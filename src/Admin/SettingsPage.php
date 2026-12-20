<?php

declare(strict_types=1);

namespace XS\Mail\Admin;

use XS\Mail\Crypto;
use XS\Mail\Icons;
use XS\Mail\Import\WpMailSmtp;
use XS\Mail\Log;
use XS\Mail\OAuth;
use XS\Mail\Providers;
use XS\Mail\Settings;

use const XS\Mail\FILE;
use const XS\Mail\VERSION;

/**
 * E-mails → Configurações (abas: Geral, Conta principal, Backup, Teste, Domínio e Ferramentas).
 */
final class SettingsPage
{
    public const SLUG      = 'xs-mail-settings';
    public const CLEAR_LOG = 'xs_mail_clear_log';
    public const IMPORT    = 'xs_mail_import';

    private string $hook = '';

    public function __construct(
        private readonly Settings $settings,
        private readonly Log $log,
    ) {
    }

    public function register(): void
    {
        add_action('admin_menu', [$this, 'menu'], 11); // depois do menu principal (LogPage)
        add_action('admin_init', [$this, 'registerSetting']);
        add_action('admin_enqueue_scripts', [$this, 'assets']);
        add_action('admin_post_' . self::CLEAR_LOG, [$this, 'clearLog']);
        add_action('admin_post_' . self::IMPORT, [$this, 'import']);
        add_filter('plugin_action_links_' . plugin_basename(FILE), [$this, 'actionLinks']);
    }

    public static function url(string $tab = ''): string
    {
        return admin_url('admin.php?page=' . self::SLUG) . ($tab !== '' ? '#' . $tab : '');
    }

    public function menu(): void
    {
        $this->hook = (string) add_submenu_page(
            LogPage::SLUG,
            __('Configurações de e-mail', 'xs-mail'),
            __('Configurações', 'xs-mail'),
            'manage_options',
            self::SLUG,
            [$this, 'render']
        );
    }

    public function registerSetting(): void
    {
        register_setting('xs_mail', Settings::OPTION, [
            'type'              => 'array',
            'sanitize_callback' => [$this, 'sanitize'],
            'default'           => [],
        ]);
    }

    public function assets(string $hook): void
    {
        if ($hook !== $this->hook) {
            return;
        }
        wp_enqueue_style('xs-mail-admin', plugins_url('assets/admin.css', FILE), [], VERSION);
        wp_enqueue_script('xs-mail-settings', plugins_url('assets/settings.js', FILE), ['wp-api-fetch', 'wp-i18n'], VERSION, true);
        wp_set_script_translations('xs-mail-settings', 'xs-mail', dirname(FILE) . '/languages');
    }

    /**
     * @param string[] $links
     * @return string[]
     */
    public function actionLinks(array $links): array
    {
        array_unshift($links, sprintf('<a href="%s">%s</a>', esc_url(self::url()), esc_html__('Configurações', 'xs-mail')));

        return $links;
    }

    /**
     * @param mixed $input
     * @return array<string, mixed>
     */
    public function sanitize($input): array
    {
        $input = is_array($input) ? $input : [];
        $old   = $this->settings->stored();

        $out = [
            'from_email'      => sanitize_email((string) ($input['from_email'] ?? '')),
            'from_name'       => sanitize_text_field((string) ($input['from_name'] ?? '')),
            'force_from'      => !empty($input['force_from']),
            'force_from_name' => !empty($input['force_from_name']),
            'return_path'     => !empty($input['return_path']),
            'log_enabled'     => !empty($input['log_enabled']),
            'log_body'        => !empty($input['log_body']),
            'log_days'        => min(3650, absint($input['log_days'] ?? 0)),
            'alerts'          => !empty($input['alerts']),
            'alert_to'        => implode(', ', array_filter(array_map('trim', explode(',', (string) ($input['alert_to'] ?? ''))), 'is_email')),
            'alert_webhook'   => esc_url_raw(trim((string) ($input['alert_webhook'] ?? '')), ['https', 'http']),
            'alert_interval'  => max(5, min(1440, absint($input['alert_interval'] ?? 30) ?: 30)),
            'alert_backup'    => !empty($input['alert_backup']),
        ];
        foreach ([Settings::PRIMARY, Settings::BACKUP] as $c) {
            $out += $this->sanitizeConnection($c, $input, $old);
        }
        $out['backup_from_email'] = sanitize_email((string) ($input['backup_from_email'] ?? ''));
        $out['backup_from_name']  = sanitize_text_field((string) ($input['backup_from_name'] ?? ''));
        if ($out['backup_from_email'] !== '' && !is_email($out['backup_from_email'])) {
            add_settings_error(Settings::OPTION, 'backup_from_email', __('O e-mail do remetente da conta de backup não é válido e foi descartado.', 'xs-mail'));
            $out['backup_from_email'] = '';
        }

        if ($out['from_email'] !== '' && !is_email($out['from_email'])) {
            add_settings_error(Settings::OPTION, 'from_email', __('O e-mail do remetente não é válido e foi descartado.', 'xs-mail'));
            $out['from_email'] = '';
        }

        // Campo travado pelo wp-config.php não vem no formulário: mantém o que estava no banco.
        foreach (array_keys(Settings::CONSTANTS) as $key) {
            if ($this->settings->isConstant($key)) {
                $out[$key] = $old[$key] ?? Settings::DEFAULTS[$key];
            }
        }

        return $out;
    }

    /**
     * Campos de uma conta SMTP (prefixo smtp_ ou backup_).
     *
     * @param array<string, mixed> $input
     * @param array<string, mixed> $old
     * @return array<string, mixed>
     */
    private function sanitizeConnection(string $c, array $input, array $old): array
    {
        $encryption = sanitize_key((string) ($input[$c . '_encryption'] ?? ''));
        $encryption = in_array($encryption, Settings::ENCRYPTIONS, true) ? $encryption : 'tls';
        $port       = absint($input[$c . '_port'] ?? 0);

        $out = [
            $c . '_enabled'    => !empty($input[$c . '_enabled']),
            $c . '_host'       => trim(sanitize_text_field((string) ($input[$c . '_host'] ?? ''))),
            $c . '_port'       => $port > 0 && $port < 65536 ? $port : Settings::defaultPort($encryption),
            $c . '_encryption' => $encryption,
            $c . '_autotls'    => !empty($input[$c . '_autotls']),
            $c . '_auth'       => !empty($input[$c . '_auth']),
            $c . '_user'       => trim(sanitize_text_field((string) ($input[$c . '_user'] ?? ''))),
        ];

        $mailer = sanitize_key((string) ($input[$c . '_mailer'] ?? 'smtp'));
        $mailer = Providers::exists($mailer) ? $mailer : 'smtp';
        $out[$c . '_mailer'] = $mailer;

        // Zoho guarda o tipo de conta no mesmo campo "mode" (campos com nomes diferentes no formulário).
        if ($mailer === 'zoho') {
            $out[$c . '_mode'] = ($input[$c . '_zoho_mode'] ?? '') === 'personal' ? 'personal' : 'pro';
        } else {
            $out[$c . '_mode'] = ($input[$c . '_mode'] ?? '') === 'smtp' ? 'smtp' : 'oauth';
        }
        // Uma lista de regiões por provedor; vale a do provedor escolhido.
        $region = sanitize_text_field((string) ($input[$c . '_region_' . $mailer] ?? ($old[$c . '_region'] ?? '')));
        $out[$c . '_region']    = strtolower(trim($region));
        $out[$c . '_api_id']    = trim(sanitize_text_field((string) ($input[$c . '_api_id'] ?? '')));
        $out[$c . '_domain']    = strtolower(trim(sanitize_text_field((string) ($input[$c . '_domain'] ?? ''))));
        $out[$c . '_client_id'] = trim(sanitize_text_field((string) ($input[$c . '_client_id'] ?? '')));
        if (str_contains($out[$c . '_client_id'], '@')) {
            // Engano comum: e-mail e senha de app nos campos do OAuth.
            if (in_array($out[$c . '_mailer'] ?? '', Providers::OAUTH, true) && ($out[$c . '_mode'] ?? '') !== 'smtp') {
                add_settings_error(Settings::OPTION, $c . '_client_id', sprintf(
                    /* translators: %s: nome da conta */
                    __('%s: o Client ID não pode ser um e-mail e foi descartado. Use o código criado no Google Cloud ou no Microsoft Entra. Se você tem uma senha de app do Gmail, escolha o método "SMTP com senha de app".', 'xs-mail'),
                    $c === Settings::BACKUP ? __('Backup', 'xs-mail') : __('Conta principal', 'xs-mail')
                ));
            }
            $out[$c . '_client_id'] = '';
        }
        $tenant                 = trim(sanitize_text_field((string) ($input[$c . '_tenant'] ?? '')));
        $out[$c . '_tenant']    = preg_match('/^[A-Za-z0-9.-]+$/', $tenant) ? $tenant : 'common';

        // Segredos: vazio mantém o salvo; a caixa "apagar" remove.
        foreach (Settings::SECRETS as $suffix) {
            $key   = $c . '_' . $suffix;
            $value = is_string($input[$key] ?? null) ? trim($input[$key]) : '';
            if (!empty($input[$key . '_clear'])) {
                $out[$key] = '';
            } elseif ($value !== '') {
                // Na primeira gravação o WordPress chama o sanitize duas vezes: não criptografa de novo.
                $out[$key] = Crypto::isEncrypted($value) ? $value : Crypto::encrypt($value);
            } else {
                $out[$key] = (string) ($old[$key] ?? '');
            }
        }

        return $out;
    }

