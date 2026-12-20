<?php

declare(strict_types=1);

namespace XS\Mail;

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\SMTP;
use WP_Error;

/**
 * E-mail de teste com a conversa SMTP capturada (SMTPDebug), sem expor a senha.
 */
final class Tester
{
    /** @var list<string> */
    private array $lines = [];

    private string $error = '';

    public function __construct(
        private readonly Settings $settings,
        private readonly ?Mailer $mailer = null,
    ) {
    }

    /**
     * @return array{ok: bool, message: string, error: string, debug: string, hints: list<string>, mailer: string}
     */
    public function send(string $to, bool $html = true, string $connection = ''): array
    {
        $this->lines = [];
        $this->error = '';

        if ($connection === 'backup' && !$this->settings->backupEnabled()) {
            return [
                'ok' => false, 'message' => __('A conta de backup não está ativada.', 'xs-mail'), 'error' => '',
                'debug' => '', 'hints' => [], 'mailer' => 'smtp', 'connection' => 'backup',
            ];
        }

        $capture = function (PHPMailer $phpmailer) use ($connection): void {
            if ($connection !== '' && $phpmailer instanceof MailCatcher) {
                $phpmailer->forceConnection($connection);
            }
            if (!in_array($phpmailer->Mailer, ['smtp', Mailer::API_MAILER], true) && $connection !== 'backup') {
                $this->lines[] = sprintf('[xs-mail] %s', __('Transporte: função mail() do PHP (conta principal desativada). Não há conversa SMTP para mostrar.', 'xs-mail'));
            }
            $phpmailer->SMTPDebug   = SMTP::DEBUG_CONNECTION;
            $phpmailer->Debugoutput = function (string $line): void {
                $this->lines[] = rtrim($line);
            };
        };
        $failed = function (WP_Error $error): void {
            $this->error = $error->get_error_message();
        };

        add_action('phpmailer_init', $capture, PHP_INT_MAX);
        add_action('wp_mail_failed', $failed);
        // Teste é interativo: o resultado já aparece na tela, não precisa de alerta.
        add_filter('xs_mail_alerts_enabled', '__return_false');

        $subject = sprintf(
            /* translators: %s: nome do site */
            __('[%s] E-mail de teste do XS Mail', 'xs-mail'),
            wp_specialchars_decode((string) get_option('blogname'), ENT_QUOTES)
        );
        $headers = $html ? ['Content-Type: text/html; charset=UTF-8'] : [];
        $ok      = wp_mail($to, $subject, $html ? $this->htmlBody() : $this->textBody(), $headers);

        remove_action('phpmailer_init', $capture, PHP_INT_MAX);
        remove_action('wp_mail_failed', $failed);
        remove_filter('xs_mail_alerts_enabled', '__return_false');

        global $phpmailer;
        $used = 'primary';
        if ($phpmailer instanceof PHPMailer) {
            $phpmailer->SMTPDebug = 0;
            if ($phpmailer instanceof MailCatcher) {
                $used = $phpmailer->lastConnection;
            }
        }

        $debug = self::redactWith($this->redact(implode("\n", $this->lines)), $this->settings->user(Settings::BACKUP), $this->settings->password(Settings::BACKUP));

        return [
            'ok'      => $ok,
            'message' => $ok
                /* translators: %s: destinatário */
                ? sprintf(__('E-mail de teste enviado para %s. Confira a caixa de entrada (e o spam).', 'xs-mail'), $to)
                    . ($used === 'backup' ? ' ' . __('Enviado pela conta de backup.', 'xs-mail') : '')
                : __('O envio falhou. Veja o erro e o registro da conexão abaixo.', 'xs-mail'),
            'error'   => $this->error,
            'debug'   => $debug,
            'hints'   => $ok ? [] : self::hints($this->error . "\n" . self::errorLines($debug), $this->settings),
            'mailer'  => $this->settings->smtpEnabled() ? $this->settings->transport() : 'mail',
            'connection' => $used,
        ];
    }

