<?php

declare(strict_types=1);

namespace XS\Mail\Transport;

/**
 * Gmail / Google Workspace pela API do Gmail (users.messages.send), com token OAuth.
 * O Gmail lê os destinatários do próprio MIME, por isso o Bcc vai no cabeçalho.
 */
final class Gmail extends Api
{
    public function send(Message $m): string
    {
        $raw = rtrim(strtr(base64_encode($m->rawWithBcc()), '+/', '-_'), '=');
        $res = $this->request('POST', 'https://gmail.googleapis.com/gmail/v1/users/me/messages/send', [
            'Authorization' => 'Bearer ' . $this->token(),
        ], ['raw' => $raw]);
        if ($res['status'] !== 200) {
            $this->fail($res);
        }

        return (string) ($res['json']['id'] ?? '');
    }

    public function verify(): string
    {
        $this->token();

        /* translators: %s: conta Google */
        return sprintf(__('Conectado ao Google como %s. O token de acesso foi renovado com sucesso.', 'xs-mail'), (string) ($this->config['account'] ?? '?'));
    }

    private function token(): string
    {
        $token = (string) ($this->config['token'] ?? '');
        if ($token === '') {
            throw new TransportException(__('A conta Google não está conectada. Clique em "Conectar com o Google" na configuração.', 'xs-mail'));
        }

        return $token;
    }
}
