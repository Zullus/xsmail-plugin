<?php

declare(strict_types=1);

namespace XS\Mail;

/**
 * Confere no DNS a configuração de autenticação do domínio do remetente: SPF, DKIM e DMARC.
 *
 * Verifica a configuração publicada, não a entrega: o SPF é avaliado contra os IPs do
 * servidor SMTP configurado (o provedor pode enviar por outros servidores) e o DKIM só é
 * encontrado pelos seletores comuns ou pelo seletor informado.
 *
 * Cada item volta como ['status' => ok|warning|error, 'title', 'record', 'details' => [], 'fix' => []].
 */
final class DnsCheck
{
    /** Seletores DKIM mais usados por provedores e painéis de hospedagem. */
    public const SELECTORS = [
        'default', 'dkim', 'mail', 'email', 'smtp', 'selector1', 'selector2', 'google', 'k1', 'k2', 'k3',
        's1', 's2', 'key1', 'key2', 'mx', 'x', 'zoho', 'zmail', 'mandrill', 'mailjet', 'sendgrid', 'smtpapi',
        'pm', 'amazonses', 'ses', 'turbo-smtp', 'mta', 'dkim1', 'uni5', 'locaweb', 'kinghost', 'hostinger',
    ];

    /** Máximo de consultas DNS que o SPF permite (RFC 7208, 4.6.4). */
    private const SPF_LOOKUP_LIMIT = 10;

    /** @var callable(string, string): list<array<string, mixed>> */
    private $resolver;

    private int $lookups = 0;

    /**
     * @param callable(string, string): list<array<string, mixed>>|null $resolver
     *        (nome, tipo TXT|A|AAAA|MX|CNAME) => registros no formato do dns_get_record(). Injetável nos testes.
     */
    public function __construct(?callable $resolver = null)
    {
        $this->resolver = $resolver ?? new DnsResolver();
    }

    /**
     * @return array{domain: string, host: string, ips: list<string>, spf: array, dkim: array, dmarc: array}
     */
    public function check(string $domain, string $smtpHost = '', string $selector = '', string $api = ''): array
    {
        $domain = strtolower(trim($domain, ". \t"));
        $ips    = $smtpHost !== '' && $api === '' ? $this->hostIps($smtpHost) : [];

        return [
            'domain' => $domain,
            'host'   => $api !== '' ? Settings::apiLabel($api) : $smtpHost,
            'ips'    => $ips,
            'spf'    => $this->spf($domain, $api !== '' ? '' : $smtpHost, $ips, $api),
            'dkim'   => $this->dkim($domain, $selector),
            'dmarc'  => $this->dmarc($domain),
        ];
    }

    /**
     * Verifica as contas configuradas: o domínio do remetente de cada uma contra o servidor dela.
     *
     * @return list<array{account: string, email: string, domain: string, host: string, ips: list<string>, spf: array, dkim: array, dmarc: array}>
     */
    public function checkSettings(Settings $settings, string $selector = ''): array
    {
        $primaryFrom = $settings->fromEmail() ?: Settings::wordpressFrom();
        $via         = static fn (string $c): array => $settings->usesApi($c) ? ['', $settings->transport($c)] : [$settings->host($c), ''];
        $accounts    = [[__('Conta principal', 'xs-mail'), $primaryFrom, ...($settings->smtpEnabled() ? $via(Settings::PRIMARY) : ['', ''])]];
        if ($settings->backupEnabled()) {
            $accounts[] = [__('Conta de backup', 'xs-mail'), $settings->backupFromEmail() ?: $primaryFrom, ...$via(Settings::BACKUP)];
        }

        $out = [];
        foreach ($accounts as [$label, $email, $host, $api]) {
            // Mesmo domínio e mesmo servidor: uma verificação só para as duas contas.
            $key = self::domainOf($email) . '|' . strtolower($host) . '|' . $api;
            if (isset($out[$key])) {
                $out[$key]['account'] = __('Contas principal e de backup', 'xs-mail');
                continue;
            }
            $out[$key] = ['account' => $label, 'email' => $email] + $this->check(self::domainOf($email), $host, $selector, $api);
        }

        return array_values($out);
    }

