=== XS Mail ===
Contributors: zullus
Tags: smtp, email, wp_mail, gmail, log
Requires at least: 6.8
Tested up to: 7.2
Requires PHP: 8.2
Stable tag: 0.7.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/old-licenses/gpl-2.0.html

Envia os e-mails do WordPress por SMTP ou pela API dos provedores, com conta de backup, e-mail de teste com diagnóstico, alertas e log.

== Description ==

O XS Mail troca o transporte do `wp_mail()` sem substituir a função: o WordPress continua montando a mensagem e o plugin só decide por onde ela sai.

* **Provedores:** SMTP genérico (com predefinições de Yahoo, iCloud, Microsoft 365, Hostinger, Locaweb, Titan, Uni5, Mailjet, SMTP2GO e outros), Gmail / Google Workspace e Outlook / Microsoft 365 por OAuth ou senha de app, Zoho Mail, Amazon SES, SendGrid, Mailgun, Brevo, Postmark e Resend.
* **Remetente fixo:** e-mail e nome, com opção de forçar e Return-Path igual ao remetente.
* **Conta de backup:** uma segunda conta usada automaticamente quando o envio pela principal falha.
* **Nova tentativa automática** quando a conexão cai antes de a mensagem ser transmitida.
* **E-mail de teste com diagnóstico:** mostra a conversa SMTP, com usuário e senha ocultos, e dicas em português para os erros comuns.
* **Testar conexão** sem salvar e sem enviar e-mail.
* **Verificação do domínio:** SPF, DKIM e DMARC do remetente, com o que corrigir.
* **Alertas de falha** por e-mail e webhook (Slack, Discord, Google Chat, n8n e outros), com limite de frequência.
* **Log de e-mails** em tabela própria, com filtros, prévia, reenviar, excluir e retenção configurável.
* **Importar do WP Mail SMTP**, com prévia e "Desfazer" por 7 dias.
* **Senhas e chaves criptografadas** no banco (libsodium) e constantes no `wp-config.php` com prioridade sobre o painel.
* **WP-CLI:** `wp xs-mail config`, `test`, `dns`, `log`, `import` e `prune`.

O código-fonte, as instruções de desenvolvimento e o rastreador de bugs ficam em [github.com/Zullus/xsmail-plugin](https://github.com/Zullus/xsmail-plugin).

= Serviços externos =

O plugin só se comunica com serviços externos que você configurar, e apenas para a finalidade indicada:

* **Provedor de envio escolhido** (Google, Microsoft, Zoho, Amazon SES, SendGrid, Mailgun, Brevo, Postmark, Resend ou o servidor SMTP informado): recebe as mensagens enviadas pelo site e, no OAuth, os dados de autorização. Vale a política de privacidade de cada provedor.
* **Cloudflare DNS-over-HTTPS** (`cloudflare-dns.com`): consultado só quando você usa a verificação do domínio, para ler os registros SPF, DKIM e DMARC públicos do domínio do remetente. Pode ser trocado ou desligado pelo filtro `xs_mail_doh_url`. [Política de privacidade](https://www.cloudflare.com/privacypolicy/).
* **Webhook de alerta:** a URL que você informar recebe o resumo das falhas de envio.

== Installation ==

1. Em **Plugins → Adicionar plugin → Enviar plugin**, envie o zip e ative o XS Mail.
2. Abra **E-mails → Configurações**, escolha o provedor na aba **Conta principal** e clique em **Testar conexão**.
3. Na aba **Teste**, envie um e-mail para confirmar a entrega.

Requer a extensão `sodium` do PHP, presente por padrão desde o PHP 7.2.

== Frequently Asked Questions ==

= Posso usar junto com o WP Mail SMTP? =

Importe a configuração em **Ferramentas → Importar do WP Mail SMTP** e depois desative o WP Mail SMTP. Com os dois ativos, só um deles envia cada e-mail.

= Onde ficam as senhas? =

Criptografadas no banco com uma chave derivada das salts do `wp-config.php`. Se preferir, defina as constantes `XS_MAIL_*` no `wp-config.php`: elas têm prioridade e não vão para o banco. Trocar as salts exige digitar as senhas de novo.

= O log guarda o conteúdo dos e-mails? =

Só se a opção "Guardar o conteúdo" estiver ligada. O conteúdo pode incluir dados pessoais e links de redefinição de senha, então ajuste a retenção conforme a sua política.

== Changelog ==

= 0.7.0 =
* Importar a configuração do WP Mail SMTP, pelo painel e pelo WP-CLI, com "Desfazer" por 7 dias.

= 0.6.0 =
* Nova tentativa automática quando a conexão cai antes da transmissão.

= 0.5.3 =
* Ícones coloridos nas abas e nos provedores.

= 0.5.2 =
* Aviso quando o Client ID é um e-mail, com sugestão de senha de app.

= 0.5.1 =
* "Testar conexão" avisa quando há alterações não salvas.

= 0.5.0 =
* Provedores populares: Gmail, Outlook, Zoho, Amazon SES, SendGrid, Mailgun, Brevo, Postmark e Resend.

= 0.4.0 =
* Alertas de falha por e-mail e webhook.

= 0.3.0 =
* Verificação de SPF, DKIM e DMARC do domínio.

= 0.2.0 =
* Conta de backup e "Testar conexão".

= 0.1.0 =
* Primeira versão: SMTP, remetente, e-mail de teste e log de envios.

== Upgrade Notice ==

= 0.7.0 =
Permite importar a configuração do WP Mail SMTP.
