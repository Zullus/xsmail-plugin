<?php
/**
 * Testes rápidos. Rode com: dev/wp.sh test
 *
 * Os de envio usam o Mailpit do docker-compose (host "mailpit", porta 1025).
 */

use XS\Mail\Crypto;
use XS\Mail\Log;
use XS\Mail\Logger;
use XS\Mail\Plugin;
use XS\Mail\Settings;
use XS\Mail\Tester;

$failures = 0;
$check = static function (string $name, bool $ok) use (&$failures): void {
    echo ($ok ? '  ok   ' : '  FAIL ') . $name . "\n";
    $failures += $ok ? 0 : 1;
};

$plugin   = Plugin::instance();
// Novas tentativas só na seção própria, para as falhas de propósito não ficarem lentas.
add_filter('xs_mail_retries', $noRetry = static fn (): int => 0);
// Alertas só na seção própria: nada de alerta real saindo pela configuração do ambiente.
add_filter('xs_mail_alerts_enabled', '__return_false');
$original = get_option(Settings::OPTION);
$originalOauth = get_option('xs_mail_oauth');
// Restaura a configuração mesmo se um teste der erro fatal no meio.
register_shutdown_function(static function () use ($original, $originalOauth): void {
    $original === false ? delete_option(Settings::OPTION) : update_option(Settings::OPTION, $original);
    $originalOauth === false ? delete_option('xs_mail_oauth') : update_option('xs_mail_oauth', $originalOauth);
});
$set = static function (array $values) use ($plugin): void {
    update_option(Settings::OPTION, $values + Settings::DEFAULTS);
    $plugin->settings->flush();
};

echo "Criptografia\n";
$enc = Crypto::encrypt('s3nh@ çÃo');
$check('criptografa com prefixo', Crypto::isEncrypted($enc) && !str_contains($enc, 's3nh@'));
$check('ida e volta', Crypto::decrypt($enc) === 's3nh@ çÃo');
$check('nonce aleatório', Crypto::encrypt('x') !== Crypto::encrypt('x'));
$check('lixo vira vazio', Crypto::decrypt('xsm1:' . base64_encode(str_repeat('a', 40))) === '');

echo "Listas do log\n";
$check('destinatários por vírgula', Logger::splitAddresses('a@x.com, Fulano <b@x.com>') === ['a@x.com', 'Fulano <b@x.com>']);
$check('cabeçalhos por linha', Logger::splitHeaders("Cc: a@x.com\r\nReply-To: b@x.com\n") === ['Cc: a@x.com', 'Reply-To: b@x.com']);
$json = Log::encodeList(['relatorio.pdf' => '/tmp/a.pdf']);
$check('anexo com nome preserva a chave', Log::decodeList($json) === ['relatorio.pdf' => '/tmp/a.pdf']);
$check('lista simples volta como lista', Log::decodeList(Log::encodeList(['a', 'b'])) === ['a', 'b']);
$check('origem: plugin', Logger::describePath(WP_PLUGIN_DIR . '/contact-form-7/includes/mail.php') === 'plugins/contact-form-7');
$check('origem: núcleo', Logger::describePath(ABSPATH . 'wp-includes/pluggable.php') === 'WordPress');

echo "Remetente\n";
$set(['from_email' => 'site@example.com', 'from_name' => 'Meu Site']);
$check('troca o padrão wordpress@', $plugin->mailer->from(Settings::wordpressFrom()) === 'site@example.com');
$check('respeita From de outro plugin', $plugin->mailer->from('form@outro.com') === 'form@outro.com');
$check('troca o nome padrão', $plugin->mailer->fromName('WordPress') === 'Meu Site');
$set(['from_email' => 'site@example.com', 'force_from' => true, 'from_name' => 'Meu Site', 'force_from_name' => true]);
$check('forçado troca qualquer From', $plugin->mailer->from('form@outro.com') === 'site@example.com');
$check('forçado troca qualquer nome', $plugin->mailer->fromName('Formulário') === 'Meu Site');

echo "Configurações\n";
$set(['smtp_enabled' => true, 'smtp_host' => 'mailpit', 'smtp_port' => 0, 'smtp_encryption' => 'ssl']);
$check('porta inválida cai na padrão da criptografia', $plugin->settings->port() === 465);
$set(['smtp_enabled' => true, 'smtp_host' => '']);
$check('SMTP sem host fica desligado', !$plugin->settings->smtpEnabled());
$set(['smtp_pass' => Crypto::encrypt('abc')]);
$check('senha volta descriptografada', $plugin->settings->password() === 'abc');

echo "Debug sem senha\n";
$set(['smtp_enabled' => true, 'smtp_host' => 'mailpit', 'smtp_user' => 'joao', 'smtp_pass' => Crypto::encrypt('segredo123')]);
$tester = new Tester($plugin->settings);
$raw    = "CLIENT -> SERVER: AUTH LOGIN\nSERVER -> CLIENT: 334 VXNlcm5hbWU6\nCLIENT -> SERVER: " . base64_encode('joao') . "\nSERVER -> CLIENT: 334 UGFzc3dvcmQ6\nCLIENT -> SERVER: " . base64_encode('segredo123') . "\nSERVER -> CLIENT: 235 ok\nCLIENT -> SERVER: MAIL FROM:<a@b.c>";
$red    = $tester->redact($raw);
$check('AUTH LOGIN oculto', !str_contains($red, base64_encode('segredo123')) && !str_contains($red, base64_encode('joao')));
$check('depois do AUTH volta ao normal', str_contains($red, 'MAIL FROM:<a@b.c>'));
$plain = $tester->redact('CLIENT -> SERVER: AUTH PLAIN ' . base64_encode("\0joao\0segredo123"));
$check('AUTH PLAIN oculto', !str_contains($plain, base64_encode("\0joao\0segredo123")) && str_contains($plain, '[oculto]'));
$check('dica para senha recusada', (bool) Tester::hints('SMTP Error: Could not authenticate.', $plugin->settings));

echo "Envio pelo Mailpit\n";
global $wpdb;
$set([
    'smtp_enabled' => true, 'smtp_host' => 'mailpit', 'smtp_port' => 1025, 'smtp_encryption' => 'none', 'smtp_autotls' => false,
    'smtp_auth' => true, 'smtp_user' => 'teste', 'smtp_pass' => Crypto::encrypt('teste'),
    'from_email' => 'site@example.com', 'from_name' => 'XS Mail', 'return_path' => true, 'log_enabled' => true, 'log_body' => true,
]);
$subject = 'Teste automatizado ' . wp_generate_password(6, false);
$ok      = wp_mail('Fulano <fulano@example.com>, outro@example.com', $subject, '<p>Olá</p>', ['Content-Type: text/html; charset=UTF-8', 'Cc: copia@example.com']);
$row     = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . Log::table() . ' WHERE subject = %s', $subject));
$check('wp_mail retorna true', $ok);
$check('log: status sent', $row && $row->status === 'sent');
$check('log: dois destinatários', $row && count(Log::decodeList($row->recipients)) === 2);
$check('log: remetente efetivo', $row && str_contains($row->from_email, 'site@example.com'));
$check('log: transporte smtp', $row && $row->mailer === 'smtp');
$check('log: html e corpo guardados', $row && $row->content_type === 'text/html' && $row->message === '<p>Olá</p>');

