<?php

declare(strict_types=1);

namespace XS\Mail\Transport;

/** Cria o transporte de API de um provedor. */
final class Factory
{
    private const CLASSES = [
        'ses'      => Ses::class,
        'sendgrid' => SendGrid::class,
        'mailgun'  => Mailgun::class,
        'brevo'    => Brevo::class,
        'postmark' => Postmark::class,
        'resend'   => Resend::class,
        'gmail'    => Gmail::class,
        'outlook'  => Microsoft::class,
    ];

    /** @param array<string, string> $config precisa de 'mailer' */
    public static function make(array $config): Api
    {
        $class = self::CLASSES[$config['mailer'] ?? ''] ?? null;
        if ($class === null) {
            throw new TransportException(__('Provedor de envio desconhecido.', 'xs-mail'));
        }

        return new $class($config);
    }
}
