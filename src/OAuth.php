<?php

declare(strict_types=1);

namespace XS\Mail;

/**
 * OAuth 2.0 do Gmail (Google) e do Outlook / Microsoft 365 (Microsoft Entra ID).
 *
 * Fluxo: "Conectar" (admin-post.php?action=xs_mail_oauth_start) → tela de consentimento do
 * provedor → volta para admin-post.php (URI de redirecionamento, sem parâmetros) com code e
 * state → troca o code pelos tokens. O refresh token fica criptografado na opção xs_mail_oauth
 * e o access token é renovado sozinho antes de expirar.
 */
final class OAuth
{
    public const OPTION     = 'xs_mail_oauth';
    public const START      = 'xs_mail_oauth_start';
    public const DISCONNECT = 'xs_mail_oauth_disconnect';

    public const PROVIDERS = [
        'google' => [
            'auth'  => 'https://accounts.google.com/o/oauth2/v2/auth',
            'token' => 'https://oauth2.googleapis.com/token',
            'scope' => 'openid email https://www.googleapis.com/auth/gmail.send',
            'extra' => ['access_type' => 'offline', 'prompt' => 'consent'],
        ],
        'microsoft' => [
            'auth'  => 'https://login.microsoftonline.com/{tenant}/oauth2/v2.0/authorize',
            'token' => 'https://login.microsoftonline.com/{tenant}/oauth2/v2.0/token',
            'scope' => 'openid email offline_access https://graph.microsoft.com/Mail.Send https://graph.microsoft.com/User.Read',
            'extra' => ['prompt' => 'select_account'],
        ],
    ];

    public function __construct(private readonly Settings $settings)
    {
    }

    public function register(): void
    {
        add_action('admin_post_' . self::START, [$this, 'start']);
        add_action('admin_post_' . self::DISCONNECT, [$this, 'disconnect']);
        // Volta do provedor: admin-post.php sem "action" (a URI cadastrada não pode ter parâmetros).
        add_action('admin_post', [$this, 'callback']);
    }

    /** URI de redirecionamento para cadastrar no Google Cloud / Microsoft Entra. */
    public static function redirectUri(): string
    {
        return admin_url('admin-post.php');
    }

    /** gmail → google, outlook → microsoft */
    public static function providerFor(string $mailer): string
    {
        return $mailer === 'outlook' ? 'microsoft' : 'google';
    }

    /** @return array<string, mixed> token salvo da conta ([] = não conectada) */
    public static function token(string $c): array
    {
        $all = get_option(self::OPTION, []);

        return is_array($all) && isset($all[$c]) && is_array($all[$c]) ? $all[$c] : [];
    }

    /** A conta está conectada a este provedor, com o client ID atual? */
    public static function connected(Settings $settings, string $c, string $provider): bool
    {
        $t = self::token($c);

        return ($t['provider'] ?? '') === $provider && ($t['refresh'] ?? '') !== '' && ($t['client'] ?? '') === $settings->clientId($c);
    }

    /** E-mail da conta conectada. */
    public static function email(string $c): string
    {
        return (string) (self::token($c)['email'] ?? '');
    }

    /** Último erro ao renovar o token (ex.: acesso revogado). */
    public static function lastError(string $c): string
    {
        return (string) (self::token($c)['error'] ?? '');
    }

    /** Link do botão "Conectar". */
    public static function startUrl(string $c): string
    {
        return wp_nonce_url(admin_url('admin-post.php?action=' . self::START . '&connection=' . $c), self::START . $c);
    }

    public static function disconnectUrl(string $c): string
    {
        return wp_nonce_url(admin_url('admin-post.php?action=' . self::DISCONNECT . '&connection=' . $c), self::DISCONNECT . $c);
    }

    /**
     * Access token válido da conta, renovando pelo refresh token quando preciso.
     *
     * @throws Transport\TransportException
     */
    public function accessToken(string $c): string
    {
        $provider = self::providerFor($this->settings->mailer($c));
        if (!self::connected($this->settings, $c, $provider)) {
            throw new Transport\TransportException($provider === 'google'
                ? __('A conta Google não está conectada. Clique em "Conectar com o Google" na configuração.', 'xs-mail')
                : __('A conta Microsoft não está conectada. Clique em "Conectar com a Microsoft" na configuração.', 'xs-mail'));
        }
        $t = self::token($c);
        if ((int) ($t['expires'] ?? 0) > time() + 60 && ($t['access'] ?? '') !== '') {
            $access = Crypto::decrypt((string) $t['access']);
            if ($access !== '') {
                return $access;
            }
        }

        $res = $this->tokenRequest($c, $provider, [
            'grant_type'    => 'refresh_token',
            'refresh_token' => Crypto::decrypt((string) $t['refresh']),
        ]);
        if (isset($res['error'])) {
            $message = (string) ($res['error_description'] ?? $res['error']);
            $t['error'] = $message;
            $this->save($c, $t);
            /* translators: %s: erro do provedor */
            throw new Transport\TransportException(sprintf(__('Não foi possível renovar o acesso OAuth (%s). Conecte a conta de novo.', 'xs-mail'), $message));
        }
        $t = $this->merge($t, $res);
        $this->save($c, $t);

        return (string) $res['access_token'];
    }

