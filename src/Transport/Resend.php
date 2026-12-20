<?php

declare(strict_types=1);

namespace XS\Mail\Transport;

/**
 * Resend: POST /emails em JSON.
 */
final class Resend extends Api
{
    private const BASE = 'https://api.resend.com';

    public function send(Message $m): string
    {
        $payload = array_filter([
            'from'     => Message::format($m->fromEmail, $m->fromName),
            'to'       => Message::formatList($m->to),
            'cc'       => Message::formatList($m->cc),
            'bcc'      => Message::formatList($m->bcc),
            'reply_to' => Message::formatList($m->replyTo),
            'subject'  => $m->subject,
            'html'     => $m->html,
            'text'     => $m->text,
            'headers'  => self::headerMap($m),
        ]);
        foreach ($m->attachments as $a) {
            $payload['attachments'][] = ['filename' => $a['name'], 'content' => base64_encode($a['content'])];
        }

        $res = $this->request('POST', self::BASE . '/emails', ['Authorization' => 'Bearer ' . $this->key()], $payload);
        if ($res['status'] !== 200) {
            $this->fail($res);
        }

        return (string) ($res['json']['id'] ?? '');
    }

    public function verify(): string
    {
        $res = $this->request('GET', self::BASE . '/domains', ['Authorization' => 'Bearer ' . $this->key()]);
        if ($res['status'] === 401 && str_contains($res['body'], 'restricted')) {
            return __('Chave do Resend válida, restrita a envio (não lista domínios). Use a aba Teste para enviar.', 'xs-mail');
        }
        if ($res['status'] !== 200) {
            $this->fail($res);
        }
        $domains = [];
        foreach ((array) ($res['json']['data'] ?? []) as $d) {
            $domains[] = ($d['name'] ?? '?') . ' (' . ($d['status'] ?? '?') . ')';
        }

        /* translators: %s: lista de domínios */
        return sprintf(__('Chave do Resend válida. Domínios: %s.', 'xs-mail'), $domains ? implode(', ', $domains) : __('nenhum cadastrado', 'xs-mail'));
    }
}
