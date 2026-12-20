<?php
/**
 * Remove configurações e o log do plugin ao excluí-lo pelo painel.
 */

declare(strict_types=1);

defined('WP_UNINSTALL_PLUGIN') || exit;

global $wpdb;

delete_option('xs_mail');
delete_option('xs_mail_db_version');
delete_option('xs_mail_alert_pending');
delete_option('xs_mail_oauth');
delete_metadata('user', 0, 'xs_mail_log_seen', '', true);
delete_metadata('user', 0, 'xs_mail_log_per_page', '', true);

$wpdb->query("DROP TABLE IF EXISTS {$wpdb->prefix}xs_mail_log"); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

$wpdb->query(
    $wpdb->prepare(
        "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
        $wpdb->esc_like('_transient_xs_mail_') . '%',
        $wpdb->esc_like('_transient_timeout_xs_mail_') . '%'
    )
);

wp_clear_scheduled_hook('xs_mail_daily');
wp_clear_scheduled_hook('xs_mail_alert_flush');
