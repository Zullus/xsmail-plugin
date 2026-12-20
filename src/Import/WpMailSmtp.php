<?php

declare(strict_types=1);

namespace XS\Mail\Import;

use XS\Mail\Crypto;
use XS\Mail\OAuth;
use XS\Mail\Providers;
use XS\Mail\Settings;

/**
 * Importa a configuração do WP Mail SMTP para a conta principal ou de backup.
 *
 * Lê a opção `wp_mail_smtp` direto do banco, então funciona com o plugin desativado ou já
 * removido, e respeita as constantes WPMS_* do wp-config.php. Nada do WP Mail SMTP é alterado.
 *
 * A configuração anterior do XS Mail fica guardada por UNDO_DAYS dias para desfazer.
 */
final class WpMailSmtp
{
    public const SOURCE    = 'wp_mail_smtp';
    public const UNDO_DAYS = 7;

    private const KEY  = 'wp_mail_smtp_mail_key';
    private const UNDO = 'xs_mail_import_undo';

    /** Mailer do WP Mail SMTP => provedor do XS Mail. Mailjet entra pelo SMTP dele. */
    private const MAILERS = [
        'smtp'       => 'smtp',
        'gmail'      => 'gmail',
        'outlook'    => 'outlook',
        'zoho'       => 'zoho',
        'amazonses'  => 'ses',
        'sendgrid'   => 'sendgrid',
        'mailgun'    => 'mailgun',
        'sendinblue' => 'brevo',
        'postmark'   => 'postmark',
        'resend'     => 'resend',
        'mailjet'    => 'smtp',
    ];

    /** [grupo][chave] => constante do WP Mail SMTP (só valem com WPMS_ON). */
    private const CONSTANTS = [
        'mail' => [
            'mailer'           => 'WPMS_MAILER',
            'from_email'       => 'WPMS_MAIL_FROM',
            'from_name'        => 'WPMS_MAIL_FROM_NAME',
            'from_email_force' => 'WPMS_MAIL_FROM_FORCE',
            'from_name_force'  => 'WPMS_MAIL_FROM_NAME_FORCE',
            'return_path'      => 'WPMS_SET_RETURN_PATH',
        ],
        'smtp' => [
            'host'       => 'WPMS_SMTP_HOST',
            'port'       => 'WPMS_SMTP_PORT',
            'encryption' => 'WPMS_SSL',
            'auth'       => 'WPMS_SMTP_AUTH',
            'autotls'    => 'WPMS_SMTP_AUTOTLS',
            'user'       => 'WPMS_SMTP_USER',
            'pass'       => 'WPMS_SMTP_PASS',
        ],
        'gmail'      => ['client_id' => 'WPMS_GMAIL_CLIENT_ID', 'client_secret' => 'WPMS_GMAIL_CLIENT_SECRET'],
        'outlook'    => ['client_id' => 'WPMS_OUTLOOK_CLIENT_ID', 'client_secret' => 'WPMS_OUTLOOK_CLIENT_SECRET'],
        'zoho'       => ['domain' => 'WPMS_ZOHO_DOMAIN'],
        'amazonses'  => ['client_id' => 'WPMS_AMAZONSES_CLIENT_ID', 'client_secret' => 'WPMS_AMAZONSES_CLIENT_SECRET', 'region' => 'WPMS_AMAZONSES_REGION'],
        'mailgun'    => ['api_key' => 'WPMS_MAILGUN_API_KEY', 'domain' => 'WPMS_MAILGUN_DOMAIN', 'region' => 'WPMS_MAILGUN_REGION'],
        'mailjet'    => ['api_key' => 'WPMS_MAILJET_API_KEY', 'secret_key' => 'WPMS_MAILJET_SECRET_KEY'],
        'sendgrid'   => ['api_key' => 'WPMS_SENDGRID_API_KEY'],
        'sendinblue' => ['api_key' => 'WPMS_SENDINBLUE_API_KEY'],
        'postmark'   => ['server_api_token' => 'WPMS_POSTMARK_SERVER_API_TOKEN', 'message_stream' => 'WPMS_POSTMARK_MESSAGE_STREAM'],
        'resend'     => ['api_key' => 'WPMS_RESEND_API_KEY'],
        'general'    => ['do_not_send' => 'WPMS_DO_NOT_SEND'],
    ];