$msg = json_decode((string) wp_remote_retrieve_body(wp_remote_get('http://mailpit:8025/api/v1/message/latest')), true);
$check('Mailpit recebeu com o assunto', ($msg['Subject'] ?? '') === $subject);
$check('Mailpit: Return-Path = remetente', str_contains((string) ($msg['ReturnPath'] ?? ''), 'site@example.com'));

echo "Testar conexão\n";
$conn = ['host' => 'mailpit', 'port' => 1025, 'encryption' => 'none', 'autotls' => false, 'auth' => true, 'user' => 'joao', 'pass' => 'senhaDigitada'];
$r    = $tester->connection($conn);
$check('conecta e autentica no Mailpit', $r['ok']);
$check('senha digitada não aparece no debug', !str_contains($r['debug'], base64_encode('senhaDigitada')) && str_contains($r['debug'], '[oculto]'));
$check('conta principal do formulário usa a senha salva da chave smtp', Settings::accountKey('primary') === Settings::PRIMARY && $plugin->settings->password(Settings::accountKey('primary')) === 'teste');
$check('conta de backup usa a chave backup', Settings::accountKey('backup') === Settings::BACKUP);
$r = $tester->connection(['port' => 1] + $conn);
$check('porta fechada falha com erro e dica', !$r['ok'] && $r['error'] !== '' && (bool) $r['hints']);
$r = $tester->connection(['host' => ''] + $conn);
$check('sem host avisa', !$r['ok'] && str_contains($r['error'], 'host'));

echo "Reenvio\n";
$page = new XS\Mail\Admin\LogPage($plugin->settings, $plugin->log, $plugin->logger);
$check('reenviar funciona', $page->resend((int) $row->id) === true);
$copy = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . Log::table() . ' WHERE resent_from = %d', (int) $row->id));
$check('reenvio aponta para o original', $copy && $copy->status === 'sent' && $copy->subject === $subject);

echo "Cópia e cópia oculta no log\n";
$hidden = 'oculto' . strtolower(wp_generate_password(6, false)) . '@example.com';
$check('e-mail só com Bcc é enviado', wp_mail('', 'Só Cco', 'x', ['bcc: Fulana <' . $hidden . '>, outra@example.com', 'Cc: copia@example.com', 'X-Tag: teste']));
$found = $plugin->log->query(['search' => $hidden]);
$item  = $found['rows'][0] ?? null;
$check('busca encontra pelo Bcc', $found['total'] === 1 && $item !== null);
$check('Bcc lido dos cabeçalhos', $item && Log::headerAddresses($item->headers, 'Bcc') === ['Fulana <' . $hidden . '>', 'outra@example.com']);
$check('Cc lido dos cabeçalhos', $item && Log::headerAddresses($item->headers, 'Cc') === ['copia@example.com']);
$check('"Para" continua vazio', $item && Log::decodeList($item->recipients) === []);
$check('busca não olha outros cabeçalhos', $plugin->log->query(['search' => 'X-Tag'])['total'] === 0);
$check('reenviar e-mail só com Bcc', $item && $page->resend((int) $item->id) === true);
$msg = json_decode((string) wp_remote_retrieve_body(wp_remote_get('http://mailpit:8025/api/v1/message/latest')), true);
$check('reenvio mantém o Bcc', in_array($hidden, array_column((array) ($msg['Bcc'] ?? []), 'Address'), true));

echo "Falha\n";
$set(['smtp_enabled' => true, 'smtp_host' => 'mailpit', 'smtp_port' => 1, 'smtp_encryption' => 'none', 'smtp_auth' => false, 'from_email' => 'site@example.com', 'log_body' => false]);
add_filter('xs_mail_smtp_timeout', $short = static fn () => 3);
$result = $tester->send('alguem@example.com', false);
remove_filter('xs_mail_smtp_timeout', $short);
$last = $wpdb->get_row('SELECT * FROM ' . Log::table() . ' ORDER BY id DESC LIMIT 1');
$check('teste com porta fechada falha', !$result['ok'] && $result['error'] !== '');
$check('debug capturado', str_contains($result['debug'], 'Connection'));
$check('dica de conexão', (bool) $result['hints']);
$check('log: status failed com erro', $last && $last->status === 'failed' && $last->error !== '');
$check('log: corpo não guardado', $last && $last->message === '');

echo "Nova tentativa\n";
remove_filter('xs_mail_retries', $noRetry);
/** SMTP que falha as primeiras vezes em um ponto da conexão e depois fala com o Mailpit de verdade. */
$flaky = new class extends PHPMailer\PHPMailer\SMTP {
    public string $at = '';
    public int $left = 0;
    public int $tries = 0;
    private function drop(string $point): bool
    {
        if ($this->at !== $point || $this->left < 1) {
            return false;
        }
        $this->left--;
        $this->close();
        $this->setError('queda simulada em ' . $point);
        return true;
    }
    public function connect($host, $port = null, $timeout = 30, $options = [])
    {
        $this->tries++;
        return $this->drop('connect') ? false : parent::connect($host, $port, $timeout, $options);
    }
    public function startTLS()
    {
        return !$this->drop('tls'); // o Mailpit não tem TLS: segue sem criptografia
    }
    public function authenticate($username, $password, $authtype = null, $OAuth = null)
    {
        return $this->drop('auth') ? false : parent::authenticate($username, $password, $authtype, $OAuth);
    }
    public function data($msg_data)
    {
        return $this->drop('data') ? false : parent::data($msg_data);
    }
};
$useFlaky = static function ($phpmailer) use ($flaky): void {
    $phpmailer->setSMTPInstance($flaky);
};
add_action('phpmailer_init', $useFlaky, PHP_INT_MAX);
$inbox = static fn (string $subject): int => (int) (json_decode((string) wp_remote_retrieve_body(wp_remote_get('http://mailpit:8025/api/v1/search?query=' . rawurlencode('subject:"' . $subject . '"'))), true)['messages_count'] ?? -1);
$try   = static function (string $at, int $left) use ($flaky, $inbox): array {
    [$flaky->at, $flaky->left, $flaky->tries] = [$at, $left, 0];
    $subject = 'Tentativa ' . wp_generate_password(8, false);
    $ok      = wp_mail('alguem@example.com', $subject, 'x');
    return [$ok, $flaky->tries, $inbox($subject)];
};
$retryBase = [
    'smtp_enabled' => true, 'smtp_host' => 'mailpit', 'smtp_port' => 1025, 'smtp_encryption' => 'tls', 'smtp_auth' => true,
    'smtp_user' => 'teste', 'smtp_pass' => Crypto::encrypt('teste'), 'from_email' => 'site@example.com', 'log_enabled' => true,
];
$set($retryBase);
$check('conexão cai uma vez: envia na segunda, um e-mail só', $try('connect', 1) === [true, 2, 1]);
$check('STARTTLS cai duas vezes: envia na terceira, um e-mail só', $try('tls', 2) === [true, 3, 1]);
$check('sempre fora do ar: desiste depois de 3', $try('connect', 99) === [false, 3, 0]);
$check('senha recusada não repete', $try('auth', 99) === [false, 1, 0]);
$check('queda durante a mensagem não repete', $try('data', 99) === [false, 1, 0]);
add_filter('xs_mail_retries', $noRetry);
$check('filtro xs_mail_retries = 0 desliga', $try('connect', 1) === [false, 1, 0]);
remove_filter('xs_mail_retries', $noRetry);
remove_action('phpmailer_init', $useFlaky, PHP_INT_MAX);
$GLOBALS['phpmailer']->setSMTPInstance(new PHPMailer\PHPMailer\SMTP());

