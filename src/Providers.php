<?php

declare(strict_types=1);

namespace XS\Mail;

/**
 * Catálogo de provedores de envio de cada conta (principal e backup).
 *
 *   smtp    servidor SMTP qualquer (com atalhos para preencher host/porta)
 *   gmail   Gmail / Google Workspace: OAuth (API do Gmail) ou senha de app (SMTP)
 *   outlook Outlook / Microsoft 365: OAuth (Microsoft Graph) ou SMTP
 *   zoho    Zoho Mail por SMTP, com o servidor da região
 *   ses, sendgrid, mailgun, brevo, postmark, resend: API HTTP do provedor
 */
final class Providers
{
    /** Provedores enviados pela API HTTP (chave de API). */
    public const API = ['ses', 'sendgrid', 'mailgun', 'brevo', 'postmark', 'resend'];

    /** Provedores com OAuth (modo "oauth") ou SMTP com senha de app (modo "smtp"). */
    public const OAUTH = ['gmail', 'outlook'];

    /** Servidor SMTP fixo dos provedores conhecidos: [host, porta, criptografia]. */
    public const SMTP_PRESETS = [
        'gmail'   => ['smtp.gmail.com', 587, 'tls'],
        'outlook' => ['smtp.office365.com', 587, 'tls'],
    ];

    /** Regiões (datacenters) do Zoho Mail: sufixo do domínio => rótulo. */
    public const ZOHO_REGIONS = [
        'com'    => 'Estados Unidos / global (zoho.com)',
        'eu'     => 'Europa (zoho.eu)',
        'in'     => 'Índia (zoho.in)',
        'com.au' => 'Austrália (zoho.com.au)',
        'jp'     => 'Japão (zoho.jp)',
        'ca'     => 'Canadá (zohocloud.ca)',
        'sa'     => 'Arábia Saudita (zoho.sa)',
    ];

    /** Regiões do Amazon SES mais usadas. */
    public const SES_REGIONS = [
        'us-east-1'      => 'US East (N. Virginia) — us-east-1',
        'us-east-2'      => 'US East (Ohio) — us-east-2',
        'us-west-2'      => 'US West (Oregon) — us-west-2',
        'sa-east-1'      => 'América do Sul (São Paulo) — sa-east-1',
        'ca-central-1'   => 'Canadá — ca-central-1',
        'eu-west-1'      => 'Europa (Irlanda) — eu-west-1',
        'eu-west-2'      => 'Europa (Londres) — eu-west-2',
        'eu-west-3'      => 'Europa (Paris) — eu-west-3',
        'eu-central-1'   => 'Europa (Frankfurt) — eu-central-1',
        'eu-south-1'     => 'Europa (Milão) — eu-south-1',
        'eu-north-1'     => 'Europa (Estocolmo) — eu-north-1',
        'ap-south-1'     => 'Ásia (Mumbai) — ap-south-1',
        'ap-southeast-1' => 'Ásia (Singapura) — ap-southeast-1',
        'ap-southeast-2' => 'Ásia (Sydney) — ap-southeast-2',
        'ap-northeast-1' => 'Ásia (Tóquio) — ap-northeast-1',
        'ap-northeast-2' => 'Ásia (Seul) — ap-northeast-2',
        'af-south-1'     => 'África (Cidade do Cabo) — af-south-1',
        'me-south-1'     => 'Oriente Médio (Bahrein) — me-south-1',
    ];