    public function render(): void
    {
        if (!current_user_can('manage_options')) {
            return;
        }
        $notice = get_transient('xs_mail_notice_' . get_current_user_id());
        delete_transient('xs_mail_notice_' . get_current_user_id());
        $tabs = [
            'geral'       => ['admin-settings', __('Geral', 'xs-mail')],
            'smtp'        => ['admin-network', __('Conta principal', 'xs-mail')],
            'backup'      => ['backup', __('Backup', 'xs-mail')],
            'teste'       => ['email-alt', __('Teste', 'xs-mail')],
            'dominio'     => ['shield', __('Domínio', 'xs-mail')],
            'ferramentas' => ['admin-tools', __('Ferramentas', 'xs-mail')],
        ];
        ?>
        <div class="wrap xs-mail-settings">
            <h1 class="wp-heading-inline"><?php echo Icons::dashicon('email-alt2'); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?><?php esc_html_e('Configurações de e-mail', 'xs-mail'); ?></h1>
            <a href="<?php echo esc_url(LogPage::url()); ?>" class="page-title-action"><?php esc_html_e('Log de e-mails', 'xs-mail'); ?></a>
            <hr class="wp-header-end">

            <?php settings_errors(); ?>
            <?php if (is_array($notice)) : ?>
                <div class="notice notice-<?php echo esc_attr($notice['type'] === 'success' ? 'success' : 'error'); ?> is-dismissible"><p><?php echo esc_html((string) $notice['message']); ?></p></div>
            <?php endif; ?>

            <?php if (!$this->settings->smtpEnabled() && (new WpMailSmtp($this->settings))->available()) : ?>
                <div class="notice notice-info"><p>
                    <?php esc_html_e('Encontramos a configuração do WP Mail SMTP neste site.', 'xs-mail'); ?>
                    <a href="#ferramentas" class="xs-mail-go-import"><?php esc_html_e('Importar em Ferramentas', 'xs-mail'); ?></a>
                </p></div>
            <?php endif; ?>

            <nav class="nav-tab-wrapper xs-mail-tabs" aria-label="<?php esc_attr_e('Seções', 'xs-mail'); ?>">
                <?php foreach ($tabs as $tab => [$icon, $label]) : ?>
                    <a href="#<?php echo esc_attr($tab); ?>" class="nav-tab" data-tab="<?php echo esc_attr($tab); ?>">
                        <?php echo Icons::dashicon($icon); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?><?php echo esc_html($label); ?>
                        <?php if (($tab === 'smtp' && $this->settings->smtpEnabled()) || ($tab === 'backup' && $this->settings->backupEnabled())) : ?>
                            <span class="xs-mail-dot" title="<?php esc_attr_e('ativado', 'xs-mail'); ?>"></span>
                        <?php endif; ?>
                    </a>
                <?php endforeach; ?>
            </nav>

            <form method="post" action="options.php" autocomplete="off">
                <?php settings_fields('xs_mail'); ?>
                <section class="xs-mail-panel" data-panel="geral"><?php $this->renderGeneral(); ?></section>
                <section class="xs-mail-panel" data-panel="smtp"><?php $this->renderSmtp(Settings::PRIMARY); ?></section>
                <section class="xs-mail-panel" data-panel="backup"><?php $this->renderBackup(); ?></section>
                <div class="xs-mail-main-submit"><?php submit_button(); ?></div>
            </form>

            <section class="xs-mail-panel" data-panel="teste"><?php $this->renderTest(); ?></section>
            <section class="xs-mail-panel" data-panel="dominio"><?php $this->renderDomain(); ?></section>
            <section class="xs-mail-panel" data-panel="ferramentas"><?php $this->renderTools(); ?></section>
        </div>
        <?php
    }

    private function renderGeneral(): void
    {
        ?>
        <h2><?php echo Icons::dashicon('admin-users'); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?><?php esc_html_e('Remetente', 'xs-mail'); ?></h2>
        <table class="form-table" role="presentation">
            <tr>
                <th scope="row"><label for="xs-mail-from_email"><?php esc_html_e('E-mail do remetente', 'xs-mail'); ?></label></th>
                <td>
                    <?php $this->input('from_email', 'email', ['placeholder' => Settings::wordpressFrom()]); ?>
                    <p><?php $this->checkbox('force_from', __('Forçar: usar este e-mail em todos os envios, mesmo quando outro plugin define outro remetente', 'xs-mail')); ?></p>
                    <p class="description"><?php esc_html_e('Sem "Forçar", só substitui o remetente padrão do WordPress (wordpress@…). Com SMTP autenticado, a maioria dos provedores exige um endereço da própria conta ou domínio.', 'xs-mail'); ?></p>
                </td>
            </tr>
            <tr>
                <th scope="row"><label for="xs-mail-from_name"><?php esc_html_e('Nome do remetente', 'xs-mail'); ?></label></th>
                <td>
                    <?php $this->input('from_name', 'text', ['placeholder' => wp_specialchars_decode((string) get_option('blogname'), ENT_QUOTES)]); ?>
                    <p><?php $this->checkbox('force_from_name', __('Forçar: usar este nome em todos os envios', 'xs-mail')); ?></p>
                    <p class="description"><?php esc_html_e('Sem "Forçar", só substitui o nome padrão "WordPress".', 'xs-mail'); ?></p>
                </td>
            </tr>
            <tr>
                <th scope="row"><?php esc_html_e('Return-Path', 'xs-mail'); ?></th>
                <td>
                    <?php $this->checkbox('return_path', __('Usar o e-mail do remetente como Return-Path', 'xs-mail')); ?>
                    <p class="description"><?php esc_html_e('Mensagens devolvidas (endereço inexistente, caixa cheia) voltam para o remetente em vez do usuário do servidor. Alguns provedores SMTP ignoram e usam o próprio.', 'xs-mail'); ?></p>
                </td>
            </tr>
        </table>

        <h2><?php echo Icons::dashicon('list-view'); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?><?php esc_html_e('Log de e-mails', 'xs-mail'); ?></h2>
        <table class="form-table" role="presentation">
            <tr>
                <th scope="row"><?php esc_html_e('Registro', 'xs-mail'); ?></th>
                <td>
                    <p><?php $this->checkbox('log_enabled', __('Registrar todos os e-mails enviados pelo site', 'xs-mail')); ?></p>
                    <p><?php $this->checkbox('log_body', __('Guardar o conteúdo dos e-mails (necessário para ver a mensagem e reenviar)', 'xs-mail')); ?></p>
                    <p class="description"><?php esc_html_e('O conteúdo pode incluir dados pessoais e links de redefinição de senha. Desmarcado, o log guarda só destinatários, assunto, cabeçalhos e o resultado.', 'xs-mail'); ?></p>
                </td>
            </tr>
            <tr>
                <th scope="row"><label for="xs-mail-log_days"><?php esc_html_e('Retenção', 'xs-mail'); ?></label></th>
                <td>
                    <?php $this->input('log_days', 'number', ['min' => '0', 'max' => '3650', 'class' => 'small-text']); ?>
                    <?php esc_html_e('dias', 'xs-mail'); ?>
                    <p class="description"><?php esc_html_e('Registros mais antigos são apagados uma vez por dia. 0 = guardar para sempre.', 'xs-mail'); ?></p>
                </td>
            </tr>
        </table>

        <h2><?php echo Icons::dashicon('megaphone'); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?><?php esc_html_e('Alertas de falha', 'xs-mail'); ?></h2>
        <table class="form-table" role="presentation">
            <tr>
                <th scope="row"><?php echo Icons::dashicon('email-alt'); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?><?php esc_html_e('Por e-mail', 'xs-mail'); ?></th>
                <td>
                    <?php $this->checkbox('alerts', __('Enviar e-mail quando um envio falhar', 'xs-mail')); ?>
                    <p>
                        <label for="xs-mail-alert_to"><?php esc_html_e('Para:', 'xs-mail'); ?></label>
                        <?php $this->input('alert_to', 'text', ['placeholder' => (string) get_option('admin_email')]); ?>
                    </p>
                    <p class="description"><?php esc_html_e('Vários e-mails separados por vírgula. Vazio = e-mail do administrador. O alerta sai pela conta principal, depois pela de backup e, se as duas falharem, pela função mail() do PHP — que muitas hospedagens bloqueiam. Para não depender do e-mail, use também o webhook.', 'xs-mail'); ?></p>
                </td>
            </tr>
            <tr>
                <th scope="row"><label for="xs-mail-alert_webhook"><?php echo Icons::dashicon('admin-links'); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?><?php esc_html_e('Por webhook', 'xs-mail'); ?></label></th>
                <td>
                    <?php $this->input('alert_webhook', 'url', ['class' => 'large-text', 'placeholder' => 'https://hooks.slack.com/services/…', 'spellcheck' => 'false']); ?>
                    <p class="description"><?php esc_html_e('Opcional. URL de "Incoming Webhook" do Slack, Discord ou Google Chat, ou de uma automação (n8n, Make, Zapier). Recebe um POST em JSON com "text"/"content" e a lista de falhas. Não depende do SMTP.', 'xs-mail'); ?></p>
                </td>
            </tr>
            <tr>
                <th scope="row"><label for="xs-mail-alert_interval"><?php esc_html_e('Frequência', 'xs-mail'); ?></label></th>
                <td>
                    <?php esc_html_e('No máximo um alerta a cada', 'xs-mail'); ?>
                    <?php $this->input('alert_interval', 'number', ['min' => '5', 'max' => '1440', 'class' => 'small-text']); ?>
                    <?php esc_html_e('minutos', 'xs-mail'); ?>
                    <p class="description"><?php esc_html_e('As falhas do intervalo se acumulam e chegam juntas no próximo alerta. Também há um contador de falhas novas no menu "E-mails".', 'xs-mail'); ?></p>
                </td>
            </tr>
            <tr>
                <th scope="row"><?php echo Icons::dashicon('backup'); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?><?php esc_html_e('Conta de backup', 'xs-mail'); ?></th>
                <td><?php $this->checkbox('alert_backup', __('Avisar também quando a conta principal falhar e o backup assumir o envio', 'xs-mail')); ?></td>
            </tr>
            <tr>
                <th scope="row"></th>
                <td>
                    <button type="button" class="button xs-mail-button-icon" id="xs-mail-alert-test"><?php echo Icons::dashicon('megaphone'); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?><?php esc_html_e('Enviar alerta de teste', 'xs-mail'); ?></button>
                    <span class="spinner" id="xs-mail-alert-spinner"></span>
                    <span class="xs-mail-inline-result" id="xs-mail-alert-result" role="status" aria-live="polite"></span>
                    <p class="description"><?php esc_html_e('Usa a configuração salva: salve as alterações antes de testar.', 'xs-mail'); ?></p>
                </td>
            </tr>
        </table>
        <?php
    }

    private function renderBackup(): void
    {
        ?>
        <div class="xs-mail-intro">
            <p><?php esc_html_e('Uma segunda conta SMTP, usada automaticamente quando o envio pela conta principal falha (servidor fora do ar, senha trocada, limite de envio atingido…). O e-mail sai normalmente e o log mostra que ele foi enviado pelo backup e qual foi o erro da principal.', 'xs-mail'); ?></p>
        </div>
        <?php
        $this->renderSmtp(Settings::BACKUP);
        ?>
        <h2><?php echo Icons::dashicon('admin-users'); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?><?php esc_html_e('Remetente da conta de backup', 'xs-mail'); ?></h2>
        <table class="form-table" role="presentation">
            <tr>
                <th scope="row"><label for="xs-mail-backup_from_email"><?php esc_html_e('E-mail do remetente', 'xs-mail'); ?></label></th>
                <td>
                    <?php $this->input('backup_from_email', 'email', ['placeholder' => $this->settings->fromEmail() ?: Settings::wordpressFrom()]); ?>
                    <p class="description"><?php esc_html_e('Vazio = o mesmo remetente da conta principal. Preencha quando a conta de backup só aceitar enviar com o próprio endereço (ex.: outro provedor ou domínio).', 'xs-mail'); ?></p>
                </td>
            </tr>
            <tr>
                <th scope="row"><label for="xs-mail-backup_from_name"><?php esc_html_e('Nome do remetente', 'xs-mail'); ?></label></th>
                <td>
                    <?php $this->input('backup_from_name', 'text', ['placeholder' => $this->settings->fromName()]); ?>
                    <p class="description"><?php esc_html_e('Vazio = o mesmo nome da conta principal.', 'xs-mail'); ?></p>
                </td>
            </tr>
        </table>
        <?php
    }