    /** Domínio de um endereço de e-mail. */
    public static function domainOf(string $email): string
    {
        $at = strrpos($email, '@');

        return $at === false ? '' : strtolower(substr($email, $at + 1));
    }

    // ---------------------------------------------------------------- SPF

    /** @param list<string> $ips */
    private function spf(string $domain, string $host, array $ips, string $api = ''): array
    {
        $records = $this->spfRecords($domain);
        if (!$records) {
            return self::item('error', __('Nenhum registro SPF', 'xs-mail'), '', [
                __('Sem SPF, os provedores não sabem quais servidores podem enviar pelo domínio e tendem a mandar para o spam.', 'xs-mail'),
            ], [
                /* translators: %s: domínio */
                sprintf(__('Crie um registro TXT em %s com o SPF indicado pelo seu provedor de e-mail, por exemplo: v=spf1 include:_spf.provedor.com -all', 'xs-mail'), $domain),
            ]);
        }
        if (count($records) > 1) {
            return self::item('error', __('Mais de um registro SPF', 'xs-mail'), implode("\n", $records), [
                __('O domínio só pode ter um registro SPF; com dois ou mais, o resultado é "permerror" e o SPF é ignorado.', 'xs-mail'),
            ], [
                __('Junte os mecanismos (include, ip4…) num único registro "v=spf1 … -all" e apague os outros.', 'xs-mail'),
            ]);
        }

        $record        = $records[0];
        $this->lookups = 0;
        $details       = [];
        $fix           = [];
        $status        = 'ok';

        $matched = $ips ? $this->spfMatches($domain, $record, $ips, 0) : null;
        $all     = preg_match('/\s([~?+-]?)all\b/i', $record, $m) ? ($m[1] ?: '+') : '';

        if ($this->lookups > self::SPF_LOOKUP_LIMIT) {
            $status   = 'error';
            /* translators: %d: número de consultas */
            $details[] = sprintf(__('O SPF faz %d consultas DNS; o limite é 10. Acima disso o resultado é "permerror".', 'xs-mail'), $this->lookups);
            $fix[]     = __('Reduza os include/a/mx (remova serviços que não usa mais ou troque por ip4/ip6).', 'xs-mail');
        }

        if ($api !== '') {
            $include = Providers::SPF_INCLUDES[$api] ?? '';
            if ($include === '') {
                /* translators: %s: provedor */
                $details[] = sprintf(__('O %s envia com o próprio domínio de retorno (Return-Path) e cuida do SPF nele: o que vale aqui é o DKIM do domínio, configurado no painel do provedor.', 'xs-mail'), Providers::label($api));
            } elseif (preg_match('/\binclude:' . preg_quote($include, '/') . '\b/i', $record)) {
                /* translators: %s: include do SPF */
                $details[] = sprintf(__('O SPF inclui %s, do provedor da API.', 'xs-mail'), 'include:' . $include);
            } else {
                $status    = self::worst($status, 'warning');
                /* translators: 1: include do SPF, 2: provedor */
                $details[] = sprintf(__('O SPF não tem %1$s (%2$s).', 'xs-mail'), 'include:' . $include, Providers::label($api));
                $fix[]     = __('Alguns provedores de API usam um domínio próprio de retorno e não precisam do include; confira as instruções de autenticação de domínio no painel do provedor. O DKIM do provedor é o que mais pesa.', 'xs-mail');
            }
        } elseif ($host === '') {
            $details[] = __('Conta principal desativada: não há servidor para comparar com o SPF.', 'xs-mail');
        } elseif (!$ips) {
            $status    = self::worst($status, 'warning');
            /* translators: %s: servidor SMTP */
            $details[] = sprintf(__('Não foi possível descobrir o IP de %s para comparar com o SPF.', 'xs-mail'), $host);
        } elseif ($matched) {
            /* translators: 1: servidor SMTP, 2: IPs */
            $details[] = sprintf(__('O servidor %1$s (%2$s) está autorizado pelo SPF.', 'xs-mail'), $host, implode(', ', $ips));
        } else {
            $status    = self::worst($status, 'warning');
            /* translators: 1: servidor SMTP, 2: IPs */
            $details[] = sprintf(__('O IP do servidor %1$s (%2$s) não aparece no SPF.', 'xs-mail'), $host, implode(', ', $ips));
            $fix[]     = __('Inclua no SPF o "include:" indicado pelo provedor do SMTP. Alguns provedores recebem por um servidor e enviam por outros: se o include do provedor já estiver lá, pode estar tudo certo.', 'xs-mail');
        }

        if ($all === '+' ) {
            $status    = 'error';
            $details[] = __('O SPF termina em "+all": qualquer servidor do mundo pode enviar pelo domínio.', 'xs-mail');
            $fix[]     = __('Troque "+all" por "~all" ou "-all".', 'xs-mail');
        } elseif ($all === '?') {
            $status    = self::worst($status, 'warning');
            $details[] = __('O SPF termina em "?all" (neutro): não protege contra falsificação.', 'xs-mail');
            $fix[]     = __('Use "~all" (suave) ou "-all" (rígido).', 'xs-mail');
        } elseif ($all === '' && !preg_match('/\bredirect=/i', $record)) {
            $status    = self::worst($status, 'warning');
            $details[] = __('O SPF não termina com "all".', 'xs-mail');
            $fix[]     = __('Termine o registro com "~all" ou "-all".', 'xs-mail');
        }

        return self::item($status, $status === 'ok' ? __('SPF configurado', 'xs-mail') : __('SPF com problemas', 'xs-mail'), $record, $details, $fix);
    }

