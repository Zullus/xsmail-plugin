<?php
/**
 * Plugin Name:       XS Mail
 * Plugin URI:        https://github.com/Zullus/xsmail-plugin
 * Description:       Envia os e-mails do WordPress por SMTP, com remetente fixo, e-mail de teste com diagnóstico e log de envios.
 * Version:           0.7.0
 * Requires at least: 6.8
 * Requires PHP:      8.2
 * Author:            Edson Santos
 * Author URI:        https://github.com/Zullus
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/old-licenses/gpl-2.0.html
 * Text Domain:       xs-mail
 * Domain Path:       /languages
 *
 * XS Mail is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 2 of the License, or
 * (at your option) any later version.
 *
 * XS Mail is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with XS Mail. If not, see <https://www.gnu.org/licenses/>.
 */

declare(strict_types=1);

namespace XS\Mail;

defined('ABSPATH') || exit;

const VERSION = '0.7.0';
const FILE    = __FILE__;

spl_autoload_register(static function (string $class): void {
    $prefix = __NAMESPACE__ . '\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }
    $path = __DIR__ . '/src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    if (is_file($path)) {
        require $path;
    }
});

// Cedo: o wp_mail pode ser chamado por outros plugins já no plugins_loaded.
Plugin::instance()->boot();
register_activation_hook(__FILE__, [Plugin::class, 'activate']);
register_deactivation_hook(__FILE__, [Plugin::class, 'deactivate']);
