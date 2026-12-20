<?php

declare(strict_types=1);

namespace XS\Mail\Transport;

/**
 * Mailgun: envia o MIME pronto em /v3/{domínio}/messages.mime (região EUA ou Europa).
 */
final class Mailgun extends Api
{
    public function send(Message $message): string
    {
        $boundary = 'xsmail' . wp_generate_password(24, false);
        $body     = '';
        foreach ($message->recipients() as $to) {
            $body .= "--{$boundary}\r\nContent-Disposition: form-data; name=\"to\"\r\n\r\n{$to}\r\n";
        }
        $body .= "--{$boundary}\r\nContent-Disposition: form-data; name=\"message\"; filename=\"message.mime\"\r\n"
            . "Content-Type: message/rfc822\r\n\r\n" . $message->raw . "\r\n--{$boundary}--\r\n";

        $res = $this->request('POST', $this->base() . '/v3/' . rawurlencode($this->domain()) . '/messages.mime', [
            'Authorization' => 'Basic ' . base64_encode('api:' . $this->key()),
            'Content-Type'  => 'multipart/form-data; boundary=' . $boundary,
        ], $body);
        if ($res['status'] !== 200) {
            $this->fail($res);
        }

        return trim((string) ($res['json']['id'] ?? ''), '<>');
    }

    public function verify(): string
    {
        $res = $this->request('GET', $this->base() . '/v3/domains/' . rawurlencode($this->domain()), [
            'Authorization' => 'Basic ' . base64_encode('api:' . $this->key()),
        ]);
        if ($res['status'] === 401 || $res['status'] === 403) {
            throw new TransportException(__('Chave recusada. Use a "Private API key" da conta (as chaves de envio por domínio não permitem esta verificação; com elas, teste pela aba Teste).', 'xs-mail'));
        }
        if ($res['status'] !== 200) {
            $this->fail($res);
        }
        $state = (string) ($res['json']['domain']['state'] ?? '');

        /* translators: 1: domínio, 2: situação */
        return sprintf(__('Domínio %1$s no Mailgun: %2$s.', 'xs-mail'), $this->domain(), $state === 'active' ? __('ativo', 'xs-mail') : ($state ?: '?'));
    }

    private function base(): string
    {
        return ($this->config['region'] ?? '') === 'eu' ? 'https://api.eu.mailgun.net' : 'https://api.mailgun.net';
    }

    private function domain(): string
    {
        $domain = (string) ($this->config['domain'] ?? '');
        if ($domain === '') {
            throw new TransportException(__('Informe o domínio de envio do Mailgun.', 'xs-mail'));
        }

        return $domain;
    }
}