    /**
     * Testa só a conexão (abre, STARTTLS, autentica e fecha), sem enviar e-mail.
     * Usa os valores recebidos (ainda não salvos); senha vazia = a senha salva.
     *
     * @param array{host: string, port: int, encryption: string, autotls: bool, auth: bool, user: string, pass: string} $c
     * @return array{ok: bool, message: string, error: string, debug: string, hints: list<string>}
     */
    public function connection(array $c): array
    {
        if (!empty($c['mailer']) && (Providers::isApi($c['mailer']) || (in_array($c['mailer'], Providers::OAUTH, true) && ($c['mode'] ?? '') !== 'smtp'))) {
            return $this->apiConnection($c);
        }
        require_once ABSPATH . WPINC . '/PHPMailer/SMTP.php';
        require_once ABSPATH . WPINC . '/PHPMailer/Exception.php';

        $pass  = $c['pass'] !== '' ? $c['pass'] : $this->settings->password(Settings::accountKey((string) ($c['connection'] ?? '')));
        $lines = [];
        $smtp  = new SMTP();
        $smtp->do_debug    = SMTP::DEBUG_CONNECTION;
        $smtp->Debugoutput = static function (string $line) use (&$lines): void {
            $lines[] = rtrim($line);
        };
        $smtp->Timeout = (int) apply_filters('xs_mail_smtp_timeout', 20);

        $error = '';
        $ok    = false;
        $host  = ($c['encryption'] === 'ssl' ? 'ssl://' : '') . $c['host'];
        $helo  = (string) (wp_parse_url(home_url(), PHP_URL_HOST) ?: 'localhost');
        try {
            if ($c['host'] === '') {
                throw new \RuntimeException(__('Informe o servidor (host).', 'xs-mail'));
            }
            if (!$smtp->connect($host, $c['port'], $smtp->Timeout)) {
                throw new \RuntimeException(__('Não foi possível conectar ao servidor.', 'xs-mail'));
            }
            if (!$smtp->hello($helo)) {
                throw new \RuntimeException(__('O servidor recusou o EHLO.', 'xs-mail'));
            }
            $extensions = (array) $smtp->getServerExtList();
            $offersTls  = array_key_exists('STARTTLS', $extensions);
            if ($c['encryption'] === 'tls' || ($c['encryption'] === 'none' && $c['autotls'] && $offersTls)) {
                if (!$smtp->startTLS()) {
                    throw new \RuntimeException(__('Falha ao iniciar o TLS (STARTTLS).', 'xs-mail'));
                }
                $smtp->hello($helo);
            }
            if ($c['auth']) {
                if (!$smtp->authenticate($c['user'], $pass)) {
                    throw new \RuntimeException(__('Usuário ou senha recusados pelo servidor.', 'xs-mail'));
                }
            }
            $ok = true;
        } catch (\Throwable $e) {
            $error = $e->getMessage();
            $last  = $smtp->getError();
            if (!empty($last['error'])) {
                $error .= ' (' . trim($last['error'] . ' ' . ($last['detail'] ?? '') . ' ' . ($last['smtp_code'] ?? '')) . ')';
            }
        } finally {
            if ($smtp->connected()) {
                $smtp->quit();
                $smtp->close();
            }
        }

        $debug = self::redactWith(implode("\n", $lines), $c['user'], $pass);

        return [
            'ok'      => $ok,
            'message' => $ok
                ? ($c['auth'] ? __('Conexão e autenticação funcionando.', 'xs-mail') : __('Conexão funcionando.', 'xs-mail'))
                : __('A conexão falhou. Veja o erro e o registro abaixo.', 'xs-mail'),
            'error'   => $error,
            'debug'   => $debug,
            'hints'   => $ok ? [] : self::hints($error . "\n" . self::errorLines($debug), $this->settings),
        ];
    }

    /**
     * Confere as credenciais de uma API (ou a conexão OAuth) sem enviar e-mail.
     *
     * @param array<string, mixed> $c mailer, connection, api_id, api_key, region, domain
     * @return array{ok: bool, message: string, error: string, debug: string, hints: list<string>}
     */
    private function apiConnection(array $c): array
    {
        $lines  = [];
        $ok     = false;
        $error  = '';
        $result = '';
        $conn   = Settings::accountKey((string) ($c['connection'] ?? ''));
        $mailer = (string) $c['mailer'];
        try {
            if (!$this->mailer) {
                throw new Transport\TransportException(__('Transporte indisponível.', 'xs-mail'));
            }
            if (in_array($mailer, Providers::OAUTH, true)) {
                // OAuth usa a conta conectada (salva); os campos do formulário não entram.
                if ($this->settings->mailer($conn) !== $mailer || $this->settings->mode($conn) === 'smtp') {
                    throw new Transport\TransportException(__('Salve as alterações e conecte a conta antes de testar.', 'xs-mail'));
                }
                $api = $this->mailer->api($conn);
            } else {
                $same   = $this->settings->mailer($conn) === $mailer;
                $config = [
                    'mailer'     => $mailer,
                    'connection' => $conn,
                    'api_id'     => (string) ($c['api_id'] ?? ''),
                    // Chave em branco = a salva (se o provedor salvo for o mesmo).
                    'api_key'    => (string) ($c['api_key'] ?? '') !== '' ? (string) $c['api_key'] : ($same ? $this->settings->apiKey($conn) : ''),
                    'region'     => (string) ($c['region'] ?? ''),
                    'domain'     => strtolower(trim((string) ($c['domain'] ?? ''))),
                ];
                $api = Transport\Factory::make($config);
            }
            $api->setDebug(static function (string $line) use (&$lines): void {
                $lines[] = $line;
            });
            $result = $api->verify();
            $ok     = true;
        } catch (Transport\TransportException $e) {
            $error = $e->getMessage();
        }

        return [
            'ok'      => $ok,
            'message' => $ok ? $result : __('A verificação falhou. Veja o erro abaixo.', 'xs-mail'),
            'error'   => $error,
            'debug'   => implode("\n", $lines),
            'hints'   => $ok ? [] : self::hints($error, $this->settings),
        ];
    }