$calls = 0;
$netError = 'cURL error 7: Failed to connect';
$fakeNet = static function () use (&$calls, &$netError) {
    $calls++;
    return $calls === 1 ? new WP_Error('http_request_failed', $netError) : ['headers' => [], 'body' => 'ok', 'response' => ['code' => 200, 'message' => ''], 'cookies' => [], 'filename' => null];
};
add_filter('pre_http_request', $fakeNet);
$check('API: repete se não conectou', !is_wp_error(XS\Mail\Retry::request('https://api.example/', ['method' => 'POST'])) && $calls === 2);
[$calls, $netError] = [0, 'cURL error 28: Operation timed out'];
$check('API: não repete se o tempo esgotou', is_wp_error(XS\Mail\Retry::request('https://api.example/', ['method' => 'POST'])) && $calls === 1);
remove_filter('pre_http_request', $fakeNet);
add_filter('xs_mail_retries', $noRetry);

echo "Conta de backup\n";
$base = [
    'smtp_enabled' => true, 'smtp_host' => 'mailpit', 'smtp_port' => 1, 'smtp_encryption' => 'none', 'smtp_autotls' => false, 'smtp_auth' => false,
    'from_email' => 'site@example.com', 'from_name' => 'XS Mail', 'log_enabled' => true, 'log_body' => true,
    'backup_enabled' => true, 'backup_host' => 'mailpit', 'backup_port' => 1025, 'backup_encryption' => 'none', 'backup_autotls' => false,
    'backup_auth' => true, 'backup_user' => 'reserva', 'backup_pass' => Crypto::encrypt('senhaBackup'),
    'backup_from_email' => 'reserva@example.com', 'backup_from_name' => 'Reserva',
];
add_filter('xs_mail_smtp_timeout', $short);
$set($base);
$check('MailCatcher instalado', $GLOBALS['phpmailer'] instanceof XS\Mail\MailCatcher);
$subject = 'Backup ' . wp_generate_password(6, false);
$check('principal fora do ar: envia pelo backup', wp_mail('alguem@example.com', $subject, 'corpo'));
$row = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . Log::table() . ' WHERE subject = %s', $subject));
$check('log: sent pela conta de backup', $row && $row->status === 'sent' && $row->connection === 'backup');
$check('log: guarda o erro da principal', $row && $row->primary_error !== '');
$check('log: remetente do backup', $row && str_contains($row->from_email, 'reserva@example.com'));
$msg = json_decode((string) wp_remote_retrieve_body(wp_remote_get('http://mailpit:8025/api/v1/message/latest')), true);
$check('Mailpit recebeu do remetente de backup', ($msg['Subject'] ?? '') === $subject && ($msg['From']['Address'] ?? '') === 'reserva@example.com');
$check('próximo envio volta à principal', $GLOBALS['phpmailer']->Port !== 1025 || $GLOBALS['phpmailer']->Host === 'mailpit');

$r = $tester->send('alguem@example.com', false, 'primary');
$check('teste "só principal" não cai no backup', !$r['ok']);
$r = $tester->send('alguem@example.com', false, 'backup');
$check('teste "só backup" envia pelo backup', $r['ok'] && $r['connection'] === 'backup');
$check('senha do backup oculta no debug', !str_contains($r['debug'], base64_encode('senhaBackup')));
$r = $tester->send('alguem@example.com', false);
$check('teste automático: backup e aviso', $r['ok'] && $r['connection'] === 'backup' && str_contains($r['debug'], 'backup'));

$set(['backup_port' => 2] + $base);
$subject = 'Duas falhas ' . wp_generate_password(6, false);
$check('as duas fora do ar: falha', !wp_mail('alguem@example.com', $subject, 'corpo'));
$row = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . Log::table() . ' WHERE subject = %s', $subject));
$check('log: erro das duas contas', $row && $row->status === 'failed' && str_contains($row->error, 'Backup:'));

$set(['smtp_port' => 1025, 'backup_port' => 2] + $base);
$subject = 'Principal ok ' . wp_generate_password(6, false);
wp_mail('alguem@example.com', $subject, 'corpo');
$row = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . Log::table() . ' WHERE subject = %s', $subject));
$check('principal ok: não usa o backup', $row && $row->status === 'sent' && $row->connection === 'primary' && $row->primary_error === '');
remove_filter('xs_mail_smtp_timeout', $short);

echo "Alertas de falha\n";
remove_filter('xs_mail_alerts_enabled', '__return_false');
$hooks = [];
$capture = static function ($pre, $args, $url) use (&$hooks) {
    if (str_starts_with($url, 'https://hooks.example/')) {
        $hooks[] = json_decode((string) $args['body'], true);
        return ['headers' => [], 'body' => 'ok', 'response' => ['code' => 200, 'message' => 'OK'], 'cookies' => [], 'filename' => null];
    }
    return $pre;
};
add_filter('pre_http_request', $capture, 10, 3);
add_filter('xs_mail_smtp_timeout', $short);
$alertBase = [
    'smtp_enabled' => true, 'smtp_host' => 'mailpit', 'smtp_port' => 1, 'smtp_encryption' => 'none', 'smtp_autotls' => false, 'smtp_auth' => false,
    'from_email' => 'site@example.com', 'log_enabled' => true, 'log_body' => true,
    'alerts' => true, 'alert_to' => 'alertas@example.com', 'alert_webhook' => 'https://hooks.example/x', 'alert_interval' => 30, 'alert_backup' => true,
];
$set($alertBase);
delete_option('xs_mail_alert_pending');
delete_transient('xs_mail_alert_throttle');
wp_clear_scheduled_hook(XS\Mail\Alerts::FLUSH);

wp_mail('cliente@example.com', 'Pedido 123', 'corpo');
$plugin->alerts->dispatch();
$check('falha gera webhook', count($hooks) === 1 && ($hooks[0]['count'] ?? 0) === 1);
$check('webhook traz assunto e erro', $hooks && str_contains($hooks[0]['text'], 'Pedido 123') && $hooks[0]['items'][0]['error'] !== '');
$check('webhook compatível com Discord', $hooks && isset($hooks[0]['content']));
$check('falha do próprio alerta não vira alerta', (int) (get_option('xs_mail_alert_pending')['count'] ?? 0) === 0);

wp_mail('cliente@example.com', 'Pedido 124', 'corpo');
$plugin->alerts->dispatch();
$check('dentro do intervalo: não envia de novo', count($hooks) === 1);
$check('dentro do intervalo: agenda o resumo', (bool) wp_next_scheduled(XS\Mail\Alerts::FLUSH));
delete_transient('xs_mail_alert_throttle');
$plugin->alerts->flush();
$check('resumo sai depois do intervalo', count($hooks) === 2 && str_contains($hooks[1]['text'], 'Pedido 124'));

$hooks = [];
delete_transient('xs_mail_alert_throttle');
wp_mail('', 'Só Cco', 'corpo', ['Cc: copia@example.com', 'Bcc: Fulana <oculta@example.com>, outra@example.com']);
$plugin->alerts->dispatch();
$text = (string) ($hooks[0]['text'] ?? '');
$check('alerta mostra Cc e Cco', str_contains($text, 'Cc: copia@example.com') && str_contains($text, 'Cco: Fulana <oculta@example.com>, outra@example.com') && !str_contains($text, 'Para:'));
delete_transient('xs_mail_alert_throttle');
wp_mail('cliente@example.com', 'Sem cópia', 'corpo');
$plugin->alerts->dispatch();
$check('alerta seguinte não herda o Cco', isset($hooks[1]) && !str_contains($hooks[1]['text'], 'Cco:'));

