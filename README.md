# TenantBilling

[![CI](https://github.com/bojan-radakovic/TenantBilling/actions/workflows/ci.yml/badge.svg?branch=main)](https://github.com/bojan-radakovic/TenantBilling/actions/workflows/ci.yml)

Usage-based billing for a multi-tenant SaaS, in Symfony. Tenants send usage events, and the service makes one
invoice per tenant and month. The goal is that every accepted event is billed exactly once, to the right
tenant, at the price of its month.

![The API, the worker, RabbitMQ and PostgreSQL are killed while events arrive. Every accepted event is on exactly one invoice](docs/crash.gif)

*A real run of `scripts/crash.sh`: every part of the system is killed while events arrive.*

## What it shows

| Problem | What the system does |
| --- | --- |
| A query forgets to ask for one tenant only | The database returns only rows of the current tenant, or an error |
| The same event arrives twice, even at the same moment | Counts it once |
| The same event id arrives with another quantity | Keeps the first one, and writes the difference down |
| RabbitMQ is down | Answers `503`, never `202`. The tenant sends the same request again |
| PostgreSQL is down | Accepted events wait in the queue. The API itself needs the database, and answers `503` |
| A worker dies in the middle of a message | Another one gets the message again, and nothing is counted twice |
| An event arrives while its month is being closed | It is on this invoice or on the next one, never on both or on none |
| An event arrives after its month was closed | The next invoice has it, at the price of its own month |
| Two people close the same month at once | Makes one invoice |
| A bug tries to change an invoice | The database refuses: the service may only add invoices |
| A key has to be replaced | The new one works before the old one ends |
| The database has to change while requests arrive | Old and new code run at the same time, and no request fails |

## How tenants are kept apart

The database does it, with row-level security, so a query that forgot its condition still sees one tenant only.

- Every row of a tenant has a `tenant_id`, which PostgreSQL compares with the setting `app.tenant_id`.
- `TenantContext` sets it for one transaction. After that it is gone, and a query fails instead of
  returning rows of the last tenant.
- The service connects as `billing_app`, which does not own the tables. The policies do not bind an owner.
- A test fails when a new table has a `tenant_id` but no policy.

The table `tenants` has no policy, because closing a month has to find every tenant. An API key is looked up before the
tenant is known, so one function may look past the policy of `api_keys`. It answers only for a key that the caller has.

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
- **A late event is paid at the price of its own month.** The next invoice gets a line for that month: the charge for
  all its units now, less what was already invoiced.
- **Rounding happens once per month**, not per event. A test with random events, prices and closings checks that the
  lines of each month add up to one charge for all its events.
- **A price can only change for a future month**, and every change is written down with its old and new value.
- **An invoice never changes.** The database does not allow the service to update or delete one.
- **If one tenant fails**, the others still get their invoices, and the next run tries it again.

```mermaid
sequenceDiagram
    participant W as worker
    participant D as PostgreSQL
    participant C as close-month
    W->>D: lock the tenant (shared) and read the last closed month
    C->>D: lock the tenant
    Note over C,D: waits for the worker
    W->>D: store the events, COMMIT
    D-->>C: locked
    W->>D: the next events: lock the tenant (shared)
    Note over W,D: waits for the closing
    C->>D: add up the events, insert the invoice,<br>mark the month as closed, COMMIT
    D-->>W: locked, and the month is closed
    W->>D: store the events for the next invoice, COMMIT
```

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

`docker compose down` stops everything, and `docker compose down --volumes` also deletes the data.

## Break it

Each of these works on the running system.

### Kill everything

```bash
scripts/crash.sh
```

This takes about a minute. It creates three tenants, sends events from 8 clients, and meanwhile kills the API,
the worker, RabbitMQ and PostgreSQL one after the other. Then it closes last month, for all tenants, twice at once, and
compares the three invoices with what the sender wrote down.

The test does find mistakes. When I turned off the wait for the confirmation of RabbitMQ, 2,798 of 59,165 accepted events
were lost.

### Send an event again, with another quantity

Send the event `e1` from above with `"quantity": 500`. The answer is `202`, but the usage does not change, and the
difference is written down:

```bash
docker compose exec postgres psql -U postgres -d billing -c "SELECT * FROM event_conflicts"
```

### Read the data of another tenant

As tenant 1, a query without any condition returns the rows of tenant 1 only:

```bash
docker compose exec postgres psql -U postgres -d billing -c "SET ROLE billing_app" -c "SET app.tenant_id = 1" -c "SELECT * FROM price_plans"
```

Without a tenant it is an error:

```bash
docker compose exec postgres psql -U postgres -d billing -c "SET ROLE billing_app" -c "SELECT * FROM price_plans"
```

And tenant 1 cannot write a row for tenant 2:

```bash
docker compose exec postgres psql -U postgres -d billing -c "SET ROLE billing_app" -c "SET app.tenant_id = 1" -c "INSERT INTO price_plans (tenant_id, valid_from, included_units, price_per_1000) VALUES (2, '2099-02-01', 0, 1)"
```

### Change an invoice

```bash
docker compose exec postgres psql -U postgres -d billing -c "SET ROLE billing_app" -c "SET app.tenant_id = 1" -c "UPDATE invoices SET total = 0"
```

The database answers `permission denied`.

### Close a month while its events arrive

This is a race, so a check does it, three times at once and with a system of its own:

```bash
scripts/check.sh billing
```

## How fast it is

One tenant sends events, and each client sends its next request when it has the answer:

| Clients | Requests/s with 1 event | Half of them within | Events/s, 100 in a request | Half of them within |
| ---: | ---: | ---: | ---: | ---: |
| 1 | 120 | 8 ms | 9,200 | 11 ms |
| 8 | 570 | 13 ms | 44,900 | 17 ms |
| 32 | 550 | 56 ms | 48,200 | 63 ms |

Workers store these events, again in messages of 100 from one tenant:

| Workers | Events/s |
| ---: | ---: |
| 1 | 46,400 |
| 2 | 81,100 |
| 4 | 129,700 |

Closing a month takes 0.3 s for one tenant with 1,000,000 events, and 1.6 s for 1,000 tenants with 1,000 events each. In
an earlier series one of three runs took 3.4 s and 5.0 s, and I do not know why. The events of a tenant wait
while its invoice is made.

*The middle one of three runs, rounded. Apple M3 Pro, everything in Docker Desktop on the same computer as the sender,
which was not otherwise idle, with default settings. No worker ran while the API was measured. Run it with
`scripts/measure.sh`; it takes about two minutes.*

- **Send many events in a request.** 100 events take hardly longer than one.
- **32 clients get hardly more done than 8.** They only wait longer.
- **One worker nearly keeps up with this API.** More of them empty the queue faster after a peak.

### What the measurement found

At first one worker stored 11,500 events per second, and four stored only 19,900. They were not waiting for each other:
PostgreSQL was busy computing. The query that looks for conflicting events was planned well only once PostgreSQL had
statistics about the table. Until then, it read all events of the tenant for every message, so storing got slower with each
event: from 27,000 to 9,000 per second within 10 seconds. `ANALYZE` alone brought it to 44,000.

Now the query looks up each event by its key, whatever PostgreSQL knows about the table. A test deletes the
statistics and counts the rows that are read.

## Replace an API key

A tenant can have several keys, so a new one can be in use before the old one ends. The first command prints the new key
and its id. The second ends key 1, and refuses to end the last key of a tenant:

```bash
docker compose exec api php bin/console app:api-key:create 1
```

```bash
docker compose exec api php bin/console app:api-key:revoke 1 1
```

## A migration without downtime

At first a tenant had one key, in the column `tenants.api_key_hash`. It moved to the table `api_keys` in steps, and in
each step the code before and after it can run at the same time:

| Step | Database | Code |
|---|---|---|
| 1. Expand | adds `api_keys`, copies the keys, and a trigger copies those that old code still writes | reads the column |
| 2. | | reads the table, writes the column |
| 3. | | uses only the table |
| 4. Contract | drops the trigger and the column | |

`scripts/check.sh upgrade` goes through all of them under load. It builds the older releases from the history of this
repository, and fails when one request fails. Two rules come out of it:

- **A migration that locks `tenants` gives up after 2 seconds.** Behind a long transaction it would wait, and every
  request would wait behind it. The check makes such a transaction, sees the migration give up, and runs it
  again. The slowest request took 2 seconds.
- **No key is revoked before step 3 is done**, because the oldest code does not know that a key can end.

Whoever deploys has to keep to these steps: run the migration of step 1 alone, with
`doctrine:migrations:migrate 'Migrations\Version20270101000004'`, and the last one when no old code is left. Plain
`docker compose up` does not do that. It runs all migrations first and then replaces the only container, so it is not a
deploy without downtime.

## Decisions and trade-offs

- **Row-level security instead of a Doctrine filter.** A filter does not cover raw SQL, and somebody can turn it off. The
  price: every query for a tenant needs a transaction, and the migrations need a second role.
- **One database for all tenants.** A schema or database for each would separate them more, but every migration would run
  once per tenant.
- **`202` only after RabbitMQ has confirmed.** Every request waits for the confirmation, and is refused while RabbitMQ is
  down. The other way, tenants would lose events that they believe are accepted.
- **A queue in front of the database.** Slow writes do not slow down the tenants, and a peak waits in the queue. The price
  is that usage is a moment behind, and that a tenant does not learn that an event conflicts with an earlier one.
- **The first event wins.** An event that could be changed later could change an invoice that was already sent.
- **Closing locks the tenant.** It is simple to reason about, but events of this tenant wait until its invoice is
  stored. Other tenants do not wait.
- **A late event goes to the next invoice** instead of changing the old one. A correction of a price that was wrong
  is not possible this way; that would need a credit note, which is left out.
- **Money is an integer number of cents**, and one rule rounds it once per month. Adding up rounded events would be wrong
  by up to half a cent for each event.
- **Usage is added up when the month is closed**, not counted along the way. There is no second number that could disagree
  with the events. The price is that closing reads all events of the month.
- **Expand/contract** needs three releases for one change. A short downtime would be cheaper, and for many systems it is
  the better choice.
- **API keys are stored as a plain SHA-256.** That is fast, and enough for 256 random bits. A password would need a
  slow hash.

## In production

- **`usage_events` partitioned by month.** It grows for ever now, and old months could move to cheaper storage.
- **Three RabbitMQ nodes with a quorum queue.** With one node, a broken disk loses the events that wait in it.
- **An alert on the age of the queue and on failed messages.** Nobody else notices when events stop being stored, and
  a month should not be closed before its events are.
- **PostgreSQL with a replica and backups**, and a tested restore.
- **A limit of requests per tenant**, so one of them cannot fill the queue for all.
- **FrankenPHP in worker mode.** Now Symfony starts again for every request. Worker mode keeps it in memory, which
  is faster, but then no state may survive from one tenant to the next.
- **The passwords from a secret store**, and HTTPS in front of the API.
- **SSO for operators** (OpenID Connect or SAML 2.0) instead of one shared key. Then the price history could say who
  made a change.
- **`close-month` on a schedule**, with an alert when a tenant fails.
- **A deploy that knows the steps** of a migration, instead of `docker compose up`.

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
once. `billing` closes a month three times at once while its events arrive. `load` runs `scripts/crash.sh`, and `upgrade`
goes from an old release to this one. It needs only Docker, and does not touch a running system or its data. CI runs the
same checks.

## What is left out

Taxes, legal invoice numbers, PDF, email and payments. An invoice here is the amount and how it was computed.

## License

[MIT](LICENSE)
