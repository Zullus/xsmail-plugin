<?php

declare(strict_types=1);

namespace XS\Mail\Transport;

/**
 * Outlook / Microsoft 365 pelo Microsoft Graph (POST /me/sendMail), com token OAuth.
 */
final class Microsoft extends Api
{
    private const BASE = 'https://graph.microsoft.com/v1.0';

    public function send(Message $m): string
    {
        $message = [
            'subject'       => $m->subject,
            'body'          => $m->html !== ''
                ? ['contentType' => 'HTML', 'content' => $m->html]
                : ['contentType' => 'Text', 'content' => $m->text],
            'toRecipients'  => self::people($m->to),
            'ccRecipients'  => self::people($m->cc),
            'bccRecipients' => self::people($m->bcc),
            'replyTo'       => self::people($m->replyTo),
        ];
        // O Graph só aceita cabeçalhos personalizados que começam com "X-".
        foreach (self::headerMap($m) as $name => $value) {
            if (stripos($name, 'x-') === 0) {
                $message['internetMessageHeaders'][] = ['name' => $name, 'value' => $value];
            }
        }
        foreach ($m->attachments as $a) {
            $message['attachments'][] = array_filter([
                '@odata.type'  => '#microsoft.graph.fileAttachment',
                'name'         => $a['name'],
                'contentType'  => $a['type'],
                'contentBytes' => base64_encode($a['content']),
                'contentId'    => $a['inline'] ? $a['cid'] : '',
                'isInline'     => $a['inline'],
            ], static fn ($v) => $v !== '' && $v !== null);
        }
        $message = array_filter($message, static fn ($v) => $v !== []);

        $res = $this->request('POST', self::BASE . '/me/sendMail', ['Authorization' => 'Bearer ' . $this->token()], [
            'message'         => $message,
            'saveToSentItems' => (bool) apply_filters('xs_mail_graph_save_sent', true),
        ]);
        if ($res['status'] !== 202) {
            $this->fail($res);
        }

        return (string) ($res['headers']['request-id'] ?? '');
    }

    public function verify(): string
    {
        $res = $this->request('GET', self::BASE . '/me?$select=mail,userPrincipalName,displayName', ['Authorization' => 'Bearer ' . $this->token()]);
        if ($res['status'] !== 200) {
            $this->fail($res);
        }
        $j = (array) $res['json'];

        /* translators: %s: conta Microsoft */
        return sprintf(__('Conectado à Microsoft como %s.', 'xs-mail'), trim(($j['displayName'] ?? '') . ' <' . ($j['mail'] ?? $j['userPrincipalName'] ?? '') . '>'));
    }

    private function token(): string
    {
        $token = (string) ($this->config['token'] ?? '');
        if ($token === '') {
            throw new TransportException(__('A conta Microsoft não está conectada. Clique em "Conectar com a Microsoft" na configuração.', 'xs-mail'));
        }

        return $token;
    }

    /** @param list<array{0: string, 1: string}> $list */
    private static function people(array $list): array
    {
        return array_map(static fn (array $p): array => ['emailAddress' => array_filter(['address' => $p[0], 'name' => $p[1]])], $list);
    }
}
