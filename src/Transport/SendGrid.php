<?php

declare(strict_types=1);

namespace XS\Mail\Transport;

/**
 * SendGrid: POST /v3/mail/send em JSON.
 */
final class SendGrid extends Api
{
    private const BASE = 'https://api.sendgrid.com';

    public function send(Message $m): string
    {
        $personalization = array_filter([
            'to'  => self::people($m->to),
            'cc'  => self::people($m->cc),
            'bcc' => self::people($m->bcc),
        ]);
        $content = [];
        if ($m->text !== '') {
            $content[] = ['type' => 'text/plain', 'value' => $m->text];
        }
        if ($m->html !== '') {
            $content[] = ['type' => 'text/html', 'value' => $m->html];
        }
        $payload = [
            'personalizations' => [$personalization],
            'from'             => self::person([$m->fromEmail, $m->fromName]),
            'subject'          => $m->subject,
            'content'          => $content ?: [['type' => 'text/plain', 'value' => ' ']],
        ];
        if (count($m->replyTo) === 1) {
            $payload['reply_to'] = self::person($m->replyTo[0]);
        } elseif ($m->replyTo) {
            $payload['reply_to_list'] = self::people($m->replyTo);
        }
        $headers = self::headerMap($m, ['x-sg-id', 'x-sg-eid', 'received', 'dkim-signature', 'content-transfer-encoding', 'return-path']);
        if ($headers) {
            $payload['headers'] = $headers;
        }
        foreach ($m->attachments as $a) {
            $payload['attachments'][] = array_filter([
                'content'     => base64_encode($a['content']),
                'type'        => $a['type'],
                'filename'    => $a['name'],
                'disposition' => $a['inline'] ? 'inline' : 'attachment',
                'content_id'  => $a['inline'] ? $a['cid'] : '',
            ]);
        }

        $res = $this->request('POST', self::BASE . '/v3/mail/send', ['Authorization' => 'Bearer ' . $this->key()], $payload);
        if ($res['status'] !== 202 && $res['status'] !== 200) {
            $this->fail($res);
        }

        return (string) ($res['headers']['x-message-id'] ?? '');
    }

    public function verify(): string
    {
        $res = $this->request('GET', self::BASE . '/v3/scopes', ['Authorization' => 'Bearer ' . $this->key()]);
        if ($res['status'] !== 200) {
            $this->fail($res);
        }
        $scopes = (array) ($res['json']['scopes'] ?? []);
        if (!in_array('mail.send', $scopes, true)) {
            throw new TransportException(__('A chave é válida, mas não tem a permissão "Mail Send". Crie uma chave com acesso a Mail Send.', 'xs-mail'));
        }

        return __('Chave do SendGrid válida, com permissão de envio (Mail Send).', 'xs-mail');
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