    /** Esconde usuário e senha que aparecem em base64 no AUTH LOGIN / AUTH PLAIN. */
    public function redact(string $debug): string
    {
        return self::redactWith($debug, $this->settings->user(), $this->settings->password());
    }

    public static function redactWith(string $debug, string $user, string $pass): string
    {
        $secrets = array_filter([
            $pass,
            $pass !== '' ? base64_encode($pass) : '',
            $user !== '' && $pass !== '' ? base64_encode("\0" . $user . "\0" . $pass) : '',
            $user !== '' && $pass !== '' ? base64_encode($user . "\0" . $user . "\0" . $pass) : '',
        ]);
        if ($secrets) {
            $debug = str_replace($secrets, '[oculto]', $debug);
        }

        // Qualquer outra linha do cliente logo depois de um AUTH (mecanismos diferentes) também sai.
        $lines = explode("\n", $debug);
        $inAuth = false;
        foreach ($lines as $i => $line) {
            if (preg_match('/CLIENT -> SERVER:\s*AUTH\s+(\S+)(\s+\S+)?/i', $line, $m)) {
                $inAuth = true;
                if (!empty($m[2])) {
                    $lines[$i] = preg_replace('/(AUTH\s+\S+)\s+\S+/i', '$1 [oculto]', $line) ?? $line;
                }
                continue;
            }
            if ($inAuth && str_contains($line, 'CLIENT -> SERVER:')) {
                $lines[$i] = preg_replace('/(CLIENT -> SERVER:).*/', '$1 [oculto]', $line) ?? $line;
                continue;
            }
            if ($inAuth && preg_match('/SERVER -> CLIENT:\s*(235|5\d\d)/', $line)) {
                $inAuth = false;
            }
        }

        return implode("\n", $lines);
    }

    /** Só as linhas de erro do debug (as demais citam "timeout=", "STARTTLS" etc. mesmo quando tudo vai bem). */
    private static function errorLines(string $debug): string
    {
        return implode("\n", preg_grep('/SMTP ERROR|SERVER -> CLIENT:\s*[45]\d\d|Connection failed|failed to connect|SMTP Error/i', explode("\n", $debug)) ?: []);
    }

