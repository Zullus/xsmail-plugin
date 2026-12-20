<?php

declare(strict_types=1);

namespace XS\Mail\Cli;

use WP_CLI;
use XS\Mail\Import\WpMailSmtp;
use XS\Mail\Log;
use XS\Mail\Settings;
use XS\Mail\Tester;

/**
 * Comandos do XS Mail.
 *
 * ## EXAMPLES
 *
 *     wp xs-mail config
 *     wp xs-mail test voce@exemplo.com.br
 *     wp xs-mail log --status=failed
 *     wp xs-mail import --dry-run
 *     wp xs-mail prune
 */
final class Command
{
    public function __construct(
        private readonly Settings $settings,
        private readonly Log $log,
        private readonly Tester $tester,
    ) {
    }

    /**
     * Mostra a configuração efetiva (banco + wp-config.php). A senha nunca aparece.
     *
     * @subcommand config
     */
    public function config(): void
    {
        $rows = [];
        foreach (array_keys(Settings::CONSTANTS) as $key) {
            $value = $this->settings->get($key);
            if (Settings::isSecret($key)) {
                [$c, $suffix] = explode('_', $key, 2);
                $value = $this->settings->hasSecret($c, $suffix) ? '(definida)' : '(vazia)';
            } elseif (is_bool($value)) {
                $value = $value ? 'sim' : 'não';
            }
            $rows[] = [
                'opção'  => $key,
                'valor'  => (string) $value,
                'origem' => $this->settings->isConstant($key) ? $this->settings->constantName($key) : 'banco',
            ];
        }
        WP_CLI\Utils\format_items('table', $rows, ['opção', 'valor', 'origem']);
        WP_CLI::log('Conta principal: ' . ($this->settings->smtpEnabled() ? $this->settings->describe() : 'desativada ou incompleta (mail() do PHP)'));
        WP_CLI::log('Backup: ' . ($this->settings->backupEnabled() ? $this->settings->describe(Settings::BACKUP) : 'desativado'));
    }

    /**
     * Envia um e-mail de teste e mostra a conversa SMTP.
     *
     * ## OPTIONS
     *
     * <email>
     * : Destinatário.
     *
     * [--text]
     * : Envia em texto puro em vez de HTML.
     *
     * [--connection=<conta>]
     * : primary ou backup. Sem a opção: principal e, se falhar, backup.
     */
    public function test(array $args, array $assoc): void
    {
        $connection = (string) ($assoc['connection'] ?? '');
        $result     = $this->tester->send((string) $args[0], !isset($assoc['text']), in_array($connection, ['primary', 'backup'], true) ? $connection : '');
        if ($result['debug'] !== '') {
            WP_CLI::log($result['debug']);
        }
        foreach ($result['hints'] as $hint) {
            WP_CLI::warning($hint);
        }
        $result['ok'] ? WP_CLI::success($result['message']) : WP_CLI::error($result['error'] ?: $result['message']);
    }

    /**
     * Lista o log de e-mails.
     *
     * ## OPTIONS
     *
     * [--status=<status>]
     * : sent, failed ou pending.
     *
     * [--search=<texto>]
     * : Busca em destinatário, assunto, remetente e erro.
     *
     * [--limit=<n>]
     * : Quantos registros. Padrão: 20.
     *
     * [--format=<format>]
     * : table, json, csv…
     */
    public function log(array $args, array $assoc): void
    {
        $result = $this->log->query(
            ['status' => (string) ($assoc['status'] ?? ''), 'search' => (string) ($assoc['search'] ?? '')],
            1,
            max(1, (int) ($assoc['limit'] ?? 20))
        );
        $items = array_map(static fn (object $row): array => [
            'id'      => $row->id,
            'data'    => get_date_from_gmt((string) $row->created_at, 'Y-m-d H:i'),
            'status'  => $row->status,
            'para'    => implode(', ', [
                ...array_values(Log::decodeList((string) $row->recipients)),
                ...array_map(static fn (string $a): string => 'Cc: ' . $a, Log::headerAddresses((string) $row->headers, 'Cc')),
                ...array_map(static fn (string $a): string => 'Cco: ' . $a, Log::headerAddresses((string) $row->headers, 'Bcc')),
            ]),
            'assunto' => $row->subject,
            'erro'    => $row->error,
        ], $result['rows']);
        WP_CLI\Utils\format_items((string) ($assoc['format'] ?? 'table'), $items, ['id', 'data', 'status', 'para', 'assunto', 'erro']);
    }

