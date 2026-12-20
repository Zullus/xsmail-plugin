<?php

declare(strict_types=1);

namespace XS\Mail;

use WP_Error;

/**
 * Novas tentativas quando a conexão cai antes de o e-mail começar a ser transmitido.
 *
 * Só nessa fase: depois que o servidor pode ter recebido a mensagem, repetir arriscaria entregar
 * o e-mail duas vezes. Senha recusada também não repete (poderia bloquear a conta).
 */
final class Retry
{
    /** Espera antes de cada nova tentativa, em milissegundos. */
    private const DELAYS = [500, 1500];

    /** Passado este tempo (segundos) desde o início, não tenta mais: quem chamou está esperando. */
    private const BUDGET = 10;

    /** Pode tentar de novo depois da falha número $attempt (a partir de 1)? Se sim, já faz a espera. */
    public static function wait(int $attempt, float $start): bool
    {
        $max = (int) apply_filters('xs_mail_retries', count(self::DELAYS));
        if ($attempt > $max || microtime(true) - $start > self::BUDGET) {
            return false;
        }
        usleep(self::DELAYS[min($attempt, count(self::DELAYS)) - 1] * 1000);

        return true;
    }

    /**
     * wp_remote_request() que repete só quando nem chegou a conectar: DNS (6), conexão (7) e TLS (35).
     * Tempo esgotado (28) fica de fora: a API pode ter recebido o pedido.
     *
     * @param array<string, mixed> $args
     * @param callable(string): void|null $log
     * @return array<string, mixed>|WP_Error
     */
    public static function request(string $url, array $args, ?callable $log = null): array|WP_Error
    {
        $start = microtime(true);
        for ($attempt = 1; ; $attempt++) {
            $response = wp_remote_request($url, $args);
            if (!is_wp_error($response) || !preg_match('/cURL error (6|7|35):/', $response->get_error_message())) {
                return $response;
            }
            if (!self::wait($attempt, $start)) {
                return $response;
            }
            if ($log) {
                $log($response->get_error_message());
                $log(self::message($attempt));
            }
        }
    }

    public static function message(int $attempt): string
    {
        /* translators: %d: número da tentativa */
        return sprintf(__('A conexão caiu. Tentando de novo (tentativa %d)…', 'xs-mail'), $attempt + 1);
    }
}