    /**
     * Atributos de uma linha/bloco que só aparece para alguns provedores.
     * Fichas: id do provedor (gmail), provedor:modo (gmail:oauth) ou "api" (qualquer API).
     */
    private function only(string $c, string $tokens): string
    {
        $visible = array_intersect(explode(' ', $tokens), $this->tokens($c)) !== [];

        return sprintf(' data-for="%s"%s', esc_attr($tokens), $visible ? '' : ' hidden');
    }

    /** @return list<string> fichas do provedor salvo de uma conta */
    private function tokens(string $c): array
    {
        $mailer = $this->settings->mailer($c);
        $mode   = in_array($mailer, Providers::OAUTH, true) ? ($this->settings->mode($c) === 'smtp' ? 'smtp' : 'oauth') : '';
        $tokens = [$mailer];
        if ($mode !== '') {
            $tokens[] = $mailer . ':' . $mode;
        }
        if (Providers::isApi($mailer)) {
            $tokens[] = 'api';
        }

        return $tokens;
    }

    /** Campos de uma conta: principal (smtp_) ou backup (backup_). */
    private function renderSmtp(string $c): void
    {
        $backup  = $c === Settings::BACKUP;
        $mailer  = $this->settings->mailer($c);
        $f       = static fn (string $key): string => 'xs-mail-' . $c . '_' . $key;
        $locked  = $this->settings->isConstant($c . '_mailer');
        ?>
        <table class="form-table xs-mail-connection" role="presentation" data-connection="<?php echo esc_attr($c); ?>">
            <tr>
                <th scope="row"><?php esc_html_e('Ativar', 'xs-mail'); ?></th>
                <td>
                    <?php if ($backup) : ?>
                        <?php $this->checkbox('backup_enabled', __('Usar esta conta quando o envio pela principal falhar', 'xs-mail')); ?>
                    <?php else : ?>
                        <?php $this->checkbox('smtp_enabled', __('Enviar os e-mails do WordPress por esta conta', 'xs-mail')); ?>
                        <p class="description"><?php esc_html_e('Desmarcado, o WordPress usa a função mail() do PHP (o remetente e o log continuam valendo).', 'xs-mail'); ?></p>
                    <?php endif; ?>
                </td>
            </tr>
            <tr>
                <th scope="row"><?php esc_html_e('Provedor', 'xs-mail'); ?></th>
                <td>
                    <fieldset class="xs-mail-providers">
                        <legend class="screen-reader-text"><?php esc_html_e('Provedor de envio', 'xs-mail'); ?></legend>
                        <?php foreach (Providers::all() as $id => $p) : ?>
                            <label class="xs-mail-provider">
                                <input type="radio" name="<?php echo esc_attr($this->name($c . '_mailer')); ?>" value="<?php echo esc_attr($id); ?>" data-kind="<?php echo esc_attr($p['kind']); ?>" <?php checked($mailer, $id); ?> <?php disabled($locked); ?>>
                                <span class="xs-mail-provider-card">
                                    <?php echo Icons::dashicon($p['icon'], 'xs-mail-provider-' . $id); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
                                    <strong><?php echo esc_html($p['label']); ?></strong>
                                    <small><?php echo esc_html($p['kind'] === 'api' ? __('API', 'xs-mail') : ($p['kind'] === 'oauth' ? __('OAuth ou SMTP', 'xs-mail') : 'SMTP')); ?></small>
                                </span>
                            </label>
                        <?php endforeach; ?>
                    </fieldset>
                    <?php $this->lockNote($c . '_mailer'); ?>
                    <?php foreach (Providers::all() as $id => $p) : ?>
                        <p class="description"<?php echo $this->only($c, $id); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>><?php echo esc_html($p['summary']); ?></p>
                    <?php endforeach; ?>
                </td>
            </tr>

            <?php /* ---------- Gmail / Outlook: OAuth ou SMTP ---------- */ ?>
            <tr<?php echo $this->only($c, 'gmail outlook'); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>>
                <th scope="row"><?php esc_html_e('Método', 'xs-mail'); ?></th>
                <td>
                    <fieldset class="xs-mail-mode">
                        <legend class="screen-reader-text"><?php esc_html_e('Método de conexão', 'xs-mail'); ?></legend>
                        <?php $mode = $this->settings->mode($c) === 'smtp' ? 'smtp' : 'oauth'; ?>
                        <label><input type="radio" name="<?php echo esc_attr($this->name($c . '_mode')); ?>" value="oauth" <?php checked($mode, 'oauth'); ?> <?php disabled($this->settings->isConstant($c . '_mode')); ?>> <strong><?php esc_html_e('OAuth — conectar com a conta (recomendado)', 'xs-mail'); ?></strong></label>
                        <p class="description"><?php esc_html_e('Sem guardar senha. Envia pela API do Gmail ou pelo Microsoft Graph. Precisa criar um app gratuito no Google Cloud ou no Microsoft Entra (passo a passo abaixo).', 'xs-mail'); ?></p>
                        <label><input type="radio" name="<?php echo esc_attr($this->name($c . '_mode')); ?>" value="smtp" <?php checked($mode, 'smtp'); ?> <?php disabled($this->settings->isConstant($c . '_mode')); ?>> <strong><?php esc_html_e('SMTP com senha de app', 'xs-mail'); ?></strong></label>
                        <p class="description"><?php esc_html_e('Mais simples, mas depende de o provedor ainda aceitar senha por SMTP na sua conta.', 'xs-mail'); ?></p>
                    </fieldset>
                    <?php $this->lockNote($c . '_mode'); ?>
                </td>
            </tr>

            <?php /* ---------- Zoho ---------- */ ?>
            <tr<?php echo $this->only($c, 'zoho'); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>>
                <th scope="row"><label for="<?php echo esc_attr($f('region_zoho')); ?>"><?php esc_html_e('Região da conta', 'xs-mail'); ?></label></th>
                <td>
                    <?php $this->select($this->name($c . '_region_zoho'), $c . '_region', Providers::ZOHO_REGIONS, $mailer === 'zoho' ? $this->settings->region($c) : 'com', $f('region_zoho')); ?>
                    <p class="description"><?php esc_html_e('A do endereço em que você entra no Zoho Mail (mail.zoho.com, mail.zoho.eu…).', 'xs-mail'); ?></p>
                    <fieldset class="xs-mail-zoho-mode">
                        <legend class="screen-reader-text"><?php esc_html_e('Tipo de conta Zoho', 'xs-mail'); ?></legend>
                        <?php $zohoMode = $mailer === 'zoho' && $this->settings->mode($c) === 'personal' ? 'personal' : 'pro'; ?>
                        <label><input type="radio" name="<?php echo esc_attr($this->name($c . '_zoho_mode')); ?>" value="pro" <?php checked($zohoMode, 'pro'); ?>> <?php esc_html_e('Conta de organização (domínio próprio) — smtppro.zoho…', 'xs-mail'); ?></label><br>
                        <label><input type="radio" name="<?php echo esc_attr($this->name($c . '_zoho_mode')); ?>" value="personal" <?php checked($zohoMode, 'personal'); ?>> <?php esc_html_e('Conta pessoal (@zohomail.com) — smtp.zoho…', 'xs-mail'); ?></label>
                    </fieldset>
                </td>
            </tr>

            <?php /* ---------- Servidor fixo dos provedores conhecidos ---------- */ ?>
            <tr<?php echo $this->only($c, 'gmail:smtp outlook:smtp zoho'); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>>
                <th scope="row"><?php esc_html_e('Servidor', 'xs-mail'); ?></th>
                <td>
                    <p<?php echo $this->only($c, 'gmail:smtp'); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>><code>smtp.gmail.com:587</code> — TLS (STARTTLS)</p>
                    <p<?php echo $this->only($c, 'outlook:smtp'); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>><code>smtp.office365.com:587</code> — TLS (STARTTLS)</p>
                    <p<?php echo $this->only($c, 'zoho'); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>><code class="xs-mail-zoho-host"><?php echo esc_html(Providers::zohoHost($mailer === 'zoho' ? $this->settings->region($c) : 'com', $mailer !== 'zoho' || $this->settings->mode($c) !== 'personal')); ?></code>:465 — SSL</p>
                    <div class="xs-mail-help"<?php echo $this->only($c, 'gmail:smtp'); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>>
                        <p><?php esc_html_e('Usuário: o endereço Gmail completo. Senha: uma senha de app de 16 letras, não a senha da conta:', 'xs-mail'); ?></p>
                        <ol>
                            <li><?php esc_html_e('Ative a verificação em duas etapas da conta Google.', 'xs-mail'); ?></li>
                            <li><?php echo wp_kses(sprintf(/* translators: %s: link */ __('Abra %s, dê um nome (ex.: "Site") e clique em Criar.', 'xs-mail'), '<a href="https://myaccount.google.com/apppasswords" target="_blank" rel="noopener">myaccount.google.com/apppasswords</a>'), ['a' => ['href' => [], 'target' => [], 'rel' => []]]); ?></li>
                            <li><?php esc_html_e('Copie a senha gerada (sem espaços) para o campo Senha abaixo.', 'xs-mail'); ?></li>
                        </ol>
                        <p class="description"><?php esc_html_e('No Google Workspace, o administrador pode ter bloqueado senhas de app: nesse caso use OAuth. Limite do Gmail: cerca de 500 destinatários por dia (Workspace: 2.000).', 'xs-mail'); ?></p>
                    </div>
                    <div class="xs-mail-help"<?php echo $this->only($c, 'outlook:smtp'); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>>
                        <p><?php esc_html_e('Usuário: o e-mail completo da caixa. Funciona só no Microsoft 365 corporativo com "SMTP autenticado" ligado na caixa (Centro de administração → Usuários → E-mail → Gerenciar aplicativos de e-mail).', 'xs-mail'); ?></p>
                        <p class="description"><?php esc_html_e('Contas pessoais (Outlook.com, Hotmail, Live) não aceitam mais senha por SMTP, e a Microsoft está desligando a autenticação básica do SMTP no 365 (desativada por padrão a partir do fim de 2026). Prefira OAuth.', 'xs-mail'); ?></p>
                    </div>
                    <div class="xs-mail-help"<?php echo $this->only($c, 'zoho'); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>>
                        <p><?php echo wp_kses(sprintf(/* translators: %s: link */ __('Usuário: o e-mail completo. Se a conta tem verificação em dois fatores, gere uma senha específica de app em %s → Segurança → Senhas específicas de app. O SMTP precisa estar habilitado em Configurações → Contas de e-mail.', 'xs-mail'), '<a href="https://accounts.zoho.com/home#security/app_password" target="_blank" rel="noopener">accounts.zoho.com</a>'), ['a' => ['href' => [], 'target' => [], 'rel' => []]]); ?></p>
                        <p class="description"><?php esc_html_e('O Zoho só envia com o endereço da própria conta (ou um alias dela) como remetente.', 'xs-mail'); ?></p>
                    </div>
                </td>
            </tr>

            <?php /* ---------- SMTP genérico ---------- */ ?>
            <tr<?php echo $this->only($c, 'smtp'); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>>
                <th scope="row"><label for="xs-mail-<?php echo esc_attr($c); ?>_host"><?php esc_html_e('Servidor (host)', 'xs-mail'); ?></label></th>
                <td>
                    <?php $this->input($c . '_host', 'text', ['placeholder' => 'smtp.exemplo.com.br', 'spellcheck' => 'false']); ?>
                    <select class="xs-mail-shortcut" aria-label="<?php esc_attr_e('Preencher com um provedor conhecido', 'xs-mail'); ?>" <?php disabled($this->settings->isConstant($c . '_host')); ?>>
                        <option value=""><?php esc_html_e('Preencher com…', 'xs-mail'); ?></option>
                        <?php foreach (Providers::SMTP_SHORTCUTS as $id => [$label, $host, $port, $enc]) : ?>
                            <option value="<?php echo esc_attr($id); ?>" data-host="<?php echo esc_attr($host); ?>" data-port="<?php echo esc_attr((string) $port); ?>" data-encryption="<?php echo esc_attr($enc); ?>"><?php echo esc_html($label); ?></option>
                        <?php endforeach; ?>
                    </select>
                </td>
            </tr>
            <tr<?php echo $this->only($c, 'smtp'); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>>
                <th scope="row"><?php esc_html_e('Criptografia', 'xs-mail'); ?></th>
                <td>
                    <?php $this->encryptionField($c); ?>
                    <p class="description"><?php esc_html_e('TLS (STARTTLS) costuma usar a porta 587; SSL, a 465. Prefira TLS quando o provedor oferecer as duas.', 'xs-mail'); ?></p>
                    <p class="xs-mail-autotls"><?php $this->checkbox($c . '_autotls', __('TLS automático: usar STARTTLS se o servidor oferecer, mesmo com "Nenhuma"', 'xs-mail')); ?></p>
                </td>
            </tr>
            <tr<?php echo $this->only($c, 'smtp'); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>>
                <th scope="row"><label for="xs-mail-<?php echo esc_attr($c); ?>_port"><?php esc_html_e('Porta', 'xs-mail'); ?></label></th>
                <td><?php $this->input($c . '_port', 'number', ['min' => '1', 'max' => '65535', 'class' => 'small-text xs-mail-port']); ?></td>
            </tr>
            <tr<?php echo $this->only($c, 'smtp'); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>>
                <th scope="row"><?php esc_html_e('Autenticação', 'xs-mail'); ?></th>
                <td><?php $this->checkbox($c . '_auth', __('O servidor exige usuário e senha', 'xs-mail')); ?></td>
            </tr>
            <tr class="xs-mail-auth-row"<?php echo $this->only($c, 'smtp gmail:smtp outlook:smtp zoho'); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>>
                <th scope="row"><label for="xs-mail-<?php echo esc_attr($c); ?>_user"><?php esc_html_e('Usuário', 'xs-mail'); ?></label></th>
                <td><?php $this->input($c . '_user', 'text', ['autocomplete' => 'off', 'spellcheck' => 'false']); ?></td>
            </tr>
            <tr class="xs-mail-auth-row"<?php echo $this->only($c, 'smtp gmail:smtp outlook:smtp zoho'); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>>
                <th scope="row"><label for="xs-mail-<?php echo esc_attr($c); ?>_pass"><?php esc_html_e('Senha', 'xs-mail'); ?></label></th>
                <td><?php $this->secretField($c, 'pass'); ?></td>
            </tr>

            <?php /* ---------- APIs ---------- */ ?>
            <tr<?php echo $this->only($c, 'ses'); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>>
                <th scope="row"><label for="<?php echo esc_attr($f('api_id')); ?>"><?php esc_html_e('Access key ID', 'xs-mail'); ?></label></th>
                <td><?php $this->input($c . '_api_id', 'text', ['autocomplete' => 'off', 'spellcheck' => 'false', 'placeholder' => 'AKIA…']); ?></td>
            </tr>
            <tr<?php echo $this->only($c, 'api'); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>>
                <th scope="row">
                    <label for="<?php echo esc_attr($f('api_key')); ?>">
                        <span<?php echo $this->only($c, 'ses'); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>><?php esc_html_e('Secret access key', 'xs-mail'); ?></span>
                        <span<?php echo $this->only($c, 'postmark'); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>><?php esc_html_e('Server API token', 'xs-mail'); ?></span>
                        <span<?php echo $this->only($c, 'sendgrid mailgun brevo resend'); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>><?php esc_html_e('Chave da API', 'xs-mail'); ?></span>
                    </label>
                </th>
                <td><?php $this->secretField($c, 'api_key'); ?></td>
            </tr>
            <tr<?php echo $this->only($c, 'ses'); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>>
                <th scope="row"><label for="<?php echo esc_attr($f('region_ses')); ?>"><?php esc_html_e('Região', 'xs-mail'); ?></label></th>
                <td><?php $this->select($this->name($c . '_region_ses'), $c . '_region', Providers::SES_REGIONS, $mailer === 'ses' ? $this->settings->region($c) : 'us-east-1', $f('region_ses')); ?></td>
            </tr>
            <tr<?php echo $this->only($c, 'mailgun'); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>>
                <th scope="row"><label for="<?php echo esc_attr($f('domain')); ?>"><?php esc_html_e('Domínio de envio', 'xs-mail'); ?></label></th>
                <td>
                    <?php $this->input($c . '_domain', 'text', ['spellcheck' => 'false', 'placeholder' => 'mg.seudominio.com.br']); ?>
                    <p class="description"><?php esc_html_e('O domínio cadastrado em Sending → Domains no Mailgun.', 'xs-mail'); ?></p>
                </td>
            </tr>
            <tr<?php echo $this->only($c, 'mailgun'); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>>
                <th scope="row"><label for="<?php echo esc_attr($f('region_mailgun')); ?>"><?php esc_html_e('Região', 'xs-mail'); ?></label></th>
                <td>
                    <?php $this->select($this->name($c . '_region_mailgun'), $c . '_region', ['us' => __('Estados Unidos (api.mailgun.net)', 'xs-mail'), 'eu' => __('Europa (api.eu.mailgun.net)', 'xs-mail')], $mailer === 'mailgun' ? $this->settings->region($c) : 'us', $f('region_mailgun')); ?>
                    <p class="description"><?php esc_html_e('A região em que o domínio foi criado no Mailgun.', 'xs-mail'); ?></p>
                </td>
            </tr>
            <tr<?php echo $this->only($c, 'api'); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>>
                <th scope="row"><?php esc_html_e('Como configurar', 'xs-mail'); ?></th>
                <td><?php $this->apiHelp($c); ?></td>
            </tr>

            <?php /* ---------- OAuth ---------- */ ?>
            <tr<?php echo $this->only($c, 'gmail:oauth outlook:oauth'); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>>
                <th scope="row"><label for="<?php echo esc_attr($f('redirect')); ?>"><?php esc_html_e('URI de redirecionamento', 'xs-mail'); ?></label></th>
                <td>
                    <input type="text" id="<?php echo esc_attr($f('redirect')); ?>" class="large-text code xs-mail-copy-source" value="<?php echo esc_attr(OAuth::redirectUri()); ?>" readonly>
                    <button type="button" class="button xs-mail-button-icon xs-mail-copy"><?php echo Icons::dashicon('admin-page'); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?><?php esc_html_e('Copiar', 'xs-mail'); ?></button>
                    <p class="description"><?php esc_html_e('Cadastre exatamente este endereço no app do Google Cloud ou do Microsoft Entra.', 'xs-mail'); ?>
                        <?php if (!is_ssl() && !in_array(wp_parse_url(admin_url(), PHP_URL_HOST), ['localhost', '127.0.0.1'], true)) : ?>
                            <strong><?php esc_html_e('O Google e a Microsoft exigem HTTPS (exceto em localhost): ative o SSL do site antes.', 'xs-mail'); ?></strong>
                        <?php endif; ?>
                    </p>
                </td>
            </tr>
            <tr<?php echo $this->only($c, 'gmail:oauth outlook:oauth'); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>>
                <th scope="row"><label for="<?php echo esc_attr($f('client_id')); ?>"><?php esc_html_e('Client ID', 'xs-mail'); ?></label></th>
                <td>
                    <?php $this->input($c . '_client_id', 'text', ['class' => 'large-text', 'autocomplete' => 'off', 'spellcheck' => 'false']); ?>
                    <div class="notice notice-warning inline xs-mail-client-id-email" role="status" hidden>
                        <p><?php esc_html_e('Isto parece um e-mail. O Client ID é um código criado no Google Cloud ou no Microsoft Entra (passo a passo abaixo), não o endereço da conta.', 'xs-mail'); ?></p>
                        <p<?php echo $this->only($c, 'gmail:oauth'); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>>
                            <?php esc_html_e('Tem uma senha de app do Google? Ela vai no outro método.', 'xs-mail'); ?>
                            <button type="button" class="button xs-mail-use-app-password"><?php esc_html_e('Usar SMTP com senha de app', 'xs-mail'); ?></button>
                        </p>
                    </div>
                </td>
            </tr>
            <tr<?php echo $this->only($c, 'gmail:oauth outlook:oauth'); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>>
                <th scope="row"><label for="<?php echo esc_attr($f('client_secret')); ?>"><?php esc_html_e('Client secret', 'xs-mail'); ?></label></th>
                <td><?php $this->secretField($c, 'client_secret'); ?></td>
            </tr>
            <tr<?php echo $this->only($c, 'outlook:oauth'); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>>
                <th scope="row"><label for="<?php echo esc_attr($f('tenant')); ?>"><?php esc_html_e('Tenant (diretório)', 'xs-mail'); ?></label></th>
                <td>
                    <?php $this->input($c . '_tenant', 'text', ['spellcheck' => 'false', 'placeholder' => 'common']); ?>
                    <p class="description"><?php esc_html_e('"common" para apps que aceitam qualquer conta (pessoal e corporativa). Se o app for "somente este diretório", cole o ID do diretório (locatário).', 'xs-mail'); ?></p>
                </td>
            </tr>
            <tr<?php echo $this->only($c, 'gmail:oauth outlook:oauth'); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>>
                <th scope="row"><?php esc_html_e('Conta conectada', 'xs-mail'); ?></th>
                <td><?php $this->oauthStatus($c); ?></td>
            </tr>
            <tr<?php echo $this->only($c, 'gmail:oauth'); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>>
                <th scope="row"><?php esc_html_e('Passo a passo', 'xs-mail'); ?></th>
                <td><?php $this->googleSteps(); ?></td>
            </tr>
            <tr<?php echo $this->only($c, 'outlook:oauth'); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>>
                <th scope="row"><?php esc_html_e('Passo a passo', 'xs-mail'); ?></th>
                <td><?php $this->microsoftSteps(); ?></td>
            </tr>

            <tr>
                <th scope="row"><?php esc_html_e('Conexão', 'xs-mail'); ?></th>
                <td>
                    <button type="button" class="button xs-mail-button-icon xs-mail-connection-test"><?php echo Icons::dashicon('admin-links'); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?><?php esc_html_e('Testar conexão', 'xs-mail'); ?></button>
                    <span class="spinner"></span>
                    <p class="description"<?php echo $this->only($c, 'smtp gmail:smtp outlook:smtp zoho'); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>><?php esc_html_e('Conecta e autentica com os valores acima, mesmo antes de salvar, sem enviar e-mail. Senha em branco usa a senha salva.', 'xs-mail'); ?></p>
                    <p class="description"<?php echo $this->only($c, 'api'); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>><?php esc_html_e('Confere a chave na API do provedor, mesmo antes de salvar, sem enviar e-mail. Chave em branco usa a salva.', 'xs-mail'); ?></p>
                    <p class="description"<?php echo $this->only($c, 'gmail:oauth outlook:oauth'); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>><?php esc_html_e('Renova o acesso da conta conectada, sem enviar e-mail.', 'xs-mail'); ?></p>
                    <?php $this->resultBox('connection-' . $c); ?>
                </td>
            </tr>
        </table>
        <?php
    }

