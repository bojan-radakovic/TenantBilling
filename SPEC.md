# TenantBilling — spec

A small Symfony service for usage-based billing in a multi-tenant SaaS. Tenants send usage events
(for example minutes of video watched), the service counts them and makes a monthly invoice per
tenant. The point of the project is the hard parts: every accepted event is billed exactly once, to
the right tenant, at the price of its month, also when messages arrive twice, workers die or a month
is closed while events are still arriving.

Work phase by phase. Plan each phase before writing code, keep the code small and readable, and ask
before adding any dependency not listed here.

## Stack

- PHP 8.5, served by FrankenPHP (`dunglas/frankenphp`, PHP 8.5 image) in its classic mode, with the
  extensions `amqp`, `pcntl` (so a worker finishes its message before it stops) and `pdo_pgsql`
- Symfony 7.4 LTS. Every Symfony package stays on 7.4, even though 8.x exists: `framework-bundle`, `console`,
  `flex`, `runtime`, `yaml`, `security-bundle`, `validator`, `monolog-bundle`, `messenger`,
  `amqp-messenger`, `doctrine-messenger` (only for failed messages)
- Doctrine ORM 3 and DBAL 4 with `doctrine-bundle` and `doctrine-migrations-bundle`
- PostgreSQL 19
- RabbitMQ 4.4
- `brick/money` for amounts (no floats)
- OpenAPI 3.0.3, written by hand and first, in `openapi.yaml`. Not 3.1: the validator below ignores some of
  its rules, such as `const` and a numeric `exclusiveMinimum`
- Tests: PHPUnit 13, `symfony/browser-kit`, `league/openapi-psr7-validator` with
  `symfony/psr-http-message-bridge` and `nyholm/psr7`
- Style and static analysis: PHP-CS-Fixer, PHPStan with its Symfony and Doctrine extensions
- Docker Compose for local runs and tests, GitHub Actions for CI. Nothing but Docker is needed

## Domain rules

### Tenants and isolation

- A tenant has a name, one currency (EUR or USD) that never changes, one or more API keys and
  `closed_through`, the last month that was closed. The last active key cannot be revoked.
- PostgreSQL row-level security keeps tenants apart. Every table with a `tenant_id` has a policy that
  compares it with the setting `app.tenant_id`. So it also covers raw SQL and a repository method that
  forgot the condition, which a Doctrine filter would not.
- All work for a tenant runs through one class, which opens a transaction and sets `app.tenant_id` for this
  transaction only. A long-running worker therefore cannot carry the tenant of one message into the next.
  The entity manager is cleared between tenants.
- Without a tenant, reading a row of such a table is an error, not an empty answer.
- Foreign keys between tables of a tenant include `tenant_id`, so a row can never point to a row of
  another tenant.
- `tenants` itself has no policy, because closing a month has to find every tenant. An API key is looked up by a function
  that may look past the policy of `api_keys`, because the tenant is not known yet. Failed
  messages have none either: only an operator reads them.
- Two database roles: `billing_owner` owns the schema and runs the migrations, and `billing_app` is used by
  the service with only the privileges it needs. The owner of a table is not bound by its policies, so the
  service must never connect as the owner.

### Access

- Tenants send `Authorization: Bearer <key>`. Keys are random, shown once by the command that creates the
  tenant, and stored only as a SHA-256 hash.
- The operator has a separate key, made by `app:operator-key:create`; its hash is in the environment. Only the
  operator can set prices, and it cannot read usage or invoices. A key without the right gets `403`.
- A tenant that asks for data of another one gets `404`, the same as for data that does not exist.

### Usage events

- An event has `event_id` (chosen by the tenant), `occurred_at` and `quantity`, a positive integer. There is
  one kind of usage.
- `POST /usage-events` accepts 1 to 1,000 events. The whole request is validated first, and becomes one
  message, so it is accepted as a whole or not at all.
- An `event_id` has 1 to 100 visible ASCII characters, a `quantity` is at most 1,000,000,000, and a request is at most
  1 MB. An unknown field is an error.
- `202` is sent only after RabbitMQ has confirmed the message (`confirm_timeout` is set; without it Symfony
  does not wait). Without a confirmation the answer is `503`, and the tenant sends the same request again.
- `occurred_at` may be at most 5 minutes in the future and 90 days in the past, and not before the first price
  plan, because such an event would have no price.
- The handler inserts a message in one transaction through DBAL, with `ON CONFLICT DO NOTHING` on
  (`tenant_id`, `event_id`). A duplicate is normal here, not an exception, and an exception would close the
  entity manager.
- The same `event_id` with other content: the first one stays, and the second is recorded in
  `event_conflicts`. The answer was already `202`, so the tenant cannot be told in it.

### Retries and failures

- Errors are retried 5 times, after 1, 2, 4, 8 and 16 seconds. While the database is down, messages are retried
  without a limit, because the failed messages are stored in the same database.
- A message that still fails for another reason goes to the failure transport, a table in PostgreSQL.
  RabbitMQ cannot be used for it, because Symfony cannot list the messages of an AMQP queue. `messenger:failed:show`
  and `messenger:failed:retry` are the tools for it; there is no command of our own.

