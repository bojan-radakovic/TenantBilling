#!/usr/bin/env bash
# Measures how many events the API accepts and a worker stores, and how long it takes to close a month. It starts a
# system of its own, so a running one and its data are not touched. Run it when the computer has nothing else to do.
set -euo pipefail
cd "$(dirname "$0")/.."

export POSTGRES_PASSWORD=measure BILLING_OWNER_PASSWORD=owner BILLING_APP_PASSWORD=app RABBITMQ_PASSWORD=queue
export OPERATOR_KEY_HASH="" POSTGRES_PORT=0 API_PORT=0 RABBITMQ_UI_PORT=0
export COMPOSE_PROJECT_NAME="tenantbilling-measure-$$" COMPOSE_ENV_FILES=/dev/null COMPOSE_PROGRESS=quiet
trap 'docker compose --profile tools down --volumes >/dev/null 2>&1 || true; docker image rm "$COMPOSE_PROJECT_NAME-app" >/dev/null 2>&1 || true' EXIT
sql() { docker compose exec -T postgres psql -U postgres -d billing -qtA -F ' ' -v ON_ERROR_STOP=1 -c "$1"; }

docker compose up --build --detach --wait --quiet-pull api
key=$(docker compose exec -T api php bin/console app:tenant:create Acme 2>/dev/null | sed -n 's/^API key: //p')

echo "== the API accepts, while no worker runs"
for size in 1 100; do
  for clients in 1 8 32; do
    docker compose run --rm --no-deps --volume ./scripts/measure.php:/measure.php load php /measure.php http://api:8080 "$key" "$clients" "$size" 5
  done
done

echo "== workers store them, 100 in a message"
for workers in 1 2 4; do
  docker compose run --rm --no-deps --volume ./scripts/measure.php:/measure.php load php /measure.php http://api:8080 "$key" 16 100 $((4 + 4 * workers)) >/dev/null
  docker compose up --detach --no-deps --scale worker="$workers" worker
  # The messages with one event are at the front of the queue.
  while [ "$(sql "SELECT count(*) FROM usage_events")" -lt 50000 ]; do sleep 0.5; done
  sleep 1
  read -r count time <<<"$(sql "SELECT count(*), extract(epoch FROM now()) FROM usage_events")"
  sleep 4
  read -r count2 time2 <<<"$(sql "SELECT count(*), extract(epoch FROM now()) FROM usage_events")"
  waiting=$(docker compose exec -T rabbitmq rabbitmqctl list_queues --silent name messages_ready | awk '$1 == "usage" { print $2 }')
  [ "$waiting" -gt 0 ] || { echo "the queue ran empty, so this would be too low"; exit 1; }
  awk -v w="$workers" -v n="$((count2 - count))" -v t="$time2" -v s="$time" 'BEGIN { printf "%d worker(s): %d events/s\n", w, n / (t - s) }'
  docker compose stop worker
done

echo "== closing a month"
TIMEFORMAT="%1R seconds"
month=$(date -u +%Y-%m-01)
tenants() { # how many, events of each: they exist since last month
  sql "TRUNCATE tenants CASCADE" 2>/dev/null
  sql "INSERT INTO tenants (name, currency, closed_through, created_at)
         SELECT 'T' || n, 'EUR', date '$month' - interval '2 months', date_trunc('second', now()) FROM generate_series(1, $1) n;
       INSERT INTO price_plans (tenant_id, valid_from, included_units, price_per_1000)
         SELECT id, date '$month' - interval '1 month', 1000, 40 FROM tenants;
       INSERT INTO usage_events (tenant_id, event_id, occurred_at, quantity, billing_month, received_at)
         SELECT id, n, date '$month' - interval '1 day', 1, date '$month' - interval '1 month', now()
         FROM tenants, generate_series(1, $2) n"
  sql "VACUUM ANALYZE"
}
last=$(sql "SELECT to_char(date '$month' - interval '1 month', 'YYYY-MM')")
for shape in "1 1000000" "1000 1000"; do
  read -r tenants events <<<"$shape"
  tenants "$tenants" "$events"
  echo "$tenants tenant(s) with $events events each:"
  time docker compose exec -T api php bin/console app:invoices:close-month "$last"
done
