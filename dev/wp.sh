#!/usr/bin/env bash
# Ambiente WordPress local para o plugin XS Mail.
#
#   dev/wp.sh up        sobe WordPress + Mailpit e instala na primeira vez (http://localhost:8081)
#   dev/wp.sh down      para os containers (mantém os dados)
#   dev/wp.sh reset     apaga tudo (banco e WordPress) para recomeçar do zero
#   dev/wp.sh logs      mostra o debug.log do WordPress
#   dev/wp.sh test      roda os testes rápidos (dev/tests/unit.php)
#   dev/wp.sh wp ...    executa o WP-CLI (ex.: dev/wp.sh wp xs-mail test admin@example.com)
set -euo pipefail

cd "$(dirname "$0")"
export COMPOSE_PROJECT_NAME=xs-mail

if docker compose version >/dev/null 2>&1; then
  compose() { docker compose "$@"; }
else
  compose() { docker-compose "$@"; }
fi

wp() { compose run --rm -T cli wp "$@"; }

case "${1:-up}" in
  up)
    compose up -d
    compose logs -f setup   # termina quando a instalação acaba
    echo "Caixa de entrada (Mailpit): http://localhost:${MAILPIT_PORT:-8026}"
    ;;
  down)  compose down ;;
  reset) compose down -v ;;
  logs)  compose exec -T wordpress sh -c 'tail -n 100 -f /var/www/html/wp-content/debug.log' ;;
  test)  wp eval-file wp-content/plugins/xs-mail/dev/tests/unit.php ;;
  wp)    shift; wp "$@" ;;
  *)     sed -n '2,10p' "$0"; exit 1 ;;
esac
