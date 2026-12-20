<?php

declare(strict_types=1);

namespace XS\Mail\Transport;

/**
 * Brevo (antigo Sendinblue): POST /v3/smtp/email em JSON.
 */
final class Brevo extends Api
{
    private const BASE = 'https://api.brevo.com/v3';

    public function send(Message $m): string
    {
        $payload = array_filter([
            'sender'      => self::person([$m->fromEmail, $m->fromName]),
            'to'          => self::people($m->to),
            'cc'          => self::people($m->cc),
            'bcc'         => self::people($m->bcc),
            'replyTo'     => $m->replyTo ? self::person($m->replyTo[0]) : [],
            'subject'     => $m->subject,
            'htmlContent' => $m->html,
            'textContent' => $m->text,
            'headers'     => self::headerMap($m),
        ]);
        foreach ($m->attachments as $a) {
            $payload['attachment'][] = ['name' => $a['name'], 'content' => base64_encode($a['content'])];
        }

        $res = $this->request('POST', self::BASE . '/smtp/email', ['api-key' => $this->key()], $payload);
        if ($res['status'] !== 201 && $res['status'] !== 200) {
            $this->fail($res);
        }

        return trim((string) ($res['json']['messageId'] ?? ''), '<>');
    }

    public function verify(): string
    {
        $res = $this->request('GET', self::BASE . '/account', ['api-key' => $this->key()]);
        if ($res['status'] !== 200) {
            $this->fail($res);
        }
        $j = (array) $res['json'];

        /* translators: %s: conta */
        return sprintf(__('Chave do Brevo válida — conta %s.', 'xs-mail'), trim(($j['companyName'] ?? '') . ' <' . ($j['email'] ?? '') . '>'));
    }

    /** @param array{0: string, 1: string} $p */
    private static function person(array $p): array
    {
        return array_filter(['email' => $p[0], 'name' => $p[1]]);
    }

    /** @param list<array{0: string, 1: string}> $list */
    private static function people(array $list): array
    {
        return array_map([self::class, 'person'], $list);
    }
}