    /**
     * Verifica SPF, DKIM e DMARC do domínio do remetente de cada conta ativa.
     *
     * ## OPTIONS
     *
     * [--selector=<seletor>]
     * : Seletor DKIM (padrão: procura pelos mais comuns).
     */
    public function dns(array $args, array $assoc): void
    {
        $labels = ['ok' => 'OK', 'warning' => 'ATENÇÃO', 'error' => 'PROBLEMA'];
        foreach ((new \XS\Mail\DnsCheck())->checkSettings($this->settings, (string) ($assoc['selector'] ?? '')) as $acc) {
            WP_CLI::log(sprintf("\n== %s: %s (remetente %s, servidor %s)", $acc['account'], $acc['domain'], $acc['email'], $acc['host'] ?: '-'));
            foreach (['SPF' => $acc['spf'], 'DKIM' => $acc['dkim'], 'DMARC' => $acc['dmarc']] as $name => $item) {
                WP_CLI::log(sprintf('[%s] %s — %s', $labels[$item['status']] ?? $item['status'], $name, $item['title']));
                if ($item['record'] !== '') {
                    WP_CLI::log('    ' . str_replace("\n", "\n    ", $item['record']));
                }
                foreach ($item['details'] as $line) {
                    WP_CLI::log('    · ' . $line);
                }
                foreach ($item['fix'] as $line) {
                    WP_CLI::log('    → ' . $line);
                }
            }
        }
    }

    /**
     * Importa a configuração do WP Mail SMTP. As senhas nunca aparecem.
     *
     * ## OPTIONS
     *
     * [--account=<conta>]
     * : primary ou backup. Padrão: primary.
     *
     * [--dry-run]
     * : Só mostra o que seria importado.
     *
     * [--undo]
     * : Volta à configuração de antes da última importação (até 7 dias).
     *
     * [--yes]
     * : Não pede confirmação.
     *
     * @subcommand import
     */
    public function import(array $args, array $assoc): void
    {
        $importer = new WpMailSmtp($this->settings);
        if (isset($assoc['undo'])) {
            WP_CLI::confirm('Voltar à configuração de antes da importação?', $assoc);
            $importer->undo() ? WP_CLI::success('Importação desfeita.') : WP_CLI::error('Não há importação para desfazer.');
            return;
        }
        $account = (string) ($assoc['account'] ?? 'primary');
        if (!in_array($account, ['primary', 'backup'], true)) {
            WP_CLI::error('Use --account=primary ou --account=backup.');
        }
        if (!$importer->available()) {
            WP_CLI::error('Não há configuração do WP Mail SMTP neste site.');
        }
        $c      = Settings::accountKey($account);
        $result = $importer->read($c);
        $rows   = [];
        foreach ($result['values'] as $key => $value) {
            if (Settings::isSecret($key)) {
                $value = $value !== '' ? '(definida)' : '(vazia)';
            }
            $rows[] = ['opção' => $key, 'valor' => is_bool($value) ? ($value ? 'sim' : 'não') : (string) $value];
        }
        WP_CLI\Utils\format_items('table', $rows, ['opção', 'valor']);
        foreach ($result['notes'] as $note) {
            WP_CLI::warning($note);
        }
        if (isset($assoc['dry-run'])) {
            return;
        }
        WP_CLI::confirm('Importar e substituir a conta?', $assoc);
        $importer->import($c);
        if (WpMailSmtp::active()) {
            WP_CLI::warning('O WP Mail SMTP continua ativo: desative-o.');
        }
        WP_CLI::success('Configuração importada. Para voltar: wp xs-mail import --undo');
    }

    /**
     * Apaga do log o que passou do prazo de retenção.
     */
    public function prune(): void
    {
        $deleted = $this->log->prune($this->settings->logDays());
        WP_CLI::success(sprintf('%d registro(s) apagado(s).', $deleted));
    }
}