    public function __construct(private readonly Settings $settings)
    {
    }

    /** Há configuração do WP Mail SMTP neste site? */
    public function available(): bool
    {
        $o = get_option(self::SOURCE);

        return (is_array($o) && !empty($o['mail'])) || ($this->constantsOn() && defined('WPMS_MAILER'));
    }

    /** O WP Mail SMTP (gratuito ou Pro) está ativo? */
    public static function active(): bool
    {
        return defined('WPMS_PLUGIN_VER') || function_exists('wp_mail_smtp');
    }

    /** Nome do mailer de origem, como o WP Mail SMTP chama. */
    public function sourceMailer(): string
    {
        return sanitize_key((string) $this->get('mail', 'mailer')) ?: 'mail';
    }

    /**
     * O que seria importado, já no formato da opção `xs_mail` (segredos em texto puro: não mostrar).
     *
     * @param string $c Settings::PRIMARY ou Settings::BACKUP
     * @return array{values: array<string, mixed>, notes: list<string>, account: bool}
     *         account = false: só o remetente pôde ser aproveitado
     */
    public function read(string $c = Settings::PRIMARY): array
    {
        $values = [];
        $notes  = [];
        $source = $this->sourceMailer();
        $mailer = self::MAILERS[$source] ?? '';

        $from = sanitize_email((string) $this->get('mail', 'from_email'));
        $from = is_email($from) ? $from : '';
        $name = $this->text('mail', 'from_name');
        if ($c === Settings::BACKUP) {
            $values += ['backup_from_email' => $from, 'backup_from_name' => $name];
        } else {
            $values += [
                'from_email'      => $from,
                'from_name'       => $name,
                'force_from'      => $this->bool($this->get('mail', 'from_email_force')),
                'force_from_name' => $this->bool($this->get('mail', 'from_name_force')),
                'return_path'     => $this->bool($this->get('mail', 'return_path')),
            ];
        }

        if ($mailer === '') {
            $notes[] = $source === 'mail'
                ? __('O WP Mail SMTP estava no mailer padrão (mail() do PHP), sem conta de envio: só o remetente será importado.', 'xs-mail')
                /* translators: %s: serviço usado no WP Mail SMTP */
                : sprintf(__('O XS Mail não tem o serviço "%s": só o remetente será importado. Se ele oferecer SMTP, configure em "Outro SMTP".', 'xs-mail'), $source);
        } else {
            // Parte do padrão da conta, para não sobrar campo do provedor anterior.
            foreach (Settings::DEFAULTS as $key => $default) {
                if (str_starts_with($key, $c . '_') && !str_starts_with($key, 'backup_from_')) {
                    $values[$key] = $default;
                }
            }
            $account = match ($source) {
                'smtp'    => $this->smtp($notes),
                'mailjet' => [
                    'host' => 'in-v3.mailjet.com', 'port' => 587, 'encryption' => 'tls',
                    'user' => $this->text('mailjet', 'api_key'), 'pass' => $this->text('mailjet', 'secret_key'),
                ],
                'gmail', 'outlook' => $this->oauth($source, $notes),
                'zoho'      => $this->zoho($from, $notes),
                'amazonses' => [
                    'api_id' => $this->text($source, 'client_id'), 'api_key' => $this->text($source, 'client_secret'),
                    'region' => strtolower($this->text($source, 'region')),
                ],
                'mailgun'  => [
                    'api_key' => $this->text($source, 'api_key'), 'domain' => strtolower($this->text($source, 'domain')),
                    'region'  => strtolower($this->text($source, 'region')) === 'eu' ? 'eu' : 'us',
                ],
                'postmark' => $this->postmark($notes),
                default    => ['api_key' => $this->text($source, 'api_key')],
            };
            if ($source === 'mailjet') {
                $notes[] = __('O Mailjet será usado pelo SMTP dele, com a mesma chave e a mesma chave secreta.', 'xs-mail');
            }
            foreach (['mailer' => $mailer, 'enabled' => true] + $account as $suffix => $value) {
                $values[$c . '_' . $suffix] = $value;
            }
        }

        if ($this->bool($this->get('general', 'do_not_send'))) {
            $notes[] = __('A opção "não enviar e-mails" do WP Mail SMTP está ligada e não existe no XS Mail: depois de importar, o site passa a enviar.', 'xs-mail');
        }
        $locked = array_filter(array_keys($values), [$this->settings, 'isConstant']);
        if ($locked) {
            $notes[] = sprintf(
                /* translators: %s: lista de constantes */
                __('Campos fixados no wp-config.php não mudam: %s.', 'xs-mail'),
                implode(', ', array_map([$this->settings, 'constantName'], $locked))
            );
            $values = array_diff_key($values, array_flip($locked));
        }

        return ['values' => $values, 'notes' => $notes, 'account' => $mailer !== ''];
    }

