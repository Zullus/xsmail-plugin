#!/bin/sh
# Instala o WordPress na primeira subida (roda no container "setup" do docker-compose).
set -e
URL="${WP_URL:-http://localhost:8081}"

# Espera o container do WordPress copiar os arquivos e criar o wp-config.php.
for _ in $(seq 1 90); do
  [ -f /var/www/html/wp-config.php ] && break
  sleep 2
done

if wp plugin is-active xs-mail 2>/dev/null; then
  echo "WordPress já instalado: $URL/wp-admin (admin / admin)"
  exit 0
fi

echo "Instalando WordPress…"
wp core is-installed 2>/dev/null || wp core install --url="$URL" --title="XS Mail Local" \
  --admin_user=admin --admin_password=admin --admin_email=admin@example.com --skip-email
wp language core install pt_BR --activate || echo "Aviso: não foi possível baixar o pt_BR (sem acesso ao wordpress.org)."
wp option update timezone_string America/Sao_Paulo
wp plugin activate xs-mail

echo "Apontando o SMTP para o Mailpit…"
wp option update xs_mail --format=json '{"smtp_enabled":true,"smtp_host":"mailpit","smtp_port":1025,"smtp_encryption":"none","smtp_autotls":false,"smtp_auth":true,"smtp_user":"teste","from_email":"site@example.com","from_name":"XS Mail Local","log_enabled":true,"log_body":true,"log_days":90}'

echo "Pronto: $URL/wp-admin (admin / admin) — Mailpit: http://localhost:8026"
