<?php

declare(strict_types=1);

namespace XS\Mail;

/**
 * Ícones do painel (dashicons nativos do WordPress).
 */
final class Icons
{
    /** Dashicon decorativo (https://developer.wordpress.org/resource/dashicons/). */
    public static function dashicon(string $name, string $extraClass = ''): string
    {
        return sprintf('<span class="dashicons dashicons-%s %s" aria-hidden="true"></span>', esc_attr($name), esc_attr($extraClass));
    }
}
