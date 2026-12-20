<?php

declare(strict_types=1);

namespace XS\Mail;

/**
 * Criptografa a senha do SMTP guardada no banco usando as salts do wp-config.php.
 *
 * Se as salts (AUTH_KEY/AUTH_SALT) forem trocadas, a senha salva deixa de ser
 * legível e precisa ser digitada de novo. Senha definida por constante
 * (XS_MAIL_SMTP_PASS) não passa por aqui.
 */
final class Crypto
{
    private const PREFIX = 'xsm1:';

    public static function isEncrypted(string $value): bool
    {
        return str_starts_with($value, self::PREFIX);
    }

    public static function encrypt(string $plain): string
    {
        if ($plain === '') {
            return '';
        }
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);

        return self::PREFIX . base64_encode($nonce . sodium_crypto_secretbox($plain, $nonce, self::key()));
    }

    public static function decrypt(string $value): string
    {
        if (!self::isEncrypted($value)) {
            return $value;
        }
        $raw = base64_decode(substr($value, strlen(self::PREFIX)), true);
        if ($raw === false || strlen($raw) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
            return '';
        }
        $nonce  = substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $cipher = substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $plain  = sodium_crypto_secretbox_open($cipher, $nonce, self::key());

        return $plain === false ? '' : $plain;
    }

    private static function key(): string
    {
        return sodium_crypto_generichash(wp_salt('auth') . '|xs-mail', '', SODIUM_CRYPTO_SECRETBOX_KEYBYTES);
    }
}
