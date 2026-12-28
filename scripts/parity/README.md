# API parity harness (Node to PHP)

Checks that the Laravel API (`apps/api-php`) returns the same status codes and JSON
as the NestJS API (`apps/api`) for the endpoints in `docs/api-contract-core.md`.
Each request goes to both backends with each backend's own Bearer token. Status
codes and bodies are normalised, then diffed. Node 20+, no npm dependencies.

## Files

| File | Purpose |
|---|---|
| `compare.mjs` | Runner. Logs in on both backends, sends the requests, writes `report.md`. |
| `differ.mjs` | Normalisation and diff logic used by the runner. |
| `requests.core.json` | Read-only (GET) checks for every core GET endpoint (130 requests). Safe on any DB copy. |
| `requests.write.json` | Opt-in mutating checks. Runs only with `--write` and `PARITY_ALLOW_WRITE=1`. |
| `selftest.mjs` | Self-test of the differ and the runner against two local fake servers. No DB needed. |
| `report.md` | Generated output (git-ignored). |

## Run it

1. Self-test (always first, no backends needed):

   ```
   node scripts/parity/selftest.mjs
   ```

2. Start the Node API. It listens on `API_PORT`, default 3001, so the base is `http://localhost:3001/api/v1`:

   ```
   cd apps/api && npm run start:prod   # or start:dev
   ```

3. Start the PHP API on the same database copy (read-only run) on port 8000:

   ```
   cd apps/api-php && php artisan serve --port=8000
   ```

4. Run the comparison with credentials in the environment (see below):

   ```
   PARITY_USER=... PARITY_PASS=... PARITY_EMP_USER=... PARITY_EMP_PASS=... \
     node scripts/parity/compare.mjs
   ```

   Useful options:

   ```
   node scripts/parity/compare.mjs --only employees,payroll   # module tags only
   node scripts/parity/compare.mjs --base-node http://host:3001/api/v1 --base-php http://host:8000/api/v1
   node scripts/parity/compare.mjs --ignore someKey --sort-by employeeCode
   node scripts/parity/compare.mjs --report /some/path/report.md
   ```

Quick check that the harness itself works, with no PHP API at all (Node against Node):

```
node scripts/parity/compare.mjs --only health --base-php http://localhost:3001/api/v1
```

## Environment variables

| Variable | Meaning |
|---|---|
| `PARITY_USER`, `PARITY_PASS` | Admin pass. Use a SUPER_ADMIN so role-gated routes run. Logged in on both backends. |
| `PARITY_EMP_USER`, `PARITY_EMP_PASS` | Optional employee pass for the `/me/*` and self-scoped checks. Without it, employee requests are SKIPPED. |
| `PARITY_BASE_NODE`, `PARITY_BASE_PHP` | Default base URLs (overridden by `--base-node`, `--base-php`). Defaults: `http://localhost:3001/api/v1`, `http://localhost:8000/api/v1`. |
| `PARITY_IGNORE_KEYS` | Extra comma-separated keys to mask (added to the defaults). |
| `PARITY_ALLOW_WRITE` | Must be `1` for `--write`. |

Without `PARITY_USER`, the run still goes ahead: public requests run, admin requests are SKIPPED. Credentials are never printed or written to the report.

## Write checks (`--write`): read this first

`requests.write.json` creates holidays, seeds defaults and generates a payroll run for 2026-12.
Run it only on two **COPIES** of the database, never the real one:

1. Make two identical copies of a database snapshot, e.g. `eitf_node` and `eitf_php`.
2. Point the Node API at `eitf_node` and the PHP API at `eitf_php`.
3. Run with `PARITY_ALLOW_WRITE=1 node scripts/parity/compare.mjs --write`.

The runner refuses `--write` unless `PARITY_ALLOW_WRITE=1` is set, and refuses when both
backends have the same base URL. It cannot tell whether two URLs share a database, so that
step is on you. Write checks run after the core list, so the core captures are available.

## How to read the report

`report.md` has four sections:

- **Header.** Base URLs, lists used, which credentials were configured (never their values), masked keys, sort key.
- **Totals.** Run, PASS, FAIL, ERROR, SKIP. Exit code 1 if FAIL or ERROR, 2 for usage or login problems.
- **Summary table.** One row per request: result, module, Node and PHP HTTP status, number of diffs.
- **Differences.** For each FAIL or ERROR, the diffs as `Path | Node | PHP`.

Path notation:

| Path | Meaning |
|---|---|
| `items[0].employeeCode` | Field inside an array element |
| `items.length` | Array length differs |
| `<status>` | HTTP status differs |
| `<content-type>` | MIME type differs (charset parameters are ignored) |
| `<body>` | One side is not JSON, or both are invalid JSON and differ |
| `<line N>` | CSV or text body: first differing line |
| `<filename>` | Content-Disposition filename differs (XLSX/PDF/CSV downloads) |
| `<missing>` | The key exists on only one side |

A `SKIP` is not a failure. It means a credential is missing, or a placeholder could not be
resolved because the request it depends on failed or was skipped. The reason is in the report.

## Normalisation rules

- **Volatile keys** (`id`, `requestId`, `timestamp`, `createdAt`, `updatedAt`, `ts`, `uptimeSec`,
  `memoryMb`, `accessToken`, `refreshToken`, `expiresAt`): the value is masked, but the key must
  still be present on both sides. A missing key is still a diff. A null on one side and a value on the other is still a diff.
- **Numbers** are rounded to 2 decimal places before comparison.
- **Arrays** keep the server's order, so an ordering mismatch is reported. Set `--sort-by <key>`
  or a per-request `"sortBy"` only for lists where order is genuinely unspecified.
- **Binary downloads** (XLSX, the TDS export, balance-sheet Excel) compare status, MIME type
  and filename only. Zip and PDF bytes carry timestamps.
- Per-request `"ignore": [...]` in a request entry adds masked keys for that request only.

## Request file format

```json
{
  "captures": [
    { "from": "employees.list", "path": "items.0.id", "as": "firstEmployeeId" },
    { "from": "payroll.runs", "path": "0.id", "match": { "year": 2026, "month": 10 }, "as": "run202610" }
  ],
  "requests": [
    { "name": "employees.detail", "tag": "employees", "path": "/employees/{{firstEmployeeId}}" },
    { "name": "me.profile", "tag": "employees", "path": "/me/profile", "auth": "employee" }
  ]
}
```

- `name` must be unique. `tag` is the module, used by `--only`.
- `auth`: `admin` (default), `employee`, or `none`.
- `method`, `query`, `body`, `ignore`, `sortBy` are optional.
- Captures are taken from each backend's own response, so each side resolves its own IDs. A
  capture only fills a variable from a 2xx JSON response. `match` filters an array before the path is applied.
- A capture source runs even when `--only` filters it out, so dependencies still resolve.

## Limits

- Only the core contract is covered (`docs/api-contract-core.md`). Out-of-scope routes are not in the lists.
- Read-only checks use one database snapshot. Node and PHP read the same data, so an ID mismatch is a real bug.
- `id` is masked, not compared by value, so an ID swap is not caught. Lists are compared by position, so a reordering is caught.
