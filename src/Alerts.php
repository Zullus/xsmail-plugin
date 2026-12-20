<?php

declare(strict_types=1);

namespace XS\Mail;

use PHPMailer\PHPMailer\PHPMailer;
use WP_Error;

/**
 * Alertas de falha de envio, por e-mail e/ou webhook (Slack, Discord, Google Chat, Teams…).
 *
 * - Falha definitiva (wp_mail_failed) e, opcionalmente, "a principal falhou e o backup assumiu".
 * - No máximo um alerta a cada N minutos: as falhas do intervalo se acumulam e vão juntas
 *   no próximo alerta (um evento único é agendado para o fim do intervalo).
 * - O alerta por e-mail não pode depender só da conta que acabou de falhar: sai pelo wp_mail()
 *   (que já tenta o backup) e, se falhar, pela função mail() do PHP. O webhook não usa SMTP.
 * - Falha ao enviar o próprio alerta não gera outro alerta.
 */
final class Alerts
{
    public const FLUSH = 'xs_mail_alert_flush';

    private const PENDING  = 'xs_mail_alert_pending';
    private const THROTTLE = 'xs_mail_alert_throttle';
    private const MAX_ITEMS = 20;

    /** Enviando um alerta agora (impede alerta de alerta). */
    private bool $sending = false;

    /** Há falhas novas para despachar no fim da requisição. */
    private bool $dirty = false;

    public function __construct(
        private readonly Settings $settings,
        private readonly Logger $logger,
    ) {
    }

    public function register(): void
    {
        add_action('wp_mail_failed', [$this, 'onFailed'], 20); // depois do Logger
        add_action('wp_mail_succeeded', [$this, 'onSucceeded'], 20);
        add_action('shutdown', [$this, 'dispatch'], 5);        // antes do shutdown do Logger
        add_action(self::FLUSH, [$this, 'flush']);
    }

    public function enabled(): bool
    {
        return ($this->settings->alertEmailEnabled() || $this->settings->alertWebhook() !== '')
            && (bool) apply_filters('xs_mail_alerts_enabled', true);
    }

    public function onFailed(WP_Error $error): void
    {
        if ($this->sending || !$this->enabled()) {
            return;
        }
        $data = (array) $error->get_error_data();
        $this->queue([
            'type'    => 'failed',
            'to'      => implode(', ', Logger::splitAddresses($data['to'] ?? [])),
            ...self::copies(),
            'subject' => (string) ($data['subject'] ?? ''),
            'error'   => $error->get_error_message(),
            'log_id'  => $this->logger->lastId(),
        ]);
    }

    /** O backup assumiu: avisa (se ligado), porque a conta principal está com problema. */
    public function onSucceeded(array $data): void
    {
        global $phpmailer;
        if ($this->sending || !$this->enabled() || !$this->settings->alertOnBackup()) {
            return;
        }
        if (!$phpmailer instanceof MailCatcher || $phpmailer->lastConnection !== 'backup') {
            return;
        }
        $this->queue([
            'type'    => 'backup',
            'to'      => implode(', ', Logger::splitAddresses($data['to'] ?? [])),
            ...self::copies(),
            'subject' => (string) ($data['subject'] ?? ''),
            'error'   => $phpmailer->primaryError,
            'log_id'  => $this->logger->lastId(),
        ]);
    }

    /**
     * Cc e Bcc do envio atual. Vêm do PHPMailer porque o wp_mail() tira os dois dos cabeçalhos
     * antes de chamar wp_mail_failed/wp_mail_succeeded.
     *
     * @return array{cc: string, bcc: string}
     */
    private static function copies(): array
    {
        global $phpmailer;
        if (!$phpmailer instanceof PHPMailer) {
            return ['cc' => '', 'bcc' => ''];
        }
        $format = static fn (array $list): string => implode(', ', array_map(
            static fn (array $a): string => ($a[1] ?? '') !== '' ? $a[1] . ' <' . $a[0] . '>' : (string) $a[0],
            $list
        ));

        return ['cc' => $format($phpmailer->getCcAddresses()), 'bcc' => $format($phpmailer->getBccAddresses())];
    }

    /** @param array<string, mixed> $item */
    private function queue(array $item): void
    {
        $pending = $this->pending();
        $pending['count']++;
        $pending['first'] = $pending['first'] ?: time();
        $item['time']     = time();
        $pending['items'][] = $item;
        // Guarda só as últimas; o total continua contado.
        $pending['items'] = array_slice($pending['items'], -self::MAX_ITEMS);
        update_option(self::PENDING, $pending, false);
        $this->dirty = true;
    }

