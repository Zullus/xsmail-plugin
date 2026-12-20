<?php

declare(strict_types=1);

namespace XS\Mail\Transport;

/**
 * Postmark: POST /email em JSON, com o Server API token.
 */
final class Postmark extends Api
{
    private const BASE = 'https://api.postmarkapp.com';

    public function send(Message $m): string
    {
        $payload = array_filter([
            'From'          => Message::format($m->fromEmail, $m->fromName),
            'To'            => implode(', ', Message::formatList($m->to)),
            'Cc'            => implode(', ', Message::formatList($m->cc)),
            'Bcc'           => implode(', ', Message::formatList($m->bcc)),
            'ReplyTo'       => implode(', ', Message::formatList($m->replyTo)),
            'Subject'       => $m->subject,
            'HtmlBody'      => $m->html,
            'TextBody'      => $m->text,
            'MessageStream' => (string) apply_filters('xs_mail_postmark_stream', 'outbound'),
        ]);
        foreach (self::headerMap($m) as $name => $value) {
            $payload['Headers'][] = ['Name' => $name, 'Value' => $value];
        }
        foreach ($m->attachments as $a) {
            $payload['Attachments'][] = array_filter([
                'Name'        => $a['name'],
                'Content'     => base64_encode($a['content']),
                'ContentType' => $a['type'],
                'ContentID'   => $a['inline'] && $a['cid'] !== '' ? 'cid:' . $a['cid'] : '',
            ]);
        }

        $res = $this->request('POST', self::BASE . '/email', ['X-Postmark-Server-Token' => $this->key()], $payload);
        if ($res['status'] !== 200 || (int) ($res['json']['ErrorCode'] ?? 0) !== 0) {
            $this->fail($res);
        }

        return (string) ($res['json']['MessageID'] ?? '');
    }

    public function verify(): string
    {
        $res = $this->request('GET', self::BASE . '/server', ['X-Postmark-Server-Token' => $this->key()]);
        if ($res['status'] !== 200) {
            $this->fail($res);
        }

        /* translators: %s: nome do servidor no Postmark */
        return sprintf(__('Token do Postmark válido — servidor "%s".', 'xs-mail'), (string) ($res['json']['Name'] ?? ''));
    }
}
