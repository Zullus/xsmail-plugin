<?php

declare(strict_types=1);

namespace XS\Mail\Rest;

use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use XS\Mail\Tester;

/**
 * Endpoints usados pela página de configurações.
 *
 *   POST /xs-mail/v1/test         envia o e-mail de teste e devolve o registro da conexão
 *   POST /xs-mail/v1/connection   só conecta/autentica com os valores do formulário (sem enviar)
 *   POST /xs-mail/v1/alert-test   envia um alerta de teste pelos canais configurados
 *   GET  /xs-mail/v1/dns          SPF, DKIM e DMARC do domínio do remetente de cada conta
 */
final class Controller
{
    public const NAMESPACE = 'xs-mail/v1';

    public function __construct(
        private readonly Tester $tester,
        private readonly \XS\Mail\Settings $settings,
        private readonly \XS\Mail\Alerts $alerts,
    ) {
    }

    public function register(): void
    {
        register_rest_route(self::NAMESPACE, '/alert-test', [
            'methods'             => 'POST',
            'callback'            => [$this, 'alertTest'],
            'permission_callback' => static fn (): bool => current_user_can('manage_options'),
        ]);
        register_rest_route(self::NAMESPACE, '/dns', [
            'methods'             => 'GET',
            'callback'            => fn (WP_REST_Request $r): WP_REST_Response => new WP_REST_Response(
                (new \XS\Mail\DnsCheck())->checkSettings($this->settings, sanitize_key((string) $r['selector']))
            ),
            'permission_callback' => static fn (): bool => current_user_can('manage_options'),
            'args'                => ['selector' => ['type' => 'string', 'default' => '']],
        ]);
        register_rest_route(self::NAMESPACE, '/connection', [
            'methods'             => 'POST',
            'callback'            => [$this, 'connection'],
            'permission_callback' => static fn (): bool => current_user_can('manage_options'),
            'args'                => [
                'mailer'     => ['type' => 'string', 'default' => 'smtp'],
                'mode'       => ['type' => 'string', 'default' => ''],
                'region'     => ['type' => 'string', 'default' => ''],
                'api_id'     => ['type' => 'string', 'default' => ''],
                'api_key'    => ['type' => 'string', 'default' => ''],
                'domain'     => ['type' => 'string', 'default' => ''],
                'host'       => ['type' => 'string', 'default' => ''],
                'port'       => ['type' => 'integer', 'default' => 0],
                'encryption' => ['type' => 'string', 'default' => 'tls'],
                'autotls'    => ['type' => 'boolean', 'default' => true],
                'auth'       => ['type' => 'boolean', 'default' => true],
                'user'       => ['type' => 'string', 'default' => ''],
                'pass'       => ['type' => 'string', 'default' => ''],
                'connection' => ['type' => 'string', 'default' => 'primary'],
            ],
        ]);
        register_rest_route(self::NAMESPACE, '/test', [
            'methods'             => 'POST',
            'callback'            => [$this, 'test'],
            'permission_callback' => static fn (): bool => current_user_can('manage_options'),
            'args'                => [
                'to'   => ['type' => 'string', 'required' => true, 'format' => 'email'],
                'html'       => ['type' => 'boolean', 'default' => true],
                'connection' => ['type' => 'string', 'default' => '', 'enum' => ['', 'primary', 'backup']],
            ],
        ]);
    }

    public function alertTest(): WP_REST_Response
    {
        if (!$this->settings->alertEmailEnabled() && $this->settings->alertWebhook() === '') {
            return new WP_REST_Response(['ok' => false, 'message' => __('Nenhum canal de alerta ativo. Marque o alerta por e-mail ou informe um webhook e salve.', 'xs-mail')]);
        }
        $result = $this->alerts->test();
        $parts  = [];
        $ok     = true;
        foreach (['email' => __('E-mail', 'xs-mail'), 'webhook' => __('Webhook', 'xs-mail')] as $key => $label) {
            if ($result[$key] === '') {
                continue;
            }
            $good = str_starts_with($result[$key], 'ok');
            $ok   = $ok && $good;
            $parts[] = $label . ': ' . ($good
                ? ($result[$key] === 'ok (mail)' ? __('enviado pela função mail() do PHP (as contas SMTP falharam)', 'xs-mail') : __('enviado', 'xs-mail'))
                : $result[$key]);
        }

        return new WP_REST_Response(['ok' => $ok, 'message' => implode(' · ', $parts)]);
    }

    public function connection(WP_REST_Request $request): WP_REST_Response
    {
        $mailer = sanitize_key((string) $request['mailer']);
        $mailer = \XS\Mail\Providers::exists($mailer) ? $mailer : 'smtp';
        $mode   = sanitize_key((string) $request['mode']);
        $region = sanitize_text_field((string) $request['region']);

        $encryption = (string) $request['encryption'];
        $config     = [
            'mailer'     => $mailer,
            'mode'       => $mode,
            'host'       => trim(sanitize_text_field((string) $request['host'])),
            'port'       => (int) $request['port'] ?: \XS\Mail\Settings::defaultPort($encryption),
            'encryption' => in_array($encryption, \XS\Mail\Settings::ENCRYPTIONS, true) ? $encryption : 'tls',
            'autotls'    => (bool) $request['autotls'],
            'auth'       => (bool) $request['auth'],
            'user'       => trim(sanitize_text_field((string) $request['user'])),
            'pass'       => (string) $request['pass'],
            'connection' => $request['connection'] === 'backup' ? 'backup' : 'primary',
            'api_id'     => trim(sanitize_text_field((string) $request['api_id'])),
            'api_key'    => trim((string) $request['api_key']),
            'region'     => $region,
            'domain'     => trim(sanitize_text_field((string) $request['domain'])),
        ];
        // Provedores com servidor SMTP conhecido: host, porta e criptografia fixos.
        if (isset(\XS\Mail\Providers::SMTP_PRESETS[$mailer])) {
            [$config['host'], $config['port'], $config['encryption']] = \XS\Mail\Providers::SMTP_PRESETS[$mailer];
            $config['auth'] = true;
        } elseif ($mailer === 'zoho') {
            $config['host']       = \XS\Mail\Providers::zohoHost($region, $mode !== 'personal');
            $config['port']       = 465;
            $config['encryption'] = 'ssl';
            $config['auth']       = true;
        }

        return new WP_REST_Response($this->tester->connection($config));
    }

    public function test(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $to = sanitize_email((string) $request['to']);
        if (!is_email($to)) {
            return new WP_Error('xs_mail_invalid_email', __('Informe um e-mail válido.', 'xs-mail'), ['status' => 400]);
        }

        return new WP_REST_Response($this->tester->send($to, (bool) $request['html'], (string) $request['connection']));
    }
}