    public function start(): void
    {
        $c = $this->connectionParam();
        check_admin_referer(self::START . $c);
        $this->guard();

        $mailer = $this->settings->mailer($c);
        if (!in_array($mailer, Providers::OAUTH, true) || $this->settings->mode($c) === 'smtp') {
            $this->back($c, 'error', __('Escolha Gmail ou Outlook com o método OAuth e salve antes de conectar.', 'xs-mail'));
        }
        if ($this->settings->clientId($c) === '' || $this->settings->clientSecret($c) === '') {
            $this->back($c, 'error', __('Preencha o Client ID e o Client secret e salve antes de conectar.', 'xs-mail'));
        }

        $provider = self::providerFor($mailer);
        $state    = wp_generate_password(32, false);
        $verifier = wp_generate_password(64, false);
        set_transient('xs_mail_oauth_' . $state, [
            'user'     => get_current_user_id(),
            'c'        => $c,
            'provider' => $provider,
            'verifier' => $verifier,
        ], 15 * MINUTE_IN_SECONDS);

        $cfg = self::PROVIDERS[$provider];
        $url = add_query_arg(array_map('rawurlencode', [
            'client_id'             => $this->settings->clientId($c),
            'redirect_uri'          => self::redirectUri(),
            'response_type'         => 'code',
            'scope'                 => $cfg['scope'],
            'state'                 => 'xsmail.' . $state,
            'code_challenge'        => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
        ] + $cfg['extra']), $this->endpoint($c, 'auth'));

        wp_redirect($url); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- domínio do provedor OAuth.
        exit;
    }

    public function callback(): void
    {
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- o "state" faz o papel do nonce.
        $state = isset($_GET['state']) ? sanitize_text_field(wp_unslash($_GET['state'])) : '';
        if (!str_starts_with($state, 'xsmail.')) {
            return; // não é a volta do nosso OAuth
        }
        $data = get_transient('xs_mail_oauth_' . substr($state, 7));
        delete_transient('xs_mail_oauth_' . substr($state, 7));
        if (!is_array($data) || (int) $data['user'] !== get_current_user_id()) {
            $this->back(Settings::PRIMARY, 'error', __('Pedido de conexão expirado ou inválido. Clique em "Conectar" de novo.', 'xs-mail'));
        }
        $this->guard();
        $c = (string) $data['c'];

        if (isset($_GET['error'])) {
            $error = sanitize_text_field(wp_unslash($_GET['error_description'] ?? $_GET['error']));
            /* translators: %s: erro do provedor */
            $this->back($c, 'error', sprintf(__('O provedor recusou a conexão: %s', 'xs-mail'), $error));
        }
        $code = isset($_GET['code']) ? sanitize_text_field(wp_unslash($_GET['code'])) : '';
        // phpcs:enable

        $res = $this->tokenRequest($c, (string) $data['provider'], [
            'grant_type'    => 'authorization_code',
            'code'          => $code,
            'redirect_uri'  => self::redirectUri(),
            'code_verifier' => (string) $data['verifier'],
        ]);
        if (isset($res['error']) || empty($res['refresh_token'])) {
            $error = (string) ($res['error_description'] ?? $res['error'] ?? __('o provedor não devolveu o refresh token', 'xs-mail'));
            /* translators: %s: erro do provedor */
            $this->back($c, 'error', sprintf(__('Não foi possível concluir a conexão: %s', 'xs-mail'), $error));
        }

        $t = $this->merge([
            'provider'     => (string) $data['provider'],
            'client'       => $this->settings->clientId($c),
            'connected_at' => time(),
        ], $res);
        $this->save($c, $t);

        /* translators: %s: conta conectada */
        $this->back($c, 'success', sprintf(__('Conta conectada: %s. Envie um e-mail de teste para confirmar.', 'xs-mail'), $t['email'] ?: '?'));
    }