### Prices and money

- A price plan has a tenant, the first month in which it is valid, the included units, and the price of
  1,000 further units in minor units. A price per single unit in cents could not express 0.0004 EUR.
- The first plan is created with the tenant and starts in the current month. Later ones can only start in a future month, and can be
  corrected until it starts, so a price never changes for usage that has already happened.
- The charge of a month is `max(0, units − included) × price / 1000`, rounded once, half up, to minor units.
  Amounts are `bigint` in the database and `brick/money` in PHP.
- Every change to a price plan is written to `price_audit` in the same transaction by a Doctrine listener:
  who, when, the old and the new value. Changes that bypass the ORM would not be seen, so `billing_app` may
  only write plans through it, and a test checks the only path that does.

### Invoices

- `app:invoices:close-month 2027-01` makes one invoice per tenant. Months are in UTC. Only a month that has
  ended can be closed, and in order.
- Closing locks the row of the tenant (`PESSIMISTIC_WRITE`), and the handler of usage events takes a shared lock
  on the same row. So an event is either stored before the invoice is computed, or sees that the month is closed.
- Each event stores its `billing_month`: the month of `occurred_at`, or the first open month if that one is closed.
- An invoice has a line for its own month, also without usage, and one for each earlier month with late events. The amount of a
  late line is the charge for all units of that month now, minus what was already invoiced for it. So late events use
  the price and the remaining included units of their own month, and the lines of a month always add up to one
  charge for all its events.
- A second run changes nothing: `closed_through` says that the month is done, and a unique index on
  (`tenant_id`, `month`) is the second line of defence. If one tenant fails, the others are still closed.
- Invoices never change. `billing_app` may only insert and read them.

## Data model

- `tenants`: `id`, `name`, `currency`, `closed_through`, `created_at`
- `api_keys`: `id`, `tenant_id`, `key_hash` (unique), `created_at`, `revoked_at`
- `price_plans`: `id`, `tenant_id`, `valid_from`, `included_units`, `price_per_1000`.
  Unique (`tenant_id`, `valid_from`)
- `price_audit`: `id`, `tenant_id`, `actor` (`operator` or `console`), `old_value`, `new_value`, `created_at`
- `usage_events`: `tenant_id`, `event_id`, `occurred_at`, `quantity`, `billing_month`, `received_at`.
  Primary key (`tenant_id`, `event_id`)
- `event_conflicts`: `id`, `tenant_id`, `event_id`, `occurred_at`, `quantity`, `received_at`. The same conflict is
  stored once
- `invoices`: `id`, `tenant_id`, `month`, `total`, `created_at`. Unique (`tenant_id`, `month`)
- `invoice_lines`: `id`, `tenant_id`, `invoice_id`, `usage_month`, `units`, `amount`

Ids are `bigint` identity columns.

## API

- `POST /usage-events` — tenant
- `GET /tenants/{id}/usage?month=2027-01` — tenant
- `GET /tenants/{id}/invoices` and `GET /invoices/{id}` — tenant
- `PUT /tenants/{id}/price-plans/{month}` — operator
- `GET /health`

Errors are `application/problem+json`. Tests check every response against `openapi.yaml`, from the phase that
adds the endpoint.

## Phases and acceptance criteria

### Phase 1 — foundation
- Symfony skeleton, Docker image, Compose with PostgreSQL, both database roles, `tenants` and `price_plans`,
  isolation, API keys, `app:tenant:create`, `scripts/check.sh` and CI.
- Accept: as `billing_app`, tenant A cannot read or write rows of tenant B, also with raw SQL; without a tenant the
  query fails; after one tenant's work the next one sees only its own rows.
- Accept: a test fails if a table with `tenant_id` has no policy.

### Phase 2 — ingestion
- `POST /usage-events`, the worker, duplicates, conflicts, retries, the failure transport, `GET .../usage`.
- Accept: the same batch sent several times at once is counted once; no `202` without a confirmation of RabbitMQ;
  a message that cannot be processed can be listed and replayed.

### Phase 3 — billing
- Prices, audit, closing a month, late events, invoices over the API.
- Accept: closing twice, or twice at once, makes one invoice; an event that arrives during closing is on exactly one
  invoice; for random events and closings, the lines of each month add up to one charge for all its events.

### Phase 4 — crashes and a migration without downtime
- A script that sends events while the worker, RabbitMQ and PostgreSQL are killed. Every event with a `202`
  is on an invoice once.
- One real change in expand/contract steps: the key moves from `tenants.api_key_hash` to a table `api_keys`, so a key can
  be replaced while the old one still works. Old and new code run at the same time under load, without a failed
  request.

### Phase 5 — README
- What it shows, diagrams, "Break it", measurements (`scripts/measure.sh`), decisions and trade-offs, what would change in production, and a
  short recording. It claims only what was measured.

## Out of scope

- Payments, taxes, PDF and email.
- A user interface.
- Several kinds of usage, and more than one currency per tenant.
- SSO (SAML 2.0 and OpenID Connect are the next step in the README).