    /** Fim da requisição: envia agora ou agenda para o fim do intervalo. */
    public function dispatch(): void
    {
        if (!$this->dirty) {
            return;
        }
        $this->dirty = false;
        $until = (int) get_transient(self::THROTTLE);
        if ($until > time()) {
            if (!wp_next_scheduled(self::FLUSH)) {
                wp_schedule_single_event($until + 5, self::FLUSH);
            }
            return;
        }
        $this->flush();
    }

    /** Envia o resumo das falhas acumuladas. */
    public function flush(): void
    {
        $pending = $this->pending();
        if (!$pending['count'] || (int) get_transient(self::THROTTLE) > time()) {
            return;
        }
        delete_option(self::PENDING);
        $minutes = $this->settings->alertInterval();
        set_transient(self::THROTTLE, time() + $minutes * MINUTE_IN_SECONDS, $minutes * MINUTE_IN_SECONDS);

        $this->send($pending);
    }

    /**
     * Alerta de teste (botão nas configurações), sem limite de frequência.
     *
     * @return array{email: string, webhook: string}
     */
    public function test(): array
    {
        return $this->send([
            'count' => 1,
            'first' => time(),
            'items' => [[
                'type'    => 'test',
                'to'      => '',
                'subject' => __('(alerta de teste)', 'xs-mail'),
                'error'   => __('Este é um alerta de teste do XS Mail. Se você recebeu, os alertas estão funcionando.', 'xs-mail'),
                'log_id'  => 0,
                'time'    => time(),
            ]],
        ]);
    }

    /**
     * @param array{count: int, first: int, items: list<array<string, mixed>>} $pending
     * @return array{email: string, webhook: string} Resultado de cada canal ('' = não configurado).
     */
    private function send(array $pending): array
    {
        [$subject, $text] = $this->compose($pending);
        $result = ['email' => '', 'webhook' => ''];

        $this->sending = true;
        try {
            if ($this->settings->alertEmailEnabled()) {
                $result['email'] = $this->sendEmail($subject, $text);
            }
            if ($this->settings->alertWebhook() !== '') {
                $result['webhook'] = $this->sendWebhook($subject, $text, $pending);
            }
        } finally {
            $this->sending = false;
        }

        return $result;
    }

    /** @return string 'ok', 'ok (mail)' ou a mensagem de erro. */
    private function sendEmail(string $subject, string $text): string
    {
        $to    = $this->settings->alertRecipients();
        $error = '';
        $catch = static function (WP_Error $e) use (&$error): void {
            $error = $e->get_error_message();
        };
        add_action('wp_mail_failed', $catch);

        // 1) Caminho normal: conta principal e, se falhar, o backup.
        if (wp_mail($to, $subject, $text)) {
            remove_action('wp_mail_failed', $catch);
            return 'ok';
        }

        // 2) As contas SMTP falharam: tenta a função mail() do PHP, sem conta de backup.
        $first = $error;
        if (!$this->settings->smtpEnabled() && !$this->settings->backupEnabled()) {
            remove_action('wp_mail_failed', $catch);
            return $first; // já era o mail() do PHP
        }
        $error = '';
        $useMail = static function ($phpmailer): void {
            $phpmailer->isMail();
            if ($phpmailer instanceof MailCatcher) {
                $phpmailer->forceConnection('primary');
            }
        };
        add_action('phpmailer_init', $useMail, PHP_INT_MAX);
        $ok = wp_mail($to, $subject, $text);
        remove_action('phpmailer_init', $useMail, PHP_INT_MAX);
        remove_action('wp_mail_failed', $catch);

        /* translators: 1: erro do SMTP, 2: erro do mail() */
        return $ok ? 'ok (mail)' : sprintf(__('SMTP: %1$s | mail(): %2$s', 'xs-mail'), $first, $error);
    }

    /**
     * POST JSON aceito por Slack/Google Chat ("text") e Discord ("content"); os demais campos
     * servem para integrações próprias (Zapier, n8n, Make…).
     *
     * @param array{count: int, first: int, items: list<array<string, mixed>>} $pending
     */
    private function sendWebhook(string $subject, string $text, array $pending): string
    {
        $body = [
            'text'    => $subject . "\n" . $text,
            'content' => mb_substr($subject . "\n" . $text, 0, 1900), // limite do Discord: 2000
            'site'    => home_url(),
            'count'   => $pending['count'],
            'items'   => $pending['items'],
        ];
        $response = wp_remote_post($this->settings->alertWebhook(), [
            'timeout' => 10,
            'headers' => ['Content-Type' => 'application/json'],
            'body'    => (string) wp_json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ]);
        if (is_wp_error($response)) {
            return $response->get_error_message();
        }
        $code = (int) wp_remote_retrieve_response_code($response);

        /* translators: %d: código HTTP */
        return $code >= 200 && $code < 300 ? 'ok' : sprintf(__('HTTP %d', 'xs-mail'), $code) . ' ' . mb_substr(wp_remote_retrieve_body($response), 0, 200);
    }

