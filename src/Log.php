<?php

declare(strict_types=1);

namespace XS\Mail;

/**
 * Log de e-mails, numa tabela própria ({prefix}xs_mail_log), uma linha por chamada ao wp_mail().
 *
 * Destinatários, cabeçalhos e anexos ficam em JSON para permitir o reenvio idêntico.
 * Situações: pending (em envio), sent (aceito pelo servidor), failed.
 */
final class Log
{
    private const DB_VERSION = '2';
    private const DB_OPTION  = 'xs_mail_db_version';

    public const STATUSES = ['sent', 'failed', 'pending'];

    public static function table(): string
    {
        global $wpdb;

        return $wpdb->prefix . 'xs_mail_log';
    }

    /** Cria ou atualiza a tabela (na ativação e quando o plugin é atualizado). */
    public static function install(): void
    {
        if (get_option(self::DB_OPTION) === self::DB_VERSION) {
            return;
        }
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        $table   = self::table();
        $charset = $wpdb->get_charset_collate();
        dbDelta("CREATE TABLE {$table} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            status varchar(20) NOT NULL,
            recipients text NOT NULL,
            subject varchar(998) NOT NULL DEFAULT '',
            message longtext NOT NULL,
            headers text NOT NULL,
            attachments text NOT NULL,
            from_email varchar(255) NOT NULL DEFAULT '',
            content_type varchar(100) NOT NULL DEFAULT '',
            mailer varchar(20) NOT NULL DEFAULT '',
            connection varchar(20) NOT NULL DEFAULT '',
            primary_error text NOT NULL,
            error text NOT NULL,
            source varchar(255) NOT NULL DEFAULT '',
            user_id bigint(20) unsigned NOT NULL DEFAULT 0,
            resent_from bigint(20) unsigned NOT NULL DEFAULT 0,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY  (id),
            KEY status_created (status, created_at),
            KEY created_at (created_at)
        ) {$charset};");

        update_option(self::DB_OPTION, self::DB_VERSION);
    }

    public static function uninstall(): void
    {
        global $wpdb;
        $wpdb->query('DROP TABLE IF EXISTS ' . self::table()); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
        delete_option(self::DB_OPTION);
    }

    /** @param array<string, mixed> $data */
    public function insert(array $data): int
    {
        global $wpdb;
        $now = current_time('mysql', true);
        $row = $data + [
            'status'      => 'pending',
            'recipients'  => '[]',
            'subject'     => '',
            'message'     => '',
            'headers'     => '[]',
            'attachments' => '[]',
            'error'       => '',
            'primary_error' => '',
            'source'      => '',
            'user_id'     => get_current_user_id(),
            'resent_from' => 0,
        ];
        $row['created_at'] = $now;
        $row['updated_at'] = $now;
        $row['subject']    = mb_substr((string) $row['subject'], 0, 998);

        return $wpdb->insert(self::table(), $row) ? (int) $wpdb->insert_id : 0;
    }

    /** @param array<string, mixed> $changes */
    public function update(int $id, array $changes): void
    {
        global $wpdb;
        $changes['updated_at'] = current_time('mysql', true);
        $wpdb->update(self::table(), $changes, ['id' => $id]);
    }

