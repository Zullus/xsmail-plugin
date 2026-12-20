<?php

declare(strict_types=1);

namespace XS\Mail;

/**
 * Acesso à opção `xs_mail`, com prioridade para as constantes do wp-config.php.
 *
 * Cada chave pode ser fixada por uma constante (ver CONSTANTS). Quando a constante
 * existe, o valor do banco é ignorado e o campo aparece travado na tela.
 *
 *   define('XS_MAIL_SMTP_HOST', 'smtp.exemplo.com.br');
 *   define('XS_MAIL_SMTP_PASS', 'segredo'); // texto puro, não vai para o banco
 *
 * A senha salva pelo painel fica criptografada (ver Crypto).
 */
final class Settings
{
    public const OPTION = 'xs_mail';

    public const ENCRYPTIONS = ['none', 'ssl', 'tls'];

    /** Campos guardados criptografados (sufixo da chave de cada conta). */
    public const SECRETS = ['pass', 'api_key', 'client_secret'];

    /** Chave => [constante, tipo]. */
    public const CONSTANTS = [
        'smtp_enabled'    => ['XS_MAIL_SMTP_ENABLED', 'bool'],
        'smtp_mailer'        => ['XS_MAIL_SMTP_MAILER', 'string'],
        'smtp_mode'          => ['XS_MAIL_SMTP_MODE', 'string'],
        'smtp_region'        => ['XS_MAIL_SMTP_REGION', 'string'],
        'smtp_api_id'        => ['XS_MAIL_SMTP_API_ID', 'string'],
        'smtp_api_key'       => ['XS_MAIL_SMTP_API_KEY', 'string'],
        'smtp_domain'        => ['XS_MAIL_SMTP_DOMAIN', 'string'],
        'smtp_client_id'     => ['XS_MAIL_SMTP_CLIENT_ID', 'string'],
        'smtp_client_secret' => ['XS_MAIL_SMTP_CLIENT_SECRET', 'string'],
        'smtp_tenant'        => ['XS_MAIL_SMTP_TENANT', 'string'],
        'smtp_host'       => ['XS_MAIL_SMTP_HOST', 'string'],
        'smtp_port'       => ['XS_MAIL_SMTP_PORT', 'int'],
        'smtp_encryption' => ['XS_MAIL_SMTP_ENCRYPTION', 'string'],
        'smtp_autotls'    => ['XS_MAIL_SMTP_AUTOTLS', 'bool'],
        'smtp_auth'       => ['XS_MAIL_SMTP_AUTH', 'bool'],
        'smtp_user'       => ['XS_MAIL_SMTP_USER', 'string'],
        'smtp_pass'       => ['XS_MAIL_SMTP_PASS', 'string'],
        'from_email'      => ['XS_MAIL_FROM_EMAIL', 'string'],
        'from_name'       => ['XS_MAIL_FROM_NAME', 'string'],
        'force_from'      => ['XS_MAIL_FORCE_FROM', 'bool'],
        'force_from_name' => ['XS_MAIL_FORCE_FROM_NAME', 'bool'],
        'return_path'     => ['XS_MAIL_RETURN_PATH', 'bool'],
        'log_enabled'     => ['XS_MAIL_LOG', 'bool'],
        'log_body'        => ['XS_MAIL_LOG_BODY', 'bool'],
        'log_days'        => ['XS_MAIL_LOG_DAYS', 'int'],
        'alerts'          => ['XS_MAIL_ALERTS', 'bool'],
        'alert_to'        => ['XS_MAIL_ALERT_TO', 'string'],
        'alert_webhook'   => ['XS_MAIL_ALERT_WEBHOOK', 'string'],
        'alert_interval'  => ['XS_MAIL_ALERT_INTERVAL', 'int'],
        'alert_backup'    => ['XS_MAIL_ALERT_BACKUP', 'bool'],
        // Conta de backup: usada quando o envio pela principal falha.
        'backup_enabled'    => ['XS_MAIL_BACKUP_ENABLED', 'bool'],
        'backup_mailer'        => ['XS_MAIL_BACKUP_MAILER', 'string'],
        'backup_mode'          => ['XS_MAIL_BACKUP_MODE', 'string'],
        'backup_region'        => ['XS_MAIL_BACKUP_REGION', 'string'],
        'backup_api_id'        => ['XS_MAIL_BACKUP_API_ID', 'string'],
        'backup_api_key'       => ['XS_MAIL_BACKUP_API_KEY', 'string'],
        'backup_domain'        => ['XS_MAIL_BACKUP_DOMAIN', 'string'],
        'backup_client_id'     => ['XS_MAIL_BACKUP_CLIENT_ID', 'string'],
        'backup_client_secret' => ['XS_MAIL_BACKUP_CLIENT_SECRET', 'string'],
        'backup_tenant'        => ['XS_MAIL_BACKUP_TENANT', 'string'],
        'backup_host'       => ['XS_MAIL_BACKUP_HOST', 'string'],
        'backup_port'       => ['XS_MAIL_BACKUP_PORT', 'int'],
        'backup_encryption' => ['XS_MAIL_BACKUP_ENCRYPTION', 'string'],
        'backup_autotls'    => ['XS_MAIL_BACKUP_AUTOTLS', 'bool'],
        'backup_auth'       => ['XS_MAIL_BACKUP_AUTH', 'bool'],
        'backup_user'       => ['XS_MAIL_BACKUP_USER', 'string'],
        'backup_pass'       => ['XS_MAIL_BACKUP_PASS', 'string'],
        'backup_from_email' => ['XS_MAIL_BACKUP_FROM_EMAIL', 'string'],
        'backup_from_name'  => ['XS_MAIL_BACKUP_FROM_NAME', 'string'],
    ];