    /**
     * Dicas em português para os erros mais comuns.
     *
     * @return list<string>
     */
    public static function hints(string $text, Settings $settings): array
    {
        $text  = strtolower($text);
        $hints = [];
        $rules = [
            ['could not authenticate|authentication failed|535|username and password not accepted|invalid credentials',
                __('O servidor recusou usuário/senha. Confira as credenciais; no Gmail e no Microsoft 365 é preciso uma "senha de app" (ou OAuth), não a senha normal da conta.', 'xs-mail')],
            ['connection refused|failed to connect|could not connect to smtp host|network is unreachable',
                __('Não foi possível abrir a conexão. Confira host e porta; muitas hospedagens bloqueiam as portas 25, 465 e 587 para fora — pergunte ao provedor ou use a porta alternativa (ex.: 2525).', 'xs-mail')],
            ['timed out|timeout',
                __('A conexão expirou. Geralmente é firewall da hospedagem bloqueando a porta ou porta/criptografia trocadas (465 usa SSL; 587 usa TLS).', 'xs-mail')],
            ['certificate|ssl routines|ssl operation failed|crypto enabling|starttls',
                __('Problema de TLS/certificado. Confira se o host é o mesmo nome do certificado do servidor e se a criptografia combina com a porta (465 = SSL, 587 = TLS).', 'xs-mail')],
            ['getaddrinfo|name or service not known|php_network_getaddresses|no such host',
                __('O nome do servidor SMTP não foi encontrado (DNS). Confira se o host foi digitado certo.', 'xs-mail')],
            ['sender address rejected|not owned by user|553|550 5.7.1|relay',
                __('O servidor recusou o remetente. Use no campo "E-mail do remetente" um endereço do mesmo domínio/conta autenticada e marque "Forçar".', 'xs-mail')],
            ['invalid address',
                __('Endereço inválido no remetente ou no destinatário. Se o site roda em localhost ou num domínio sem ponto, preencha o "E-mail do remetente" na aba Geral.', 'xs-mail')],
            ['http 401|http 403|unauthorized|invalid api key|api key is invalid|key not found|signaturedoesnotmatch|security token included in the request is invalid|unrecognizedclient',
                __('A API recusou a chave. Confira se copiou a chave inteira, sem espaços, e se ela tem permissão de envio. No Amazon SES, confira também o Access key ID e a região.', 'xs-mail')],
            ['not verified|not authorized to send|sandbox|domain is not verified|sender.*not.*valid|validation_error|unverified',
                __('O provedor não reconhece o remetente. Verifique o domínio (ou o endereço) do "E-mail do remetente" no painel do provedor. No Amazon SES em sandbox, o destinatário também precisa ser verificado.', 'xs-mail')],
            ['invalid_grant|renovar o acesso oauth|não está conectada',
                __('A conexão OAuth expirou ou foi revogada. Clique em "Conectar" de novo na configuração da conta. No Google, apps em modo "Teste" perdem o acesso em 7 dias: publique o app (Em produção).', 'xs-mail')],
            ['could not instantiate mail function',
                __('A função mail() do PHP não está disponível neste servidor. Ative o envio na aba Conta principal.', 'xs-mail')],
        ];
        foreach ($rules as [$pattern, $hint]) {
            if (preg_match('/' . $pattern . '/', $text)) {
                $hints[] = $hint;
            }
        }
        if (str_contains($text, 'usuário ou senha recusados') && !$hints) {
            $hints[] = __('O servidor recusou usuário/senha. Confira as credenciais; no Gmail e no Microsoft 365 é preciso uma "senha de app" (ou OAuth), não a senha normal da conta.', 'xs-mail');
        }
        if (!$hints && $settings->smtpEnabled() && $settings->auth() && !$settings->hasPassword()) {
            $hints[] = __('A autenticação está ligada, mas não há senha salva.', 'xs-mail');
        }

        return $hints;
    }

    private function htmlBody(): string
    {
        $site = esc_html(wp_specialchars_decode((string) get_option('blogname'), ENT_QUOTES));
        $when = esc_html(wp_date(get_option('date_format') . ' H:i:s'));
        $how  = $this->settings->smtpEnabled()
            ? esc_html($this->settings->describe())
            : esc_html__('função mail() do PHP', 'xs-mail');

        return '<!DOCTYPE html><html lang="pt-BR"><body style="margin:0;padding:24px;background:#f0f0f1;font-family:-apple-system,BlinkMacSystemFont,Segoe UI,Roboto,sans-serif;color:#1d2327">'
            . '<div style="max-width:560px;margin:0 auto;background:#fff;border-radius:6px;padding:24px 28px">'
            . '<h1 style="margin:0 0 12px;font-size:20px">' . esc_html__('Funcionou!', 'xs-mail') . '</h1>'
            /* translators: %s: nome do site */
            . '<p>' . sprintf(esc_html__('Este é um e-mail de teste enviado pelo XS Mail no site %s.', 'xs-mail'), '<strong>' . $site . '</strong>') . '</p>'
            . '<p style="color:#646970;font-size:13px">' . esc_html__('Transporte:', 'xs-mail') . ' ' . $how . '<br>' . esc_html__('Enviado em:', 'xs-mail') . ' ' . $when . '</p>'
            . '</div></body></html>';
    }

    private function textBody(): string
    {
        return sprintf(
            /* translators: %s: nome do site */
            __("Funcionou!\n\nEste é um e-mail de teste enviado pelo XS Mail no site %s.", 'xs-mail'),
            wp_specialchars_decode((string) get_option('blogname'), ENT_QUOTES)
        ) . "\n\n" . wp_date(get_option('date_format') . ' H:i:s');
    }
}
