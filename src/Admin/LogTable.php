<?php

declare(strict_types=1);

namespace XS\Mail\Admin;

use XS\Mail\Icons;
use XS\Mail\Log;

if (!class_exists('WP_List_Table')) {
    require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

/**
 * Tabela do log de e-mails (E-mails → Log).
 */
final class LogTable extends \WP_List_Table
{
    public const PER_PAGE_OPTION = 'xs_mail_log_per_page';

    public function __construct(private readonly Log $log)
    {
        parent::__construct(['singular' => 'email', 'plural' => 'emails', 'ajax' => false, 'screen' => get_current_screen()]);
    }

    /** @return array<string, string> */
    public static function statuses(): array
    {
        return [
            'sent'    => __('Enviado', 'xs-mail'),
            'failed'  => __('Falhou', 'xs-mail'),
            'pending' => __('Em envio', 'xs-mail'),
        ];
    }

    public static function statusBadge(string $status): string
    {
        $icons = ['sent' => 'yes-alt', 'failed' => 'warning', 'pending' => 'clock'];

        return sprintf(
            '<span class="xs-mail-status is-%s">%s%s</span>',
            esc_attr($status),
            Icons::dashicon($icons[$status] ?? 'info'),
            esc_html(self::statuses()[$status] ?? $status)
        );
    }

    public static function mailerLabel(string $mailer): string
    {
        return match ($mailer) {
            'smtp'  => 'SMTP',
            'mail'  => __('mail() do PHP', 'xs-mail'),
            ''      => '—',
            'gmail', 'outlook' => \XS\Mail\Providers::label($mailer) . ' (OAuth)',
            default => \XS\Mail\Providers::exists($mailer) ? \XS\Mail\Providers::label($mailer) . ' (API)' : $mailer,
        };
    }

    /** Data UTC do banco no fuso e formato do site. */
    public static function date(string $gmt, bool $seconds = false): string
    {
        $time = strtotime($gmt . ' UTC');

        return (string) wp_date(get_option('date_format') . ($seconds ? ' H:i:s' : ' H:i'), $time ?: null);
    }

    /** @return array<string, string> */
    public function get_columns(): array
    {
        return [
            'cb'         => '<input type="checkbox">',
            'status'     => __('Situação', 'xs-mail'),
            'subject'    => __('Assunto', 'xs-mail'),
            'recipients' => __('Para', 'xs-mail'),
            'source'     => __('Origem', 'xs-mail'),
            'date'       => __('Data', 'xs-mail'),
        ];
    }

    /** @return array<string, string> */
    protected function get_bulk_actions(): array
    {
        return [
            'resend' => __('Reenviar', 'xs-mail'),
            'delete' => __('Excluir', 'xs-mail'),
        ];
    }

    /** @return array{status: string, search: string, from: string, to: string} */
    private static function filters(): array
    {
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- filtros de leitura.
        return [
            'status' => sanitize_key(wp_unslash($_GET['status'] ?? '')),
            'search' => sanitize_text_field(wp_unslash($_GET['s'] ?? '')),
            'from'   => sanitize_text_field(wp_unslash($_GET['date_from'] ?? '')),
            'to'     => sanitize_text_field(wp_unslash($_GET['date_to'] ?? '')),
        ];
        // phpcs:enable
    }

    public function prepare_items(): void
    {
        $perPage = $this->get_items_per_page(self::PER_PAGE_OPTION, 30);
        $result  = $this->log->query(self::filters(), $this->get_pagenum(), $perPage);

        $this->items           = $result['rows'];
        $this->_column_headers = [$this->get_columns(), [], []];
        $this->set_pagination_args([
            'total_items' => $result['total'],
            'per_page'    => $perPage,
            'total_pages' => (int) ceil($result['total'] / $perPage),
        ]);
    }

    public function no_items(): void
    {
        esc_html_e('Nenhum e-mail encontrado.', 'xs-mail');
    }

    /** @return array<string, string> Todos | Enviados | Falhas | Em envio */
    protected function get_views(): array
    {
        $counts  = $this->log->counts();
        $current = self::filters()['status'];
        $labels  = [
            ''        => [__('Todos', 'xs-mail'), array_sum($counts)],
            'sent'    => [__('Enviados', 'xs-mail'), $counts['sent']],
            'failed'  => [__('Falhas', 'xs-mail'), $counts['failed']],
            'pending' => [__('Em envio', 'xs-mail'), $counts['pending']],
        ];
        $views = [];
        foreach ($labels as $status => [$label, $count]) {
            if ($status === 'pending' && !$count) {
                continue;
            }
            $views[$status ?: 'all'] = sprintf(
                '<a href="%s"%s>%s <span class="count">(%s)</span></a>',
                esc_url(LogPage::url($status ? ['status' => $status] : [])),
                $current === $status ? ' class="current" aria-current="page"' : '',
                esc_html($label),
                esc_html(number_format_i18n($count))
            );
        }

        return $views;
    }

    /** Filtro por período, acima da tabela. */
    protected function extra_tablenav($which): void
    {
        if ($which !== 'top') {
            return;
        }
        $filters = self::filters();
        ?>
        <div class="alignleft actions xs-mail-dates">
            <label for="xs-mail-date-from"><?php esc_html_e('De', 'xs-mail'); ?></label>
            <input type="date" id="xs-mail-date-from" name="date_from" value="<?php echo esc_attr($filters['from']); ?>">
            <label for="xs-mail-date-to"><?php esc_html_e('até', 'xs-mail'); ?></label>
            <input type="date" id="xs-mail-date-to" name="date_to" value="<?php echo esc_attr($filters['to']); ?>">
            <?php submit_button(__('Filtrar', 'xs-mail'), '', 'filter_action', false); ?>
            <?php if ($filters['from'] || $filters['to'] || $filters['search']) : ?>
                <a class="button-link" href="<?php echo esc_url(LogPage::url($filters['status'] ? ['status' => $filters['status']] : [])); ?>"><?php esc_html_e('Limpar filtros', 'xs-mail'); ?></a>
            <?php endif; ?>
        </div>
        <?php
    }

    /** @param object $item */
    protected function column_cb($item): string
    {
        return sprintf(
            '<label class="screen-reader-text" for="xs-mail-cb-%1$d">%2$s</label><input type="checkbox" id="xs-mail-cb-%1$d" name="ids[]" value="%1$d">',
            (int) $item->id,
            esc_html__('Selecionar', 'xs-mail')
        );
    }

    /** @param object $item */
    protected function column_status($item): string
    {
        return self::statusBadge((string) $item->status);
    }

    /** @param object $item */
    protected function column_subject($item): string
    {
        $id      = (int) $item->id;
        $subject = (string) $item->subject !== '' ? (string) $item->subject : __('(sem assunto)', 'xs-mail');
        $out     = sprintf('<strong><a class="row-title" href="%s">%s</a></strong>', esc_url(LogPage::url(['view' => $id])), esc_html($subject));
        if ((string) $item->error !== '') {
            $out .= '<div class="xs-mail-row-error">' . esc_html(wp_trim_words((string) $item->error, 30)) . '</div>';
        }

        $actions = [
            'view' => sprintf('<a href="%s">%s</a>', esc_url(LogPage::url(['view' => $id])), esc_html__('Ver detalhes', 'xs-mail')),
        ];
        if ((int) $item->has_body) {
            $actions['resend'] = sprintf('<a href="%s">%s</a>', esc_url(LogPage::actionUrl(LogPage::RESEND, $id)), esc_html__('Reenviar', 'xs-mail'));
        }
        $actions['delete'] = sprintf(
            '<a href="%s" class="submitdelete" onclick="return confirm(\'%s\');">%s</a>',
            esc_url(LogPage::actionUrl(LogPage::DELETE, $id)),
            esc_js(__('Excluir este registro do log?', 'xs-mail')),
            esc_html__('Excluir', 'xs-mail')
        );

        return $out . $this->row_actions($actions);
    }

    /** @param object $item */
    protected function column_recipients($item): string
    {
        $out = self::addresses(Log::decodeList((string) $item->recipients));
        foreach (['Cc' => __('Cc:', 'xs-mail'), 'Bcc' => __('Cco:', 'xs-mail')] as $header => $label) {
            $list = Log::headerAddresses((string) $item->headers, $header);
            if ($list) {
                $out .= '<div><span class="xs-mail-muted">' . esc_html($label) . '</span> ' . self::addresses($list) . '</div>';
            }
        }

        return $out ?: '—';
    }

    /** Até três endereços e o total restante, já com escape. @param array<int|string, string> $list */
    private static function addresses(array $list): string
    {
        $out = esc_html(implode(', ', array_slice($list, 0, 3)));
        if (count($list) > 3) {
            /* translators: %d: quantidade */
            $out .= ' <span class="xs-mail-muted">' . esc_html(sprintf(__('+%d', 'xs-mail'), count($list) - 3)) . '</span>';
        }

        return $out;
    }

    /** @param object $item */
    protected function column_source($item): string
    {
        $out = (string) $item->source !== '' ? '<code>' . esc_html((string) $item->source) . '</code>' : '—';
        $out .= '<div class="description">' . esc_html(self::mailerLabel((string) $item->mailer)) . '</div>';
        if ((string) $item->connection === 'backup') {
            $out .= '<div class="xs-mail-via-backup">' . Icons::dashicon('backup') . esc_html__('pela conta de backup', 'xs-mail') . '</div>';
        }
        if ((int) $item->resent_from) {
            /* translators: %d: id do registro original */
            $out .= '<div class="description">' . esc_html(sprintf(__('reenvio de #%d', 'xs-mail'), (int) $item->resent_from)) . '</div>';
        }

        return $out;
    }

    /** @param object $item */
    protected function column_date($item): string
    {
        $time = (int) strtotime((string) $item->created_at . ' UTC');

        return esc_html(self::date((string) $item->created_at))
            . '<div class="description">' . esc_html(sprintf(/* translators: %s: tempo */ __('há %s', 'xs-mail'), human_time_diff($time))) . '</div>';
    }
}