    /** Prefixo das chaves de cada conta. */
    public const PRIMARY = 'smtp';
    public const BACKUP  = 'backup';

    public const DEFAULTS = [
        'smtp_enabled'    => false,
        'smtp_mailer'        => 'smtp',
        'smtp_mode'          => 'oauth',
        'smtp_region'        => '',
        'smtp_api_id'        => '',
        'smtp_api_key'       => '',
        'smtp_domain'        => '',
        'smtp_client_id'     => '',
        'smtp_client_secret' => '',
        'smtp_tenant'        => 'common',
        'smtp_host'       => '',
        'smtp_port'       => 587,
        'smtp_encryption' => 'tls',
        'smtp_autotls'    => true,
        'smtp_auth'       => true,
        'smtp_user'       => '',
        'smtp_pass'       => '',
        'from_email'      => '',
        'from_name'       => '',
        'force_from'      => false,
        'force_from_name' => false,
        'return_path'     => false,
        'log_enabled'     => true,
        'log_body'        => true,
        'log_days'        => 90,
        'alerts'          => true,
        'alert_to'        => '',
        'alert_webhook'   => '',
        'alert_interval'  => 30,
        'alert_backup'    => true,
        'backup_enabled'    => false,
        'backup_mailer'        => 'smtp',
        'backup_mode'          => 'oauth',
        'backup_region'        => '',
        'backup_api_id'        => '',
        'backup_api_key'       => '',
        'backup_domain'        => '',
        'backup_client_id'     => '',
        'backup_client_secret' => '',
        'backup_tenant'        => 'common',
        'backup_host'       => '',
        'backup_port'       => 587,
        'backup_encryption' => 'tls',
        'backup_autotls'    => true,
        'backup_auth'       => true,
        'backup_user'       => '',
        'backup_pass'       => '',
        'backup_from_email' => '',
        'backup_from_name'  => '',
    ];

    /** @var array<string, mixed>|null */
    private ?array $cache = null;

    /** Valores guardados no banco (sem as constantes), já com os padrões. */
    public function stored(): array
    {
        if ($this->cache === null) {
            $value       = get_option(self::OPTION, []);
            $this->cache = (is_array($value) ? $value : []) + self::DEFAULTS;
        }

        return $this->cache;
    }

    /** Esquece o cache (depois de salvar a opção). */
    public function flush(): void
    {
        $this->cache = null;
    }

    /** O valor está fixado no wp-config.php? */
    public function isConstant(string $key): bool
    {
        return isset(self::CONSTANTS[$key]) && defined(self::CONSTANTS[$key][0]);
    }

    public function constantName(string $key): string
    {
        return self::CONSTANTS[$key][0] ?? '';
    }

