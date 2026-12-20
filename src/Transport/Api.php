<?php

declare(strict_types=1);

namespace XS\Mail\Transport;

/**
 * Base dos transportes por API HTTP. Cada provedor implementa send() e verify().
 *
 * O registro (debug) mostra método, URL, status e o corpo de erro: nunca cabeçalhos,
 * para não vazar chaves e tokens.
 */
abstract class Api
{
    /** @var callable(string): void|null */
    private $debug = null;

    /**
     * @param array{mailer?: string, connection?: string, api_id?: string, api_key?: string, region?: string, domain?: string, token?: string} $config
     */
    public function __construct(protected array $config)
    {
    }

    /** Envia e devolve o ID da mensagem no provedor ('' se ele não informar). */
    abstract public function send(Message $message): string;

    /** Confere as credenciais sem enviar e-mail. Devolve uma descrição curta da conta. */
    abstract public function verify(): string;

    public function setDebug(?callable $debug): void
    {
        $this->debug = $debug;
    }

    protected function key(): string
    {
        $key = (string) ($this->config['api_key'] ?? '');
        if ($key === '') {
            throw new TransportException(__('Informe a chave da API.', 'xs-mail'));
        }

        return $key;
    }

    /**
     * @param array<string, string> $headers
     * @param array<mixed>|string|null $body array = JSON
     * @return array{status: int, body: string, json: mixed, headers: array<string, string>}
     */
    protected function request(string $method, string $url, array $headers = [], array|string|null $body = null): array
    {
        if (is_array($body)) {
            $body = (string) wp_json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $headers += ['Content-Type' => 'application/json'];
        }
        $headers += ['Accept' => 'application/json'];

        $this->log(sprintf('%s %s', $method, $url));
        $start    = microtime(true);
        $response = \XS\Mail\Retry::request($url, [
            'method'      => $method,
            'headers'     => $headers,
            'body'        => $body,
            'timeout'     => (int) apply_filters('xs_mail_api_timeout', 30),
            'redirection' => 0,
            'user-agent'  => 'XS-Mail/' . \XS\Mail\VERSION . '; WordPress',
        ], fn (string $line) => $this->log($line));
        if (is_wp_error($response)) {
            $this->log('ERRO: ' . $response->get_error_message());
            /* translators: %s: erro de rede */
            throw new TransportException(sprintf(__('Falha de conexão com a API: %s', 'xs-mail'), $response->get_error_message()));
        }

        $status = (int) wp_remote_retrieve_response_code($response);
        $text   = (string) wp_remote_retrieve_body($response);
        $this->log(sprintf('HTTP %d (%d ms)', $status, (int) round((microtime(true) - $start) * 1000)));
        if ($status >= 400) {
            $this->log(mb_substr($text, 0, 1000));
        }
        $out = [];
        foreach ((array) wp_remote_retrieve_headers($response) as $name => $value) {
            $out[strtolower((string) $name)] = is_array($value) ? implode(', ', $value) : (string) $value;
        }

        return ['status' => $status, 'body' => $text, 'json' => json_decode($text, true), 'headers' => $out];
    }

    /**
     * Erro da API como exceção, com a mensagem que o provedor mandou.
     *
     * @param array{status: int, body: string, json: mixed} $res
     */
    protected function fail(array $res): never
    {
        $message = $this->errorMessage($res['json']) ?: trim(wp_strip_all_tags(mb_substr($res['body'], 0, 300)));
        /* translators: 1: status HTTP, 2: mensagem do provedor */
        throw new TransportException(sprintf(__('A API respondeu HTTP %1$d: %2$s', 'xs-mail'), $res['status'], $message ?: __('sem detalhes', 'xs-mail')));
    }

    /** Extrai a mensagem de erro dos formatos JSON mais comuns. */
    protected function errorMessage(mixed $json): string
    {
        if (!is_array($json)) {
            return '';
        }
        foreach (['message', 'Message', 'error_description', 'detail'] as $key) {
            if (isset($json[$key]) && is_string($json[$key])) {
                return $json[$key];
            }
        }
        if (isset($json['error'])) {
            return is_string($json['error']) ? $json['error'] : (string) ($json['error']['message'] ?? wp_json_encode($json['error']));
        }
        if (isset($json['errors'][0])) {
            $e = $json['errors'][0];

            return is_array($e) ? (string) ($e['message'] ?? wp_json_encode($e)) : (string) $e;
        }

        return '';
    }

    protected function log(string $line): void
    {
        if ($this->debug) {
            ($this->debug)('[api] ' . $line);
        }
    }

    /** @return array<string, string> cabeçalhos personalizados como objeto nome => valor */
    protected static function headerMap(Message $m, array $skip = []): array
    {
        $skip = array_map('strtolower', array_merge(['content-type', 'mime-version', 'from', 'to', 'cc', 'bcc', 'subject', 'reply-to', 'date', 'message-id'], $skip));
        $out  = [];
        foreach ($m->headers as [$name, $value]) {
            if (!in_array(strtolower($name), $skip, true)) {
                $out[$name] = $value;
            }
        }

        return $out;
    }
}