    /** Situação da conexão OAuth, com os botões Conectar / Desconectar. */
    private function oauthStatus(string $c): void
    {
        $mailer    = $this->settings->mailer($c);
        $provider  = OAuth::providerFor($mailer);
        $token     = OAuth::token($c);
        $connected = in_array($mailer, Providers::OAUTH, true) && OAuth::connected($this->settings, $c, $provider);
        $label     = $mailer === 'outlook' ? __('Conectar com a Microsoft', 'xs-mail') : __('Conectar com o Google', 'xs-mail');
        $saved     = in_array($mailer, Providers::OAUTH, true) && $this->settings->mode($c) !== 'smtp';

        if ($connected) {
            echo '<p class="xs-mail-oauth-ok">' . Icons::dashicon('yes-alt'); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
            /* translators: 1: e-mail, 2: data */
            echo esc_html(sprintf(__('Conectado como %1$s desde %2$s.', 'xs-mail'), OAuth::email($c) ?: '?', wp_date(get_option('date_format'), (int) ($token['connected_at'] ?? time()))));
            echo '</p>';
            if (OAuth::lastError($c) !== '') {
                /* translators: %s: erro */
                echo '<p class="xs-mail-oauth-error">' . Icons::dashicon('warning') . esc_html(sprintf(__('Falha ao renovar o acesso: %s. Conecte de novo.', 'xs-mail'), OAuth::lastError($c))) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
            }
        } elseif (!empty($token) && ($token['client'] ?? '') !== $this->settings->clientId($c)) {
            echo '<p class="description">' . esc_html__('O Client ID mudou desde a última conexão: conecte de novo.', 'xs-mail') . '</p>';
        } else {
            echo '<p class="description">' . esc_html__('Nenhuma conta conectada.', 'xs-mail') . '</p>';
        }

        if (!$saved || $this->settings->clientId($c) === '' || !$this->settings->hasSecret($c, 'client_secret')) {
            echo '<p class="description">' . esc_html__('Preencha o Client ID e o Client secret e clique em "Salvar alterações": o botão de conectar aparece depois.', 'xs-mail') . '</p>';
            return;
        }
        printf(
            '<p><a class="button button-primary xs-mail-button-icon" href="%s">%s%s</a> ',
            esc_url(OAuth::startUrl($c)),
            Icons::dashicon($mailer === 'outlook' ? 'admin-network' : 'google'), // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
            esc_html($connected ? __('Conectar outra conta', 'xs-mail') : $label)
        );
        if ($connected || !empty($token)) {
            printf(
                '<a class="button xs-mail-button-icon" href="%s" onclick="return confirm(\'%s\');">%s%s</a>',
                esc_url(OAuth::disconnectUrl($c)),
                esc_js(__('Desconectar esta conta? Os e-mails deixam de sair por ela até conectar de novo.', 'xs-mail')),
                Icons::dashicon('dismiss'), // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
                esc_html__('Desconectar', 'xs-mail')
            );
        }
        echo '</p>';
        echo '<p class="description">' . esc_html($mailer === 'outlook'
            ? __('Os e-mails saem pela caixa conectada (e ficam em Itens Enviados), com o endereço dela como remetente.', 'xs-mail')
            : __('Os e-mails saem pela conta conectada. O remetente precisa ser o endereço dela ou um alias configurado no Gmail ("Enviar e-mail como"); senão o Gmail troca pelo da conta.', 'xs-mail')) . '</p>';
    }

