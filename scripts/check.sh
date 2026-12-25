#!/usr/bin/env bash
# Runs the checks of the project. Needs only Docker: no PHP and no Composer.
#   scripts/check.sh          all of them at the same time
#   scripts/check.sh <name>   one of them: style, static, vulnerable, test, compose, broker, crash, billing, load or upgrade
# CI runs the same checks, each on its own machine.
set -euo pipefail
cd "$(dirname "$0")/.."

checks="style static vulnerable test compose broker crash billing load upgrade"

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
    export APP_ENV=test DATABASE_URL=postgresql://none RABBITMQ_URL=amqp://none OPERATOR_KEY_HASH=
    php bin/console cache:warmup
    php bin/console lint:yaml config --parse-tags
    php bin/console doctrine:schema:validate --skip-sync
    vendor/bin/phpstan analyse --no-progress --memory-limit=1G'
}

vulnerable() { in_image 'composer audit --locked'; }

# A project of its own, so a running system and its data are not touched.
own_project() {
  export POSTGRES_PASSWORD=check BILLING_OWNER_PASSWORD=owner BILLING_APP_PASSWORD=app RABBITMQ_PASSWORD=queue
  export OPERATOR_KEY_HASH="" POSTGRES_PORT=0 API_PORT=0 RABBITMQ_UI_PORT=0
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

# For broker, crash and billing: the running system with three workers, and functions to send events and count them.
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

# Closes a month several times at once while its events are still arriving.
billing() (
  own_project billing
  start_system
  # The tenant exists since last month, and sends events of last month.
  sql "UPDATE tenants SET closed_through = closed_through - interval '1 month';
       UPDATE price_plans SET valid_from = valid_from - interval '1 month', price_per_1000 = 1000"
  month=$(sql "SELECT to_char(valid_from, 'YYYY-MM') FROM price_plans")
  now="$month-28T12:00:00Z"
  close_month() { docker compose exec -T api php bin/console app:invoices:close-month "$month"; }

  echo "== events arrive before, while and after the month is closed three times at once"
  accept
  counted
  closings=$(mktemp)
  for _ in 1 2 3; do close_month >>"$closings" & done
  for _ in {1..15}; do accept; done
  wait
  accept
  counted
  cat "$closings"
  [ "$(awk '{ made += $1 } END { print made + 0 }' "$closings")" = 1 ] || { echo "want one invoice in all three runs"; exit 1; }

  invoice=$(sql "SELECT units || '|' || amount FROM invoice_lines")
  billed=$(sql "SELECT sum(quantity) FROM usage_events WHERE billing_month = '$month-01'")
  open=$(sql "SELECT sum(quantity) FROM usage_events WHERE billing_month > '$month-01'")
  echo "$invoice are the units and cents of the invoice, $billed units were stored before it and $open after it"
  [ "$invoice" = "$billed|$billed" ] || { echo "the invoice is wrong"; exit 1; }
  [ "$((billed + open))" = $((sent * 2)) ] && [ "$open" -ge 200 ] || { echo "events are missing"; exit 1; }

  echo "== only the operator can set a price"
  put() { # key, month: prints the status
    curl --silent --output /dev/null --write-out '%{http_code}' --max-time 10 -X PUT -H "Authorization: Bearer $1" \
      -H 'Content-Type: application/json' --data '{"included_units":0,"price_per_1000":0}' "$url/tenants/1/price-plans/${2:-2099-01}"
  }
  operator=$(docker compose exec -T api php bin/console app:operator-key:create)
  operator_key=$(echo "$operator" | sed -n 's/^Operator key: //p')
  [ "$(put "$operator_key")" = 401 ] || { echo "the key works before its hash is in the environment"; exit 1; }
  OPERATOR_KEY_HASH=$(echo "$operator" | sed -n 's/^OPERATOR_KEY_HASH=//p')
  export OPERATOR_KEY_HASH
  docker compose up --detach --wait api
  url="http://$(docker compose port api 8080)"
  [ "$(put "$key")" = 403 ] || { echo "a tenant can set its price"; exit 1; }
  [ "$(put "$operator_key")" = 200 ] || { echo "the operator cannot set a price"; exit 1; }

  echo "== the same new price ten times at once"
  # Nobody can store while the tenant is locked, so all ten look for the old price before one has stored the new one.
  docker compose exec -T postgres psql -U postgres -d billing -qc "BEGIN" -c "SELECT 1 FROM tenants FOR UPDATE" \
    -c "SELECT pg_sleep(3)" -c "COMMIT" >/dev/null &
  sleep 1
  answers=$(mktemp)
  for _ in {1..10}; do put "$operator_key" 2098-01 >>"$answers" & done
  wait
  [ "$(cat "$answers")" = "$(printf '200%.0s' {1..10})" ] || { echo "answered $(cat "$answers")"; exit 1; }
  [ "$(sql "SELECT count(*) FROM price_audit WHERE new_value->>'valid_from' = '2098-01-01'")" = 1 ] ||
    { echo "the history is wrong"; exit 1; }
)

# Kills every part of the system while events arrive, and compares the invoices with the books of the sender.
load() (
  own_project load
  docker compose up --build --detach --wait --quiet-pull api worker || { docker compose logs; exit 1; }
  scripts/crash.sh || { docker compose logs --tail 60 api worker; exit 1; }
)

# Goes from the release with tenants.api_key_hash to the one with api_keys. In every step two versions run at
# the same time under load, and no request may fail.
upgrade() (
  own_project upgrade
  images=()
  trap 'docker ps --all --quiet --filter "name=$COMPOSE_PROJECT_NAME-v-" | xargs docker rm --force --volumes >/dev/null 2>&1 || true
    docker compose --profile tools down --volumes >/dev/null 2>&1 || true
    docker image rm "${images[@]}" "$COMPOSE_PROJECT_NAME-app" >/dev/null 2>&1 || true' EXIT

  builds=()
  for release in old:4fea87f19688 both:8a4467f2225d; do
    image="$COMPOSE_PROJECT_NAME-${release%:*}"
    images+=("$image")
    git archive "${release#*:}" | docker build --quiet --target prod --tag "$image" - &
    builds+=($!)
  done
  docker compose build --quiet api
  for build in "${builds[@]}"; do wait "$build"; done
  docker tag "$COMPOSE_PROJECT_NAME-app" "$COMPOSE_PROJECT_NAME-new"
  images+=("$COMPOSE_PROJECT_NAME-new")
  docker compose up --detach --wait --quiet-pull postgres rabbitmq

  run() { # version, role, docker options and command
    local version=$1 role=$2
    shift 2
    docker run --network "${COMPOSE_PROJECT_NAME}_default" -e OPERATOR_KEY_HASH= -e RABBITMQ_URL=amqp://billing:queue@rabbitmq:5672/%2f \
      -e DATABASE_URL="postgresql://billing_$role:$role@postgres:5432/billing" "${@:1:$#-1}" "$COMPOSE_PROJECT_NAME-$version" sh -c "${!#}"
  }
  migrate() { run "$1" owner --rm "php bin/console doctrine:migrations:migrate --no-interaction --quiet"; } # version
  start() { # version
    run "$1" app --detach --name "$COMPOSE_PROJECT_NAME-v-$1" --network-alias "$1" "exec frankenphp run --config /etc/frankenphp/Caddyfile" >/dev/null
    run "$1" app --detach --name "$COMPOSE_PROJECT_NAME-v-$1-worker" "exec php bin/console messenger:consume usage" >/dev/null
    for _ in {1..50}; do
      docker exec "$COMPOSE_PROJECT_NAME-v-$1" curl --fail --silent http://localhost:8080/health >/dev/null && return
      sleep 0.2
    done
    echo "$1 did not start"
    return 1
  }
  stop() { docker stop "$COMPOSE_PROJECT_NAME-v-$1" "$COMPOSE_PROJECT_NAME-v-$1-worker" >/dev/null; } # version
  keys=()
  tenant() { # version: creates a tenant with this version of the code
    keys+=("$(docker exec "$COMPOSE_PROJECT_NAME-v-$1" php bin/console app:tenant:create "of $1" 2>/dev/null | sed -n 's/^API key: //p' || true)")
    [ -n "${keys[${#keys[@]}-1]}" ] || { echo "$1 cannot create a tenant"; exit 1; }
  }
  books=$(mktemp)
  send() { # seconds, versions: every request must be accepted
    docker compose run --rm --no-deps load php /load.php --strict --seconds="$1" --month="$(date -u +%Y-%m)" "$2" "${keys[@]}" >>"$books"
  }
  both_work() { send 3 "http://$1:8080,http://$2:8080" || { echo "$1 and $2 do not work together"; exit 1; }; }
  sql() { docker compose exec -T postgres psql -U postgres -d billing -qtA -c "$1"; }

  # A migration must give up quickly behind a long transaction, or all requests would wait. Then it is run again.
  migrate_under_load() { # version of the migration, version that runs
    local sender blocker answer
    send 9 "http://$2:8080" &
    sender=$!
    sleep 1
    sql "BEGIN; SELECT count(*) FROM tenants; SELECT pg_sleep(5); COMMIT" >/dev/null &
    blocker=$!
    sleep 1
    answer=$(migrate "$1" 2>&1) && { echo "the migration did not give up"; exit 1; }
    [[ $answer = *"lock timeout"* ]] || { echo "the migration failed for another reason: $answer"; exit 1; }
    wait "$blocker"
    migrate "$1"
    wait "$sender" || { echo "a request failed during the migration"; exit 1; }
  }

  echo "== the old release"
  migrate old
  start old
  tenant old

  echo "== expand"
  migrate_under_load both old

  echo "== old and both"
  start both
  tenant old
  tenant both
  both_work old both
  stop old

  echo "== both and new"
  start new
  tenant both
  tenant new
  replaced=${keys[0]}
  keys[0]=$(docker exec "$COMPOSE_PROJECT_NAME-v-new" php bin/console app:api-key:create 1 2>/dev/null | sed -n 's/^API key: //p')
  docker exec "$COMPOSE_PROJECT_NAME-v-new" php bin/console app:api-key:revoke 1 1
  for version in both new; do
    got=$(docker exec "$COMPOSE_PROJECT_NAME-v-$version" curl --silent --output /dev/null --write-out '%{http_code}' \
      -H "Authorization: Bearer $replaced" "http://localhost:8080/tenants/1/usage?month=$(date -u +%Y-%m)")
    [ "$got" = 401 ] || { echo "$version answered $got to a revoked key, want 401"; exit 1; }
  done
  both_work both new
  stop both

  echo "== contract"
  migrate_under_load new new
  tenant new
  send 1 http://new:8080

  grep '^total' "$books"
  slowest=$(sed -n 's/^total.*slowest \([0-9]*\) ms/\1/p' "$books" | sort -n | tail -1)
  [ "$slowest" -lt 4000 ] || { echo "a request took $slowest ms, because it waited for a migration"; exit 1; }
  want=$(awk '/^tenant/ { n += $3 } END { print n }' "$books")
  for _ in {1..60}; do
    got=$(sql "SELECT count(*) FROM usage_events")
    [ "$got" != "$want" ] || break
    sleep 0.5
  done
  [ "$got" = "$want" ] || { echo "$got events are stored, but $want were accepted"; exit 1; }
  echo "$want events accepted and stored, and no request failed"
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
