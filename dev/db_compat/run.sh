#!/bin/sh
# Database compatibility check for older servers (TEST machine only; uses throwaway containers).
#   sh dev/db_compat/run.sh            (from the project root)
# Creates the plugin's tables and runs its kinds of queries on MySQL 5.7 and MariaDB 10.1
# (Ubuntu 18.04's versions), in strict mode, then removes the containers.
set -e
cd "$(dirname "$0")/../.."
docker run --rm -v "$PWD":/app -w /app php:8.2-cli php dev/db_compat/dump_schema.php > /tmp/tt_schema.sql

for image in mysql:5.7 mariadb:10.1; do
  name=tt-dbcheck-$(echo "$image" | tr ':.' '--')
  docker rm -f "$name" >/dev/null 2>&1 || true
  docker run -d --name "$name" -e MYSQL_ROOT_PASSWORD=check -e MYSQL_DATABASE=osticket "$image" \
    --character-set-server=utf8mb4 --sql-mode=STRICT_TRANS_TABLES,ONLY_FULL_GROUP_BY,NO_ZERO_IN_DATE,NO_ZERO_DATE,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION >/dev/null
  i=0
  until docker exec "$name" mysql -uroot -pcheck -e 'SELECT 1' osticket >/dev/null 2>&1; do
    i=$((i+1)); [ $i -gt 60 ] && { echo "$image did not start"; docker logs "$name" | tail -5; exit 1; }; sleep 2
  done
  echo "== $image ($(docker exec "$name" mysql -uroot -pcheck -N -e 'SELECT VERSION()' 2>/dev/null))"
  docker exec -i "$name" mysql -uroot -pcheck --default-character-set=utf8mb4 osticket < /tmp/tt_schema.sql 2>&1 | grep -v 'Using a password' || true
  docker exec "$name" mysql -uroot -pcheck -N -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='osticket' AND table_name LIKE 'ost_time%'" 2>/dev/null | sed 's/^/tables created: /'
  docker exec -i "$name" mysql -uroot -pcheck --default-character-set=utf8mb4 osticket < dev/db_compat/queries.sql 2>&1 | grep -v 'Using a password' | tail -3
  docker rm -f "$name" >/dev/null
  docker rmi "$image" >/dev/null 2>&1 || true   # keep the test machine's disk free
done
rm -f /tmp/tt_schema.sql