    private const LINK_TAGS = ['a' => ['href' => [], 'target' => [], 'rel' => []], 'strong' => [], 'code' => []];

    private static function link(string $url, string $text = ''): string
    {
        return sprintf('<a href="%s" target="_blank" rel="noopener">%s</a>', esc_url($url), esc_html($text ?: preg_replace('#^https?://#', '', $url)));
    }

    /** Passo a passo do app OAuth no Google Cloud. */
    private function googleSteps(): void
    {
        $uri   = '<code>' . esc_html(OAuth::redirectUri()) . '</code>';
        $steps = [
            /* translators: %s: link */
            sprintf(__('Acesse %s e crie um projeto (ex.: "E-mails do site") ou escolha um existente.', 'xs-mail'), self::link('https://console.cloud.google.com/projectcreate', 'console.cloud.google.com')),
            /* translators: %s: link */
            sprintf(__('Ative a <strong>Gmail API</strong>: %s → Ativar.', 'xs-mail'), self::link('https://console.cloud.google.com/apis/library/gmail.googleapis.com', 'APIs e serviços → Biblioteca → Gmail API')),
            /* translators: %s: link */
            sprintf(__('Configure a tela de consentimento em %s: nome do app, e-mail de suporte e público. Use <strong>Interno</strong> se for Google Workspace (só contas da empresa) ou <strong>Externo</strong> para Gmail comum.', 'xs-mail'), self::link('https://console.cloud.google.com/auth/branding', 'Google Auth Platform → Branding')),
            __('Com público Externo, em <strong>Público</strong> clique em <strong>Publicar app</strong> (status "Em produção"). Em modo de teste o Google corta o acesso a cada 7 dias.', 'xs-mail'),
            /* translators: 1: link, 2: URI de redirecionamento */
            sprintf(__('Em %1$s, clique em <strong>Criar cliente</strong>, tipo <strong>Aplicativo da Web</strong>, e em "URIs de redirecionamento autorizados" adicione: %2$s', 'xs-mail'), self::link('https://console.cloud.google.com/auth/clients', 'Google Auth Platform → Clientes'), $uri),
            __('Copie o <strong>ID do cliente</strong> e a <strong>Chave secreta do cliente</strong> para os campos Client ID e Client secret acima e clique em <strong>Salvar alterações</strong>.', 'xs-mail'),
            __('Clique em <strong>Conectar com o Google</strong>, escolha a conta que vai enviar e permita "Enviar e-mail em seu nome". Se aparecer "O Google não verificou este app", clique em Avançado → Acessar: o app é seu, e a verificação só é exigida para apps públicos.', 'xs-mail'),
        ];
        $this->steps($steps, __('Limites do Gmail: cerca de 500 destinatários por dia na conta gratuita e 2.000 no Workspace. Para volume maior, use um serviço de envio (Amazon SES, SendGrid, Brevo…).', 'xs-mail'));
    }

    /** Passo a passo do app no Microsoft Entra ID. */
    private function microsoftSteps(): void
    {
        $uri   = '<code>' . esc_html(OAuth::redirectUri()) . '</code>';
        $steps = [
            /* translators: %s: link */
            sprintf(__('Acesse %s → <strong>Registros de aplicativo</strong> → <strong>Novo registro</strong>.', 'xs-mail'), self::link('https://entra.microsoft.com/#view/Microsoft_AAD_RegisteredApps/ApplicationsListBlade', 'entra.microsoft.com')),
            __('Dê um nome (ex.: "E-mails do site"). Em <strong>Tipos de conta</strong>, escolha "Contas em qualquer diretório organizacional e contas pessoais da Microsoft" (serve para Microsoft 365 e Outlook.com) ou "Somente este diretório" (só a sua empresa).', 'xs-mail'),
            /* translators: %s: URI de redirecionamento */
            sprintf(__('Em <strong>URI de redirecionamento</strong>, plataforma <strong>Web</strong>, cole: %s e clique em Registrar.', 'xs-mail'), $uri),
            __('Na página do app, copie o <strong>ID do aplicativo (cliente)</strong> para o campo Client ID. Se escolheu "Somente este diretório", copie também o <strong>ID do diretório (locatário)</strong> para o campo Tenant.', 'xs-mail'),
            __('Em <strong>Certificados e segredos</strong> → <strong>Novo segredo do cliente</strong>, copie o <strong>Valor</strong> (não o "ID do segredo") para o campo Client secret. Anote a validade: quando vencer, crie outro e atualize aqui.', 'xs-mail'),
            __('Em <strong>Permissões de API</strong> → Adicionar → Microsoft Graph → <strong>Permissões delegadas</strong>, marque <code>Mail.Send</code>, <code>offline_access</code>, <code>User.Read</code>, <code>openid</code> e <code>email</code>. Em contas corporativas, um administrador pode precisar clicar em "Conceder consentimento do administrador".', 'xs-mail'),
            __('Clique em <strong>Salvar alterações</strong> aqui e depois em <strong>Conectar com a Microsoft</strong>, entrando com a caixa que vai enviar.', 'xs-mail'),
        ];
        $this->steps($steps, __('Limite do Microsoft 365: 10.000 destinatários por dia por caixa. A caixa precisa ter licença do Exchange Online.', 'xs-mail'));
    }

    /** @param list<string> $steps */
    private function steps(array $steps, string $note): void
    {
        echo '<details class="xs-mail-steps"><summary>' . esc_html__('Como criar o app (uma vez só, uns 10 minutos)', 'xs-mail') . '</summary><ol>';
        foreach ($steps as $step) {
            echo '<li>' . wp_kses($step, self::LINK_TAGS) . '</li>';
        }
        echo '</ol><p class="description">' . esc_html($note) . '</p></details>';
    }