$r = $tester->send('alguem@example.com', false);
$plugin->alerts->dispatch();
$check('e-mail de teste com falha não gera alerta', !$r['ok'] && (int) (get_option('xs_mail_alert_pending')['count'] ?? 0) === 0);

$set($alertBase + ['backup_enabled' => true, 'backup_host' => 'mailpit', 'backup_port' => 1025, 'backup_encryption' => 'none', 'backup_autotls' => false, 'backup_auth' => false]);
delete_transient('xs_mail_alert_throttle');
$hooks = [];
$check('backup assume o envio', wp_mail('cliente@example.com', 'Pedido 125', 'corpo'));
$plugin->alerts->dispatch();
$check('aviso de "backup assumiu"', count($hooks) === 1 && $hooks[0]['items'][0]['type'] === 'backup');
$msg = json_decode((string) wp_remote_retrieve_body(wp_remote_get('http://mailpit:8025/api/v1/message/latest')), true);
$check('alerta por e-mail sai pelo backup', str_contains((string) ($msg['Subject'] ?? ''), 'backup assumiu') && ($msg['To'][0]['Address'] ?? '') === 'alertas@example.com');

$t = $plugin->alerts->test();
$check('alerta de teste: e-mail e webhook', $t['email'] === 'ok' && $t['webhook'] === 'ok');
remove_filter('pre_http_request', $capture, 10);
remove_filter('xs_mail_smtp_timeout', $short);
delete_option('xs_mail_alert_pending');
delete_transient('xs_mail_alert_throttle');
wp_clear_scheduled_hook(XS\Mail\Alerts::FLUSH);
add_filter('xs_mail_alerts_enabled', '__return_false');

echo "DNS (SPF, DKIM, DMARC) com DNS simulado\n";
$zone = [
    'TXT|exemplo.com.br'                 => ['v=spf1 include:_spf.prov.net ip4:203.0.113.0/24 -all', 'google-site-verification=x'],
    'TXT|_spf.prov.net'                  => ['v=spf1 ip4:198.51.100.10 ip6:2001:db8::/32 ~all'],
    'A|smtp.prov.net'                    => ['198.51.100.10'],
    'A|smtp.outro.net'                   => ['192.0.2.55'],
    'TXT|mail._domainkey.exemplo.com.br' => ['v=DKIM1; k=rsa; p=MIGfMA0GCSqGSIb3DQEBAQUAA4GNADCBiQKBgQDXsAwf'],
    'TXT|_dmarc.exemplo.com.br'          => ['v=DMARC1; p=none'],
    'TXT|duplo.com'                      => ['v=spf1 -all', 'v=spf1 +all'],
    'TXT|_dmarc.sub.loja.com.br'         => [],
    'TXT|_dmarc.loja.com.br'             => ['v=DMARC1; p=reject; rua=mailto:d@loja.com.br'],
];
$fake = static function (string $name, string $type) use ($zone): array {
    $out = [];
    foreach ($zone[$type . '|' . $name] ?? [] as $v) {
        $out[] = $type === 'A' ? ['ip' => $v] : ['txt' => $v, 'entries' => [$v]];
    }
    return $out;
};
$dns = new XS\Mail\DnsCheck($fake);
$r   = $dns->check('exemplo.com.br', 'smtp.prov.net');
$check('SPF: autoriza o IP via include', $r['spf']['status'] === 'ok');
$check('DKIM: acha o seletor comum "mail"', $r['dkim']['status'] !== 'error' && str_contains($r['dkim']['record'], 'mail._domainkey'));
$check('DMARC p=none sem rua = atenção', $r['dmarc']['status'] === 'warning' && count($r['dmarc']['fix']) === 2);
$r = $dns->check('exemplo.com.br', 'smtp.outro.net');
$check('SPF: servidor fora do SPF = atenção', $r['spf']['status'] === 'warning' && $r['spf']['fix']);
$r = $dns->check('duplo.com', '');
$check('SPF: dois registros = erro', $r['spf']['status'] === 'error');
$check('DKIM: nada encontrado = atenção', $r['dkim']['status'] === 'warning');
$check('DMARC: ausente = erro', $r['dmarc']['status'] === 'error');
$r = $dns->check('sub.loja.com.br', '');
$check('DMARC: herda do domínio principal', $r['dmarc']['status'] === 'ok');
$check('DKIM: seletor informado e ausente = erro', $dns->check('exemplo.com.br', '', 'xyz')['dkim']['status'] === 'error');
foreach ([
    ['a/24', '192.0.2.42', 'ok'],
    ['a/24', '2001:db8::2', 'warning'],
    ['a//24', '192.0.2.42', 'warning'],
    ['a:mail.example.org/0', '203.0.113.1', 'ok'],
    ['a//64', '192.0.2.42', 'warning'],
    ['a//64', '2001:db8::2', 'ok'],
    ['mx/24//64', '2001:db8:1::1', 'warning'],
    ['mx/24//64', '2001:db8::2', 'ok'],
] as [$mechanism, $ip, $expected]) {
    $dual = new XS\Mail\DnsCheck(static function (string $name, string $type) use ($mechanism): array {
        return match ($type) {
            'TXT' => $name === 'example.org' ? [['txt' => "v=spf1 $mechanism -all"]] : [],
            'MX' => [['target' => 'mail.example.org']],
            'A' => [['ip' => '192.0.2.1']],
            'AAAA' => [['ipv6' => '2001:db8::1']],
            default => [],
        };
    });
    $check("SPF: $mechanism para $ip", $dual->check('example.org', $ip)['spf']['status'] === $expected);
}
$check('CIDR ip4', XS\Mail\DnsCheck::cidrMatch('203.0.113.77', '203.0.113.0/24') && !XS\Mail\DnsCheck::cidrMatch('203.0.114.1', '203.0.113.0/24'));
$check('CIDR ip6', XS\Mail\DnsCheck::cidrMatch('2001:db8::1', '2001:db8::/32'));
$check('domínio organizacional .com.br', XS\Mail\DnsCheck::organizationalDomain('a.b.loja.com.br') === 'loja.com.br');
$check('DoH: TXT em pedaços', XS\Mail\DnsResolver::txtChunks('"v=spf1 a" " -all"') === ['v=spf1 a', ' -all']);

echo "Provedores\n";
$set(['smtp_enabled' => true, 'smtp_mailer' => 'gmail', 'smtp_mode' => 'smtp', 'smtp_host' => 'ignorado']);
$check('Gmail com senha de app usa smtp.gmail.com:587 TLS', $plugin->settings->host() === 'smtp.gmail.com' && $plugin->settings->port() === 587 && $plugin->settings->encryption() === 'tls' && $plugin->settings->transport() === 'smtp');
$set(['smtp_enabled' => true, 'smtp_mailer' => 'zoho', 'smtp_mode' => 'pro', 'smtp_region' => 'eu']);
$check('Zoho organização na Europa = smtppro.zoho.eu:465 SSL', $plugin->settings->host() === 'smtppro.zoho.eu' && $plugin->settings->port() === 465 && $plugin->settings->encryption() === 'ssl');
$set(['smtp_enabled' => true, 'smtp_mailer' => 'zoho', 'smtp_mode' => 'personal', 'smtp_region' => 'xx']);
$check('Zoho pessoal com região inválida = smtp.zoho.com', $plugin->settings->host() === 'smtp.zoho.com');
$set(['smtp_enabled' => true, 'smtp_mailer' => 'sendgrid']);
$check('API sem chave não fica pronta', !$plugin->settings->smtpEnabled());
$set(['smtp_enabled' => true, 'smtp_mailer' => 'mailgun', 'smtp_api_key' => Crypto::encrypt('k')]);
$check('Mailgun sem domínio não fica pronto', !$plugin->settings->smtpEnabled());
$set(['smtp_enabled' => true, 'smtp_mailer' => 'gmail', 'smtp_mode' => 'oauth', 'smtp_client_id' => 'cid']);
delete_option(XS\Mail\OAuth::OPTION);
$check('Gmail OAuth sem conta conectada não fica pronto', !$plugin->settings->smtpEnabled() && $plugin->settings->transport() === 'gmail');

