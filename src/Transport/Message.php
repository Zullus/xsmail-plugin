<?php

declare(strict_types=1);

namespace XS\Mail\Transport;

use PHPMailer\PHPMailer\PHPMailer;

/**
 * A mensagem já montada pelo PHPMailer, nos dois formatos que as APIs aceitam:
 * MIME pronto (SES, Mailgun, Gmail) ou campos separados (SendGrid, Brevo, Postmark, Resend, Graph).
 */
final class Message
{
    public string $fromEmail = '';
    public string $fromName = '';
    public string $subject = '';
    public string $html = '';
    public string $text = '';
    /** @var list<array{0: string, 1: string}> [e-mail, nome] */
    public array $to = [];
    /** @var list<array{0: string, 1: string}> */
    public array $cc = [];
    /** @var list<array{0: string, 1: string}> */
    public array $bcc = [];
    /** @var list<array{0: string, 1: string}> */
    public array $replyTo = [];
    /** @var list<array{0: string, 1: string}> [nome, valor] */
    public array $headers = [];
    /** @var list<array{name: string, content: string, type: string, inline: bool, cid: string}> */
    public array $attachments = [];
    /** MIME completo, sem o cabeçalho Bcc. */
    public string $raw = '';
    /** Linha "Bcc:" pronta, para as APIs que leem os destinatários do próprio MIME (Gmail). */
    public string $bccHeader = '';

    public static function fromMailer(PHPMailer $m, string $header, string $body): self
    {
        $msg            = new self();
        $msg->fromEmail = $m->From;
        $msg->fromName  = $m->FromName;
        $msg->subject   = $m->Subject;
        if (stripos($m->ContentType, 'html') !== false) {
            $msg->html = $m->Body;
            $msg->text = $m->AltBody;
        } else {
            $msg->text = $m->Body;
        }
        $msg->to      = self::pairs($m->getToAddresses());
        $msg->cc      = self::pairs($m->getCcAddresses());
        $msg->bcc     = self::pairs($m->getBccAddresses());
        $msg->replyTo = self::pairs(array_values($m->getReplyToAddresses()));
        foreach ($m->getCustomHeaders() as $h) {
            $msg->headers[] = [(string) $h[0], (string) $h[1]];
        }
        foreach ($m->getAttachments() as $a) {
            $content = $a[5] ? (string) $a[0] : (string) @file_get_contents((string) $a[0]); // phpcs:ignore
            $msg->attachments[] = [
                'name'    => (string) ($a[2] ?: $a[1]),
                'content' => $content,
                'type'    => (string) ($a[4] ?: 'application/octet-stream'),
                'inline'  => ($a[6] ?? '') === 'inline',
                'cid'     => (string) ($a[7] ?? ''),
            ];
        }
        $le       = PHPMailer::getLE();
        $msg->raw = rtrim($header) . $le . $le . $body;
        if ($msg->bcc) {
            $msg->bccHeader = rtrim($m->addrAppend('Bcc', $m->getBccAddresses()));
        }

        return $msg;
    }

    /** MIME com o cabeçalho Bcc (o provedor tira antes de entregar). */
    public function rawWithBcc(): string
    {
        return $this->bccHeader !== '' ? $this->bccHeader . PHPMailer::getLE() . $this->raw : $this->raw;
    }

    /** @return list<string> Todos os destinatários (para, cópia e cópia oculta). */
    public function recipients(): array
    {
        return array_values(array_unique(array_merge(self::emails($this->to), self::emails($this->cc), self::emails($this->bcc))));
    }

    /**
     * @param list<array{0: string, 1: string}> $list
     * @return list<string>
     */
    public static function emails(array $list): array
    {
        return array_map(static fn (array $p): string => $p[0], $list);
    }

    /** "Nome <email>" (nome entre aspas quando tem caracteres especiais). */
    public static function format(string $email, string $name = ''): string
    {
        $name = trim(str_replace(["\r", "\n"], '', $name));
        if ($name === '') {
            return $email;
        }
        if (preg_match('/[()<>\[\]:;@\\\\,."]/', $name)) {
            $name = '"' . addcslashes($name, '"\\') . '"';
        }

        return $name . ' <' . $email . '>';
    }

    /**
     * @param list<array{0: string, 1: string}> $list
     * @return list<string>
     */
    public static function formatList(array $list): array
    {
        return array_map(static fn (array $p): string => self::format($p[0], $p[1]), $list);
    }

    /**
     * @param array<int, array<int, string>> $list
     * @return list<array{0: string, 1: string}>
     */
    private static function pairs(array $list): array
    {
        $out = [];
        foreach ($list as $p) {
            $out[] = [(string) ($p[0] ?? ''), (string) ($p[1] ?? '')];
        }

        return $out;
    }
}