    /** Onde pegar a chave de cada API. */
    private function apiHelp(string $c): void
    {
        $help = [
            'ses' => [
                /* translators: %s: link */
                sprintf(__('No %s, verifique o domínio do remetente em Identidades (registros DKIM no DNS).', 'xs-mail'), self::link('https://console.aws.amazon.com/ses/home', 'console do Amazon SES')),
                __('Contas novas ficam no <strong>sandbox</strong>: só enviam para endereços verificados. Peça o acesso de produção em "Get set up" / "Request production access".', 'xs-mail'),
                /* translators: %s: link */
                sprintf(__('No %s, crie um usuário com permissão <code>ses:SendEmail</code> e <code>ses:SendRawEmail</code> (e <code>ses:GetAccount</code> para o botão Testar conexão) e gere uma chave de acesso em Credenciais de segurança.', 'xs-mail'), self::link('https://console.aws.amazon.com/iam/home#/users', 'IAM')),
                __('Escolha abaixo a mesma região em que o domínio foi verificado.', 'xs-mail'),
            ],
            'sendgrid' => [
                /* translators: %s: link */
                sprintf(__('Em %s, autentique o domínio do remetente (registros CNAME no DNS).', 'xs-mail'), self::link('https://app.sendgrid.com/settings/sender_auth', 'Settings → Sender Authentication')),
                /* translators: %s: link */
                sprintf(__('Em %s, crie uma chave "Restricted Access" com <strong>Mail Send</strong> em Full Access e cole acima (ela só aparece uma vez).', 'xs-mail'), self::link('https://app.sendgrid.com/settings/api_keys', 'Settings → API Keys')),
            ],
            'mailgun' => [
                /* translators: %s: link */
                sprintf(__('Em %s, adicione e verifique o domínio de envio (recomendado um subdomínio, ex.: mg.seudominio.com.br).', 'xs-mail'), self::link('https://app.mailgun.com/mg/sending/domains', 'Send → Sending → Domains')),
                /* translators: %s: link */
                sprintf(__('Em %s, copie a <strong>Private API key</strong> (ou crie uma "Sending key" do domínio) e cole acima.', 'xs-mail'), self::link('https://app.mailgun.com/settings/api_security', 'Settings → API Security')),
            ],
            'brevo' => [
                /* translators: %s: link */
                sprintf(__('Em %s, autentique o domínio do remetente.', 'xs-mail'), self::link('https://app.brevo.com/senders/domain/list', 'Remetentes, domínios e IPs → Domínios')),
                /* translators: %s: link */
                sprintf(__('Em %s, gere uma chave de API (v3) e cole acima. Não confunda com a chave SMTP.', 'xs-mail'), self::link('https://app.brevo.com/settings/keys/api', 'SMTP e API → Chaves de API')),
            ],
            'postmark' => [
                /* translators: %s: link */
                sprintf(__('Em %s, adicione o domínio (ou o endereço) do remetente e publique os registros DKIM e Return-Path.', 'xs-mail'), self::link('https://account.postmarkapp.com/signature_domains', 'Sender Signatures')),
                __('No servidor do Postmark, abra a aba <strong>API Tokens</strong> e copie o <strong>Server API token</strong> para o campo acima.', 'xs-mail'),
            ],
            'resend' => [
                /* translators: %s: link */
                sprintf(__('Em %s, adicione e verifique o domínio do remetente.', 'xs-mail'), self::link('https://resend.com/domains', 'Domains')),
                /* translators: %s: link */
                sprintf(__('Em %s, crie uma chave (permissão "Sending access" basta) e cole acima.', 'xs-mail'), self::link('https://resend.com/api-keys', 'API Keys')),
            ],
        ];
        foreach ($help as $id => $steps) {
            echo '<div class="xs-mail-help"' . $this->only($c, $id) . '><ol>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
            foreach ($steps as $step) {
                echo '<li>' . wp_kses($step, self::LINK_TAGS) . '</li>';
            }
            echo '</ol></div>';
        }
        echo '<p class="description">' . esc_html__('O "E-mail do remetente" (aba Geral) precisa ser de um domínio verificado no provedor, senão a API recusa o envio.', 'xs-mail') . '</p>';
    }

    private function renderTest(): void
    {
        $user = wp_get_current_user();
        ?>
        <table class="form-table" role="presentation">
            <tr>
                <th scope="row"><?php esc_html_e('Configuração atual', 'xs-mail'); ?></th>
                <td>
                    <ul class="xs-mail-summary">
                        <?php foreach ($this->summary() as [$label, $value]) : ?>
                            <li><strong><?php echo esc_html($label); ?>:</strong> <?php echo esc_html($value); ?></li>
                        <?php endforeach; ?>
                    </ul>
                    <p class="description"><?php esc_html_e('Salve as alterações das outras abas antes de testar.', 'xs-mail'); ?></p>
                </td>
            </tr>
            <tr>
                <th scope="row"><label for="xs-mail-test-to"><?php esc_html_e('Enviar para', 'xs-mail'); ?></label></th>
                <td>
                    <input type="email" id="xs-mail-test-to" class="regular-text" value="<?php echo esc_attr($user->user_email); ?>" required>
                    <p><label><input type="checkbox" id="xs-mail-test-html" checked> <?php esc_html_e('Mensagem em HTML', 'xs-mail'); ?></label></p>
                </td>
            </tr>
            <?php if ($this->settings->backupEnabled()) : ?>
                <tr>
                    <th scope="row"><?php esc_html_e('Enviar pela', 'xs-mail'); ?></th>
                    <td>
                        <fieldset class="xs-mail-test-connection">
                            <legend class="screen-reader-text"><?php esc_html_e('Conta usada no teste', 'xs-mail'); ?></legend>
                            <label><input type="radio" name="xs-mail-test-connection" value="" checked> <?php esc_html_e('Automático (principal; backup se falhar)', 'xs-mail'); ?></label><br>
                            <label><input type="radio" name="xs-mail-test-connection" value="primary"> <?php esc_html_e('Só a conta principal', 'xs-mail'); ?></label><br>
                            <label><input type="radio" name="xs-mail-test-connection" value="backup"> <?php esc_html_e('Só a conta de backup', 'xs-mail'); ?></label>
                        </fieldset>
                    </td>
                </tr>
            <?php endif; ?>
            <tr>
                <th scope="row"></th>
                <td>
                    <button type="button" class="button button-primary xs-mail-button-icon" id="xs-mail-test-send"><?php echo Icons::dashicon('email-alt'); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?><?php esc_html_e('Enviar e-mail de teste', 'xs-mail'); ?></button>
                    <span class="spinner" id="xs-mail-test-spinner"></span>
                </td>
            </tr>
        </table>

        <?php $this->resultBox('email'); ?>
        <?php
    }

    private function renderDomain(): void
    {
        ?>
        <div class="xs-mail-intro">
            <p><?php esc_html_e('Confere no DNS se o domínio do remetente está preparado para entregar na caixa de entrada: SPF (quais servidores podem enviar), DKIM (assinatura das mensagens) e DMARC (o que fazer com quem falha). Verifica cada conta ativa: o domínio do remetente dela contra o servidor SMTP dela.', 'xs-mail'); ?></p>
            <p><?php esc_html_e('É uma checagem da configuração publicada no DNS, não da entrega: para confirmar de fato, envie um teste para uma caixa do Gmail e veja "Mostrar original" (SPF, DKIM e DMARC devem aparecer como PASS). As consultas usam DNS-over-HTTPS público (Cloudflare) e só enviam nomes de domínio.', 'xs-mail'); ?></p>
        </div>
        <table class="form-table" role="presentation">
            <tr>
                <th scope="row"><label for="xs-mail-dkim-selector"><?php esc_html_e('Seletor DKIM', 'xs-mail'); ?></label></th>
                <td>
                    <input type="text" id="xs-mail-dkim-selector" class="regular-text" placeholder="<?php esc_attr_e('opcional — ex.: default, mail, selector1', 'xs-mail'); ?>" spellcheck="false">
                    <p class="description"><?php esc_html_e('Em branco, procura pelos seletores mais comuns. Para saber o seu, abra um e-mail enviado pelo site e veja o "s=" no cabeçalho DKIM-Signature.', 'xs-mail'); ?></p>
                </td>
            </tr>
            <tr>
                <th scope="row"></th>
                <td>
                    <button type="button" class="button button-primary xs-mail-button-icon" id="xs-mail-dns-check"><?php echo Icons::dashicon('shield'); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?><?php esc_html_e('Verificar domínio', 'xs-mail'); ?></button>
                    <span class="spinner" id="xs-mail-dns-spinner"></span>
                    <button type="button" class="button xs-mail-button-icon" id="xs-mail-dns-clear" hidden><?php echo Icons::dashicon('no-alt'); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?><?php esc_html_e('Limpar resultado', 'xs-mail'); ?></button>
                </td>
            </tr>
        </table>
        <div id="xs-mail-dns-result" class="xs-mail-dns-result" aria-live="polite"></div>
        <?php
    }

    /** Área de resultado de um teste (preenchida pelo settings.js), com botão Limpar. */
    private function resultBox(string $kind): void
    {
        ?>
        <div class="xs-mail-test-result" data-result="<?php echo esc_attr($kind); ?>" hidden>
            <div class="notice inline xs-mail-test-notice">
                <p class="xs-mail-test-message" role="status" aria-live="polite"></p>
                <p><button type="button" class="button xs-mail-button-icon xs-mail-test-clear"><?php echo Icons::dashicon('no-alt'); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?><?php esc_html_e('Limpar resultado', 'xs-mail'); ?></button></p>
            </div>
            <div class="notice notice-warning inline xs-mail-test-unsaved" hidden>
                <p class="xs-mail-test-unsaved-text" role="status" aria-live="polite"></p>
                <p><button type="button" class="button button-primary xs-mail-test-save"><?php esc_html_e('Salvar alterações', 'xs-mail'); ?></button></p>
            </div>
            <div class="xs-mail-test-error" hidden>
                <h3><?php esc_html_e('Erro', 'xs-mail'); ?></h3>
                <p><code class="xs-mail-test-error-text"></code></p>
            </div>
            <div class="xs-mail-test-hints" hidden>
                <h3><?php echo Icons::dashicon('lightbulb'); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?><?php esc_html_e('O que verificar', 'xs-mail'); ?></h3>
                <ul></ul>
            </div>
            <details class="xs-mail-test-debug">
                <summary><?php esc_html_e('Registro da conexão (debug)', 'xs-mail'); ?></summary>
                <p class="description"><?php esc_html_e('Senhas, chaves e tokens não aparecem. Pode copiar e mandar para o suporte do provedor.', 'xs-mail'); ?></p>
                <pre class="xs-mail-pre"></pre>
            </details>
        </div>
        <?php
    }

