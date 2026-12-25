#!/usr/bin/env bash
# Runs the checks of the project. Needs only Docker: no PHP and no Composer.
#   scripts/check.sh          all of them at the same time
#   scripts/check.sh <name>   one of them: style, static, vulnerable, test, compose, broker or crash
# CI runs the same checks, each on its own machine.
set -euo pipefail
cd "$(dirname "$0")/.."

checks="style static vulnerable test compose broker crash"

# Runs a script in the image with the tools. It works on a copy, so nothing reaches the repository.
in_image() {
  local image
  image=$(docker build --quiet --target dev .)
  docker run --rm --init "$image" sh -euc "$1"
}

style() {
  in_image '
    composer validate --strict
    vendor/bin/php-cs-fixer check --diff
    find bin config migrations public src tests -name "*.php" -print0 | xargs -0 -n1 php -l >/dev/null'
}

static() {
  in_image '
    export APP_ENV=test DATABASE_URL=postgresql://none RABBITMQ_URL=amqp://none
    php bin/console cache:warmup
    php bin/console lint:yaml config --parse-tags
    php bin/console doctrine:schema:validate --skip-sync
    vendor/bin/phpstan analyse --no-progress --memory-limit=1G'
}

vulnerable() { in_image 'composer audit --locked'; }

# A project of its own, so a running system and its data are not touched.
own_project() {
  export POSTGRES_PASSWORD=check BILLING_OWNER_PASSWORD=owner BILLING_APP_PASSWORD=app RABBITMQ_PASSWORD=queue
  export POSTGRES_PORT=0 API_PORT=0 RABBITMQ_UI_PORT=0
  export COMPOSE_PROJECT_NAME="tenantbilling-check-$1-$$" COMPOSE_ENV_FILES=/dev/null
  trap 'docker compose --profile tools down --volumes >/dev/null 2>&1 || true; docker image rm "$COMPOSE_PROJECT_NAME-app" "$COMPOSE_PROJECT_NAME-dev" >/dev/null 2>&1 || true' EXIT
}

# The tests use a real PostgreSQL, as the role of the service.
test() (
  own_project test
  docker compose --profile tools build --quiet migrate test
  docker compose --profile tools run --rm --quiet-pull test
)

# Starts the whole system on an empty database.
compose() (
  own_project compose
  docker compose up --build --detach --wait --quiet-pull api worker || { docker compose logs; exit 1; }
  url="http://$(docker compose port api 8080)"

  echo "== a tenant can be created"
  docker compose exec -T api php bin/console app:tenant:create Acme --included-units 1000 --price-per-1000 40 |
    grep -E '^API key: tb_[0-9a-f]{64}$' >/dev/null

  status() { curl --silent --output /dev/null --write-out '%{http_code}' --max-time 10 "$url$1"; }
  expect() { # path, status
    local got
    got=$(status "$1") || true
    [ "$got" = "$2" ] || { echo "$1 answered $got, want $2"; docker compose logs api; exit 1; }
  }

  echo "== health follows the database"
  expect /health 200
  docker compose stop postgres
  expect /health 503
  docker compose up --detach --wait postgres
  expect /health 200

  echo "== the service must not run as root"
  [ "$(docker compose exec -T api id -u)" != 0 ] || { echo "it does"; exit 1; }

  echo "== the migrations can be run again and undone"
  docker compose run --rm migrate
  docker compose run --rm migrate php bin/console doctrine:migrations:migrate first --no-interaction

  echo "== the service must stop cleanly"
  docker compose stop api
  code=$(docker inspect --format '{{.State.ExitCode}}' "$(docker compose ps --all --quiet api)")
  [ "$code" = 0 ] || { echo "it exited with $code"; exit 1; }
)

# For broker and crash: the running system with three workers, and functions to send events and count them.
start_system() {
  docker compose up --build --detach --wait --quiet-pull --scale worker=3 api worker || { docker compose logs; exit 1; }
  url="http://$(docker compose port api 8080)"
  key=$(docker compose exec -T api php bin/console app:tenant:create Acme | sed -n 's/^API key: //p')
  now=$(date -u +%Y-%m-%dT%H:%M:%SZ)
  sent=0

  batch() { # first id, last id, order: 100 events or so, each with quantity 2
    local ids separator=""
    ids=$(seq "$1" "$2")
    [ "${3:-}" != reversed ] || ids=$(echo "$ids" | sort -rn)
    printf '{"events":['
    for id in $ids; do
      printf '%s{"event_id":"e%s","occurred_at":"%s","quantity":2}' "$separator" "$id" "$now"
      separator=,
    done
    printf ']}'
  }
  post() { # body: prints the status
    curl --silent --output /dev/null --write-out '%{http_code}' --max-time 30 -H "Authorization: Bearer $key" \
      -H 'Content-Type: application/json' --data "$1" "$url/usage-events" || true
  }
  accept() { # sends the next 100 events, which must be accepted
    local got
    got=$(post "$(batch $((sent + 1)) $((sent + 100)))")
    [ "$got" = 202 ] || { echo "answered $got, want 202"; docker compose logs --tail 20 api; exit 1; }
    sent=$((sent + 100))
  }
  refuse() { # sends the next 100 events, which must not be accepted
    local got
    got=$(post "$(batch $((sent + 1)) $((sent + 100)))")
    [ "$got" = 503 ] || { echo "answered $got, want 503"; exit 1; }
  }
  sql() { docker compose exec -T postgres psql -U postgres -d billing -qtA -c "$1"; }
  waiting() { docker compose exec -T rabbitmq rabbitmqctl --quiet --no-table-headers list_queues name messages | awk '{ n += $2 } END { print n + 0 }'; }
  counted() { # waits until everything is stored, and compares it with what was accepted
    local usage want="\"units\":$((sent * 2)),\"events\":$sent}"
    for _ in {1..90}; do
      usage=$(curl --silent --max-time 10 -H "Authorization: Bearer $key" "$url/tenants/1/usage?month=${now:0:7}") || true
      [[ "$usage" == *"$want" ]] && [ "$(waiting)" = 0 ] && break
      sleep 0.5
    done
    [[ "$usage" == *"$want" ]] || { echo "got $usage, want $want"; docker compose logs --tail 30 worker; exit 1; }
    [ "$(sql 'SELECT (SELECT count(*) FROM failed_messages) + (SELECT count(*) FROM event_conflicts)')" = 0 ] ||
      { echo "a message failed or an event has a conflict"; exit 1; }
    echo "$sent events, each counted once"
  }

}

