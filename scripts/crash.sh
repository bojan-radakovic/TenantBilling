#!/usr/bin/env bash
# Kills every part of the running system while events arrive, closes the month and compares the invoices with the
# books of the sender. It uses three tenants of its own.
#   scripts/crash.sh [seconds]
set -euo pipefail
cd "$(dirname "$0")/.."

seconds=${1:-40}
export COMPOSE_PROGRESS=quiet
# Without /dev/null it would read the rest of the list in the last loop.
sql() { docker compose exec -T postgres psql -U postgres -d billing -qtA -v ON_ERROR_STOP=1 -c "$1" </dev/null; }

ids=()
keys=()
for name in one two three; do
  created=$(docker compose exec -T api php bin/console app:tenant:create "crash $name" --included-units 1000 --price-per-1000 40 2>/dev/null)
  ids+=("$(echo "$created" | sed -n 's/^Tenant: *//p')")
  keys+=("$(echo "$created" | sed -n 's/^API key: //p')")
done
list=$(IFS=,; echo "${ids[*]}")
# The tenants exist since last month, and send events of last month, so it can be closed now.
sql "UPDATE tenants SET closed_through = closed_through - interval '1 month' WHERE id IN ($list);
     UPDATE price_plans SET valid_from = valid_from - interval '1 month' WHERE tenant_id IN ($list)"
month=$(sql "SELECT to_char(min(valid_from), 'YYYY-MM') FROM price_plans WHERE tenant_id = ${ids[0]}")

books=$(mktemp)
docker compose run --rm --no-deps load php /load.php --seconds="$seconds" --month="$month" http://api:8080 "${keys[@]}" >"$books" &
load=$!
start=$SECONDS
sleep 2
while [ $((SECONDS - start)) -lt $((seconds - 5)) ]; do
  for service in api worker rabbitmq postgres; do
    [ $((SECONDS - start)) -lt $((seconds - 5)) ] || break
    echo "killing $service"
    docker compose kill "$service" >/dev/null 2>&1
    sleep 0.5
    docker compose up --detach --no-deps --wait "$service" >/dev/null 2>&1
    sleep 1
  done
done
wait "$load" || { echo "the sender failed"; exit 1; }
tail -1 "$books"
grep -qv ' 0 sent again' <(tail -1 "$books") || { echo "every request was answered at once, so this proves nothing"; exit 1; }

echo "waiting until every event is stored"
want=$(awk '/^tenant/ { n += $3 } END { print n }' "$books")
for _ in {1..180}; do
  got=$(sql "SELECT count(*) FROM usage_events WHERE tenant_id IN ($list)")
  [ "$got" != "$want" ] || break
  sleep 0.5
done
[ "$got" = "$want" ] || { echo "$got events are stored, but $want were accepted"; exit 1; }
[ "$(sql "SELECT count(*) FROM failed_messages")" = 0 ] || { echo "messages failed: messenger:failed:show lists them"; exit 1; }

echo "closing $month twice at once"
docker compose exec -T api php bin/console app:invoices:close-month "$month" &
first=$!
docker compose exec -T api php bin/console app:invoices:close-month "$month"
wait "$first"

compared=0
while read -r _ tenant _ units; do
  billed=$((units > 1000 ? units - 1000 : 0))
  want="$units|$(((2 * billed * 40 + 1000) / 2000))"
  got=$(sql "SELECT units || '|' || amount FROM invoice_lines WHERE tenant_id = ${ids[$tenant]}")
  echo "tenant ${ids[$tenant]}: $units units sent, invoice for ${got%|*} units and ${got#*|} cents"
  [ "$got" = "$want" ] || { echo "want $want"; exit 1; }
  compared=$((compared + 1))
done < <(grep '^tenant' "$books")
[ "$compared" = 3 ] || { echo "only $compared of 3 invoices were compared"; exit 1; }
echo "Every accepted event is on exactly one invoice."