    private function renderTools(): void
    {
        $counts = $this->log->counts();
        $this->renderImport();
        ?>
        <h2><?php echo Icons::dashicon('editor-code'); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?><?php esc_html_e('Configuração pelo wp-config.php', 'xs-mail'); ?></h2>
        <p><?php esc_html_e('Qualquer opção pode ser fixada por uma constante no wp-config.php (antes da linha "That\'s all, stop editing!"). A constante tem prioridade sobre o painel e o campo aparece travado. Útil para manter a senha fora do banco e para servidores com vários sites.', 'xs-mail'); ?></p>
        <pre class="xs-mail-cli">define('XS_MAIL_SMTP_ENABLED', true);
define('XS_MAIL_SMTP_HOST', 'smtp.exemplo.com.br');
define('XS_MAIL_SMTP_PORT', 587);
define('XS_MAIL_SMTP_ENCRYPTION', 'tls'); // none | ssl | tls
define('XS_MAIL_SMTP_AUTH', true);
define('XS_MAIL_SMTP_USER', 'contato@exemplo.com.br');
define('XS_MAIL_SMTP_PASS', 'senha');
define('XS_MAIL_FROM_EMAIL', 'contato@exemplo.com.br');
define('XS_MAIL_FROM_NAME', 'Meu site');
define('XS_MAIL_FORCE_FROM', true);

// Ou por API (exemplo: Amazon SES). Provedores: smtp, gmail, outlook, zoho,
// ses, sendgrid, mailgun, brevo, postmark, resend.
define('XS_MAIL_SMTP_MAILER', 'ses');
define('XS_MAIL_SMTP_API_ID', 'AKIA…');
define('XS_MAIL_SMTP_API_KEY', 'chave-secreta');
define('XS_MAIL_SMTP_REGION', 'sa-east-1');

// Conta de backup (opcional): usada quando a principal falha.
define('XS_MAIL_BACKUP_ENABLED', true);
define('XS_MAIL_BACKUP_HOST', 'smtp.outro-provedor.com');
define('XS_MAIL_BACKUP_PORT', 587);
define('XS_MAIL_BACKUP_ENCRYPTION', 'tls');
define('XS_MAIL_BACKUP_USER', 'usuario');
define('XS_MAIL_BACKUP_PASS', 'senha');</pre>

        <table class="widefat striped xs-mail-constants">
            <thead><tr><th><?php esc_html_e('Constante', 'xs-mail'); ?></th><th><?php esc_html_e('Opção', 'xs-mail'); ?></th><th><?php esc_html_e('Situação', 'xs-mail'); ?></th></tr></thead>
            <tbody>
                <?php foreach (Settings::CONSTANTS as $key => [$constant]) : ?>
                    <tr>
                        <td><code><?php echo esc_html($constant); ?></code></td>
                        <td><?php echo esc_html($this->label($key)); ?></td>
                        <td>
                            <?php if ($this->settings->isConstant($key)) : ?>
                                <span class="xs-mail-badge is-active"><?php echo Icons::dashicon('lock'); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?><?php esc_html_e('definida', 'xs-mail'); ?></span>
                            <?php else : ?>
                                <span class="xs-mail-muted">—</span>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>

        <h2><?php echo Icons::dashicon('trash'); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?><?php esc_html_e('Esvaziar o log', 'xs-mail'); ?></h2>
        <p>
            <?php
            /* translators: %s: quantidade de registros */
            echo esc_html(sprintf(__('O log tem %s registro(s). Esta ação apaga todos e não pode ser desfeita.', 'xs-mail'), number_format_i18n(array_sum($counts))));
            ?>
        </p>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" onsubmit="return confirm('<?php echo esc_js(__('Apagar todos os registros do log?', 'xs-mail')); ?>');">
            <input type="hidden" name="action" value="<?php echo esc_attr(self::CLEAR_LOG); ?>">
            <?php wp_nonce_field(self::CLEAR_LOG); ?>
            <button type="submit" class="button xs-mail-button-icon"><?php echo Icons::dashicon('trash'); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?><?php esc_html_e('Esvaziar o log', 'xs-mail'); ?></button>
        </form>

        <h2><?php echo Icons::dashicon('editor-code'); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?><?php esc_html_e('Linha de comando (WP-CLI)', 'xs-mail'); ?></h2>
        <pre class="xs-mail-cli">wp xs-mail config
wp xs-mail test voce@exemplo.com.br
wp xs-mail test voce@exemplo.com.br --connection=backup
wp xs-mail dns --selector=mail
wp xs-mail log --status=failed
wp xs-mail import --dry-run
wp xs-mail prune</pre>
        <?php
    }

    /** Importar do WP Mail SMTP: prévia, escolha da conta e desfazer. */
    private function renderImport(): void
    {
        $importer  = new WpMailSmtp($this->settings);
        $undo      = $importer->undoTime();
        $available = $importer->available();
        if (!$available && !$undo) {
            return;
        }
        ?>
        <h2 id="xs-mail-import"><?php echo Icons::dashicon('migrate'); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?><?php esc_html_e('Importar do WP Mail SMTP', 'xs-mail'); ?></h2>
        <?php if ($undo) : ?>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="xs-mail-import-undo" onsubmit="return confirm('<?php echo esc_js(__('Voltar à configuração de antes da importação? O que foi alterado depois dela será perdido.', 'xs-mail')); ?>');">
                <input type="hidden" name="action" value="<?php echo esc_attr(self::IMPORT); ?>">
                <input type="hidden" name="undo" value="1">
                <?php wp_nonce_field(self::IMPORT); ?>
                <?php
                echo esc_html(sprintf(
                    /* translators: 1: data da importação, 2: dias */
                    __('Configuração importada em %1$s. A anterior fica guardada por %2$d dias.', 'xs-mail'),
                    wp_date(get_option('date_format') . ' H:i', $undo),
                    WpMailSmtp::UNDO_DAYS
                ));
                ?>
                <button type="submit" class="button xs-mail-button-icon"><?php echo Icons::dashicon('undo'); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?><?php esc_html_e('Desfazer importação', 'xs-mail'); ?></button>
            </form>
        <?php endif; ?>
        <?php
        if (!$available) {
            return;
        }
        $data = $importer->read();
        ?>
        <p><?php esc_html_e('Copia a conta de envio e o remetente para o XS Mail. O WP Mail SMTP não é alterado, e o log dele não é importado.', 'xs-mail'); ?></p>
        <table class="widefat striped xs-mail-constants">
            <thead><tr>
                <th><?php esc_html_e('Opção', 'xs-mail'); ?></th>
                <th><?php esc_html_e('No WP Mail SMTP', 'xs-mail'); ?></th>
                <th><?php esc_html_e('Conta principal hoje', 'xs-mail'); ?></th>
                <th><?php esc_html_e('Backup hoje', 'xs-mail'); ?></th>
            </tr></thead>
            <tbody>
                <?php foreach ($data['values'] as $key => $value) : ?>
                    <?php
                    $backup = str_starts_with($key, 'smtp_') ? 'backup_' . substr($key, 5) : 'backup_' . $key;
                    $new    = $this->importValue($key, $value);
                    // Campo vazio ou padrão dos dois lados não interessa na prévia.
                    if ($key !== 'smtp_port' && $value === Settings::DEFAULTS[$key] && $this->settings->get($key) === $value) {
                        continue;
                    }
                    ?>
                    <tr>
                        <td><?php echo esc_html($this->label($key)); ?></td>
                        <td><strong><?php echo esc_html($new); ?></strong></td>
                        <td><?php echo esc_html($this->importValue($key, $this->settings->get($key))); ?></td>
                        <td><?php echo esc_html(isset(Settings::DEFAULTS[$backup]) ? $this->importValue($backup, $this->settings->get($backup)) : '—'); ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
        <?php if ($data['notes']) : ?>
            <ul class="ul-disc">
                <?php foreach ($data['notes'] as $note) : ?>
                    <li><?php echo esc_html($note); ?></li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="xs-mail-import-form" onsubmit="return confirm('<?php echo esc_js(__('Importar e substituir a conta escolhida? Dá para desfazer depois.', 'xs-mail')); ?>');">
            <input type="hidden" name="action" value="<?php echo esc_attr(self::IMPORT); ?>">
            <?php wp_nonce_field(self::IMPORT); ?>
            <label for="xs-mail-import-account"><?php esc_html_e('Importar para:', 'xs-mail'); ?></label>
            <select name="account" id="xs-mail-import-account">
                <option value="primary"><?php esc_html_e('Conta principal', 'xs-mail'); ?></option>
                <option value="backup"><?php esc_html_e('Backup', 'xs-mail'); ?></option>
            </select>
            <button type="submit" class="button button-primary xs-mail-button-icon"><?php echo Icons::dashicon('migrate'); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?><?php esc_html_e('Importar', 'xs-mail'); ?></button>
        </form>
        <?php
    }

    /** Valor de uma opção para a prévia: segredo nunca aparece. */
    private function importValue(string $key, mixed $value): string
    {
        if (Settings::isSecret($key)) {
            return (string) $value !== '' ? __('(definida)', 'xs-mail') : '—';
        }
        if (is_bool($value)) {
            return $value ? __('sim', 'xs-mail') : __('não', 'xs-mail');
        }
        if (str_ends_with($key, '_mailer')) {
            return Providers::label((string) $value);
        }

        return (string) $value !== '' ? (string) $value : '—';
    }

    public function import(): void
    {
        check_admin_referer(self::IMPORT);
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Sem permissão.', 'xs-mail'), 403);
        }
        $importer = new WpMailSmtp($this->settings);
        $type     = 'success';
        $tab      = 'ferramentas';
        if (!empty($_POST['undo'])) {
            if ($importer->undo()) {
                $message = __('Importação desfeita: a configuração anterior voltou.', 'xs-mail');
            } else {
                $type    = 'error';
                $message = __('Não há importação para desfazer.', 'xs-mail');
            }
        } elseif (!$importer->available()) {
            $type    = 'error';
            $message = __('Não há configuração do WP Mail SMTP neste site.', 'xs-mail');
        } else {
            $c       = Settings::accountKey(sanitize_key(wp_unslash((string) ($_POST['account'] ?? ''))));
            $result  = $importer->import($c);
            $message = implode(' ', [
                $result['account']
                    ? __('Configuração importada. Confira os campos e use "Testar conexão".', 'xs-mail')
                    : __('Remetente importado.', 'xs-mail'),
                ...$result['notes'],
                ...(WpMailSmtp::active() ? [__('O WP Mail SMTP continua ativo: desative-o para os dois plugins não disputarem o envio.', 'xs-mail')] : []),
            ]);
            $tab = $result['account'] ? $c : ($c === Settings::BACKUP ? 'backup' : 'geral');
        }
        set_transient('xs_mail_notice_' . get_current_user_id(), ['type' => $type, 'message' => $message], MINUTE_IN_SECONDS);

