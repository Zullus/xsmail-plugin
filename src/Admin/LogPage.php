<?php

declare(strict_types=1);

namespace XS\Mail\Admin;

use XS\Mail\Icons;
use XS\Mail\Log;
use XS\Mail\Logger;
use XS\Mail\Settings;

use const XS\Mail\FILE;
use const XS\Mail\VERSION;

/**
 * Menu "E-mails" no painel, com a página Log (listagem, filtros, detalhes, reenviar, excluir).
 * A página de configurações fica como submenu (ver SettingsPage).
 */
final class LogPage
{
    public const SLUG   = 'xs-mail';
    public const RESEND = 'xs_mail_resend';
    public const DELETE = 'xs_mail_delete';

    /** Momento em que o usuário abriu o log pela última vez (para o contador de falhas no menu). */
    private const SEEN_META = 'xs_mail_log_seen';

    private string $hook = '';

    public function __construct(
        private readonly Settings $settings,
        private readonly Log $log,
        private readonly Logger $logger,
    ) {
    }

    public function register(): void
    {
        add_action('admin_menu', [$this, 'menu']);
        add_action('admin_enqueue_scripts', [$this, 'assets']);
        add_action('admin_post_' . self::RESEND, [$this, 'resendAction']);
        add_action('admin_post_' . self::DELETE, [$this, 'deleteAction']);
        // Precisa existir antes do set_screen_options() do wp-admin/admin.php.
        add_filter('set_screen_option_' . LogTable::PER_PAGE_OPTION, static fn ($status, $option, $value) => max(5, min(200, (int) $value)), 10, 3);
    }

    /** @param array<string, scalar> $args */
    public static function url(array $args = []): string
    {
        return add_query_arg($args, admin_url('admin.php?page=' . self::SLUG));
    }

    public static function actionUrl(string $action, int $id): string
    {
        return wp_nonce_url(admin_url('admin-post.php?action=' . $action . '&id=' . $id), $action . '_' . $id);
    }

    public function menu(): void
    {
        $count = current_user_can('manage_options') ? $this->unseen() : 0;
        $badge = $count ? sprintf(' <span class="awaiting-mod">%d</span>', $count) : '';

        add_menu_page(
            __('E-mails', 'xs-mail'),
            __('E-mails', 'xs-mail') . $badge,
            'manage_options',
            self::SLUG,
            [$this, 'render'],
            'dashicons-email-alt2',
            81
        );
        $this->hook = (string) add_submenu_page(
            self::SLUG,
            __('Log de e-mails', 'xs-mail'),
            __('Log', 'xs-mail') . $badge,
            'manage_options',
            self::SLUG,
            [$this, 'render']
        );
        add_action('load-' . $this->hook, [$this, 'load']);
    }

    public function assets(string $hook): void
    {
        if ($hook === $this->hook) {
            wp_enqueue_style('xs-mail-admin', plugins_url('assets/admin.css', FILE), [], VERSION);
        }
    }

    /** Falhas desde a última visita ao log. */
    private function unseen(): int
    {
        $seen = (int) get_user_meta(get_current_user_id(), self::SEEN_META, true);

        return $this->log->countFailedSince($seen ?: time() - WEEK_IN_SECONDS);
    }

    /** Antes de qualquer saída: ações em massa (com redirecionamento) e opções de tela. */
    public function load(): void
    {
        add_screen_option('per_page', ['default' => 30, 'option' => LogTable::PER_PAGE_OPTION]);
        // Antes do menu ser desenhado, para o contador de falhas já sumir nesta visita.
        update_user_meta(get_current_user_id(), self::SEEN_META, time());

        $table  = new LogTable($this->log);
        $action = $table->current_action();
        if (!$action) {
            return;
        }
        check_admin_referer('bulk-emails');
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- verificado acima.
        $ids = array_map('intval', (array) ($_REQUEST['ids'] ?? []));

        if ($action === 'delete') {
            $n = $this->log->delete($ids);
            /* translators: %d: quantidade */
            $this->notice('success', sprintf(_n('%d registro excluído.', '%d registros excluídos.', $n, 'xs-mail'), $n));
        } elseif ($action === 'resend') {
            [$ok, $fail] = [0, 0];
            foreach ($ids as $id) {
                $this->resend($id) === true ? $ok++ : $fail++;
            }
            /* translators: 1: enviados, 2: falhas */
            $this->notice($fail ? 'error' : 'success', sprintf(__('Reenvio: %1$d enviado(s), %2$d com falha.', 'xs-mail'), $ok, $fail));
        }

        wp_safe_redirect(remove_query_arg(['action', 'action2', 'ids', '_wpnonce', '_wp_http_referer'], wp_get_referer() ?: self::url()));
        exit;
    }