    /** Atalhos do "Outro SMTP": preenchem host, porta e criptografia. */
    public const SMTP_SHORTCUTS = [
        'yahoo'     => ['Yahoo Mail', 'smtp.mail.yahoo.com', 465, 'ssl'],
        'icloud'    => ['iCloud Mail', 'smtp.mail.me.com', 587, 'tls'],
        'office365' => ['Microsoft 365 (SMTP)', 'smtp.office365.com', 587, 'tls'],
        'hostinger' => ['Hostinger', 'smtp.hostinger.com', 465, 'ssl'],
        'locaweb'   => ['Locaweb', 'email-ssl.com.br', 465, 'ssl'],
        'titan'     => ['Titan (HostGator, Hostinger…)', 'smtp.titan.email', 465, 'ssl'],
        'uni5'      => ['Uni5', 'smtp.uni5.net', 587, 'tls'],
        'sessmtp'   => ['Amazon SES (SMTP, us-east-1)', 'email-smtp.us-east-1.amazonaws.com', 587, 'tls'],
        'mailjet'   => ['Mailjet', 'in-v3.mailjet.com', 587, 'tls'],
        'smtp2go'   => ['SMTP2GO', 'mail.smtp2go.com', 587, 'tls'],
        'brevo'     => ['Brevo (SMTP)', 'smtp-relay.brevo.com', 587, 'tls'],
    ];

    /**
     * SPF que o domínio do remetente precisa incluir quando o envio é pela API.
     * Os serviços de envio (SES, SendGrid…) usam um domínio de retorno próprio e não precisam.
     */
    public const SPF_INCLUDES = [
        'gmail'   => '_spf.google.com',
        'outlook' => 'spf.protection.outlook.com',
    ];

    /** @return array<string, array{label: string, icon: string, kind: string, summary: string}> */
    public static function all(): array
    {
        return [
            'smtp'     => ['label' => __('Outro SMTP', 'xs-mail'), 'icon' => 'admin-network', 'kind' => 'smtp',
                'summary' => __('Qualquer servidor SMTP: hospedagem, provedor do domínio, servidor próprio.', 'xs-mail')],
            'gmail'    => ['label' => 'Gmail / Google Workspace', 'icon' => 'email', 'kind' => 'oauth',
                'summary' => __('Conexão segura com a conta Google (OAuth) ou senha de app.', 'xs-mail')],
            'outlook'  => ['label' => 'Outlook / Microsoft 365', 'icon' => 'email-alt2', 'kind' => 'oauth',
                'summary' => __('Conexão segura com a conta Microsoft (OAuth) ou SMTP.', 'xs-mail')],
            'zoho'     => ['label' => 'Zoho Mail', 'icon' => 'email-alt', 'kind' => 'smtp',
                'summary' => __('SMTP do Zoho com o servidor da sua região.', 'xs-mail')],
            'ses'      => ['label' => 'Amazon SES', 'icon' => 'cloud', 'kind' => 'api',
                'summary' => __('API da AWS. Barato para volume alto.', 'xs-mail')],
            'sendgrid' => ['label' => 'SendGrid', 'icon' => 'cloud-upload', 'kind' => 'api',
                'summary' => __('API do Twilio SendGrid.', 'xs-mail')],
            'mailgun'  => ['label' => 'Mailgun', 'icon' => 'megaphone', 'kind' => 'api',
                'summary' => __('API do Mailgun (EUA ou Europa).', 'xs-mail')],
            'brevo'    => ['label' => 'Brevo', 'icon' => 'groups', 'kind' => 'api',
                'summary' => __('API do Brevo (antigo Sendinblue).', 'xs-mail')],
            'postmark' => ['label' => 'Postmark', 'icon' => 'tickets-alt', 'kind' => 'api',
                'summary' => __('API do Postmark, focada em e-mail transacional.', 'xs-mail')],
            'resend'   => ['label' => 'Resend', 'icon' => 'controls-repeat', 'kind' => 'api',
                'summary' => __('API do Resend.', 'xs-mail')],
        ];
    }

    public static function exists(string $id): bool
    {
        return isset(self::all()[$id]);
    }

    public static function label(string $id): string
    {
        return self::all()[$id]['label'] ?? $id;
    }

    public static function isApi(string $id): bool
    {
        return in_array($id, self::API, true);
    }

    /** Servidor SMTP do Zoho: smtp (conta pessoal) ou smtppro (organização / domínio próprio). */
    public static function zohoHost(string $region, bool $organization): string
    {
        $region = isset(self::ZOHO_REGIONS[$region]) ? $region : 'com';
        $domain = $region === 'ca' ? 'zohocloud.ca' : 'zoho.' . $region;

        return ($organization ? 'smtppro.' : 'smtp.') . $domain;
    }
}