    /** @return list<string> */
    private function spfRecords(string $domain): array
    {
        $out = [];
        foreach ($this->txt($domain) as $txt) {
            if (preg_match('/^v=spf1(\s|$)/i', $txt)) {
                $out[] = $txt;
            }
        }

        return $out;
    }

    /**
     * Algum dos IPs passa no SPF? Segue include/redirect/a/mx (sem macros), contando as consultas.
     *
     * @param list<string> $ips
     */
    private function spfMatches(string $domain, string $record, array $ips, int $depth): bool
    {
        if ($depth > 10) {
            return false;
        }
        $redirect = '';
        foreach (preg_split('/\s+/', trim($record)) ?: [] as $term) {
            $term = strtolower($term);
            if ($term === 'v=spf1' || $term === '') {
                continue;
            }
            if (str_starts_with($term, 'redirect=')) {
                $redirect = substr($term, 9);
                continue;
            }
            $qualifier = in_array($term[0], ['+', '-', '~', '?'], true) ? $term[0] : '+';
            $mech      = ltrim($term, '+-~?');
            $pass      = $qualifier === '+';

            if (str_starts_with($mech, 'ip4:') || str_starts_with($mech, 'ip6:')) {
                foreach ($ips as $ip) {
                    if (self::cidrMatch($ip, substr($mech, 4))) {
                        return $pass;
                    }
                }
            } elseif (str_starts_with($mech, 'include:')) {
                $this->lookups++;
                $target = substr($mech, 8);
                foreach ($this->spfRecords($target) as $inner) {
                    if ($this->spfMatches($target, $inner, $ips, $depth + 1)) {
                        return $pass;
                    }
                }
            } elseif ($mech === 'a' || str_starts_with($mech, 'a:') || str_starts_with($mech, 'a/')) {
                $this->lookups++;
                [$target, $prefixes] = self::targetAndPrefixes($mech, 'a', $domain);
                if (self::anyInHosts($ips, $this->hostIps($target), $prefixes)) {
                    return $pass;
                }
            } elseif ($mech === 'mx' || str_starts_with($mech, 'mx:') || str_starts_with($mech, 'mx/')) {
                $this->lookups++;
                [$target, $prefixes] = self::targetAndPrefixes($mech, 'mx', $domain);
                foreach (($this->resolver)($target, 'MX') as $mx) {
                    if (!empty($mx['target']) && self::anyInHosts($ips, $this->hostIps((string) $mx['target']), $prefixes)) {
                        return $pass;
                    }
                }
            } elseif (str_starts_with($mech, 'exists:') || str_starts_with($mech, 'ptr')) {
                $this->lookups++;
            }
        }
        if ($redirect !== '') {
            $this->lookups++;
            foreach ($this->spfRecords($redirect) as $inner) {
                return $this->spfMatches($redirect, $inner, $ips, $depth + 1);
            }
        }

        return false;
    }