    public function disconnect(): void
    {
        $c = $this->connectionParam();
        check_admin_referer(self::DISCONNECT . $c);
        $this->guard();

        $t = self::token($c);
        if (($t['provider'] ?? '') === 'google' && ($t['refresh'] ?? '') !== '') {
            // Revoga no Google também (melhor esforço).
            wp_remote_post('https://oauth2.googleapis.com/revoke', ['body' => ['token' => Crypto::decrypt((string) $t['refresh'])], 'timeout' => 10]);
        }
        $all = get_option(self::OPTION, []);
        if (is_array($all)) {
            unset($all[$c]);
            update_option(self::OPTION, $all, false);
        }
        $this->back($c, 'success', __('Conta desconectada.', 'xs-mail'));
    }

    /**
     * POST no endpoint de token do provedor.
     *
     * @param array<string, string> $params
     * @return array<string, mixed>
     */
    private function tokenRequest(string $c, string $provider, array $params): array
    {
        $params += [
            'client_id'     => $this->settings->clientId($c),
            'client_secret' => $this->settings->clientSecret($c),
        ];
        if ($provider === 'microsoft') {
            $params['scope'] = self::PROVIDERS['microsoft']['scope'];
        }
        $response = Retry::request($this->endpoint($c, 'token', $provider), [
            'method'  => 'POST',
            'body'    => $params,
            'timeout' => 20,
            'headers' => ['Accept' => 'application/json'],
        ]);
        if (is_wp_error($response)) {
            return ['error' => $response->get_error_message()];
        }
        $json = json_decode((string) wp_remote_retrieve_body($response), true);
        if (!is_array($json)) {
            return ['error' => 'HTTP ' . wp_remote_retrieve_response_code($response)];
        }
        if (!isset($json['error']) && empty($json['access_token'])) {
            $json['error'] = __('resposta sem access token', 'xs-mail');
        }

        return $json;
    }

    /**
     * Junta a resposta do endpoint de token ao registro salvo.
     *
     * @param array<string, mixed> $t
     * @param array<string, mixed> $res
     * @return array<string, mixed>
     */
    private function merge(array $t, array $res): array
    {
        $t['access']  = Crypto::encrypt((string) $res['access_token']);
        $t['expires'] = time() + max(60, (int) ($res['expires_in'] ?? 3600));
        if (!empty($res['refresh_token'])) {
            // A Microsoft pode trocar o refresh token a cada renovação.
            $t['refresh'] = Crypto::encrypt((string) $res['refresh_token']);
        }
        if (!empty($res['id_token'])) {
            $claims     = self::jwtClaims((string) $res['id_token']);
            $t['email'] = (string) ($claims['email'] ?? $claims['preferred_username'] ?? $t['email'] ?? '');
        }
        unset($t['error']);

        return $t;
    }

    /** @param array<string, mixed> $t */
    private function save(string $c, array $t): void
    {
        $all = get_option(self::OPTION, []);
        $all = is_array($all) ? $all : [];
        $all[$c] = $t;
        update_option(self::OPTION, $all, false);
    }

    /**
     * Claims do id_token. Sem validar a assinatura: veio direto do endpoint de token, por HTTPS.
     *
     * @return array<string, mixed>
     */
    private static function jwtClaims(string $jwt): array
    {
        $parts = explode('.', $jwt);
        if (count($parts) < 2) {
            return [];
        }
        $json = json_decode((string) base64_decode(strtr($parts[1], '-_', '+/'), false), true);

        return is_array($json) ? $json : [];
    }

    private function endpoint(string $c, string $kind, string $provider = ''): string
    {
        $provider = $provider ?: self::providerFor($this->settings->mailer($c));

        return str_replace('{tenant}', $this->settings->tenant($c), self::PROVIDERS[$provider][$kind]);
    }

    private function connectionParam(): string
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- conferido logo depois com check_admin_referer.
        return ($_GET['connection'] ?? '') === Settings::BACKUP ? Settings::BACKUP : Settings::PRIMARY;
    }

    private function guard(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Sem permissão.', 'xs-mail'), 403);
        }
    }

    private function back(string $c, string $type, string $message): never
    {
        set_transient('xs_mail_notice_' . get_current_user_id(), ['type' => $type, 'message' => $message], MINUTE_IN_SECONDS);
        wp_safe_redirect(Admin\SettingsPage::url($c === Settings::BACKUP ? 'backup' : 'smtp'));
        exit;
    }
}