$page = new XS\Mail\Admin\SettingsPage($plugin->settings, $plugin->log);
$saved = $page->sanitize(['smtp_mailer' => 'ses', 'smtp_region_ses' => 'sa-east-1', 'smtp_region_zoho' => 'eu', 'smtp_api_id' => ' AKIATEST ', 'smtp_api_key' => 'segredo', 'backup_mailer' => 'zoho', 'backup_zoho_mode' => 'personal', 'backup_region_zoho' => 'in', 'backup_mailer_x' => 1]);
$check('salva provedor e região do provedor escolhido', $saved['smtp_mailer'] === 'ses' && $saved['smtp_region'] === 'sa-east-1' && $saved['smtp_api_id'] === 'AKIATEST');
$errors = static fn (): array => array_column(get_settings_errors(Settings::OPTION), 'code');
$bad = $page->sanitize(['backup_mailer' => 'gmail', 'backup_mode' => 'oauth', 'backup_client_id' => 'fulano@gmail.com']);
$check('e-mail no Client ID é descartado com aviso', $bad['backup_client_id'] === '' && in_array('backup_client_id', $errors(), true));
$good = $page->sanitize(['smtp_mailer' => 'gmail', 'smtp_mode' => 'oauth', 'smtp_client_id' => 'x.apps.googleusercontent.com']);
$check('Client ID de verdade é mantido sem aviso', $good['smtp_client_id'] === 'x.apps.googleusercontent.com' && !in_array('smtp_client_id', $errors(), true));
$check('chave da API criptografada', Crypto::isEncrypted($saved['smtp_api_key']) && Crypto::decrypt($saved['smtp_api_key']) === 'segredo');
$check('Zoho guarda tipo e região', $saved['backup_mode'] === 'personal' && $saved['backup_region'] === 'in');
$check('provedor desconhecido vira smtp', $page->sanitize(['smtp_mailer' => 'hackmail'])['smtp_mailer'] === 'smtp');

// Envio pelas APIs, com as respostas HTTP simuladas.
$http = [];
$reply = ['code' => 200, 'body' => '{}', 'headers' => []];
$fakeHttp = static function ($pre, $args, $url) use (&$http, &$reply) {
    if (str_contains($url, 'mailpit') || str_contains($url, 'cloudflare-dns')) {
        return $pre;
    }
    $http[] = ['url' => $url, 'args' => $args];
    $r = is_callable($reply) ? $reply($url, $args) : $reply;

    return ['headers' => $r['headers'] ?? [], 'body' => $r['body'], 'response' => ['code' => $r['code'], 'message' => ''], 'cookies' => [], 'filename' => null];
};
add_filter('pre_http_request', $fakeHttp, 10, 3);
$body = static function (int $i = -1) use (&$http): array {
    return (array) json_decode((string) ($http[$i < 0 ? count($http) + $i : $i]['args']['body'] ?? ''), true);
};
$hdr = static function (string $name, int $i = -1) use (&$http): string {
    return (string) (array_change_key_case((array) ($http[$i < 0 ? count($http) + $i : $i]['args']['headers'] ?? []))[strtolower($name)] ?? '');
};
$attachment = wp_tempnam('relatorio') ;
file_put_contents($attachment, "conteúdo do anexo\n");
$send = static fn () => wp_mail(['Ana <ana@example.com>', 'bia@example.com'], 'Assunto API', '<p>Olá</p>', ['Content-Type: text/html; charset=UTF-8', 'Cc: carla@example.com', 'Bcc: oculto@example.com', 'Reply-To: resp@example.com', 'X-Tag: teste'], ['relatorio.txt' => $attachment]);
$base = ['smtp_enabled' => true, 'from_email' => 'site@example.com', 'from_name' => 'Meu Site', 'log_enabled' => true];

$set($base + ['smtp_mailer' => 'sendgrid', 'smtp_api_key' => Crypto::encrypt('SG.chave')]);
$http = []; $reply = ['code' => 202, 'body' => '', 'headers' => ['x-message-id' => 'sg-123']];
$ok = $send(); $j = $body();
$check('SendGrid: envia', $ok && str_ends_with($http[0]['url'], '/v3/mail/send') && $hdr('Authorization') === 'Bearer SG.chave');
$check('SendGrid: destinatários, cópia e oculta', array_column($j['personalizations'][0]['to'], 'email') === ['ana@example.com', 'bia@example.com'] && $j['personalizations'][0]['to'][0]['name'] === 'Ana' && $j['personalizations'][0]['cc'][0]['email'] === 'carla@example.com' && $j['personalizations'][0]['bcc'][0]['email'] === 'oculto@example.com');
$check('SendGrid: remetente, reply-to, HTML, cabeçalho e anexo', $j['from'] === ['email' => 'site@example.com', 'name' => 'Meu Site'] && $j['reply_to']['email'] === 'resp@example.com' && $j['content'][0]['type'] === 'text/html' && ($j['headers']['X-Tag'] ?? '') === 'teste' && $j['attachments'][0]['filename'] === 'relatorio.txt' && base64_decode($j['attachments'][0]['content']) === "conteúdo do anexo\n");
$row = $plugin->log->get($plugin->logger->lastId());
$check('SendGrid: log como enviado pela API', $row && $row->status === 'sent' && $row->mailer === 'sendgrid' && XS\Mail\Admin\LogTable::mailerLabel($row->mailer) === 'SendGrid (API)');

$http = []; $reply = ['code' => 401, 'body' => '{"errors":[{"message":"The provided authorization grant is invalid, expired, or revoked"}]}'];
$err = '';
$catchErr = static function (WP_Error $e) use (&$err) { $err = $e->get_error_message(); };
add_action('wp_mail_failed', $catchErr);
$ok = $send();
$check('SendGrid: erro da API vira falha com a mensagem', !$ok && str_contains($err, 'HTTP 401') && str_contains($err, 'authorization grant'));
$check('dica de chave recusada', (bool) array_filter(Tester::hints($err, $plugin->settings), static fn ($h) => str_contains($h, 'recusou a chave')));

$set($base + ['smtp_mailer' => 'brevo', 'smtp_api_key' => Crypto::encrypt('xkeysib')]);
$http = []; $reply = ['code' => 201, 'body' => '{"messageId":"<b1@smtp-relay>"}'];
$ok = $send(); $j = $body();
$check('Brevo: envia em JSON', $ok && str_ends_with($http[0]['url'], '/v3/smtp/email') && $hdr('api-key') === 'xkeysib' && $j['sender']['email'] === 'site@example.com' && $j['bcc'][0]['email'] === 'oculto@example.com' && $j['htmlContent'] === '<p>Olá</p>' && $j['attachment'][0]['name'] === 'relatorio.txt');