    /** @return array{string, array{4: string, 6: string}} alvo e prefixos por família ("" = exato) */
    private static function targetAndPrefixes(string $mech, string $name, string $domain): array
    {
        // RFC 7208, 5.6: /IPv4 e //IPv6 são opcionais e independentes.
        $rest = substr($mech, strlen($name));
        preg_match('#(?:/(\d+))?(?://(\d+))?$#', $rest, $matches);
        $host = explode('/', $rest, 2)[0];
        $target = str_starts_with($host, ':') ? substr($host, 1) : $domain;

        return [$target, [4 => $matches[1] ?? '', 6 => $matches[2] ?? '']];
    }

    /**
     * @param list<string> $ips
     * @param list<string> $hostIps
     * @param array{4: string, 6: string} $prefixes
     */
    private static function anyInHosts(array $ips, array $hostIps, array $prefixes): bool
    {
        foreach ($ips as $ip) {
            $prefix = $prefixes[str_contains($ip, ':') ? 6 : 4];
            foreach ($hostIps as $hostIp) {
                if (self::cidrMatch($ip, $prefix !== '' ? $hostIp . '/' . $prefix : $hostIp)) {
                    return true;
                }
            }
        }

        return false;
    }

    /** IP dentro da faixa (ip4/ip6, com ou sem /prefixo)? */
    public static function cidrMatch(string $ip, string $range): bool
    {
        [$net, $bits] = str_contains($range, '/') ? explode('/', $range, 2) : [$range, null];
        $ipBin  = @inet_pton($ip); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
        $netBin = @inet_pton($net); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
        if ($ipBin === false || $netBin === false || strlen($ipBin) !== strlen($netBin)) {
            return false;
        }
        $bits = $bits === null ? strlen($ipBin) * 8 : (int) $bits;
        $bytes = intdiv($bits, 8);
        if (substr($ipBin, 0, $bytes) !== substr($netBin, 0, $bytes)) {
            return false;
        }
        $rest = $bits % 8;
        if ($rest === 0) {
            return true;
        }
        $mask = chr((0xFF << (8 - $rest)) & 0xFF);

        return (($ipBin[$bytes] & $mask) === ($netBin[$bytes] & $mask));
    }

    /** @return list<string> */
    private function hostIps(string $host): array
    {
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return [$host];
        }
        $ips = [];
        foreach (($this->resolver)($host, 'A') as $r) {
            if (!empty($r['ip'])) {
                $ips[] = (string) $r['ip'];
            }
        }
        foreach (($this->resolver)($host, 'AAAA') as $r) {
            if (!empty($r['ipv6'])) {
                $ips[] = (string) $r['ipv6'];
            }
        }