    /**
     * Grava na conta escolhida. A configuração atual fica guardada para desfazer.
     *
     * @return array{values: array<string, mixed>, notes: list<string>, account: bool}
     */
    public function import(string $c = Settings::PRIMARY): array
    {
        $result = $this->read($c);
        $stored = get_option(Settings::OPTION, []);
        $stored = is_array($stored) ? $stored : [];
        set_transient(self::UNDO, ['options' => $stored, 'time' => time()], self::UNDO_DAYS * DAY_IN_SECONDS);

        $new = $result['values'];
        foreach ($new as $key => $value) {
            if (Settings::isSecret($key)) {
                $new[$key] = Crypto::encrypt((string) $value);
            }
        }
        $this->save($new + $stored);

        return $result;
    }

    /** Momento da importação que ainda pode ser desfeita (0 = nenhuma). */
    public function undoTime(): int
    {
        $undo = get_transient(self::UNDO);

        return is_array($undo) ? (int) ($undo['time'] ?? 0) : 0;
    }

    /** Volta a configuração do XS Mail para como estava antes da importação. */
    public function undo(): bool
    {
        $undo = get_transient(self::UNDO);
        if (!is_array($undo) || !is_array($undo['options'] ?? null)) {
            return false;
        }
        $this->save($undo['options']);
        delete_transient(self::UNDO);

        return true;
    }

    /** @param array<string, mixed> $options já no formato da opção, com os segredos criptografados */
    private function save(array $options): void
    {
        // No painel, o sanitize registrado espera os campos do formulário e descartaria valores.
        if (isset(get_registered_settings()[Settings::OPTION])) {
            unregister_setting('xs_mail', Settings::OPTION);
        }
        update_option(Settings::OPTION, $options);
        $this->settings->flush();
    }

    /**
     * @param list<string> $notes
     * @return array<string, mixed>
     */
    private function smtp(array &$notes): array
    {
        $encryption = strtolower($this->text('smtp', 'encryption'));
        $encryption = in_array($encryption, Settings::ENCRYPTIONS, true) ? $encryption : 'none';
        $port       = (int) $this->get('smtp', 'port');
        $pass       = $this->password();
        if ($pass === null) {
            $notes[] = __('A senha está criptografada e não pôde ser lida (a chave do WP Mail SMTP não está neste site). Digite a senha na conta depois de importar.', 'xs-mail');
        }

        return [
            'host'       => $this->text('smtp', 'host'),
            'port'       => $port > 0 && $port < 65536 ? $port : Settings::defaultPort($encryption),
            'encryption' => $encryption,
            'autotls'    => $this->bool($this->get('smtp', 'autotls')),
            'auth'       => $this->bool($this->get('smtp', 'auth')),
            'user'       => $this->text('smtp', 'user'),
            'pass'       => (string) $pass,
        ];
    }

    /**
     * @param list<string> $notes
     * @return array<string, mixed>
     */
    private function oauth(string $source, array &$notes): array
    {
        $id = $this->text($source, 'client_id');
        $notes[] = $id === ''
            ? __('Não há Client ID salvo (configuração em um clique do WP Mail SMTP, por exemplo). Crie o app OAuth ou use uma senha de app na conta.', 'xs-mail')
            : sprintf(
                /* translators: %s: endereço de redirecionamento */
                __('A autorização da conta não pode ser copiada. Depois de importar, acrescente %s às URIs de redirecionamento do app e clique em "Conectar".', 'xs-mail'),
                OAuth::redirectUri()
            );

        return ['mode' => 'oauth', 'client_id' => $id, 'client_secret' => $this->text($source, 'client_secret')];
    }