    /**
     * @param array{count: int, first: int, items: list<array<string, mixed>>} $pending
     * @return array{0: string, 1: string} assunto e texto
     */
    private function compose(array $pending): array
    {
        $site   = wp_specialchars_decode((string) get_option('blogname'), ENT_QUOTES);
        $failed = count(array_filter($pending['items'], static fn (array $i): bool => $i['type'] === 'failed'));
        $test   = ($pending['items'][0]['type'] ?? '') === 'test';

        if ($test) {
            /* translators: %s: nome do site */
            $subject = sprintf(__('[%s] Alerta de teste do XS Mail', 'xs-mail'), $site);
        } elseif ($failed) {
            /* translators: 1: nome do site, 2: quantidade */
            $subject = sprintf(_n('[%1$s] %2$d e-mail não foi enviado', '[%1$s] %2$d e-mails não foram enviados', $pending['count'], 'xs-mail'), $site, $pending['count']);
        } else {
            /* translators: %s: nome do site */
            $subject = sprintf(__('[%s] A conta SMTP principal falhou; o backup assumiu', 'xs-mail'), $site);
        }

        $lines = [];
        if (!$test) {
            $lines[] = sprintf(
                /* translators: 1: quantidade, 2: data */
                _n('%1$d ocorrência desde %2$s.', '%1$d ocorrências desde %2$s.', $pending['count'], 'xs-mail'),
                $pending['count'],
                wp_date(get_option('date_format') . ' H:i', $pending['first'])
            );
            if ($pending['count'] > count($pending['items'])) {
                /* translators: %d: quantidade */
                $lines[] = sprintf(__('Mostrando as últimas %d.', 'xs-mail'), count($pending['items']));
            }
            $lines[] = '';
        }
        foreach ($pending['items'] as $item) {
            $label = match ($item['type']) {
                'failed' => __('NÃO ENVIADO', 'xs-mail'),
                'backup' => __('ENVIADO PELO BACKUP', 'xs-mail'),
                default  => __('TESTE', 'xs-mail'),
            };
            $lines[] = sprintf('• %s — %s', wp_date('H:i', (int) $item['time']), $label);
            if ($item['subject'] !== '') {
                $lines[] = '  ' . __('Assunto:', 'xs-mail') . ' ' . $item['subject'];
            }
            if ($item['to'] !== '') {
                $lines[] = '  ' . __('Para:', 'xs-mail') . ' ' . $item['to'];
            }
            if (($item['cc'] ?? '') !== '') {
                $lines[] = '  ' . __('Cc:', 'xs-mail') . ' ' . $item['cc'];
            }
            if (($item['bcc'] ?? '') !== '') {
                $lines[] = '  ' . __('Cco:', 'xs-mail') . ' ' . $item['bcc'];
            }
            $lines[] = '  ' . ($item['type'] === 'backup' ? __('Erro da conta principal:', 'xs-mail') : __('Erro:', 'xs-mail')) . ' ' . $item['error'];
            if (!empty($item['log_id'])) {
                $lines[] = '  ' . admin_url('admin.php?page=xs-mail&view=' . (int) $item['log_id']);
            }
            $lines[] = '';
        }
        $lines[] = __('Log de e-mails:', 'xs-mail') . ' ' . admin_url('admin.php?page=xs-mail&status=failed');
        /* translators: %d: minutos */
        $lines[] = sprintf(__('Você recebe no máximo um alerta a cada %d minutos. Configure em E-mails → Configurações → Geral.', 'xs-mail'), $this->settings->alertInterval());

        return [$subject, implode("\n", $lines)];
    }

    /** @return array{count: int, first: int, items: list<array<string, mixed>>} */
    private function pending(): array
    {
        $value = get_option(self::PENDING, []);
        $value = is_array($value) ? $value : [];

        return [
            'count' => (int) ($value['count'] ?? 0),
            'first' => (int) ($value['first'] ?? 0),
            'items' => array_values((array) ($value['items'] ?? [])),
        ];
    }
}