    /** Valor efetivo: constante, senão banco, senão padrão. A senha volta descriptografada. */
    public function get(string $key): mixed
    {
        if ($this->isConstant($key)) {
            return self::cast(constant(self::CONSTANTS[$key][0]), self::CONSTANTS[$key][1]);
        }
        $value = $this->stored()[$key] ?? (self::DEFAULTS[$key] ?? null);
        if (self::isSecret($key)) {
            return Crypto::decrypt((string) $value);
        }

        return isset(self::CONSTANTS[$key]) ? self::cast($value, self::CONSTANTS[$key][1]) : $value;
    }

    /** A chave guarda um segredo (senha, chave de API, client secret)? */
    public static function isSecret(string $key): bool
    {
        foreach (self::SECRETS as $suffix) {
            if ($key === self::PRIMARY . '_' . $suffix || $key === self::BACKUP . '_' . $suffix) {
                return true;
            }
        }

        return false;
    }

    /** Conta principal ativada e pronta para enviar. */
    public function smtpEnabled(): bool
    {
        return (bool) $this->get('smtp_enabled') && $this->ready(self::PRIMARY);
    }

    /** Conta de backup ligada e pronta para enviar. */
    public function backupEnabled(): bool
    {
        return (bool) $this->get('backup_enabled') && $this->ready(self::BACKUP);
    }

    /** Provedor da conta (ver Providers). */
    public function mailer(string $c = self::PRIMARY): string
    {
        $mailer = sanitize_key((string) $this->get($c . '_mailer'));

        return Providers::exists($mailer) ? $mailer : 'smtp';
    }

    /** Gmail/Outlook: oauth | smtp. Zoho: personal | (qualquer outro = organização). */
    public function mode(string $c = self::PRIMARY): string
    {
        return sanitize_key((string) $this->get($c . '_mode'));
    }

    /**
     * Como a conta envia: 'smtp' (inclui Zoho e Gmail/Outlook com senha de app),
     * o id do provedor de API (ses, sendgrid…) ou gmail/outlook com OAuth.
     */
    public function transport(string $c = self::PRIMARY): string
    {
        $mailer = $this->mailer($c);
        if (Providers::isApi($mailer)) {
            return $mailer;
        }
        if (in_array($mailer, Providers::OAUTH, true) && $this->mode($c) !== 'smtp') {
            return $mailer;
        }

        return 'smtp';
    }

    /** Envia pela API HTTP do provedor (inclui OAuth), não por SMTP? */
    public function usesApi(string $c = self::PRIMARY): bool
    {
        return $this->transport($c) !== 'smtp';
    }

    /** A conta tem o mínimo para enviar? */
    public function ready(string $c = self::PRIMARY): bool
    {
        return match ($this->transport($c)) {
            'smtp'    => $this->host($c) !== '',
            'ses'     => $this->apiId($c) !== '' && $this->apiKey($c) !== '',
            'mailgun' => $this->apiKey($c) !== '' && $this->domain($c) !== '',
            'gmail'   => OAuth::connected($this, $c, 'google'),
            'outlook' => OAuth::connected($this, $c, 'microsoft'),
            default   => $this->apiKey($c) !== '',
        };
    }

    /** Nome do transporte para a tela e o log ("SMTP — host:porta", "Amazon SES (API)"…). */
    public function describe(string $c = self::PRIMARY): string
    {
        $t = $this->transport($c);
        if ($t === 'smtp') {
            $prefix = $this->mailer($c) === 'smtp' ? 'SMTP' : Providers::label($this->mailer($c)) . ' — SMTP';

            return sprintf('%s %s:%d', $prefix, $this->host($c), $this->port($c));
        }
        if (in_array($t, Providers::OAUTH, true)) {
            $email = OAuth::email($c);

            /* translators: 1: provedor, 2: conta conectada */
            return trim(sprintf(__('%1$s (OAuth) %2$s', 'xs-mail'), Providers::label($t), $email));
        }

        /* translators: %s: provedor */
        return sprintf(__('%s (API)', 'xs-mail'), Providers::label($t));
    }

    /** Rótulo de um transporte de API para a tela ("API Amazon SES", "Gmail (OAuth)"). */
    public static function apiLabel(string $transport): string
    {
        return in_array($transport, Providers::OAUTH, true)
            ? Providers::label($transport) . ' (OAuth)'
            /* translators: %s: provedor */
            : sprintf(__('API %s', 'xs-mail'), Providers::label($transport));
    }

