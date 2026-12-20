# Como contribuir

Obrigado pelo interesse no XS Mail. Relatos de bugs, sugestões e pull requests são bem-vindos.

## Relatar um bug

Abra uma [issue](https://github.com/Zullus/xsmail-plugin/issues) com:

- versões do WordPress, do PHP e do XS Mail;
- provedor configurado (SMTP, Gmail, SES…) e se o envio foi pela conta principal ou de backup;
- o que você esperava e o que aconteceu, com o erro do log ou a saída de `wp xs-mail test`.

**Nunca publique senhas, chaves de API, tokens, salts ou endereços de e-mail reais.** A saída do teste já oculta usuário e senha, mas confira antes de colar.

## Falha de segurança

Não abra issue pública. Use o [aviso privado de vulnerabilidade](https://github.com/Zullus/xsmail-plugin/security/advisories/new) do GitHub.

## Ambiente de desenvolvimento

É preciso Docker com o Compose. O ambiente sobe WordPress, MariaDB e [Mailpit](https://mailpit.axllent.org/), e nada sai para a internet:

```
dev/wp.sh up       # WordPress em http://localhost:8081/wp-admin (admin / admin)
dev/wp.sh test     # roda dev/tests/unit.php
dev/wp.sh down     # para (mantém os dados)
dev/wp.sh reset    # apaga tudo
```

A caixa de entrada do Mailpit fica em http://localhost:8026. As portas mudam com `WP_PORT` e `MAILPIT_PORT`.

## Pull requests

1. Crie um branch a partir do `main`.
2. Siga o padrão do código: PHP 8.2 com `declare(strict_types=1)`, namespace `XS\Mail`, PSR-12, textos da interface em pt-BR com o text domain `xs-mail`.
3. Acrescente ou ajuste os testes em `dev/tests/unit.php` e rode `dev/wp.sh test`. Os testes de provedores simulam o HTTP: não use credenciais reais.
4. Se mudar textos da interface, atualize `languages/xs-mail.pot` (`wp i18n make-pot . languages/xs-mail.pot`).
5. Descreva o que mudou e como testar. Mensagens de commit curtas, no formato `tipo: descrição` (`feat`, `fix`, `ui`, `docs`, `dev`).

Ao enviar uma contribuição, você concorda em licenciá-la sob a [GPL-2.0-or-later](LICENSE), a mesma licença do projeto.