# Every event with a 202 must be counted once, whatever happens to RabbitMQ.
broker() (
  own_project broker
  start_system

  echo "== the same events 20 times at once, in both orders, with three workers"
  for i in {1..20}; do
    if [ $((i % 2)) = 0 ]; then post "$(batch 1 100)"; else post "$(batch 1 100 reversed)"; fi >"$(mktemp)" &
  done
  wait
  accept
  counted
  ! docker compose logs worker | grep -i deadlock || { echo "two workers waited for each other"; exit 1; }

  echo "== RabbitMQ takes a message but does not confirm it: no 202"
  docker compose exec -T rabbitmq rabbitmqctl --quiet set_vm_memory_high_watermark 0
  sleep 1
  refuse
  docker compose exec -T rabbitmq rabbitmqctl --quiet set_vm_memory_high_watermark 0.6
  accept
  counted

  echo "== RabbitMQ is killed with messages in the queue"
  docker compose stop worker
  accept
  accept
  docker compose kill rabbitmq
  refuse
  docker compose up --detach --wait rabbitmq
  [ "$(waiting)" -ge 2 ] || { echo "the messages are gone"; exit 1; }
  docker compose up --detach --wait --scale worker=3 worker
  counted

)

# The same when a worker is killed or PostgreSQL is down.
crash() (
  own_project crash
  start_system

  echo "== a worker is killed in the middle of a message"
  docker compose up --detach --wait --scale worker=1 worker
  docker compose exec -T postgres psql -U postgres -d billing -qc \
    "BEGIN" -c "SELECT 1 FROM tenants FOR UPDATE" -c "SELECT pg_sleep(6)" -c "COMMIT" >/dev/null &
  sleep 1
  accept
  for _ in {1..20}; do
    [ "$(sql "SELECT count(*) FROM pg_stat_activity WHERE usename = 'billing_app' AND wait_event_type = 'Lock'")" = 0 ] || break
    sleep 0.2
  done
  [ "$(sql "SELECT count(*) FROM pg_stat_activity WHERE usename = 'billing_app' AND wait_event_type = 'Lock'")" = 1 ] ||
    { echo "no worker was in the middle of a message, so this proves nothing"; exit 1; }
  docker compose kill worker
  wait
  docker compose up --detach --wait worker
  counted

  echo "== PostgreSQL is killed and comes back while a worker is connected to it"
  docker compose kill postgres
  docker compose up --detach --wait postgres
  accept
  counted

  echo "== PostgreSQL is down for longer than the normal retries last"
  docker compose stop worker
  accept
  docker compose stop postgres
  refuse
  docker compose up --detach --no-deps worker
  for _ in {1..60}; do
    docker compose logs --since 60s worker | grep -q 'retry #6' && break
    sleep 1
  done
  docker compose logs worker | grep -q 'retry #6' || { echo "the worker did not go on trying"; docker compose logs --tail 20 worker; exit 1; }
  docker compose up --detach --wait postgres
  counted
)

case " $checks " in
  *" ${1:-all} "*) "$1"; exit ;;
esac
[ $# -eq 0 ] || { echo "usage: scripts/check.sh [${checks// /|}]" >&2; exit 2; }
docker info >/dev/null 2>&1 || { echo "Docker is not running." >&2; exit 2; }

logs=$(mktemp -d)
pids=()
for check in $checks; do
  scripts/check.sh "$check" >"$logs/$check.log" 2>&1 &
  pids+=($!)
done

failed=0
for check in $checks; do
  if wait "${pids[0]}"; then
    echo "PASS  $check"
  else
    failed=1
    echo "FAIL  $check   full log: $logs/$check.log"
    tail -25 "$logs/$check.log"
  fi
  pids=("${pids[@]:1}")
done
exit $failed