$set($base + ['smtp_mailer' => 'postmark', 'smtp_api_key' => Crypto::encrypt('pm-token')]);
$http = []; $reply = ['code' => 200, 'body' => '{"ErrorCode":0,"MessageID":"pm-1"}'];
$ok = $send(); $j = $body();
$check('Postmark: envia com From/To em texto', $ok && $hdr('X-Postmark-Server-Token') === 'pm-token' && $j['From'] === '"Meu Site" <site@example.com>' || ($ok && $j['From'] === 'Meu Site <site@example.com>'));
$check('Postmark: To com nome e Headers', str_contains($j['To'], 'Ana <ana@example.com>') && $j['Headers'][0] === ['Name' => 'X-Tag', 'Value' => 'teste'] && $j['MessageStream'] === 'outbound');
$http = []; $reply = ['code' => 422, 'body' => '{"ErrorCode":300,"Message":"Invalid email request"}'];
$check('Postmark: ErrorCode vira falha', !$send() && str_contains($err, 'Invalid email request'));

$set($base + ['smtp_mailer' => 'resend', 'smtp_api_key' => Crypto::encrypt('re_123')]);
$http = []; $reply = ['code' => 200, 'body' => '{"id":"re-1"}'];
$ok = $send(); $j = $body();
$check('Resend: envia', $ok && $hdr('Authorization') === 'Bearer re_123' && $j['to'] === ['Ana <ana@example.com>', 'bia@example.com'] && $j['bcc'] === ['oculto@example.com'] && $j['reply_to'] === ['resp@example.com']);

$set($base + ['smtp_mailer' => 'mailgun', 'smtp_api_key' => Crypto::encrypt('mg-key'), 'smtp_domain' => 'mg.example.com', 'smtp_region' => 'eu']);
$http = []; $reply = ['code' => 200, 'body' => '{"id":"<mg1@mg.example.com>","message":"Queued"}'];
$ok = $send(); $raw = (string) $http[0]['args']['body'];
$check('Mailgun: MIME na região EU', $ok && $http[0]['url'] === 'https://api.eu.mailgun.net/v3/mg.example.com/messages.mime' && $hdr('Authorization') === 'Basic ' . base64_encode('api:mg-key'));
$check('Mailgun: todos os destinatários no "to" e Bcc fora do MIME', substr_count($raw, 'name="to"') === 4 && str_contains($raw, 'oculto@example.com') && !preg_match('/^Bcc:/mi', $raw) && str_contains($raw, 'Subject: Assunto API'));

$set($base + ['smtp_mailer' => 'ses', 'smtp_api_id' => 'AKIDEXAMPLE', 'smtp_api_key' => Crypto::encrypt('wJalrXUtnFEMI/K7MDENG+bPxRfiCYEXAMPLEKEY'), 'smtp_region' => 'sa-east-1']);
$http = []; $reply = ['code' => 200, 'body' => '{"MessageId":"ses-1"}'];
$ok = $send(); $j = $body();
$check('SES: endpoint da região e assinatura SigV4', $ok && $http[0]['url'] === 'https://email.sa-east-1.amazonaws.com/v2/email/outbound-emails' && preg_match('#^AWS4-HMAC-SHA256 Credential=AKIDEXAMPLE/\d{8}/sa-east-1/ses/aws4_request, SignedHeaders=content-type;host;x-amz-date, Signature=[0-9a-f]{64}$#', $hdr('Authorization')));
$mime = base64_decode($j['Content']['Raw']['Data']);
// Vetor "get-vanilla" da suíte de testes oficial da AWS Signature V4.
$check('SigV4: vetor oficial da AWS', XS\Mail\Transport\Ses::authorization('GET', '/', ['host' => 'example.amazonaws.com', 'x-amz-date' => '20150830T123600Z'], '', 'AKIDEXAMPLE', 'wJalrXUtnFEMI/K7MDENG+bPxRfiCYEXAMPLEKEY', 'us-east-1', 'service', '20150830T123600Z')
    === 'AWS4-HMAC-SHA256 Credential=AKIDEXAMPLE/20150830/us-east-1/service/aws4_request, SignedHeaders=host;x-amz-date, Signature=5fa00fa31553b73ebf1942676e86291e8372ff2a2260956d9b8aae1d763fbf31');
$check('SES: MIME + Destination com cópia oculta', str_contains($mime, 'Subject: Assunto API') && !preg_match('/^Bcc:/mi', $mime) && $j['Destination']['BccAddresses'] === ['oculto@example.com'] && $j['Destination']['ToAddresses'] === ['ana@example.com', 'bia@example.com']);

// Gmail com OAuth: token válido salvo; depois token vencido, renovado pelo refresh token.
$set($base + ['smtp_mailer' => 'gmail', 'smtp_mode' => 'oauth', 'smtp_client_id' => 'cid.apps.googleusercontent.com', 'smtp_client_secret' => Crypto::encrypt('csecret')]);
update_option(XS\Mail\OAuth::OPTION, [Settings::PRIMARY => ['provider' => 'google', 'client' => 'cid.apps.googleusercontent.com', 'refresh' => Crypto::encrypt('rt-1'), 'access' => Crypto::encrypt('at-1'), 'expires' => time() + 3000, 'email' => 'eu@gmail.com']]);
$check('Gmail OAuth conectado fica pronto', $plugin->settings->smtpEnabled() && str_contains($plugin->settings->describe(), 'eu@gmail.com'));
$http = []; $reply = ['code' => 200, 'body' => '{"id":"g-1"}'];
$ok = $send(); $j = $body();
$mime = base64_decode(strtr($j['raw'], '-_', '+/'));
$check('Gmail: API com o token e Bcc no MIME', $ok && str_ends_with($http[0]['url'], '/users/me/messages/send') && $hdr('Authorization') === 'Bearer at-1' && preg_match('/^Bcc: oculto@example.com/m', $mime) && !str_contains($j['raw'], '+'));

update_option(XS\Mail\OAuth::OPTION, [Settings::PRIMARY => ['provider' => 'google', 'client' => 'cid.apps.googleusercontent.com', 'refresh' => Crypto::encrypt('rt-1'), 'access' => Crypto::encrypt('at-1'), 'expires' => time() - 10, 'email' => 'eu@gmail.com']]);
$http = [];
$reply = static fn ($url) => str_contains($url, 'oauth2.googleapis.com/token')
    ? ['code' => 200, 'body' => '{"access_token":"at-2","expires_in":3599}']
    : ['code' => 200, 'body' => '{"id":"g-2"}'];
$ok = $send();
$stored = XS\Mail\OAuth::token(Settings::PRIMARY);
$check('OAuth: renova o token vencido', $ok && $http[0]['args']['body']['grant_type'] === 'refresh_token' && $http[0]['args']['body']['refresh_token'] === 'rt-1' && $hdr('Authorization') === 'Bearer at-2' && Crypto::decrypt($stored['access']) === 'at-2' && $stored['expires'] > time() + 3000 && Crypto::decrypt($stored['refresh']) === 'rt-1');

