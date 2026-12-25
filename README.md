# TenantBilling

[![CI](https://github.com/bojan-radakovic/TenantBilling/actions/workflows/ci.yml/badge.svg?branch=main)](https://github.com/bojan-radakovic/TenantBilling/actions/workflows/ci.yml)

Usage-based billing for a multi-tenant SaaS, in Symfony. Tenants send usage events, and the service makes one
invoice per tenant and month. The goal is that every accepted event is billed exactly once, to the right
tenant, at the price of its month.

**In progress.** Everything works: events, prices and invoices. A longer crash test and a migration without downtime
come next. [SPEC.md](SPEC.md) describes the whole project and its phases.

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

## How a month is billed

`app:invoices:close-month 2027-01` makes one invoice per tenant. It is safe to run it again, or twice at once.

- **An event is on exactly one invoice**, also when it arrives while the month is being closed. Closing locks the tenant,
  and storing events needs the same lock. So an event is either stored before the invoice is computed, or sees that
  the month is closed, and then it goes to the next one.
- **A late event is paid at the price of its own month.** The next invoice gets a line for that month: the charge for all its
  units now, less what was already invoiced.
- **Rounding happens once per month**, not per event. A test with random events, prices and closings checks that the
  lines of each month add up to one charge for all its events.
- **A price can only change for a future month**, and every change is written down with its old and new value.
- **An invoice never changes.** The database does not allow the service to update or delete one.
- **If one tenant fails**, the others still get their invoices, and the next run tries it again.

Close a month a little after its end: events that still wait in the queue go to the next invoice.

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

Make a key for the operator, who sets the prices. Put the line `OPERATOR_KEY_HASH=…` from the answer into `.env`, and
start the service again:

```bash
docker compose exec api php bin/console app:operator-key:create
```

```bash
docker compose up --detach --wait api worker
```

```bash
curl -X PUT http://localhost:8085/tenants/1/price-plans/2099-01 -H "Authorization: Bearer <operator key>" -H 'Content-Type: application/json' -d '{"included_units": 500, "price_per_1000": 60}'
```

Only a month that has ended can be closed, so there is nothing to bill for a new tenant. To see an invoice now, pretend
that the tenant is a month older:

```bash
docker compose exec postgres psql -U postgres -d billing -c "UPDATE tenants SET closed_through = closed_through - interval '1 month' WHERE id = 1" -c "UPDATE price_plans SET valid_from = valid_from - interval '1 month' WHERE tenant_id = 1 AND valid_from < now()"
```

Send events of last month as above, with another `event_id`. Then close that month, for example November 2026:

```bash
docker compose exec api php bin/console app:invoices:close-month 2026-11
```

```bash
curl http://localhost:8085/invoices/1 -H "Authorization: Bearer $KEY"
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
once. `billing` closes a month three times at once while its events arrive. It needs
only Docker, and does not touch a running system or its data. CI runs the same checks.

## What is left out

Taxes, legal invoice numbers, PDF, email and payments. An invoice here is the amount and how it was computed.

## License

[MIT](LICENSE)
