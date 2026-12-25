#!/usr/bin/env bash
# Runs the checks of the project. Needs only Docker: no PHP and no Composer.
#   scripts/check.sh          all of them at the same time
#   scripts/check.sh <name>   one of them: style, static, vulnerable, test or compose
# CI runs the same checks, each on its own machine.
set -euo pipefail
cd "$(dirname "$0")/.."

checks="style static vulnerable test compose"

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
    export APP_ENV=test DATABASE_URL=postgresql://none
    php bin/console cache:warmup
    php bin/console lint:yaml config --parse-tags
    php bin/console doctrine:schema:validate --skip-sync
    vendor/bin/phpstan analyse --no-progress --memory-limit=1G'
}

vulnerable() { in_image 'composer audit --locked'; }

# A project of its own, so a running system and its data are not touched.
own_project() {
  export POSTGRES_PASSWORD=check BILLING_OWNER_PASSWORD=owner BILLING_APP_PASSWORD=app
  export POSTGRES_PORT=0 API_PORT=0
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
  docker compose up --build --detach --wait --quiet-pull api || { docker compose logs; exit 1; }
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