    public function get(int $id): ?object
    {
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . self::table() . ' WHERE id = %d', $id)); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

        return is_object($row) ? $row : null;
    }

    /**
     * @param array{status?: string, search?: string, from?: string, to?: string} $filters Datas em Y-m-d (fuso do site).
     * @return array{rows: list<object>, total: int}
     */
    public function query(array $filters = [], int $page = 1, int $perPage = 30): array
    {
        global $wpdb;
        [$where, $args] = self::where($filters);
        $table  = self::table();
        $offset = max(0, ($page - 1) * $perPage);

        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $where é montado com placeholders.
        $countSql = "SELECT COUNT(*) FROM {$table} WHERE {$where}";
        $total    = (int) $wpdb->get_var($args ? $wpdb->prepare($countSql, ...$args) : $countSql);
        $rows     = $wpdb->get_results($wpdb->prepare(
            "SELECT id, status, recipients, headers, subject, from_email, mailer, connection, error, source, user_id, resent_from, created_at, updated_at, (message <> '') AS has_body
             FROM {$table} WHERE {$where} ORDER BY created_at DESC, id DESC LIMIT %d OFFSET %d",
            ...[...$args, $perPage, $offset]
        ));
        // phpcs:enable

        return ['rows' => is_array($rows) ? $rows : [], 'total' => $total];
    }

    /** @return array<string, int> Total por situação. */
    public function counts(): array
    {
        global $wpdb;
        $rows = $wpdb->get_results('SELECT status, COUNT(*) AS total FROM ' . self::table() . ' GROUP BY status'); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
        $out  = array_fill_keys(self::STATUSES, 0);
        foreach ((array) $rows as $row) {
            $out[(string) $row->status] = (int) $row->total;
        }

        return $out;
    }

    /** Falhas registradas depois de um momento (timestamp UTC). */
    public function countFailedSince(int $timestamp): int
    {
        global $wpdb;

        return (int) $wpdb->get_var($wpdb->prepare(
            'SELECT COUNT(*) FROM ' . self::table() . ' WHERE status = %s AND created_at > %s', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
            'failed',
            gmdate('Y-m-d H:i:s', $timestamp)
        ));
    }

    /** @param int[] $ids */
    public function delete(array $ids): int
    {
        global $wpdb;
        $ids = array_values(array_filter(array_map('intval', $ids)));
        if (!$ids) {
            return 0;
        }
        $placeholders = implode(',', array_fill(0, count($ids), '%d'));

        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        return (int) $wpdb->query($wpdb->prepare('DELETE FROM ' . self::table() . " WHERE id IN ({$placeholders})", ...$ids));
    }

    public function truncate(): void
    {
        global $wpdb;
        $wpdb->query('TRUNCATE TABLE ' . self::table()); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
    }

    /** Apaga registros mais antigos que $days dias (0 = não apaga nada). */
    public function prune(int $days): int
    {
        if ($days <= 0) {
            return 0;
        }
        global $wpdb;

        return (int) $wpdb->query($wpdb->prepare(
            'DELETE FROM ' . self::table() . ' WHERE created_at < %s', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
            gmdate('Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS)
        ));
    }

    /**
     * Lista guardada em JSON. Anexos podem ter chave = nome do arquivo (wp_mail aceita).
     *
     * @return array<int|string, string>
     */
    public static function decodeList(?string $json): array
    {
        $value = json_decode((string) $json, true);

        return is_array($value) ? array_map('strval', array_filter($value, 'is_scalar')) : [];
    }

    /**
     * Endereços de um cabeçalho (Cc, Bcc) do e-mail. Ficam só na coluna headers: a coluna
     * recipients guarda apenas o "Para", para o "Reenviar" repetir o envio original.
     *
     * @return list<string>
     */
    public static function headerAddresses(?string $headersJson, string $name): array
    {
        $out = [];
        foreach (self::decodeList($headersJson) as $header) {
            [$key, $value] = array_pad(explode(':', $header, 2), 2, '');
            if (strcasecmp(trim($key), $name) === 0) {
                array_push($out, ...Logger::splitAddresses($value));
            }
        }

        return $out;
    }

    /** @param array<int|string, mixed> $value */
    public static function encodeList(array $value): string
    {
        $value = array_map('strval', array_filter($value, 'is_scalar'));
        if (array_is_list($value) || !array_filter(array_keys($value), 'is_string')) {
            $value = array_values($value);
        }

        return (string) wp_json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * @param array{status?: string, search?: string, from?: string, to?: string} $filters
     * @return array{0: string, 1: list<string|int>}
     */
    private static function where(array $filters): array
    {
        global $wpdb;
        $where = ['1=1'];
        $args  = [];
        if (!empty($filters['status']) && in_array($filters['status'], self::STATUSES, true)) {
            $where[] = 'status = %s';
            $args[]  = $filters['status'];
        }
        if (!empty($filters['search'])) {
            $where[] = '(recipients LIKE %s OR headers REGEXP %s OR subject LIKE %s OR error LIKE %s OR from_email LIKE %s)';
            $like    = '%' . $wpdb->esc_like($filters['search']) . '%';
            // Nos cabeçalhos, só dentro do Cc e do Bcc (cada um é uma string do JSON).
            $copies = '"b?cc:([^"\\\\]|\\\\.)*' . preg_quote($filters['search']);
            array_push($args, $like, $copies, $like, $like, $like);
        }
        // Datas do filtro estão no fuso do site; a tabela guarda UTC.
        foreach (['from' => ['>=', '00:00:00'], 'to' => ['<=', '23:59:59']] as $key => [$op, $time]) {
            if (!empty($filters[$key]) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $filters[$key])) {
                $where[] = "created_at {$op} %s";
                $args[]  = get_gmt_from_date($filters[$key] . ' ' . $time);
            }
        }

        return [implode(' AND ', $where), $args];
    }
}