        return array_values(array_unique($ips));
    }

    // ---------------------------------------------------------------- DKIM

    private function dkim(string $domain, string $selector): array
    {
        $selectors = $selector !== '' ? [strtolower($selector)] : self::SELECTORS;
        $found     = [];
        if ($this->resolver instanceof DnsResolver) {
            $this->resolver->prefetch(array_map(static fn (string $sel): array => [$sel . '._domainkey.' . $domain, 'TXT'], $selectors));
        }
        foreach ($selectors as $sel) {
            $name = $sel . '._domainkey.' . $domain;
            foreach ($this->txt($name) as $txt) {
                if (preg_match('/(^|;)\s*(v=DKIM1|k=|p=)/i', $txt)) {
                    $found[$sel] = $txt;
                    break;
                }
            }
        }

        if (!$found) {
            if ($selector !== '') {
                return self::item('error', __('DKIM não encontrado', 'xs-mail'), '', [
                    /* translators: %s: nome DNS consultado */
                    sprintf(__('Não há chave DKIM em %s.', 'xs-mail'), $selector . '._domainkey.' . $domain),
                ], [
                    __('Ative o DKIM no painel do provedor de e-mail e publique o registro TXT/CNAME que ele indicar.', 'xs-mail'),
                ]);
            }

            return self::item('warning', __('DKIM não encontrado nos seletores comuns', 'xs-mail'), '', [
                __('O DKIM usa um "seletor" escolhido pelo provedor, e não dá para listar todos pelo DNS. Pode estar configurado com um seletor diferente.', 'xs-mail'),
            ], [
                __('Abra um e-mail enviado pelo site, veja o cabeçalho "DKIM-Signature" e copie o valor de "s=" no campo Seletor DKIM. Se não houver DKIM-Signature, ative o DKIM no provedor.', 'xs-mail'),
            ]);
        }

        $details = [];
        $status  = 'ok';
        foreach ($found as $sel => $txt) {
            if (preg_match('/(^|;)\s*p=\s*(;|$)/i', $txt)) {
                $status = 'error';
                /* translators: %s: seletor */
                $details[] = sprintf(__('Seletor "%s": chave revogada (p= vazio).', 'xs-mail'), $sel);
                continue;
            }
            $bits = self::dkimKeyBits($txt);
            /* translators: 1: seletor, 2: tamanho da chave */
            $details[] = $bits ? sprintf(__('Seletor "%1$s": chave de %2$d bits.', 'xs-mail'), $sel, $bits) : sprintf(__('Seletor "%s": chave publicada.', 'xs-mail'), $sel);
            if ($bits && $bits < 1024) {
                $status = self::worst($status, 'warning');
            }
        }
        $fix = $status === 'ok' ? [] : [__('Gere uma chave nova (2048 bits) no provedor e publique o registro atualizado.', 'xs-mail')];

        return self::item($status, $status === 'ok' ? __('DKIM publicado', 'xs-mail') : __('DKIM com problemas', 'xs-mail'), implode("\n", array_map(
            static fn (string $sel, string $txt): string => $sel . '._domainkey: ' . (strlen($txt) > 120 ? substr($txt, 0, 117) . '…' : $txt),
            array_keys($found),
            $found
        )), $details, $fix);
    }

    private static function dkimKeyBits(string $txt): int
    {
        if (!preg_match('/p=([A-Za-z0-9+\/=\s]+)/', $txt, $m) || !function_exists('openssl_pkey_get_public')) {
            return 0;
        }
        $pem = "-----BEGIN PUBLIC KEY-----\n" . chunk_split((string) preg_replace('/\s+/', '', $m[1]), 64, "\n") . "-----END PUBLIC KEY-----\n";
        $key = @openssl_pkey_get_public($pem); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
        $det = $key ? openssl_pkey_get_details($key) : false;

        return is_array($det) ? (int) $det['bits'] : 0;
    }

    // ---------------------------------------------------------------- DMARC

    private function dmarc(string $domain): array
    {
        $org    = self::organizationalDomain($domain);
        $record = $this->dmarcRecord($domain);
        $source = $domain;
        if ($record === '' && $org !== $domain) {
            $record = $this->dmarcRecord($org);
            $source = $org;
        }

        if ($record === '') {
            return self::item('error', __('Nenhum registro DMARC', 'xs-mail'), '', [
                __('Desde 2024 o Gmail e o Yahoo exigem DMARC de quem envia em volume, e sem ele o domínio fica mais fácil de falsificar.', 'xs-mail'),
            ], [
                /* translators: %s: domínio */
                sprintf(__('Crie um registro TXT em _dmarc.%s começando por monitoramento: v=DMARC1; p=none; rua=mailto:dmarc@%s', 'xs-mail'), $org, $org),
                __('Depois de algumas semanas sem falhas nos relatórios, endureça para p=quarantine e, por fim, p=reject.', 'xs-mail'),
            ]);
        }

        $tags    = self::tags($record);
        $policy  = strtolower($tags['p'] ?? '');
        $details = [];
        $fix     = [];
        $status  = 'ok';

        if ($source !== $domain) {
            /* translators: %s: domínio */
            $details[] = sprintf(__('Herdado do domínio principal %s.', 'xs-mail'), $source);
        }
        switch ($policy) {
            case 'reject':
                $details[] = __('Política "reject": e-mails que falham no SPF e no DKIM são recusados.', 'xs-mail');
                break;
            case 'quarantine':
                $details[] = __('Política "quarantine": e-mails que falham vão para o spam.', 'xs-mail');
                break;
            case 'none':
                $status    = 'warning';
                $details[] = __('Política "none": só monitora, não protege contra falsificação.', 'xs-mail');
                $fix[]     = __('Quando os relatórios mostrarem que tudo passa, troque para p=quarantine e depois p=reject.', 'xs-mail');
                break;
            default:
                $status    = 'error';
                $details[] = __('O registro não tem uma política "p=" válida.', 'xs-mail');
                $fix[]     = __('Corrija o registro para conter p=none, p=quarantine ou p=reject.', 'xs-mail');
        }
        if (isset($tags['pct']) && (int) $tags['pct'] < 100) {
            /* translators: %d: percentual */
            $details[] = sprintf(__('A política vale só para %d%% das mensagens (pct).', 'xs-mail'), (int) $tags['pct']);
        }
        if (empty($tags['rua'])) {
            $status    = self::worst($status, 'warning');
            $details[] = __('Sem "rua=": você não recebe os relatórios de quem falha.', 'xs-mail');
            $fix[]     = __('Adicione rua=mailto:um-endereco@seu-dominio para receber os relatórios diários.', 'xs-mail');
        }

        return self::item($status, $status === 'ok' ? __('DMARC configurado', 'xs-mail') : __('DMARC com ressalvas', 'xs-mail'), $record, $details, $fix);
    }

    private function dmarcRecord(string $domain): string
    {
        foreach ($this->txt('_dmarc.' . $domain) as $txt) {
            if (preg_match('/^v=DMARC1\s*(;|$)/i', $txt)) {
                return $txt;
            }
        }

        return '';
    }

    /** Domínio "registrável": exemplo.com.br, exemplo.com (aproximação sem a Public Suffix List). */
    public static function organizationalDomain(string $domain): string
    {
        $labels = explode('.', $domain);
        $n      = count($labels);
        if ($n <= 2) {
            return $domain;
        }
        $secondLevel = ['com', 'net', 'org', 'gov', 'edu', 'co', 'ac', 'art', 'blog', 'eco', 'emp', 'ind', 'inf', 'tv', 'adv', 'med', 'srv', 'tur', 'app', 'dev', 'log', 'nom'];
        $keep = strlen($labels[$n - 1]) === 2 && in_array($labels[$n - 2], $secondLevel, true) ? 3 : 2;

        return implode('.', array_slice($labels, -$keep));
    }

    /** @return array<string, string> */
    private static function tags(string $record): array
    {
        $out = [];
        foreach (explode(';', $record) as $part) {
            if (str_contains($part, '=')) {
                [$k, $v] = explode('=', $part, 2);
                $out[strtolower(trim($k))] = trim($v);
            }
        }

        return $out;
    }

    // ---------------------------------------------------------------- util

    /** @return list<string> Textos dos registros TXT (partes juntadas). */
    private function txt(string $name, int $depth = 0): array
    {
        $out = [];
        foreach (($this->resolver)($name, 'TXT') as $r) {
            if (isset($r['entries']) && is_array($r['entries'])) {
                $out[] = implode('', $r['entries']);
            } elseif (isset($r['txt'])) {
                $out[] = (string) $r['txt'];
            }
        }
        if (!$out && !$this->resolver instanceof DnsResolver) {
            // DKIM costuma ser CNAME para o provedor (o DoH já segue o CNAME).
            foreach (($this->resolver)($name, 'CNAME') as $r) {
                if (!empty($r['target']) && $r['target'] !== $name && $depth < 5) {
                    return $this->txt((string) $r['target'], $depth + 1);
                }
            }
        }

        return $out;
    }

    private static function worst(string $a, string $b): string
    {
        $rank = ['ok' => 0, 'warning' => 1, 'error' => 2];

        return $rank[$b] > $rank[$a] ? $b : $a;
    }

    /**
     * @param list<string> $details
     * @param list<string> $fix
     */
    private static function item(string $status, string $title, string $record, array $details, array $fix): array
    {
        return ['status' => $status, 'title' => $title, 'record' => $record, 'details' => $details, 'fix' => $fix];
    }
}
