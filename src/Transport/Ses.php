<?php

declare(strict_types=1);

namespace XS\Mail\Transport;

/**
 * Amazon SES pela API v2 (SendEmail com o MIME pronto), assinada com AWS Signature V4.
 */
final class Ses extends Api
{
    public function send(Message $message): string
    {
        $destination = array_filter([
            'ToAddresses'  => Message::emails($message->to),
            'CcAddresses'  => Message::emails($message->cc),
            'BccAddresses' => Message::emails($message->bcc),
        ]);
        $res = $this->aws('POST', '/v2/email/outbound-emails', [
            'Content'     => ['Raw' => ['Data' => base64_encode($message->raw)]],
            'Destination' => $destination ?: new \stdClass(),
        ]);
        if ($res['status'] !== 200) {
            $this->fail($res);
        }

        return (string) ($res['json']['MessageId'] ?? '');
    }

    public function verify(): string
    {
        $res = $this->aws('GET', '/v2/email/account');
        if ($res['status'] !== 200) {
            $this->fail($res);
        }
        $j     = (array) $res['json'];
        $quota = (array) ($j['SendQuota'] ?? []);

        return sprintf(
            /* translators: 1: região, 2: produção/sandbox, 3: enviados nas últimas 24h, 4: limite de 24h */
            __('Conta SES em %1$s (%2$s). Enviados nas últimas 24h: %3$s de %4$s.', 'xs-mail'),
            $this->region(),
            !empty($j['ProductionAccessEnabled']) ? __('produção', 'xs-mail') : __('sandbox: só envia para endereços verificados', 'xs-mail'),
            number_format_i18n((float) ($quota['SentLast24Hours'] ?? 0)),
            number_format_i18n((float) ($quota['Max24HourSend'] ?? 0))
        );
    }

    private function region(): string
    {
        return (string) ($this->config['region'] ?? '') ?: 'us-east-1';
    }

    /**
     * Requisição assinada (SigV4) para email.{região}.amazonaws.com.
     *
     * @param array<mixed>|null $payload
     * @return array{status: int, body: string, json: mixed, headers: array<string, string>}
     */
    private function aws(string $method, string $path, ?array $payload = null): array
    {
        $id = (string) ($this->config['api_id'] ?? '');
        if ($id === '') {
            throw new TransportException(__('Informe o Access key ID.', 'xs-mail'));
        }
        $secret = $this->key();
        $region = $this->region();
        $host   = 'email.' . $region . '.amazonaws.com';
        $body   = $payload === null ? '' : (string) wp_json_encode($payload, JSON_UNESCAPED_SLASHES);
        $amzDate = gmdate('Ymd\THis\Z');

        $headers = ['content-type' => 'application/json', 'host' => $host, 'x-amz-date' => $amzDate];
        $auth    = self::authorization($method, $path, $headers, $body, $id, $secret, $region, 'ses', $amzDate);

        return $this->request($method, 'https://' . $host . $path, [
            'Content-Type'  => 'application/json',
            'X-Amz-Date'    => $amzDate,
            'Authorization' => $auth,
        ], $payload === null ? null : $body);
    }

    /**
     * Cabeçalho Authorization da AWS Signature V4 (sem query string).
     *
     * @param array<string, string> $headers nomes em minúsculas, já em ordem alfabética
     */
    public static function authorization(string $method, string $path, array $headers, string $body, string $id, string $secret, string $region, string $service, string $amzDate): string
    {
        $date      = substr($amzDate, 0, 8);
        $signed    = implode(';', array_keys($headers));
        $canonical = implode("\n", [
            $method,
            $path,
            '',
            implode('', array_map(static fn ($k, $v) => $k . ':' . trim($v) . "\n", array_keys($headers), $headers)),
            $signed,
            hash('sha256', $body),
        ]);
        $scope  = $date . '/' . $region . '/' . $service . '/aws4_request';
        $toSign = "AWS4-HMAC-SHA256\n" . $amzDate . "\n" . $scope . "\n" . hash('sha256', $canonical);
        $key    = 'AWS4' . $secret;
        foreach ([$date, $region, $service, 'aws4_request'] as $part) {
            $key = hash_hmac('sha256', $part, $key, true);
        }

        return sprintf('AWS4-HMAC-SHA256 Credential=%s/%s, SignedHeaders=%s, Signature=%s', $id, $scope, $signed, hash_hmac('sha256', $toSign, $key));
    }
}
