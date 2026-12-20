<?php

declare(strict_types=1);

namespace XS\Mail;

use PHPMailer\PHPMailer\PHPMailer;
use WP_Error;

/**
 * Registra no Log cada chamada ao wp_mail() e o resultado.
 *
 *   pre_wp_mail         (prioridade máxima) cria a linha "pending", com os argumentos finais
 *   phpmailer_init      completa com remetente, tipo de conteúdo e transporte efetivos
 *   wp_mail_succeeded   marca "sent"
 *   wp_mail_failed      marca "failed" com a mensagem de erro do PHPMailer
 *
 * Se outro plugin interromper o wp_mail() pelo pre_wp_mail, nada é registrado.
 */
final class Logger
{
    /** @var list<int> Linhas abertas (wp_mail dentro de wp_mail é raro, mas possível). */
    private array $open = [];

    /** Linha do último envio concluído (para o alerta apontar o registro). */
    private int $lastId = 0;

    /** Id da linha de origem quando o envio é um "Reenviar" do log. */
    private int $resentFrom = 0;

    public function __construct(
        private readonly Settings $settings,
        private readonly Log $log,
    ) {
    }

    public function register(): void
    {
        add_filter('pre_wp_mail', [$this, 'start'], PHP_INT_MAX, 2);
        add_action('phpmailer_init', [$this, 'details'], PHP_INT_MAX);
        add_action('wp_mail_succeeded', [$this, 'succeeded']);
        add_action('wp_mail_failed', [$this, 'failed']);
        add_action('shutdown', [$this, 'shutdown']);
    }

    /** O próximo wp_mail() é um reenvio da linha $id. */
    public function markResend(int $id): void
    {
        $this->resentFrom = $id;
    }

    /**
     * @param null|bool $short Retorno de outro plugin que interrompeu o envio.
     * @param array<string, mixed> $atts
     */
    public function start(mixed $short, array $atts): mixed
    {
        $resentFrom       = $this->resentFrom;
        $this->resentFrom = 0;
        if ($short !== null || !$this->settings->logEnabled()) {
            return $short;
        }

        $body = $this->settings->logBody();
        $id   = $this->log->insert([
            'recipients'  => Log::encodeList(self::splitAddresses($atts['to'] ?? [])),
            'subject'     => (string) ($atts['subject'] ?? ''),
            'message'     => $body ? (string) ($atts['message'] ?? '') : '',
            'headers'     => Log::encodeList(self::splitHeaders($atts['headers'] ?? [])),
            'attachments' => Log::encodeList(self::splitAttachments($atts['attachments'] ?? [])),
            'source'      => self::source(),
            'resent_from' => $resentFrom,
            'mailer'      => $this->settings->smtpEnabled() ? $this->settings->transport() : 'mail',
        ]);
        if ($id) {
            $this->open[] = $id;
        }

        return $short;
    }

    public function details(PHPMailer $phpmailer): void
    {
        $id = end($this->open);
        if (!$id) {
            return;
        }
        $this->log->update($id, [
            'from_email'   => mb_substr(trim($phpmailer->FromName . ' <' . $phpmailer->From . '>'), 0, 255),
            'content_type' => (string) $phpmailer->ContentType,
            'mailer'       => $phpmailer->Mailer === Mailer::API_MAILER ? $this->settings->transport() : (string) $phpmailer->Mailer,
        ]);
    }

    public function lastId(): int
    {
        return $this->lastId;
    }

    public function succeeded(): void
    {
        $id           = (int) array_pop($this->open);
        $this->lastId = $id;
        if ($id) {
            $this->log->update($id, ['status' => 'sent', 'error' => ''] + $this->connectionInfo());
        }
    }

    public function failed(WP_Error $error): void
    {
        $id           = (int) array_pop($this->open);
        $this->lastId = $id;
        if ($id) {
            $this->log->update($id, ['status' => 'failed', 'error' => $error->get_error_message()] + $this->connectionInfo());
        }
    }

    /** Qual conta enviou (principal/backup) e o erro da principal quando caiu para o backup. */
    private function connectionInfo(): array
    {
        global $phpmailer;
        if (!$phpmailer instanceof MailCatcher) {
            return ['connection' => 'primary'];
        }
        $info = ['connection' => $phpmailer->lastConnection, 'primary_error' => $phpmailer->primaryError];
        if ($phpmailer->lastConnection === 'backup') {
            $info['mailer']     = $this->settings->transport(Settings::BACKUP);
            $info['from_email'] = mb_substr($phpmailer->backupFrom, 0, 255);
        }

        return $info;
    }

    /** Fim da requisição com envio sem resposta (fatal, timeout, exit no meio). */
    public function shutdown(): void
    {
        foreach ($this->open as $id) {
            $this->log->update($id, ['status' => 'failed', 'error' => __('O envio foi interrompido antes de terminar.', 'xs-mail')]);
        }
        $this->open = [];
    }

    /**
     * Quem chamou o wp_mail(): "plugins/contact-form-7", "themes/meu-tema", "WordPress"…
     */
    public static function source(): string
    {
        // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace
        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
            if (($frame['function'] ?? '') !== 'wp_mail' || empty($frame['file'])) {
                continue;
            }

            return self::describePath((string) $frame['file']);
        }

        return '';
    }

    public static function describePath(string $file): string
    {
        $file = wp_normalize_path($file);
        foreach ([WP_PLUGIN_DIR => 'plugins', WPMU_PLUGIN_DIR => 'mu-plugins', get_theme_root() => 'themes'] as $dir => $label) {
            $dir = trailingslashit(wp_normalize_path((string) $dir));
            if (str_starts_with($file, $dir)) {
                $slug = strtok(substr($file, strlen($dir)), '/');

                return $label . '/' . $slug;
            }
        }
        $abs = wp_normalize_path(ABSPATH);
        if (str_starts_with($file, $abs . 'wp-includes/') || str_starts_with($file, $abs . 'wp-admin/')) {
            return 'WordPress';
        }

        return str_starts_with($file, $abs) ? substr($file, strlen($abs)) : basename($file);
    }

    /**
     * @return list<string>
     */
    public static function splitAddresses(mixed $to): array
    {
        if (is_array($to)) {
            return array_values(array_filter(array_map('trim', array_map('strval', $to))));
        }

        return array_values(array_filter(array_map('trim', explode(',', (string) $to))));
    }

    /**
     * @return list<string>
     */
    public static function splitHeaders(mixed $headers): array
    {
        if (is_array($headers)) {
            return array_values(array_filter(array_map('trim', array_map('strval', $headers))));
        }

        return array_values(array_filter(array_map('trim', explode("\n", str_replace("\r\n", "\n", (string) $headers)))));
    }

    /**
     * @return array<int|string, string> Chave string = nome do arquivo no e-mail.
     */
    public static function splitAttachments(mixed $attachments): array
    {
        if (is_array($attachments)) {
            return array_filter(array_map('strval', array_filter($attachments, 'is_scalar')));
        }

        return array_values(array_filter(explode("\n", str_replace("\r\n", "\n", (string) $attachments))));
    }
}