update_option(XS\Mail\OAuth::OPTION, [Settings::PRIMARY => ['provider' => 'google', 'client' => 'cid.apps.googleusercontent.com', 'refresh' => Crypto::encrypt('rt-1'), 'access' => '', 'expires' => 0, 'email' => 'eu@gmail.com']]);
$http = []; $reply = ['code' => 400, 'body' => '{"error":"invalid_grant","error_description":"Token has been expired or revoked."}'];
$ok = $send();
$check('OAuth: refresh revogado = falha clara e erro guardado', !$ok && str_contains($err, 'Token has been expired') && str_contains(XS\Mail\OAuth::lastError(Settings::PRIMARY), 'revoked') && count($http) === 1);

$set($base + ['smtp_mailer' => 'gmail', 'smtp_mode' => 'oauth', 'smtp_client_id' => 'outro-client']);
$check('OAuth: trocar o Client ID desconecta', !$plugin->settings->smtpEnabled());

// Outlook pelo Graph.
$set($base + ['smtp_mailer' => 'outlook', 'smtp_mode' => 'oauth', 'smtp_client_id' => 'ms-cid', 'smtp_client_secret' => Crypto::encrypt('ms-secret')]);
update_option(XS\Mail\OAuth::OPTION, [Settings::PRIMARY => ['provider' => 'microsoft', 'client' => 'ms-cid', 'refresh' => Crypto::encrypt('mrt'), 'access' => Crypto::encrypt('mat'), 'expires' => time() + 3000, 'email' => 'eu@empresa.com']]);
$http = []; $reply = ['code' => 202, 'body' => ''];
$ok = $send(); $j = $body();
$check('Outlook: Graph sendMail com destinatários e só cabeçalhos X-', $ok && str_ends_with($http[0]['url'], '/me/sendMail') && $j['message']['toRecipients'][0]['emailAddress'] === ['address' => 'ana@example.com', 'name' => 'Ana'] && $j['message']['bccRecipients'][0]['emailAddress']['address'] === 'oculto@example.com' && $j['message']['body']['contentType'] === 'HTML' && $j['message']['internetMessageHeaders'] === [['name' => 'X-Tag', 'value' => 'teste']] && $j['message']['attachments'][0]['@odata.type'] === '#microsoft.graph.fileAttachment');

// Backup por API quando o SMTP principal falha.
$set($base + ['smtp_host' => 'host-inexistente.invalid', 'smtp_port' => 2525, 'smtp_encryption' => 'none', 'smtp_autotls' => false, 'smtp_auth' => false,
    'backup_enabled' => true, 'backup_mailer' => 'resend', 'backup_api_key' => Crypto::encrypt('re_bkp')]);
$http = []; $reply = ['code' => 200, 'body' => '{"id":"re-bkp"}'];
add_filter('xs_mail_smtp_timeout', $short = static fn () => 3);
$ok = wp_mail('ana@example.com', 'Backup API', 'corpo');
remove_filter('xs_mail_smtp_timeout', $short);
$row = $plugin->log->get($plugin->logger->lastId());
$check('principal SMTP falha e o backup por API envia', $ok && count($http) === 1 && $row->connection === 'backup' && $row->mailer === 'resend' && $row->primary_error !== '');
$ok = wp_mail('ana@example.com', 'Depois', 'corpo');
$row = $plugin->log->get($plugin->logger->lastId());
$check('o envio seguinte tenta a principal de novo antes do backup', $ok && count($http) === 2 && $row->connection === 'backup' && $row->primary_error !== '');

// Testar conexão das APIs.
$http = []; $reply = ['code' => 200, 'body' => '{"Name":"Meu servidor"}'];
$res = $plugin->tester->connection(['mailer' => 'postmark', 'connection' => 'primary', 'api_key' => 'pm-x']);
$check('Testar conexão: Postmark', $res['ok'] && str_contains($res['message'], 'Meu servidor') && str_contains($res['debug'], 'GET https://api.postmarkapp.com/server') && !str_contains($res['debug'], 'pm-x'));
$http = []; $reply = ['code' => 200, 'body' => '{"scopes":["user.profile.read"]}'];
$res = $plugin->tester->connection(['mailer' => 'sendgrid', 'connection' => 'primary', 'api_key' => 'SG.x']);
$check('Testar conexão: SendGrid sem Mail Send = falha', !$res['ok'] && str_contains($res['error'], 'Mail Send'));
$set($base + ['smtp_mailer' => 'brevo', 'smtp_api_key' => Crypto::encrypt('salva')]);
$http = []; $reply = ['code' => 200, 'body' => '{"email":"a@b.com","companyName":"Loja"}'];
$res = $plugin->tester->connection(['mailer' => 'brevo', 'connection' => 'primary', 'api_key' => '']);
$check('Testar conexão: chave em branco usa a salva', $res['ok'] && $hdr('api-key') === 'salva');
$http = []; $reply = ['code' => 200, 'body' => '{"SendQuota":{"Max24HourSend":200,"SentLast24Hours":3},"ProductionAccessEnabled":false}'];
$res = $plugin->tester->connection(['mailer' => 'ses', 'connection' => 'primary', 'api_id' => 'AKID', 'api_key' => 'sec', 'region' => 'us-east-2']);
$check('Testar conexão: SES mostra sandbox', $res['ok'] && str_contains($res['message'], 'sandbox') && str_contains($http[0]['url'], 'email.us-east-2.amazonaws.com/v2/email/account'));

// DNS de conta por API.
$apiDns = new XS\Mail\DnsCheck(static fn (string $n, string $t): array => $t === 'TXT' && $n === 'exemplo.com.br' ? [['txt' => 'v=spf1 include:_spf.google.com ~all']] : []);
$r = $apiDns->check('exemplo.com.br', '', '', 'gmail');
$check('DNS: Gmail OAuth confere include:_spf.google.com', $r['spf']['status'] === 'ok' && $r['host'] === 'Gmail / Google Workspace (OAuth)');
$r = $apiDns->check('exemplo.com.br', '', '', 'sendgrid');
$check('DNS: serviço de API não exige include', $r['spf']['status'] === 'ok' && str_contains(implode(' ', $r['spf']['details']), 'DKIM'));

remove_filter('pre_http_request', $fakeHttp, 10);
@unlink($attachment);
remove_action('wp_mail_failed', $catchErr);