    public function render(): void
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- só leitura.
        $view = absint($_GET['view'] ?? 0);
        ?>
        <div class="wrap xs-mail-page">
            <?php
            $this->renderNotice();
            if ($view) {
                $this->renderDetail($view);
            } else {
                $this->renderList();
            }
            ?>
        </div>
        <?php
    }

    private function renderList(): void
    {
        $table = new LogTable($this->log);
        $table->prepare_items();
        ?>
        <h1 class="wp-heading-inline"><?php echo Icons::dashicon('email-alt2'); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?><?php esc_html_e('Log de e-mails', 'xs-mail'); ?></h1>
        <a href="<?php echo esc_url(SettingsPage::url()); ?>" class="page-title-action"><?php esc_html_e('Configurações', 'xs-mail'); ?></a>
        <hr class="wp-header-end">

        <?php if (!$this->settings->logEnabled()) : ?>
            <div class="notice notice-warning inline"><p><?php echo Icons::dashicon('warning'); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?><?php esc_html_e('O log está desligado: novos e-mails não são registrados. Ative em Configurações → Geral.', 'xs-mail'); ?></p></div>
        <?php endif; ?>

        <?php $table->views(); ?>
        <form method="get">
            <input type="hidden" name="page" value="<?php echo esc_attr(self::SLUG); ?>">
            <?php
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended
            $status = sanitize_key(wp_unslash($_GET['status'] ?? ''));
            if ($status !== '') {
                printf('<input type="hidden" name="status" value="%s">', esc_attr($status));
            }
            $table->search_box(__('Buscar', 'xs-mail'), 'xs-mail-log');
            $table->display();
            ?>
        </form>
        <?php
    }

    private function renderDetail(int $id): void
    {
        $row = $this->log->get($id);
        ?>
        <h1 class="wp-heading-inline"><?php echo Icons::dashicon('email-alt2'); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?><?php esc_html_e('Detalhes do e-mail', 'xs-mail'); ?></h1>
        <a href="<?php echo esc_url(wp_get_referer() && str_contains((string) wp_get_referer(), 'page=' . self::SLUG) ? (string) wp_get_referer() : self::url()); ?>" class="page-title-action"><?php esc_html_e('Voltar ao log', 'xs-mail'); ?></a>
        <hr class="wp-header-end">
        <?php
        if (!$row) {
            echo '<p>' . esc_html__('Registro não encontrado (talvez já tenha sido excluído).', 'xs-mail') . '</p>';
            return;
        }

        $recipients  = Log::decodeList((string) $row->recipients);
        $headers     = Log::decodeList((string) $row->headers);
        $cc          = Log::headerAddresses((string) $row->headers, 'Cc');
        $bcc         = Log::headerAddresses((string) $row->headers, 'Bcc');
        $attachments = Log::decodeList((string) $row->attachments);
        $isHtml      = str_contains((string) $row->content_type, 'html');
        ?>
        <div class="xs-mail-detail">
            <table class="widefat striped xs-mail-meta" role="presentation">
                <tbody>
                    <tr><th scope="row"><?php esc_html_e('Situação', 'xs-mail'); ?></th><td><?php echo LogTable::statusBadge((string) $row->status); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></td></tr>
                    <tr><th scope="row"><?php esc_html_e('Data', 'xs-mail'); ?></th><td><?php echo esc_html(LogTable::date((string) $row->created_at, true)); ?></td></tr>
                    <tr><th scope="row"><?php esc_html_e('Assunto', 'xs-mail'); ?></th><td><strong><?php echo esc_html((string) $row->subject); ?></strong></td></tr>
                    <tr><th scope="row"><?php esc_html_e('Para', 'xs-mail'); ?></th><td><?php echo esc_html(implode(', ', $recipients) ?: '—'); ?></td></tr>
                    <?php if ($cc) : ?>
                        <tr><th scope="row"><?php esc_html_e('Cópia (Cc)', 'xs-mail'); ?></th><td><?php echo esc_html(implode(', ', $cc)); ?></td></tr>
                    <?php endif; ?>
                    <?php if ($bcc) : ?>
                        <tr><th scope="row"><?php esc_html_e('Cópia oculta (Cco)', 'xs-mail'); ?></th><td><?php echo esc_html(implode(', ', $bcc)); ?></td></tr>
                    <?php endif; ?>
                    <tr><th scope="row"><?php esc_html_e('De', 'xs-mail'); ?></th><td><?php echo esc_html((string) $row->from_email ?: '—'); ?></td></tr>
                    <tr>
                        <th scope="row"><?php esc_html_e('Transporte', 'xs-mail'); ?></th>
                        <td>
                            <?php echo esc_html(LogTable::mailerLabel((string) $row->mailer)); ?>
                            <?php if ((string) ($row->connection ?? '') === 'backup') : ?>
                                — <span class="xs-mail-via-backup"><?php esc_html_e('conta de backup', 'xs-mail'); ?></span>
                            <?php elseif ((string) ($row->connection ?? '') === 'primary') : ?>
                                — <?php esc_html_e('conta principal', 'xs-mail'); ?>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <tr><th scope="row"><?php esc_html_e('Origem', 'xs-mail'); ?></th><td><code><?php echo esc_html((string) $row->source ?: '—'); ?></code></td></tr>
                    <?php if ((int) $row->user_id && ($user = get_userdata((int) $row->user_id))) : ?>
                        <tr><th scope="row"><?php esc_html_e('Usuário', 'xs-mail'); ?></th><td><?php echo esc_html($user->display_name); ?></td></tr>
                    <?php endif; ?>
                    <?php if ((int) $row->resent_from) : ?>
                        <tr><th scope="row"><?php esc_html_e('Reenvio de', 'xs-mail'); ?></th><td><a href="<?php echo esc_url(self::url(['view' => (int) $row->resent_from])); ?>">#<?php echo (int) $row->resent_from; ?></a></td></tr>
                    <?php endif; ?>
                    <?php if ($attachments) : ?>
                        <tr>
                            <th scope="row"><?php esc_html_e('Anexos', 'xs-mail'); ?></th>
                            <td>
                                <?php foreach ($attachments as $name => $path) : ?>
                                    <div>
                                        <code><?php echo esc_html(is_string($name) ? $name . ' — ' . $path : $path); ?></code>
                                        <?php if (!is_file($path)) : ?>
                                            <span class="xs-mail-muted"><?php esc_html_e('(arquivo não existe mais)', 'xs-mail'); ?></span>
                                        <?php endif; ?>
                                    </div>
                                <?php endforeach; ?>
                            </td>
                        </tr>
                    <?php endif; ?>
                </tbody>
            </table>

            <?php if ((string) ($row->primary_error ?? '') !== '' && (string) $row->status === 'sent') : ?>
                <div class="notice notice-warning inline xs-mail-error"><p><?php echo Icons::dashicon('backup'); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?><strong><?php esc_html_e('A conta principal falhou e o e-mail saiu pela conta de backup.', 'xs-mail'); ?></strong> <?php echo esc_html((string) $row->primary_error); ?></p></div>
            <?php endif; ?>
            <?php if ((string) $row->error !== '') : ?>
                <div class="notice notice-error inline xs-mail-error"><p><?php echo Icons::dashicon('warning'); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?><strong><?php esc_html_e('Erro:', 'xs-mail'); ?></strong> <?php echo esc_html((string) $row->error); ?></p></div>
            <?php endif; ?>

            <p class="xs-mail-actions">
                <?php if ((string) $row->message !== '') : ?>
                    <a class="button button-primary xs-mail-button-icon" href="<?php echo esc_url(self::actionUrl(self::RESEND, (int) $row->id)); ?>"><?php echo Icons::dashicon('controls-repeat'); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?><?php esc_html_e('Reenviar', 'xs-mail'); ?></a>
                <?php endif; ?>
                <a class="button xs-mail-button-icon xs-mail-delete" href="<?php echo esc_url(self::actionUrl(self::DELETE, (int) $row->id)); ?>" onclick="return confirm('<?php echo esc_js(__('Excluir este registro do log?', 'xs-mail')); ?>');"><?php echo Icons::dashicon('trash'); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?><?php esc_html_e('Excluir', 'xs-mail'); ?></a>
            </p>

            <h2><?php esc_html_e('Mensagem', 'xs-mail'); ?></h2>
            <?php if ((string) $row->message === '') : ?>
                <p class="description"><?php esc_html_e('O conteúdo não foi guardado (opção "Guardar o conteúdo dos e-mails" desligada quando ele foi enviado).', 'xs-mail'); ?></p>
            <?php elseif ($isHtml) : ?>
                <?php
                // Sem scripts nem formulários: sandbox vazio e CSP bloqueando tudo exceto estilos e imagens.
                $csp = '<meta http-equiv="Content-Security-Policy" content="default-src \'none\'; style-src \'unsafe-inline\' https:; img-src https: http: data:; font-src https: data:">';
                ?>
                <iframe class="xs-mail-preview" sandbox="" referrerpolicy="no-referrer" title="<?php esc_attr_e('Prévia da mensagem', 'xs-mail'); ?>" srcdoc="<?php echo esc_attr($csp . (string) $row->message); ?>"></iframe>
                <details>
                    <summary><?php esc_html_e('Código HTML', 'xs-mail'); ?></summary>
                    <pre class="xs-mail-pre"><?php echo esc_html((string) $row->message); ?></pre>
                </details>
            <?php else : ?>
                <pre class="xs-mail-pre xs-mail-body"><?php echo esc_html((string) $row->message); ?></pre>
            <?php endif; ?>

            <h2><?php esc_html_e('Cabeçalhos', 'xs-mail'); ?></h2>
            <?php if ($headers) : ?>
                <pre class="xs-mail-pre"><?php echo esc_html(implode("\n", $headers)); ?></pre>
            <?php else : ?>
                <p class="description"><?php esc_html_e('Nenhum cabeçalho extra.', 'xs-mail'); ?></p>
            <?php endif; ?>
        </div>
        <?php
    }

    public function resendAction(): void
    {
        $id = absint($_GET['id'] ?? 0); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- verificado abaixo.
        check_admin_referer(self::RESEND . '_' . $id);
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Sem permissão.', 'xs-mail'), 403);
        }

        $result = $this->resend($id);
        if ($result === true) {
            $this->notice('success', __('E-mail reenviado.', 'xs-mail'));
        } else {
            /* translators: %s: erro */
            $this->notice('error', sprintf(__('O reenvio falhou: %s', 'xs-mail'), $result));
        }

        wp_safe_redirect(wp_get_referer() ?: self::url());
        exit;
    }

    public function deleteAction(): void
    {
        $id = absint($_GET['id'] ?? 0); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- verificado abaixo.
        check_admin_referer(self::DELETE . '_' . $id);
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Sem permissão.', 'xs-mail'), 403);
        }

        $this->log->delete([$id]);
        $this->notice('success', __('Registro excluído.', 'xs-mail'));

        // Excluído na tela de detalhes: volta para a lista.
        $referer = (string) wp_get_referer();
        wp_safe_redirect($referer && !str_contains($referer, 'view=') ? $referer : self::url());
        exit;
    }

    /**
     * Envia de novo exatamente a mesma mensagem (destinatários, cabeçalhos e anexos que ainda existem).
     *
     * @return true|string true ou a mensagem de erro.
     */
    public function resend(int $id): bool|string
    {
        $row = $this->log->get($id);
        if (!$row) {
            return __('registro não encontrado.', 'xs-mail');
        }
        if ((string) $row->message === '') {
            return __('o conteúdo deste e-mail não foi guardado.', 'xs-mail');
        }

        $attachments = array_filter(Log::decodeList((string) $row->attachments), 'is_file');
        $error       = '';
        $catch       = static function (\WP_Error $e) use (&$error): void {
            $error = $e->get_error_message();
        };
        add_action('wp_mail_failed', $catch);
        $this->logger->markResend($id);
        $ok = wp_mail(
            Log::decodeList((string) $row->recipients),
            (string) $row->subject,
            (string) $row->message,
            Log::decodeList((string) $row->headers),
            $attachments
        );
        remove_action('wp_mail_failed', $catch);

        return $ok ? true : ($error ?: __('erro desconhecido.', 'xs-mail'));
    }

    private function notice(string $type, string $message): void
    {
        set_transient('xs_mail_notice_' . get_current_user_id(), ['type' => $type, 'message' => $message], MINUTE_IN_SECONDS);
    }

    private function renderNotice(): void
    {
        $notice = get_transient('xs_mail_notice_' . get_current_user_id());
        delete_transient('xs_mail_notice_' . get_current_user_id());
        if (is_array($notice)) {
            printf(
                '<div class="notice notice-%s is-dismissible"><p>%s</p></div>',
                esc_attr($notice['type'] === 'success' ? 'success' : 'error'),
                esc_html((string) $notice['message'])
            );
        }
    }
}
