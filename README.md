# XS Mail

Plugin WordPress que envia os e-mails do site por SMTP ou pela API dos provedores mais usados (Gmail, Outlook/Microsoft 365, Amazon SES, SendGrid, Mailgun, Brevo, Postmark, Resend, Zoho), com remetente fixo, conta de backup, e-mail de teste com diagnóstico, alertas de falha e log de envios.

Requer WordPress 6.8+ e PHP 8.2+ (com a extensão sodium, padrão desde o PHP 7.2).

Código livre sob a licença [GPL-2.0-or-later](LICENSE).

## Instalação

1. Baixe o zip da [última versão](https://github.com/Zullus/xsmail-plugin/releases) ou gere um a partir do código:

   ```
   git archive --format=zip --prefix=xs-mail/ -o xs-mail.zip HEAD
   ```

   O `git archive` respeita o `.gitattributes` e deixa de fora o ambiente de desenvolvimento.
2. No painel do WordPress, vá em **Plugins → Adicionar plugin → Enviar plugin**, escolha o zip e ative.
3. Configure em **E-mails → Configurações** e envie um e-mail pela aba **Teste**.

Vindo do WP Mail SMTP, use **Ferramentas → Importar do WP Mail SMTP** antes de desativá-lo.

## O que faz

- **Provedor por conta** (principal e backup), escolhido em cartões na tela:

  | Provedor | Como envia | O que pede |
  |---|---|---|
  | Outro SMTP | SMTP | host, porta, criptografia, usuário e senha. "Preencher com…" traz Yahoo, iCloud, Microsoft 365, Hostinger, Locaweb, Titan, Uni5, SES (SMTP), Mailjet, SMTP2GO e Brevo (SMTP) |
  | Gmail / Google Workspace | **OAuth** + API do Gmail (`gmail.send`) ou SMTP com senha de app | Client ID e secret de um app do Google Cloud (passo a passo na tela) |
  | Outlook / Microsoft 365 | **OAuth** + Microsoft Graph (`Mail.Send`) ou SMTP (`smtp.office365.com`) | Client ID, secret e tenant de um app do Microsoft Entra (passo a passo na tela) |
  | Zoho Mail | SMTP (`smtp`/`smtppro.zoho.<região>`:465) | região, tipo de conta, usuário e senha |
  | Amazon SES | API v2 (`SendEmail` com MIME, assinatura SigV4) | Access key ID, secret e região |
  | SendGrid, Brevo, Postmark, Resend | API JSON | chave/token da API |
  | Mailgun | API (`messages.mime`) | chave, domínio e região (EUA/Europa) |

  Nas APIs o PHPMailer continua montando a mensagem (anexos, HTML, cabeçalhos, cópias); o plugin só troca o transporte ("Mailer" `xsmail` no `MailCatcher`). O OAuth guarda o refresh token criptografado (opção `xs_mail_oauth`), renova o access token sozinho e mostra na tela quando o acesso foi revogado. A URI de redirecionamento é `wp-admin/admin-post.php` (sem parâmetros) e exige HTTPS fora de localhost.
- **SMTP genérico** via `phpmailer_init`: host, porta, criptografia (nenhuma / SSL / TLS), TLS automático e autenticação. O `wp_mail()` não é substituído: o WordPress monta a mensagem e o plugin só troca o transporte.
- **Remetente**: e-mail e nome, com "Forçar" (sem forçar, só substitui o padrão `wordpress@dominio` / "WordPress"), e Return-Path igual ao remetente.
- **E-mail de teste** (aba Teste e `wp xs-mail test`): mostra a conversa SMTP (`SMTPDebug`) com usuário e senha ocultos e dicas em português para os erros comuns.
- **Senhas, chaves de API e client secrets criptografados** no banco (libsodium, chave derivada de `wp_salt('auth')`). Trocar as salts do `wp-config.php` exige digitar a senha de novo.
- **Constantes no `wp-config.php`** com prioridade sobre o painel (o campo aparece travado).
- **Conta de backup** (aba Backup): uma segunda conta SMTP com servidor, usuário, senha e remetente próprios, usada automaticamente quando o envio pela principal falha. O log mostra que o e-mail saiu pelo backup e o erro da principal. O teste pode ser feito em modo automático, só pela principal ou só pelo backup.
- **Nova tentativa automática**: se a conexão cair antes de o e-mail começar a ser transmitido (servidor fora do ar por um instante, STARTTLS interrompido), tenta de novo até 2 vezes (0,5 s e 1,5 s depois) antes de usar o backup ou registrar a falha. Não repete com senha recusada, quando a espera já passou de 10 s ou depois que a mensagem pode ter sido recebida, para não entregar em dobro.
- **Testar conexão** nas abas Conta principal e Backup: no SMTP conecta e autentica com os valores do formulário; nas APIs confere a chave (permissão de envio no SendGrid, sandbox/cota no SES, domínio no Mailgun…); no OAuth renova o acesso. Sem salvar e sem enviar e-mail.
- **Verificação do domínio** (aba Domínio e `wp xs-mail dns`): consulta SPF, DKIM e DMARC do domínio do remetente de cada conta. Confere se o servidor SMTP está autorizado no SPF (seguindo include/a/mx e o limite de 10 consultas), procura o DKIM pelos seletores comuns ou pelo informado (e o tamanho da chave) e avalia a política do DMARC, com o que corrigir. Usa DNS-over-HTTPS (Cloudflare, filtro `xs_mail_doh_url`; `false` usa o DNS do servidor). Verifica a configuração publicada, não a entrega.
- **Alertas de falha** (aba Geral): por e-mail (destinatários separados por vírgula; vazio = administrador) e/ou webhook (Slack, Discord, Google Chat, n8n…, POST JSON com `text`/`content` e a lista de falhas). No máximo um alerta a cada N minutos (padrão 30): as falhas do intervalo chegam juntas no próximo. Opcionalmente avisa quando o backup assumiu. O alerta por e-mail sai pela principal, depois pelo backup e, por último, pela função mail() do PHP; falha do próprio alerta não gera outro. Botão "Enviar alerta de teste".
- **Log de e-mails** em tabela própria (`{prefix}xs_mail_log`): situação, erro, destinatários, assunto, corpo, cabeçalhos, anexos, remetente efetivo, transporte e origem (qual plugin/tema chamou o `wp_mail`). Tela com filtros (situação, período, busca), detalhes com prévia do HTML isolada, reenviar, excluir (individual e em massa) e retenção configurável com limpeza diária por cron. Contador de falhas novas no menu.
- **Importar do WP Mail SMTP** (aba Ferramentas e `wp xs-mail import`): copia conta de envio (com a senha, que é descriptografada e guardada com a chave do XS Mail) e remetente para a conta principal ou de backup, com prévia e "Desfazer" por 7 dias. Lê o banco e as constantes `WPMS_*`, então funciona com o WP Mail SMTP desativado ou removido, e não altera nada dele. Vêm: Outro SMTP, SES, SendGrid, Mailgun, Brevo, Postmark, Resend e Mailjet (pelo SMTP). Gmail e Outlook trazem o app OAuth, mas a conta precisa ser conectada de novo; Zoho pede a senha. Não vêm: log, alertas, contas adicionais e roteamento da versão Pro, nem provedores que o XS Mail não tem (nesse caso, só o remetente).

## Telas

- **E-mails → Log**: listagem, filtros e ações.
- **E-mails → Configurações**: abas Geral (remetente, log e alertas), Conta principal, Backup, Teste, Domínio e Ferramentas (importar do WP Mail SMTP, constantes, esvaziar o log, WP-CLI).

## Constantes

| Constante | Opção |
|---|---|
| `XS_MAIL_SMTP_ENABLED` | ativar SMTP (bool) |
| `XS_MAIL_SMTP_HOST` | servidor |
| `XS_MAIL_SMTP_PORT` | porta |
| `XS_MAIL_SMTP_ENCRYPTION` | `none`, `ssl` ou `tls` |
| `XS_MAIL_SMTP_AUTOTLS` | STARTTLS automático quando a criptografia é `none` |
| `XS_MAIL_SMTP_AUTH` | exige usuário/senha |
| `XS_MAIL_SMTP_USER` | usuário |
| `XS_MAIL_SMTP_PASS` | senha (texto puro, não vai para o banco) |
| `XS_MAIL_FROM_EMAIL` / `XS_MAIL_FROM_NAME` | remetente |
| `XS_MAIL_FORCE_FROM` / `XS_MAIL_FORCE_FROM_NAME` | forçar remetente |
| `XS_MAIL_RETURN_PATH` | Return-Path = remetente |
| `XS_MAIL_LOG` / `XS_MAIL_LOG_BODY` | registrar e-mails / guardar o conteúdo |
| `XS_MAIL_LOG_DAYS` | retenção do log em dias (0 = para sempre) |
| `XS_MAIL_ALERTS`, `XS_MAIL_ALERT_TO`, `XS_MAIL_ALERT_WEBHOOK`, `XS_MAIL_ALERT_INTERVAL`, `XS_MAIL_ALERT_BACKUP` | alertas de falha |
| `XS_MAIL_SMTP_MAILER` | provedor: `smtp`, `gmail`, `outlook`, `zoho`, `ses`, `sendgrid`, `mailgun`, `brevo`, `postmark`, `resend` |
| `XS_MAIL_SMTP_MODE` | Gmail/Outlook: `oauth` ou `smtp`; Zoho: `pro` ou `personal` |
| `XS_MAIL_SMTP_REGION` | SES (`us-east-1`…), Mailgun (`us`, `eu`) ou Zoho (`com`, `eu`, `in`…) |
| `XS_MAIL_SMTP_API_ID` / `XS_MAIL_SMTP_API_KEY` | Access key ID do SES / chave ou token da API |
| `XS_MAIL_SMTP_DOMAIN` | domínio de envio do Mailgun |
| `XS_MAIL_SMTP_CLIENT_ID` / `XS_MAIL_SMTP_CLIENT_SECRET` / `XS_MAIL_SMTP_TENANT` | app OAuth (tenant só na Microsoft) |
| `XS_MAIL_BACKUP_ENABLED`, `_MAILER`, `_MODE`, `_REGION`, `_API_ID`, `_API_KEY`, `_DOMAIN`, `_CLIENT_ID`, `_CLIENT_SECRET`, `_TENANT`, `_HOST`, `_PORT`, `_ENCRYPTION`, `_AUTOTLS`, `_AUTH`, `_USER`, `_PASS`, `_FROM_EMAIL`, `_FROM_NAME` | conta de backup (mesmo significado das da principal) |

```php
define('XS_MAIL_SMTP_ENABLED', true);
define('XS_MAIL_SMTP_HOST', 'smtp.exemplo.com.br');
define('XS_MAIL_SMTP_PORT', 587);
define('XS_MAIL_SMTP_ENCRYPTION', 'tls');
define('XS_MAIL_SMTP_AUTH', true);
define('XS_MAIL_SMTP_USER', 'contato@exemplo.com.br');
define('XS_MAIL_SMTP_PASS', 'senha');
define('XS_MAIL_FROM_EMAIL', 'contato@exemplo.com.br');
define('XS_MAIL_FORCE_FROM', true);

// Ou por API, ex.: Amazon SES
define('XS_MAIL_SMTP_MAILER', 'ses');
define('XS_MAIL_SMTP_API_ID', 'AKIA…');
define('XS_MAIL_SMTP_API_KEY', 'chave-secreta');
define('XS_MAIL_SMTP_REGION', 'sa-east-1');
```

## Hooks

- `xs_mail_phpmailer` (action, `$phpmailer`, `$settings`): ajustes finos depois da configuração do SMTP (ex.: `SMTPOptions` para certificado autoassinado).
- `xs_mail_retries` (filtro): quantas novas tentativas de conexão fazer (padrão 2; 0 desliga).
- `xs_mail_backup_phpmailer` (action): o mesmo, antes do envio pela conta de backup.
- `xs_mail_alerts_enabled` (filter): `false` suspende os alertas (o e-mail de teste já faz isso).
- `xs_mail_doh_url` (filter): serviço DNS-over-HTTPS da verificação do domínio; `false` usa o DNS do servidor.
- `xs_mail_smtp_timeout` (filter, padrão 20 s) e `xs_mail_api_timeout` (filter, padrão 30 s).
- `xs_mail_postmark_stream` (filter, padrão `outbound`): Message Stream do Postmark.
- `xs_mail_graph_save_sent` (filter, padrão `true`): guardar em Itens Enviados no envio pelo Microsoft Graph.
- `xs_mail_log_days` (filter): retenção usada pela limpeza diária.

## WP-CLI

```
wp xs-mail config                     # configuração efetiva e de onde vem cada valor
wp xs-mail test voce@exemplo.com.br   # envia o teste e mostra a conversa SMTP
wp xs-mail test voce@exemplo.com.br --connection=backup
wp xs-mail dns [--selector=mail]       # SPF, DKIM e DMARC do remetente
wp xs-mail log --status=failed
wp xs-mail import [--account=backup] [--dry-run] [--undo]
wp xs-mail prune
```

## Desenvolvimento

O ambiente de teste fica em `dev/docker-compose.yml`: WordPress + MariaDB + [Mailpit](https://mailpit.axllent.org/) (servidor SMTP de teste, nada sai para a internet). Na primeira subida, o serviço `setup` instala o WordPress, ativa o plugin e aponta o SMTP para o Mailpit.

```
dev/wp.sh up       # ou: docker compose -f dev/docker-compose.yml -p xs-mail up -d
dev/wp.sh test     # testes em dev/tests/unit.php, com envios reais pelo Mailpit
dev/wp.sh down     # para (mantém os dados)
dev/wp.sh reset    # apaga tudo para recomeçar do zero
```

- WordPress: http://localhost:8081/wp-admin — usuário `admin`, senha `admin`
- Caixa de entrada do Mailpit: http://localhost:8026
- Portas configuráveis com `WP_PORT` e `MAILPIT_PORT`.

O arquivo de tradução base fica em `languages/xs-mail.pot` (textos-fonte em pt-BR, text domain `xs-mail`).

## Contribuir

Relatos de bugs, sugestões e pull requests são bem-vindos. Veja o [CONTRIBUTING.md](CONTRIBUTING.md) e abra uma [issue](https://github.com/Zullus/xsmail-plugin/issues).

## Licença

XS Mail é software livre: você pode redistribuí-lo e modificá-lo nos termos da GNU General Public License, versão 2 ou (a seu critério) qualquer versão posterior. O texto completo está em [LICENSE](LICENSE).

Copyright (C) 2026 Edson Santos.