    /** @param string $c self::PRIMARY ou self::BACKUP */
    public function host(string $c = self::PRIMARY): string
    {
        $mailer = $this->mailer($c);
        if (isset(Providers::SMTP_PRESETS[$mailer])) {
            return Providers::SMTP_PRESETS[$mailer][0];
        }
        if ($mailer === 'zoho') {
            return Providers::zohoHost($this->region($c), $this->mode($c) !== 'personal');
        }

        return trim((string) $this->get($c . '_host'));
    }

    public function port(string $c = self::PRIMARY): int
    {
        $mailer = $this->mailer($c);
        if (isset(Providers::SMTP_PRESETS[$mailer])) {
            return Providers::SMTP_PRESETS[$mailer][1];
        }
        if ($mailer === 'zoho') {
            return 465;
        }
        $port = (int) $this->get($c . '_port');

        return $port > 0 && $port < 65536 ? $port : self::defaultPort($this->encryption($c));
    }

    /** none | ssl | tls */
    public function encryption(string $c = self::PRIMARY): string
    {
        $mailer = $this->mailer($c);
        if (isset(Providers::SMTP_PRESETS[$mailer])) {
            return Providers::SMTP_PRESETS[$mailer][2];
        }
        if ($mailer === 'zoho') {
            return 'ssl';
        }
        $value = strtolower((string) $this->get($c . '_encryption'));

        return in_array($value, self::ENCRYPTIONS, true) ? $value : 'tls';
    }

    /** Região: do SES (us-east-1…), do Mailgun (us/eu) ou do Zoho (com, eu…). */
    public function region(string $c = self::PRIMARY): string
    {
        $region = strtolower(trim((string) $this->get($c . '_region')));

        return match ($this->mailer($c)) {
            'ses'     => preg_match('/^[a-z]{2}(-[a-z]+)+-\d$/', $region) ? $region : 'us-east-1',
            'mailgun' => $region === 'eu' ? 'eu' : 'us',
            'zoho'    => isset(Providers::ZOHO_REGIONS[$region]) ? $region : 'com',
            default   => $region,
        };
    }

    /** Access key ID (Amazon SES). */
    public function apiId(string $c = self::PRIMARY): string
    {
        return trim((string) $this->get($c . '_api_id'));
    }

    /** Chave/token da API (descriptografada). */
    public function apiKey(string $c = self::PRIMARY): string
    {
        return trim((string) $this->get($c . '_api_key'));
    }

    /** Domínio de envio (Mailgun). */
    public function domain(string $c = self::PRIMARY): string
    {
        return strtolower(trim((string) $this->get($c . '_domain')));
    }

    public function clientId(string $c = self::PRIMARY): string
    {
        return trim((string) $this->get($c . '_client_id'));
    }

    public function clientSecret(string $c = self::PRIMARY): string
    {
        return trim((string) $this->get($c . '_client_secret'));
    }

    /** Tenant do Microsoft Entra ID: common, organizations, consumers ou o ID do diretório. */
    public function tenant(string $c = self::PRIMARY): string
    {
        $tenant = trim((string) $this->get($c . '_tenant'));

        return preg_match('/^[A-Za-z0-9.-]+$/', $tenant) ? $tenant : 'common';
    }

    /** Nome da conta nas telas, REST e log (primary, backup) → prefixo das chaves (smtp, backup). */
    public static function accountKey(string $connection): string
    {
        return $connection === 'backup' ? self::BACKUP : self::PRIMARY;
    }

    /** Há segredo salvo (no banco ou na constante)? */
    public function hasSecret(string $c, string $suffix): bool
    {
        $key = $c . '_' . $suffix;

        return $this->isConstant($key) ? (string) $this->get($key) !== '' : (string) ($this->stored()[$key] ?? '') !== '';
    }

    /**
     * Configuração da API de uma conta, no formato dos transportes (Transport\Api).
     *
     * @return array{mailer: string, connection: string, api_id: string, api_key: string, region: string, domain: string}
     */
    public function apiConfig(string $c = self::PRIMARY): array
    {
        return [
            'mailer'     => $this->transport($c),
            'connection' => $c,
            'api_id'     => $this->apiId($c),
            'api_key'    => $this->apiKey($c),
            'region'     => $this->region($c),
            'domain'     => $this->domain($c),
        ];
    }

