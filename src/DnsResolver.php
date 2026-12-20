<?php

declare(strict_types=1);

namespace XS\Mail;

use WpOrg\Requests\Requests;

/**
 * Consultas DNS para o DnsCheck, por DNS-over-HTTPS (JSON) com fallback para dns_get_record().
 *
 * O DoH responde rápido e em paralelo (dezenas de seletores DKIM de uma vez), enquanto o
 * resolvedor do servidor pode levar segundos por nome inexistente. Só nomes DNS públicos
 * (domínio do remetente e servidor SMTP) são consultados.
 *
 * Filtro xs_mail_doh_url: endereço do serviço (padrão Cloudflare); false usa só o DNS do servidor.
 * Devolve registros no formato do dns_get_record().
 */
final class DnsResolver
{
    private const TYPES = ['A' => 1, 'CNAME' => 5, 'MX' => 15, 'TXT' => 16, 'AAAA' => 28];

    /** @var array<string, list<array<string, mixed>>> */
    private array $cache = [];

    private string|false $doh;

    public function __construct()
    {
        $url       = apply_filters('xs_mail_doh_url', 'https://cloudflare-dns.com/dns-query');
        $this->doh = is_string($url) && $url !== '' ? $url : false;
    }

    /** @return list<array<string, mixed>> */
    public function __invoke(string $name, string $type): array
    {
        $key = strtolower($name) . '|' . $type;
        if (!array_key_exists($key, $this->cache)) {
            $this->prefetch([[$name, $type]]);
        }

        return $this->cache[$key] ?? [];
    }

    /**
     * Consulta vários nomes de uma vez (em paralelo pelo DoH).
     *
     * @param list<array{0: string, 1: string}> $queries [nome, tipo]
     */
    public function prefetch(array $queries): void
    {
        $pending = [];
        foreach ($queries as [$name, $type]) {
            $key = strtolower($name) . '|' . $type;
            if (!array_key_exists($key, $this->cache)) {
                $pending[$key] = [$name, $type];
            }
        }
        if (!$pending) {
            return;
        }

        if ($this->doh !== false && class_exists(Requests::class)) {
            $requests = [];
            foreach ($pending as $key => [$name, $type]) {
                $requests[$key] = [
                    'url'     => add_query_arg(['name' => rawurlencode($name), 'type' => $type], $this->doh),
                    'headers' => ['Accept' => 'application/dns-json'],
                    'type'    => Requests::GET,
                ];
            }
            try {
                $responses = Requests::request_multiple($requests, ['timeout' => 8, 'connect_timeout' => 5]);
            } catch (\Throwable $e) {
                $responses = [];
            }
            foreach ($responses as $key => $response) {
                $data = is_object($response) && !($response instanceof \Throwable) && (int) $response->status_code === 200
                    ? json_decode((string) $response->body, true)
                    : null;
                // Status 0 = NOERROR, 3 = NXDOMAIN (resposta válida, só vazia).
                if (is_array($data) && in_array((int) ($data['Status'] ?? -1), [0, 3], true)) {
                    $this->cache[$key] = self::convert((array) ($data['Answer'] ?? []), $pending[$key][1]);
                    unset($pending[$key]);
                }
            }
        }

        // O que o DoH não respondeu vai pelo DNS do servidor.
        foreach ($pending as $key => [$name, $type]) {
            $const = ['TXT' => DNS_TXT, 'A' => DNS_A, 'AAAA' => DNS_AAAA, 'MX' => DNS_MX, 'CNAME' => DNS_CNAME][$type] ?? DNS_TXT;
            // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- domínio inexistente gera warning.
            $records           = @dns_get_record($name, $const);
            $this->cache[$key] = is_array($records) ? array_values($records) : [];
        }
    }

    /**
     * Respostas do DoH no formato do dns_get_record().
     *
     * @param list<array<string, mixed>> $answers
     * @return list<array<string, mixed>>
     */
    public static function convert(array $answers, string $type): array
    {
        $want = self::TYPES[$type] ?? 16;
        $out  = [];
        foreach ($answers as $a) {
            if ((int) ($a['type'] ?? 0) !== $want) {
                continue;
            }
            $data = (string) ($a['data'] ?? '');
            $host = rtrim((string) ($a['name'] ?? ''), '.');
            $out[] = match ($type) {
                'A'     => ['host' => $host, 'type' => 'A', 'ip' => $data],
                'AAAA'  => ['host' => $host, 'type' => 'AAAA', 'ipv6' => $data],
                'CNAME' => ['host' => $host, 'type' => 'CNAME', 'target' => rtrim($data, '.')],
                'MX'    => ['host' => $host, 'type' => 'MX', 'pri' => (int) strtok($data, ' '), 'target' => rtrim((string) substr($data, (int) strpos($data, ' ') + 1), '.')],
                default => ['host' => $host, 'type' => 'TXT', 'entries' => self::txtChunks($data), 'txt' => implode('', self::txtChunks($data))],
            };
        }

        return $out;
    }

    /**
     * "v=spf1 a" "b -all" → ['v=spf1 a', 'b -all']
     *
     * @return list<string>
     */
    public static function txtChunks(string $data): array
    {
        if (!str_starts_with($data, '"')) {
            return [$data];
        }
        preg_match_all('/"((?:[^"\\\\]|\\\\.)*)"/', $data, $m);

        return array_map(static fn (string $s): string => stripcslashes($s), $m[1]);
    }
}
