<?php

declare(strict_types=1);

namespace XS\Mail;

use PHPMailer\PHPMailer\PHPMailer;

/**
 * Configura o PHPMailer do wp_mail(): SMTP, remetente e Return-Path.
 *
 * Nada de wp_mail() substituído: o WordPress continua montando a mensagem e o plugin
 * só ajusta o transporte (phpmailer_init) e o remetente (wp_mail_from/_name).
 */
final class Mailer
{
    /** Nome do "Mailer" do PHPMailer que envia pela API (o PHPMailer chama xsmailSend()). */
    public const API_MAILER = 'xsmail';

    public function __construct(
        private readonly Settings $settings,
        private readonly OAuth $oauth,
    ) {
    }

    public function register(): void
    {
        add_filter('wp_mail_from', [$this, 'from'], 999);
        add_filter('wp_mail_from_name', [$this, 'fromName'], 999);
        add_action('phpmailer_init', [$this, 'configure'], 999);
    }

    /**
     * Sem "Forçar", só troca o remetente padrão do WordPress (wordpress@dominio):
     * quem definiu outro From (formulário de contato, outro plugin) é respeitado.
     */
    public function from(mixed $email): string
    {
        $email = (string) $email;
        $ours  = $this->settings->fromEmail();
        if ($ours === '') {
            return $email;
        }
        if ($this->settings->forceFrom() || $email === '' || strcasecmp($email, Settings::wordpressFrom()) === 0) {
            return $ours;
        }

        return $email;
    }

    public function fromName(mixed $name): string
    {
        $name = (string) $name;
        $ours = $this->settings->fromName();
        if ($ours === '') {
            return $name;
        }
        if ($this->settings->forceFromName() || $name === '' || $name === 'WordPress') {
            return $ours;
        }

        return $name;
    }

    public function configure(PHPMailer $phpmailer): void
    {
        if ($this->settings->returnPath()) {
            // Envelope sender: devoluções (bounces) voltam para o remetente, não para o usuário do servidor.
            $phpmailer->Sender = $phpmailer->From;
        }

        if (!$this->settings->smtpEnabled()) {
            return;
        }

        $this->apply($phpmailer, Settings::PRIMARY);

        /**
         * Ajustes finos no PHPMailer depois da configuração do plugin
         * (ex.: SMTPOptions para certificado autoassinado em ambiente de teste).
         */
        do_action('xs_mail_phpmailer', $phpmailer, $this->settings);
    }

    /** Aponta o PHPMailer para uma das contas (principal ou backup): SMTP ou API do provedor. */
    public function apply(PHPMailer $phpmailer, string $connection): void
    {
        if ($this->settings->usesApi($connection)) {
            if ($phpmailer instanceof MailCatcher) {
                $phpmailer->Mailer = self::API_MAILER;
                $phpmailer->useApi($connection);
            } else {
                // Outro plugin trocou o PHPMailer global: sem o MailCatcher não há como chamar a API.
                // Melhor falhar (e aparecer no log) do que cair na função mail() do PHP sem avisar.
                $phpmailer->isSMTP();
                $phpmailer->Host = 'xs-mail-api-indisponivel.invalid';
            }
            return;
        }
        $this->applySmtp($phpmailer, $connection);
    }

    /**
     * Transporte de API pronto para enviar por uma conta (com o token OAuth renovado, se for o caso).
     *
     * @throws Transport\TransportException
     */
    public function api(string $connection): Transport\Api
    {
        $config = $this->settings->apiConfig($connection);
        if (in_array($config['mailer'], Providers::OAUTH, true)) {
            $config['token']   = $this->oauth->accessToken($connection);
            $config['account'] = OAuth::email($connection);
        }

        return Transport\Factory::make($config);
    }

    /** Aponta o PHPMailer para o servidor SMTP de uma conta. */
    public function applySmtp(PHPMailer $phpmailer, string $connection): void
    {
        $s = $this->settings;
        $phpmailer->isSMTP();
        $phpmailer->Host = $s->host($connection);
        $phpmailer->Port = $s->port($connection);

        $encryption = $s->encryption($connection);
        $phpmailer->SMTPSecure  = $encryption === 'none' ? '' : $encryption;
        // Sem criptografia escolhida, o PHPMailer ainda tenta STARTTLS se o servidor oferecer.
        $phpmailer->SMTPAutoTLS = $encryption === 'none' ? $s->autoTls($connection) : true;

        $phpmailer->SMTPAuth = $s->auth($connection);
        $phpmailer->Username = $phpmailer->SMTPAuth ? $s->user($connection) : '';
        $phpmailer->Password = $phpmailer->SMTPAuth ? $s->password($connection) : '';

        $phpmailer->Timeout = (int) apply_filters('xs_mail_smtp_timeout', 20);
    }

    /**
     * Troca o PHPMailer global do wp_mail() pelo MailCatcher, que tenta a conta de backup
     * quando o envio pela principal falha. O wp_mail() aceita qualquer subclasse de PHPMailer.
     */
    public function installCatcher(): void
    {
        global $phpmailer;
        if ($phpmailer instanceof MailCatcher || !is_file(ABSPATH . WPINC . '/class-wp-phpmailer.php')) {
            return;
        }
        require_once ABSPATH . WPINC . '/PHPMailer/PHPMailer.php';
        require_once ABSPATH . WPINC . '/PHPMailer/SMTP.php';
        require_once ABSPATH . WPINC . '/PHPMailer/Exception.php';
        require_once ABSPATH . WPINC . '/class-wp-phpmailer.php';

        $phpmailer = new MailCatcher(true);
        $phpmailer::$validator = static fn ($email): bool => (bool) is_email($email);
        $phpmailer->setBackup($this, $this->settings);
    }
}