    public function autoTls(string $c = self::PRIMARY): bool
    {
        return $this->mailer($c) !== 'smtp' || (bool) $this->get($c . '_autotls');
    }

    public function auth(string $c = self::PRIMARY): bool
    {
        return $this->mailer($c) !== 'smtp' || (bool) $this->get($c . '_auth');
    }

    public function user(string $c = self::PRIMARY): string
    {
        return (string) $this->get($c . '_user');
    }

    public function password(string $c = self::PRIMARY): string
    {
        return (string) $this->get($c . '_pass');
    }

    /** Há senha salva (no banco ou na constante)? */
    public function hasPassword(string $c = self::PRIMARY): bool
    {
        return $this->hasSecret($c, 'pass');
    }

    /** Remetente próprio da conta de backup ('' = o mesmo da principal). */
    public function backupFromEmail(): string
    {
        $email = sanitize_email((string) $this->get('backup_from_email'));

        return is_email($email) ? $email : '';
    }

    public function backupFromName(): string
    {
        return trim((string) $this->get('backup_from_name'));
    }

    /** E-mail do remetente configurado, ou '' para não mexer no do WordPress. */
    public function fromEmail(): string
    {
        $email = sanitize_email((string) $this->get('from_email'));

        return is_email($email) ? $email : '';
    }

    public function fromName(): string
    {
        return trim((string) $this->get('from_name'));
    }

    public function forceFrom(): bool
    {
        return (bool) $this->get('force_from');
    }

    public function forceFromName(): bool
    {
        return (bool) $this->get('force_from_name');
    }

    /** Return-Path (envelope sender) igual ao e-mail do remetente. */
    public function returnPath(): bool
    {
        return (bool) $this->get('return_path');
    }

    public function logEnabled(): bool
    {
        return (bool) $this->get('log_enabled');
    }

    /** Guardar assunto e corpo completos? Desligado, só o assunto e os metadados. */
    public function logBody(): bool
    {
        return (bool) $this->get('log_body');
    }

    /** Dias de retenção do log (0 = para sempre). */
    public function logDays(): int
    {
        return max(0, (int) $this->get('log_days'));
    }

    /** Alerta por e-mail ligado. */
    public function alertEmailEnabled(): bool
    {
        return (bool) $this->get('alerts');
    }

    /** @return string[] Destinatários dos alertas (padrão: e-mail do administrador). */
    public function alertRecipients(): array
    {
        $emails = array_values(array_filter(array_map('trim', explode(',', (string) $this->get('alert_to'))), 'is_email'));

        return $emails ?: [(string) get_option('admin_email')];
    }

    /** URL do webhook ('' = desligado). */
    public function alertWebhook(): string
    {
        $url = trim((string) $this->get('alert_webhook'));

        // Validação só de formato: o webhook pode ser interno (n8n na mesma rede, por exemplo).
        return filter_var($url, FILTER_VALIDATE_URL) && preg_match('#^https?://#i', $url) ? $url : '';
    }

    /** Intervalo mínimo entre alertas, em minutos (5 a 1440). */
    public function alertInterval(): int
    {
        return max(5, min(1440, (int) $this->get('alert_interval') ?: 30));
    }

    /** Avisar também quando a conta de backup assumir o envio. */
    public function alertOnBackup(): bool
    {
        return (bool) $this->get('alert_backup');
    }

    public static function defaultPort(string $encryption): int
    {
        return match ($encryption) {
            'ssl'   => 465,
            'none'  => 25,
            default => 587,
        };
    }

    /** Remetente padrão do WordPress (wordpress@dominio), usado para saber se alguém já trocou o From. */
    public static function wordpressFrom(): string
    {
        $host = (string) wp_parse_url(network_home_url(), PHP_URL_HOST);
        if (str_starts_with($host, 'www.')) {
            $host = substr($host, 4);
        }

        return 'wordpress@' . $host;
    }

    private static function cast(mixed $value, string $type): mixed
    {
        return match ($type) {
            'bool'  => is_string($value) ? filter_var($value, FILTER_VALIDATE_BOOLEAN) : (bool) $value,
            'int'   => (int) $value,
            default => is_scalar($value) ? (string) $value : '',
        };
    }
}