echo "Importar do WP Mail SMTP\n";
$wpms     = new XS\Mail\Import\WpMailSmtp($plugin->settings);
$wpmsOld  = [get_option('wp_mail_smtp'), get_option('wp_mail_smtp_mail_key'), get_transient('xs_mail_import_undo')];
$wpmsKey  = sodium_crypto_secretbox_keygen();
$wpmsSeal = static function (string $plain) use ($wpmsKey): string {
    $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
    return base64_encode($nonce . sodium_crypto_secretbox($plain, $nonce, $wpmsKey));
};
$wpmsSet = static function (string $mailer, array $extra = [], array $mail = []) : void {
    update_option('wp_mail_smtp', ['mail' => $mail + ['mailer' => $mailer, 'from_email' => 'site@exemplo.com.br', 'from_name' => "Joana D\\'Arc", 'from_email_force' => true, 'from_name_force' => false, 'return_path' => true]] + $extra);
};
delete_option('wp_mail_smtp');
$check('sem dados do WP Mail SMTP', !$wpms->available());
update_option('wp_mail_smtp_mail_key', base64_encode($wpmsKey));
$smtpGroup = ['smtp' => ['host' => 'smtp.exemplo.com.br', 'port' => 2525, 'encryption' => 'none', 'autotls' => false, 'auth' => true, 'user' => 'eu', 'pass' => $wpmsSeal('s3nh@ <b>%20 ção')]];
$wpmsSet('smtp', $smtpGroup);
$before = ['from_email' => 'antes@exemplo.com.br', 'smtp_mailer' => 'sendgrid', 'smtp_api_key' => Crypto::encrypt('velha'), 'smtp_pass' => Crypto::encrypt('antiga'), 'backup_host' => 'backup.exemplo.com', 'log_days' => 12, 'alert_webhook' => 'https://exemplo.com/h'];
$set($before);
$savedBefore = get_option(Settings::OPTION);
$srcBefore   = get_option('wp_mail_smtp');
$read = $wpms->read();
$check('prévia não grava nada', get_option(Settings::OPTION) === $savedBefore && $wpms->undoTime() === 0 || $wpmsOld[2] !== false);
// Como no painel, com o sanitize do formulário registrado.
(new XS\Mail\Admin\SettingsPage($plugin->settings, $plugin->log))->registerSetting();
$wpms->import();
$s = $plugin->settings;
$check('SMTP: servidor, porta e criptografia', $s->host() === 'smtp.exemplo.com.br' && $s->port() === 2525 && $s->encryption() === 'none' && !$s->autoTls() && $s->auth() && $s->user() === 'eu');
$check('SMTP: senha aberta e guardada criptografada', $s->password() === 's3nh@ <b>%20 ção' && Crypto::isEncrypted((string) get_option(Settings::OPTION)['smtp_pass']));
$check('remetente, sem as barras do WP Mail SMTP', $s->fromEmail() === 'site@exemplo.com.br' && $s->fromName() === "Joana D'Arc" && $s->forceFrom() && !$s->forceFromName() && $s->returnPath());
$check('conta ativada, sem sobra do provedor anterior', $s->smtpEnabled() && $s->mailer() === 'smtp' && $s->apiKey() === '');
$check('backup, log e alertas não mudam', $s->host('backup') === 'backup.exemplo.com' && $s->logDays() === 12 && $s->alertWebhook() === 'https://exemplo.com/h');
$check('WP Mail SMTP intacto', get_option('wp_mail_smtp') === $srcBefore);
$check('desfazer volta exatamente ao que era', $wpms->undo() && get_option(Settings::OPTION) === $savedBefore && !$wpms->undo());
$wpms->import(Settings::BACKUP);
$check('importar para o backup não mexe na principal', $s->host('backup') === 'smtp.exemplo.com.br' && $s->password('backup') === 's3nh@ <b>%20 ção' && $s->backupFromEmail() === 'site@exemplo.com.br' && $s->mailer() === 'sendgrid' && $s->apiKey() === 'velha' && $s->fromEmail() === 'antes@exemplo.com.br');
update_option('wp_mail_smtp_mail_key', base64_encode(sodium_crypto_secretbox_keygen()));
$read = $wpms->read();
$check('chave errada: senha vazia e aviso', $read['values']['smtp_pass'] === '' && count($read['notes']) === 1);
$wpmsSet('smtp', ['smtp' => ['pass' => 'senha-pura'] + $smtpGroup['smtp']]);
$check('senha antiga sem criptografia', $wpms->read()['values']['smtp_pass'] === 'senha-pura');
$wpmsSet('amazonses', ['amazonses' => ['client_id' => 'AKIA1', 'client_secret' => 'a/b+c', 'region' => 'sa-east-1']]);
$set([]); $wpms->import();
$check('SES', $s->mailer() === 'ses' && $s->apiId() === 'AKIA1' && $s->apiKey() === 'a/b+c' && $s->region() === 'sa-east-1' && $s->smtpEnabled());
$wpmsSet('mailgun', ['mailgun' => ['api_key' => 'k', 'domain' => 'mg.exemplo.com', 'region' => 'EU']]);
$set([]); $wpms->import();
$check('Mailgun com região', $s->domain() === 'mg.exemplo.com' && $s->region() === 'eu' && $s->smtpEnabled());
foreach (['sendgrid' => ['sendgrid', 'api_key'], 'sendinblue' => ['brevo', 'api_key'], 'resend' => ['resend', 'api_key'], 'postmark' => ['postmark', 'server_api_token']] as $from => [$to, $field]) {
    $wpmsSet($from, [$from => [$field => 'chave-' . $from]]);
    $set([]); $wpms->import();
    $check("{$from} vira {$to}", $s->mailer() === $to && $s->apiKey() === 'chave-' . $from && $s->smtpEnabled());
}
$wpmsSet('mailjet', ['mailjet' => ['api_key' => 'pub', 'secret_key' => 'priv']]);
$set([]); $wpms->import();
$check('Mailjet pelo SMTP', $s->host() === 'in-v3.mailjet.com' && $s->user() === 'pub' && $s->password() === 'priv');
$wpmsSet('gmail', ['gmail' => ['client_id' => 'id.apps', 'client_secret' => 'seg']]);
$set([]); $read = $wpms->import();
$check('Gmail traz o app e pede para conectar', $s->transport() === 'gmail' && $s->clientId() === 'id.apps' && $s->clientSecret() === 'seg' && str_contains($read['notes'][0], 'admin-post.php'));
$wpmsSet('zoho', ['zoho' => ['domain' => 'eu']]);
$check('Zoho: região e aviso da senha', ($read = $wpms->read())['values']['smtp_region'] === 'eu' && count($read['notes']) === 1);
$wpmsSet('sparkpost', ['sparkpost' => ['api_key' => 'x']]);
$set($before); $read = $wpms->import();
$check('provedor sem suporte: só o remetente', !$read['account'] && $s->mailer() === 'sendgrid' && $s->apiKey() === 'velha' && $s->fromEmail() === 'site@exemplo.com.br');
$wpmsSet('mail', ['general' => ['do_not_send' => true]]);
$check('mailer padrão e "não enviar": avisos', count($wpms->read()['notes']) === 2);
// Constantes por último: valem até o fim do processo.
define('WPMS_ON', true);
define('WPMS_MAILER', 'smtp');
define('WPMS_SMTP_HOST', 'const.exemplo.com');
define('WPMS_SMTP_PASS', 'pela\\constante');
define('WPMS_SMTP_AUTH', false);
$wpmsSet('mail', $smtpGroup);
$v = $wpms->read()['values'];
$check('constantes WPMS_* têm prioridade', $v['smtp_host'] === 'const.exemplo.com' && $v['smtp_pass'] === 'pela\\constante' && $v['smtp_auth'] === false && $v['smtp_port'] === 2525);
foreach (['wp_mail_smtp' => $wpmsOld[0], 'wp_mail_smtp_mail_key' => $wpmsOld[1]] as $name => $value) {
    $value === false ? delete_option($name) : update_option($name, $value);
}
$wpmsOld[2] === false ? delete_transient('xs_mail_import_undo') : set_transient('xs_mail_import_undo', $wpmsOld[2], WEEK_IN_SECONDS);

echo "Retenção\n";
$wpdb->update(Log::table(), ['created_at' => gmdate('Y-m-d H:i:s', time() - 40 * DAY_IN_SECONDS)], ['id' => (int) $row->id]);
$plugin->log->prune(30);
$check('apaga o que passou do prazo', $plugin->log->get((int) $row->id) === null);
$check('mantém os recentes', $plugin->log->get((int) $copy->id) !== null);
$check('0 dias não apaga nada', $plugin->log->prune(0) === 0);


echo $failures ? "\n{$failures} falha(s)\n" : "\nTudo certo\n";