    /**
     * @param list<string> $notes
     * @return array<string, mixed>
     */
    private function zoho(string $from, array &$notes): array
    {
        $region  = strtolower($this->text('zoho', 'domain'));
        $notes[] = __('No WP Mail SMTP o Zoho usa OAuth; no XS Mail, SMTP. Depois de importar, confira o usuário e o tipo de conta e digite a senha (ou senha de app) do Zoho.', 'xs-mail');

        return ['mode' => 'pro', 'region' => isset(Providers::ZOHO_REGIONS[$region]) ? $region : 'com', 'user' => $from];
    }

    /**
     * @param list<string> $notes
     * @return array<string, mixed>
     */
    private function postmark(array &$notes): array
    {
        $stream = $this->text('postmark', 'message_stream');
        if ($stream !== '' && $stream !== 'outbound') {
            /* translators: %s: message stream */
            $notes[] = sprintf(__('O Message Stream "%s" não é importado: defina pelo filtro xs_mail_postmark_stream.', 'xs-mail'), $stream);
        }

        return ['api_key' => $this->text('postmark', 'server_api_token')];
    }

    /** Senha do SMTP em texto puro; null se estiver criptografada e não for possível abrir. */
    private function password(): ?string
    {
        if ($this->constant('smtp', 'pass') !== null) {
            return (string) $this->constant('smtp', 'pass');
        }
        $value = $this->option('smtp', 'pass');
        $value = is_string($value) ? $value : '';
        $raw   = base64_decode($value, true);
        // Versões antigas guardavam a senha sem criptografia.
        if ($raw === false || strlen($raw) < SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + SODIUM_CRYPTO_SECRETBOX_MACBYTES) {
            return stripslashes($value);
        }
        $key = defined('WPMS_CRYPTO_KEY') ? (string) constant('WPMS_CRYPTO_KEY') : (string) base64_decode((string) get_option(self::KEY, ''));
        if (strlen($key) !== SODIUM_CRYPTO_SECRETBOX_KEYBYTES) {
            return null;
        }
        $plain = sodium_crypto_secretbox_open(
            substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
            substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
            $key
        );

        // O WP Mail SMTP também tira as barras do valor aberto antes de autenticar.
        return $plain === false ? null : stripslashes($plain);
    }

    private function text(string $group, string $key): string
    {
        $value = $this->get($group, $key);
        $value = is_scalar($value) ? trim((string) $value) : '';

        // Chaves e segredos passam como estão: a limpeza de texto poderia mudar o valor.
        return in_array($key, ['api_key', 'secret_key', 'client_secret', 'server_api_token'], true) ? $value : sanitize_text_field($value);
    }

    /** Constante, senão banco (sem as barras, como o WP Mail SMTP lê). Null = não existe. */
    private function get(string $group, string $key): mixed
    {
        $value = $this->constant($group, $key);
        if ($value !== null) {
            return $value;
        }
        $value = $this->option($group, $key);

        return is_string($value) ? stripslashes($value) : $value;
    }

    private function option(string $group, string $key): mixed
    {
        $o = get_option(self::SOURCE);

        return is_array($o) && is_array($o[$group] ?? null) ? ($o[$group][$key] ?? null) : null;
    }

    private function constant(string $group, string $key): mixed
    {
        $name = self::CONSTANTS[$group][$key] ?? '';
        if ($name === '' || !$this->constantsOn() || !defined($name)) {
            return null;
        }
        $value = constant($name);
        if ($key === 'encryption') {
            return $value === '' ? 'none' : $value;
        }
        // Vazia não vale, como no WP Mail SMTP; autenticação e TLS automático aceitam false.
        return $value || in_array($key, ['auth', 'autotls'], true) ? $value : null;
    }

    private function constantsOn(): bool
    {
        return defined('WPMS_ON') && constant('WPMS_ON') === true;
    }

    private function bool(mixed $value): bool
    {
        return is_string($value) ? filter_var($value, FILTER_VALIDATE_BOOLEAN) : (bool) $value;
    }
}