        wp_safe_redirect(self::url($tab));
        exit;
    }

    public function clearLog(): void
    {
        check_admin_referer(self::CLEAR_LOG);
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Sem permissão.', 'xs-mail'), 403);
        }
        $this->log->truncate();
        set_transient('xs_mail_notice_' . get_current_user_id(), ['type' => 'success', 'message' => __('Log esvaziado.', 'xs-mail')], MINUTE_IN_SECONDS);

        wp_safe_redirect(self::url('ferramentas'));
        exit;
    }

    /** @return list<array{0: string, 1: string}> */
    private function summary(): array
    {
        $s = $this->settings;
        $out = [];
        if ($s->smtpEnabled() && $s->usesApi()) {
            $out[] = [__('Transporte', 'xs-mail'), $s->describe()];
        } elseif ($s->smtpEnabled()) {
            $out[] = [__('Transporte', 'xs-mail'), $s->describe()];
            $out[] = [__('Criptografia', 'xs-mail'), $this->encryptionLabel($s->encryption())];
            $out[] = [__('Autenticação', 'xs-mail'), $s->auth()
                /* translators: 1: usuário, 2: situação da senha */
                ? sprintf(__('%1$s (senha %2$s)', 'xs-mail'), $s->user() ?: '—', $s->hasPassword() ? __('salva', 'xs-mail') : __('vazia', 'xs-mail'))
                : __('não', 'xs-mail')];
        } else {
            $out[] = [__('Transporte', 'xs-mail'), (bool) $s->get('smtp_enabled') ? __('Conta ativada, mas incompleta — usando mail() do PHP', 'xs-mail') : __('mail() do PHP (conta principal desativada)', 'xs-mail')];
        }
        $out[] = [__('Backup', 'xs-mail'), $s->backupEnabled()
            ? $s->describe(Settings::BACKUP)
            : __('desativado', 'xs-mail')];
        $from = $s->fromEmail() ?: Settings::wordpressFrom();
        $out[] = [__('Remetente', 'xs-mail'), trim(($s->fromName() ?: 'WordPress') . ' <' . $from . '>') . ($s->forceFrom() ? ' — ' . __('forçado', 'xs-mail') : '')];

        return $out;
    }

    private function encryptionLabel(string $value): string
    {
        return [
            'none' => __('Nenhuma', 'xs-mail'),
            'ssl'  => 'SSL',
            'tls'  => 'TLS (STARTTLS)',
        ][$value] ?? $value;
    }

    private function label(string $key): string
    {
        return [
            'smtp_enabled'    => __('Ativar SMTP', 'xs-mail'),
            'smtp_host'       => __('Servidor (host)', 'xs-mail'),
            'smtp_port'       => __('Porta', 'xs-mail'),
            'smtp_encryption' => __('Criptografia (none, ssl, tls)', 'xs-mail'),
            'smtp_autotls'    => __('TLS automático', 'xs-mail'),
            'smtp_auth'       => __('Autenticação', 'xs-mail'),
            'smtp_user'       => __('Usuário', 'xs-mail'),
            'smtp_pass'       => __('Senha', 'xs-mail'),
            'from_email'      => __('E-mail do remetente', 'xs-mail'),
            'from_name'       => __('Nome do remetente', 'xs-mail'),
            'force_from'      => __('Forçar e-mail do remetente', 'xs-mail'),
            'force_from_name' => __('Forçar nome do remetente', 'xs-mail'),
            'return_path'     => __('Return-Path = remetente', 'xs-mail'),
            'log_enabled'     => __('Registrar e-mails', 'xs-mail'),
            'log_body'        => __('Guardar o conteúdo', 'xs-mail'),
            'log_days'        => __('Retenção do log (dias)', 'xs-mail'),
            'alerts'            => __('Alerta por e-mail', 'xs-mail'),
            'alert_to'          => __('Destinatários dos alertas', 'xs-mail'),
            'alert_webhook'     => __('Webhook dos alertas', 'xs-mail'),
            'alert_interval'    => __('Intervalo entre alertas (minutos)', 'xs-mail'),
            'alert_backup'      => __('Alertar quando o backup assumir', 'xs-mail'),
            'backup_enabled'    => __('Backup: ativar', 'xs-mail'),
            'backup_host'       => __('Backup: servidor (host)', 'xs-mail'),
            'backup_port'       => __('Backup: porta', 'xs-mail'),
            'backup_encryption' => __('Backup: criptografia (none, ssl, tls)', 'xs-mail'),
            'backup_autotls'    => __('Backup: TLS automático', 'xs-mail'),
            'backup_auth'       => __('Backup: autenticação', 'xs-mail'),
            'backup_user'       => __('Backup: usuário', 'xs-mail'),
            'backup_pass'       => __('Backup: senha', 'xs-mail'),
            'backup_from_email' => __('Backup: e-mail do remetente', 'xs-mail'),
            'backup_from_name'  => __('Backup: nome do remetente', 'xs-mail'),
        ][$key] ?? $this->providerLabel($key);
    }

    /** Rótulo das chaves de provedor (smtp_mailer, backup_api_key…). */
    private function providerLabel(string $key): string
    {
        $backup = str_starts_with($key, Settings::BACKUP . '_');
        $suffix = (string) preg_replace('/^(smtp|backup)_/', '', $key);
        $label  = [
            'mailer'        => __('Provedor (smtp, gmail, outlook, zoho, ses, sendgrid, mailgun, brevo, postmark, resend)', 'xs-mail'),
            'mode'          => __('Método do Gmail/Outlook (oauth, smtp) ou tipo de conta Zoho (pro, personal)', 'xs-mail'),
            'region'        => __('Região (SES: us-east-1…; Mailgun: us, eu; Zoho: com, eu…)', 'xs-mail'),
            'api_id'        => __('Access key ID (Amazon SES)', 'xs-mail'),
            'api_key'       => __('Chave/token da API', 'xs-mail'),
            'domain'        => __('Domínio de envio (Mailgun)', 'xs-mail'),
            'client_id'     => __('OAuth: Client ID', 'xs-mail'),
            'client_secret' => __('OAuth: Client secret', 'xs-mail'),
            'tenant'        => __('OAuth: tenant da Microsoft', 'xs-mail'),
        ][$suffix] ?? $key;

        return $backup ? __('Backup:', 'xs-mail') . ' ' . $label : $label;
    }

    private function name(string $key): string
    {
        return Settings::OPTION . '[' . $key . ']';
    }

    /** Aviso "definido no wp-config.php" ao lado de um campo travado. */
    private function lockNote(string $key): void
    {
        if (!$this->settings->isConstant($key)) {
            return;
        }
        printf(
            '<span class="xs-mail-lock">%s%s</span>',
            Icons::dashicon('lock'), // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
            /* translators: %s: nome da constante */
            esc_html(sprintf(__('definido no wp-config.php (%s)', 'xs-mail'), $this->settings->constantName($key)))
        );
    }

    /** @param array<string, string> $attrs */
    private function input(string $key, string $type, array $attrs = []): void
    {
        $locked = $this->settings->isConstant($key);
        $attrs += ['class' => 'regular-text'];
        $html   = '';
        foreach ($attrs as $attr => $value) {
            $html .= sprintf(' %s="%s"', esc_attr($attr), esc_attr($value));
        }
        printf(
            '<input type="%s" id="xs-mail-%s" name="%s" value="%s"%s%s>',
            esc_attr($type),
            esc_attr($key),
            esc_attr($this->name($key)),
            esc_attr((string) $this->settings->get($key)),
            $html, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- montado com esc_attr.
            $locked ? ' disabled' : ''
        );
        $this->lockNote($key);
    }

    private function checkbox(string $key, string $label): void
    {
        printf(
            '<label><input type="checkbox" id="xs-mail-%s" name="%s" value="1"%s%s> %s</label>',
            esc_attr($key),
            esc_attr($this->name($key)),
            checked((bool) $this->settings->get($key), true, false),
            disabled($this->settings->isConstant($key), true, false),
            esc_html($label)
        );
        $this->lockNote($key);
    }

    private function encryptionField(string $c): void
    {
        $current = $this->settings->encryption($c);
        $locked  = $this->settings->isConstant($c . '_encryption');
        echo '<fieldset class="xs-mail-encryption">';
        printf('<legend class="screen-reader-text">%s</legend>', esc_html__('Criptografia', 'xs-mail'));
        foreach (Settings::ENCRYPTIONS as $value) {
            printf(
                '<label><input type="radio" name="%s" value="%s" data-port="%d"%s%s> %s</label>',
                esc_attr($this->name($c . '_encryption')),
                esc_attr($value),
                Settings::defaultPort($value),
                checked($current, $value, false),
                disabled($locked, true, false),
                esc_html($this->encryptionLabel($value))
            );
        }
        echo '</fieldset>';
        $this->lockNote($c . '_encryption');
    }

    /**
     * Campo de segredo (senha, chave de API, client secret): nunca mostra o valor salvo.
     */
    private function secretField(string $c, string $suffix, bool $note = true): void
    {
        $key = $c . '_' . $suffix;
        $id  = 'xs-mail-' . $key;
        if ($this->settings->isConstant($key)) {
            printf('<input type="password" id="%s" class="regular-text" value="" placeholder="••••••••" disabled>', esc_attr($id));
            $this->lockNote($key);
            return;
        }
        $saved = $this->settings->hasSecret($c, $suffix);
        printf(
            '<input type="password" id="%s" name="%s" value="" class="regular-text" autocomplete="new-password" spellcheck="false" placeholder="%s">',
            esc_attr($id),
            esc_attr($this->name($key)),
            esc_attr($saved ? __('•••••••• (salvo — deixe vazio para manter)', 'xs-mail') : '')
        );
        if ($saved) {
            printf(
                '<p><label><input type="checkbox" name="%s" value="1"> %s</label></p>',
                esc_attr($this->name($key . '_clear')),
                esc_html__('Apagar o valor salvo', 'xs-mail')
            );
        }
        if ($note) {
            printf(
                '<p class="description">%s</p>',
                /* translators: %s: nome da constante */
                esc_html(sprintf(__('Guardado criptografado no banco com as chaves do wp-config.php (AUTH_KEY/AUTH_SALT). Se as chaves forem trocadas, digite de novo. Para não guardar no banco, use a constante %s.', 'xs-mail'), $this->settings->constantName($key)))
            );
        }
    }

    /**
     * <select> com nome próprio (ex.: região de um provedor) e valor salvo em outra chave.
     *
     * @param array<string, string> $options
     */
    private function select(string $name, string $key, array $options, string $current, string $id): void
    {
        printf('<select id="%s" name="%s"%s>', esc_attr($id), esc_attr($name), disabled($this->settings->isConstant($key), true, false));
        foreach ($options as $value => $label) {
            printf('<option value="%s"%s>%s</option>', esc_attr((string) $value), selected($current, (string) $value, false), esc_html($label));
        }
        echo '</select>';
        $this->lockNote($key);
    }
}
