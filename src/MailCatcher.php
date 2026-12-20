<?php

declare(strict_types=1);

namespace XS\Mail;

use PHPMailer\PHPMailer\Exception as MailerException;

/**
 * PHPMailer do wp_mail() com novas tentativas de conexão e conta de backup: se o envio
 * pela principal falhar mesmo assim, tenta de novo pela conta de backup antes de devolver o erro ao WordPress.
 *
 * Depois da tentativa, a configuração anterior é restaurada, para o próximo
 * wp_mail() começar de novo pela principal.
 */
final class MailCatcher extends \WP_PHPMailer
{
    private ?Mailer $mailer = null;
    private ?Settings $settings = null;

    /** Forçar uma conta no próximo envio (e-mail de teste): '' | primary | backup. */
    private string $force = '';

    /** Conta usada no último envio e erro da principal quando caiu para o backup. */
    public string $lastConnection = 'primary';
    public string $primaryError = '';
    /** Remetente usado pelo backup ("Nome <email>"), já que o From é restaurado depois. */
    public string $backupFrom = '';

    public function setBackup(Mailer $mailer, Settings $settings): void
    {
        $this->mailer   = $mailer;
        $this->settings = $settings;
    }

    public function forceConnection(string $connection): void
    {
        $this->force = $connection;
    }

    /** Conta cuja API envia esta mensagem (definida por Mailer::apply). */
    private string $apiConnection = '';

    /** ID da mensagem devolvido pela API no último envio. */
    public string $apiMessageId = '';

    public function useApi(string $connection): void
    {
        $this->apiConnection = $connection;
    }

    /**
     * Envio pela API do provedor. O PHPMailer chama "{Mailer}Send" com o MIME já montado.
     *
     * @throws MailerException
     */
    protected function xsmailSend(string $header, string $body): bool
    {
        if (!$this->mailer || $this->apiConnection === '') {
            throw new MailerException(__('Envio por API sem conta configurada.', 'xs-mail'));
        }
        try {
            $api = $this->mailer->api($this->apiConnection);
            if ($this->SMTPDebug > 0) {
                $api->setDebug(fn (string $line) => $this->debugLine($line));
            }
            $this->debugLine('[xs-mail] ' . sprintf(
                /* translators: %s: provedor */
                __('Enviando pela API: %s', 'xs-mail'),
                $this->settings ? $this->settings->describe($this->apiConnection) : ''
            ));
            $this->apiMessageId = $api->send(Transport\Message::fromMailer($this, $header, $body));
            if ($this->apiMessageId !== '') {
                $this->debugLine('[xs-mail] ID da mensagem: ' . $this->apiMessageId);
            }
        } catch (Transport\TransportException $e) {
            throw new MailerException($e->getMessage());
        }

        return true;
    }

    /**
     * Conecta, negocia o TLS e autentica, com novas tentativas se a conexão cair. Nada da
     * mensagem foi transmitido ainda, então repetir não duplica o e-mail.
     *
     * @param array<mixed>|null $options
     * @throws MailerException
     */
    public function smtpConnect($options = null)
    {
        $start = microtime(true);
        for ($attempt = 1; ; $attempt++) {
            $error = null;
            try {
                if (parent::smtpConnect($options)) {
                    return true;
                }
            } catch (MailerException $e) {
                $error = $e;
                if ($e->getMessage() === $this->lang('authenticate')) {
                    throw $e; // senha recusada: repetir não resolve
                }
            }
            if (!Retry::wait($attempt, $start)) {
                if ($error) {
                    throw $error;
                }
                return false;
            }
            $this->debugLine('[xs-mail] ' . Retry::message($attempt));
        }
    }

    /**
     * @throws MailerException
     */
    public function send()
    {
        $this->lastConnection = 'primary';
        $this->primaryError   = '';
        $this->backupFrom     = '';
        $this->apiMessageId   = '';
        $force                = $this->force;
        $this->force          = '';

        $backup = $this->settings && $this->mailer && $this->settings->backupEnabled();
        if (!$backup) {
            return parent::send();
        }
        if ($force === 'backup') {
            return $this->sendWithBackup();
        }

        try {
            if (parent::send()) {
                return true;
            }
            $error = $this->ErrorInfo;
        } catch (MailerException $e) {
            $error = $e->getMessage();
        }
        if ($force === 'primary') {
            throw new MailerException($error);
        }

        $this->primaryError = $error;
        $this->debugLine(sprintf('[xs-mail] %s', __('A conta principal falhou. Tentando pela conta de backup…', 'xs-mail')));
        try {
            return $this->sendWithBackup();
        } catch (MailerException $e) {
            /* translators: 1: erro da principal, 2: erro do backup */
            throw new MailerException(sprintf(__('Principal: %1$s | Backup: %2$s', 'xs-mail'), $error, $e->getMessage()));
        }
    }

    /**
     * @throws MailerException
     */
    private function sendWithBackup(): bool
    {
        $saved = [];
        $savedApi = $this->apiConnection;
        foreach (['Mailer', 'Host', 'Port', 'SMTPSecure', 'SMTPAutoTLS', 'SMTPAuth', 'Username', 'Password', 'Timeout', 'From', 'FromName', 'Sender'] as $prop) {
            $saved[$prop] = $this->$prop;
        }

        try {
            $this->smtpClose();
            $this->mailer->apply($this, Settings::BACKUP);

            $from = $this->settings->backupFromEmail();
            if ($from !== '') {
                $this->setFrom($from, $this->settings->backupFromName() ?: $this->FromName, false);
                if ($saved['Sender'] !== '') {
                    $this->Sender = $from;
                }
            }
            $this->lastConnection = 'backup';
            do_action('xs_mail_backup_phpmailer', $this, $this->settings);

            $ok = parent::send();
            if (!$ok) {
                throw new MailerException($this->ErrorInfo);
            }

            return true;
        } finally {
            $this->backupFrom = trim($this->FromName . ' <' . $this->From . '>');
            $this->smtpClose();
            foreach ($saved as $prop => $value) {
                $this->$prop = $value;
            }
            $this->apiConnection = $savedApi;
        }
    }

    private function debugLine(string $line): void
    {
        if ($this->SMTPDebug > 0 && is_callable($this->Debugoutput)) {
            ($this->Debugoutput)($line, 0);
        }
    }
}
