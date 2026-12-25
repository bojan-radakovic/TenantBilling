# TenantBilling

[![CI](https://github.com/bojan-radakovic/TenantBilling/actions/workflows/ci.yml/badge.svg?branch=main)](https://github.com/bojan-radakovic/TenantBilling/actions/workflows/ci.yml)

Usage-based billing for a multi-tenant SaaS, in Symfony. Tenants send usage events, and the service makes one
invoice per tenant and month. The goal is that every accepted event is billed exactly once, to the right
tenant, at the price of its month.

**In progress.** The foundation is ready: tenants, API keys and the isolation between tenants. Events and
invoices come next. [SPEC.md](SPEC.md) describes the whole project and its phases.

## How tenants are kept apart

The database does it, with row-level security, so a query that forgot its condition still sees one tenant only.

- Every row of a tenant has a `tenant_id`, which PostgreSQL compares with the setting `app.tenant_id`.
- `TenantContext` sets it for one transaction. After that it is gone, and a query fails instead of
  returning rows of the last tenant.
- The service connects as `billing_app`, which does not own the tables. The policies do not bind an owner.
- A test fails when a new table has a `tenant_id` but no policy.

The table `tenants` has no policy, because a key is looked up before the tenant is known.

## Run it

You need Docker with Compose, and nothing else.

```bash
cp .env.example .env    # then replace the passwords in .env
docker compose up --build --detach --wait api
```

This starts PostgreSQL, applies the migrations and serves the API on http://localhost:8085.

```bash
curl http://localhost:8085/health
```

Create two tenants. The API key is shown once, and only its hash is stored:

```bash
docker compose exec api php bin/console app:tenant:create Acme --included-units 1000 --price-per-1000 40
docker compose exec api php bin/console app:tenant:create Globex --currency USD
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

## Tests

```bash
scripts/check.sh
```

This checks the style, the types and known vulnerabilities, runs the tests against a real PostgreSQL, and
starts the whole system on an empty database. It needs only Docker, and does not touch a running system or its
data. CI runs the same checks.

## License

[MIT](LICENSE)
