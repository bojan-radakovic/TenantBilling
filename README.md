# TenantBilling

[![CI](https://github.com/bojan-radakovic/TenantBilling/actions/workflows/ci.yml/badge.svg?branch=main)](https://github.com/bojan-radakovic/TenantBilling/actions/workflows/ci.yml)

Usage-based billing for a multi-tenant SaaS, in Symfony. Tenants send usage events, and the service makes one
invoice per tenant and month. The goal is that every accepted event is billed exactly once, to the right
tenant, at the price of its month.

**In progress.** Tenants can send usage events, and see how much they used. Prices and invoices come next. [SPEC.md](SPEC.md) describes the whole project and its phases.

## How tenants are kept apart

The database does it, with row-level security, so a query that forgot its condition still sees one tenant only.

- Every row of a tenant has a `tenant_id`, which PostgreSQL compares with the setting `app.tenant_id`.
- `TenantContext` sets it for one transaction. After that it is gone, and a query fails instead of
  returning rows of the last tenant.
- The service connects as `billing_app`, which does not own the tables. The policies do not bind an owner.
- A test fails when a new table has a `tenant_id` but no policy.

The table `tenants` has no policy, because a key is looked up before the tenant is known.

## How an event is stored

```mermaid
flowchart LR
    T([Tenant]) -->|up to 1,000 events| A[api]
    A -->|one message,<br>waits for the confirmation| Q[[RabbitMQ]]
    A -->|202| T
    Q --> W[worker]
    W -->|one transaction| D[(PostgreSQL)]
    W -.->|keeps failing| F[(failed messages)]
```

- **`202` means that RabbitMQ has the events.** Without its confirmation the answer is `503`, and the tenant sends
  the same request again. By default Symfony does not wait for the confirmation.
- **An event counts once**, however often it arrives: `event_id` is part of the primary key.
- **The same `event_id` with other content** does not change the first event. It is recorded in `event_conflicts`. The
  tenant does not learn about it, because the answer was already sent.
- **While PostgreSQL is down, the worker tries again without a limit.** Any other error is tried 6 times in about half
  a minute, and then the message goes to a table, where it can be read and replayed.
- **Usage is a moment behind**, because events are stored after they are accepted.

[openapi.yaml](openapi.yaml) describes the API, and the tests compare every answer with it.

## Run it

You need Docker with Compose, and nothing else.

```bash
cp .env.example .env    # then replace the passwords in .env
docker compose up --build --detach --wait api worker
```

This starts PostgreSQL and RabbitMQ, applies the migrations and serves the API on http://localhost:8085. RabbitMQ has a
page on http://localhost:15673, user `billing`, password `RABBITMQ_PASSWORD`.

```bash
curl http://localhost:8085/health
```

Create two tenants. The API key is shown once, and only its hash is stored:

```bash
docker compose exec api php bin/console app:tenant:create Acme --included-units 1000 --price-per-1000 40
docker compose exec api php bin/console app:tenant:create Globex --currency USD
```

Send an event with the key of the first tenant, also more than once, and look at the usage of this month:

```bash
KEY=<API key>
```

```bash
curl -i http://localhost:8085/usage-events -H "Authorization: Bearer $KEY" -H 'Content-Type: application/json' -d "{\"events\": [{\"event_id\": \"e1\", \"occurred_at\": \"$(date -u +%Y-%m-%dT00:00:00Z)\", \"quantity\": 5}]}"
```

```bash
curl "http://localhost:8085/tenants/1/usage?month=$(date -u +%Y-%m)" -H "Authorization: Bearer $KEY"
```

See the isolation at work. As tenant 1, a query without any condition returns one plan:

```bash
docker compose exec postgres psql -U postgres -d billing -c "SET ROLE billing_app" -c "SET app.tenant_id = 1" -c "SELECT * FROM price_plans"
```

Without a tenant it is an error:

```bash
docker compose exec postgres psql -U postgres -d billing -c "SET ROLE billing_app" -c "SELECT * FROM price_plans"
```

`docker compose down` stops everything, and `docker compose down --volumes` also deletes the data.

## Failed messages

```bash
docker compose exec worker php bin/console messenger:failed:show
docker compose exec worker php bin/console messenger:failed:retry
```

The first command lists them, and the second asks for each one whether to try it again.

## Tests

```bash
scripts/check.sh
```

This checks the style, the types and known vulnerabilities, runs the tests against a real PostgreSQL and
RabbitMQ, and starts the whole system on an empty database. `broker` and `crash` kill
RabbitMQ and a worker and stop PostgreSQL while events arrive, and then every accepted event must be counted
once. It needs only Docker, and does not touch a running system or its data. CI runs the same checks.

## License

[MIT](LICENSE)
