#!/usr/bin/env bash
set -euo pipefail
work="$1"
socket="$work/mysql-socket"
mkdir -m 777 "$socket"
container="fonitas-setup-$RANDOM-$$"
trap 'docker rm -f "$container" >/dev/null 2>&1 || true' EXIT
docker run --detach --name "$container" \
  -e MYSQL_ROOT_PASSWORD=fixture-root -e MYSQL_DATABASE=fonitas \
  -v "$socket:/var/run/mysqld" \
  public.ecr.aws/docker/library/mysql:8.4 >/dev/null
for i in $(seq 1 90); do
  if docker exec "$container" mysql -h127.0.0.1 -uroot -pfixture-root -e 'SELECT 1' >/dev/null 2>&1; then break; fi
  sleep 2
done
docker exec -i "$container" mysql -uroot -pfixture-root <<'SQL'
CREATE USER 'fonitas_runtime'@'localhost' IDENTIFIED BY 'runtime$"secret';
CREATE USER 'fonitas_migrator'@'localhost' IDENTIFIED BY 'fixture-migrator';
GRANT SELECT, INSERT, UPDATE, DELETE ON fonitas.* TO 'fonitas_runtime'@'localhost';
GRANT ALL PRIVILEGES ON fonitas.* TO 'fonitas_migrator'@'localhost';
SQL
private="$(find "$work/browser" -maxdepth 1 -type d -name 'fonitas-setup-*')"
php -d "pdo_mysql.default_socket=$socket/mysqld.sock" tests/setup-activation.php "$private"
