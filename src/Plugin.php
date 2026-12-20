<?php

declare(strict_types=1);

namespace XS\Mail;

/**
 * Monta as dependências e registra os hooks do plugin.
 */
final class Plugin
{
    /** Evento diário de manutenção (limpeza do log). */
    public const DAILY = 'xs_mail_daily';

    private static ?self $instance = null;

    public readonly Settings $settings;
    public readonly OAuth $oauth;
    public readonly Mailer $mailer;
    public readonly Log $log;
    public readonly Logger $logger;
    public readonly Tester $tester;
    public readonly Alerts $alerts;

    public static function instance(): self
    {
        return self::$instance ??= new self();
    }

    private function __construct()
    {
        $this->settings = new Settings();
        $this->oauth    = new OAuth($this->settings);
        $this->mailer   = new Mailer($this->settings, $this->oauth);
        $this->log      = new Log();
        $this->logger   = new Logger($this->settings, $this->log);
        $this->tester   = new Tester($this->settings, $this->mailer);
        $this->alerts   = new Alerts($this->settings, $this->logger);
    }

    public function boot(): void
    {
        $this->mailer->register();
        $this->mailer->installCatcher();
        $this->logger->register();
        $this->alerts->register();

        add_action('init', [$this, 'init']);
        add_action(self::DAILY, [$this, 'daily']);
        add_action('update_option_' . Settings::OPTION, [$this->settings, 'flush']);
        add_action('add_option_' . Settings::OPTION, [$this->settings, 'flush']);

        $rest = new Rest\Controller($this->tester, $this->settings, $this->alerts);
        add_action('rest_api_init', [$rest, 'register']);

        if (is_admin()) {
            $this->oauth->register();
            $logPage = new Admin\LogPage($this->settings, $this->log, $this->logger);
            $logPage->register();
            (new Admin\SettingsPage($this->settings, $this->log))->register();
        }

        if (defined('WP_CLI') && WP_CLI) {
            \WP_CLI::add_command('xs-mail', new Cli\Command($this->settings, $this->log, $this->tester));
        }
    }

    public function init(): void
    {
        load_plugin_textdomain('xs-mail', false, dirname(plugin_basename(FILE)) . '/languages');

        // Atualização do plugin sem passar pela ativação: cria/atualiza a tabela do log.
        Log::install();
        if (!wp_next_scheduled(self::DAILY)) {
            wp_schedule_event(time() + HOUR_IN_SECONDS, 'daily', self::DAILY);
        }
    }

    /** Apaga do log o que passou do prazo de retenção. */
    public function daily(): void
    {
        $this->log->prune((int) apply_filters('xs_mail_log_days', $this->settings->logDays()));
    }

    public static function activate(): void
    {
        Log::install();
    }

    public static function deactivate(): void
    {
        wp_clear_scheduled_hook(self::DAILY);
        wp_clear_scheduled_hook(Alerts::FLUSH);
    }
}
