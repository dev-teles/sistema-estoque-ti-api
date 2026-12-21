#!/usr/bin/env bash
set -e

php artisan config:clear
php artisan migrate --force

# Primeiro deploy: cria o admin a partir de ADMIN_EMAIL / ADMIN_PASSWORD (não faz nada se já houver utilizadores)
php artisan estoque:criar-admin

exec php artisan serve --host=0.0.0.0 --port="${PORT:-10000}"
