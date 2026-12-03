# Bakes daily net sales API

The route is disabled until a dedicated token hash is configured. It does not
accept a regular POS login in place of the token, and the token cannot
authenticate other routes. It returns completed Manila business dates only.

1. Generate a 32-byte random token encoded as lowercase hex in a secure local
   environment (for example, with `openssl rand -hex 32`). Save it in the
   authorized client's secret storage, never in Git, chat, or a URL.
2. Hash that exact 64-character token with SHA-256 and no trailing newline.
   Configure only the lowercase hex digest as
   `BAKES_DAILY_SALES_TOKEN_SHA256` on the HTTPS-serving deployment. Refresh
   Laravel's cached config and reload long-running workers, if used.
3. From the authorized client send `Authorization: Bearer <token>` and
   `Accept: application/json` to
   `GET /api/v1/bakes/daily-sales?from=YYYY-MM-DD&to=YYYY-MM-DD`.
   An unauthenticated request must get 401 before opening the integration.
4. Remove or replace the configured digest and refresh config to revoke or
   rotate access. Do not log Authorization headers or cache API responses.

See [the OpenAPI contract](bakes-daily-sales.openapi.yaml). Net sales include
negative payment ledger entries, such as refunds, on their ledger transaction
dates. Divide integer centavos by 100 for pesos. Missing dates mean that there
were no payment ledger entries, not that the shop was necessarily closed.
These totals are not historical snapshots; a strict as-of backtest must also
account for when ledger entries were recorded, using the existing replay flow.

Run `php artisan test --filter=BakesDailySalesTest` against the testing
database to verify the route without live data or production credentials.
