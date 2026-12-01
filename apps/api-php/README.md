# EITF HRMS API — PHP (Laravel 12)

Rewrite of the NestJS API (`apps/api`, kept as the reference) for **Bluehost shared hosting**
(PHP 8.2+, PostgreSQL, no SSH, no Node). Same database schema, same HTTP contract
(`/api/v1/...`, same JSON). Integration branch: `flutter_tech_app`.

This directory is the **foundation only**: skeleton, schema baseline, core models, money
helper, Nest-compatible errors, health endpoint, tests, CI. Auth, payroll, attendance etc. are
ported on top of it by later work.

## Run locally

```bash
cd apps/api-php
composer install
cp .env.example .env        # points at the local demo DB (localhost:5435, eitf_hrms)
php artisan key:generate
php artisan serve --port=8000
curl http://localhost:8000/api/v1/health
```

Requires PHP 8.2+ with `pdo_pgsql`, `bcmath`, `mbstring`, `intl`, `gd`, `zip`.
Composer is pinned to `platform.php = 8.2.0` so the lock resolves for 8.2 hosting.

### Database

* The database is **shared with the Node API** (Prisma owns the schema). `database/schema.sql`
  is the Prisma baseline, regenerated with:
  `cd apps/api && npx prisma migrate diff --from-empty --to-schema-datamodel prisma/schema.prisma --script > ../api-php/database/schema.sql`
* Migration `0000_00_00_000000_baseline_schema` runs that SQL **only if `companies` does not exist**
  (no-op on an existing DB; builds an empty/test DB). Re-generate `schema.sql` whenever
  `schema.prisma` changes.
* Laravel's own tables are prefixed `laravel_` (`laravel_cache`, `laravel_cache_locks`,
  `laravel_jobs`, `laravel_job_batches`, `laravel_failed_jobs`) and Laravel's `migrations`
  table is the only other addition. No sessions table: the API is stateless (cache/session = file,
  queue = database; no Redis).
* Do **not** run `php artisan migrate` against the demo DB unless you intend to add those tables.

### Tests

```bash
# one-time: create the test DB (separate from eitf_hrms!)
php -r '(new PDO("pgsql:host=127.0.0.1;port=5435;dbname=postgres","eitf","eitf_dev_password"))->exec("CREATE DATABASE eitf_hrms_php_test");'
DB_DATABASE=eitf_hrms_php_test php artisan migrate --force
vendor/bin/phpunit
```

`phpunit.xml` pins `DB_DATABASE=eitf_hrms_php_test`, and `tests/TestCase.php` aborts if any
other database is configured. Tests that write use `DatabaseTransactions`.
(On PHP 8.6 Laravel 12 prints `spl_object_hash` deprecations — harmless, PHP 8.2 is the target.)

## Conventions for porting a Nest module

| Nest | PHP |
|---|---|
| `src/<module>/<module>.controller.ts` | `app/Http/Controllers/Api/V1/<Module>Controller.php` (extend `Controller`, return `$this->respond($data)`) |
| `<module>.service.ts` | `app/Services/<Module>/<Name>Service.php` (plain classes, constructor-injected) |
| DTO + `class-validator` | `app/Http/Requests/<Module>/<Name>Request.php` (FormRequest). Validation failures already render as Nest's 400 |
| `@Roles(...)`, guards | middleware in `app/Http/Middleware` (route alias) and/or Policies; apply via `Route::middleware(...)` |
| `@Public()` | route outside the auth middleware group |
| Prisma model | `app/Models/*` (see below) |
| `ConfigService` | `config/*.php` + `.env` |
| cron / `@Cron` | `routes/console.php` Schedule + one cPanel cron `php artisan schedule:run` |

Register routes in `routes/api.php` (already under `/api/v1`). Keep path, verb and JSON identical
to Nest; `ROUTE-CHECKLIST.md` at the repo root lists the routes.

### Response / JSON rules (important)

* **Always return payloads via `$this->respond(...)`** (or `Money::serializeMoney`). It mirrors
  Nest's `MoneySerializeInterceptor`: every `BigDecimal` → number with 2 dp, Eloquent models →
  Prisma-shaped **camelCase** arrays (`toApi()`, includes loaded relations), dates → ISO-8601 UTC with
  ms (`2026-01-01T00:00:00.000Z`, also for `@db.Date` columns, as Prisma does).
  Nest has no `{data: ...}` envelope — bodies are returned as-is.
* **Errors**: `App\Exceptions\ApiExceptionRenderer` is a port of `AllExceptionsFilter`. Shape:
  `{ statusCode, message (string), code?, requestId (8 chars), timestamp, path }`.
  Throw `new ApiException(409, 'message', 'OPTIONAL_CODE')` for Nest's `ConflictException` etc.
  Unknown routes → 404 `Cannot GET /api/v1/x`; `findOrFail` → 404 `Record not found.`;
  PG unique/FK/missing-table errors are mapped like the Prisma error codes.
  **Note**: contrary to NestJS's default ValidationPipe output, this API's filter flattens
  validation errors: `statusCode 400`, `message` = all messages joined by `", "`, **no `error` field**.
  The PHP port reproduces that actual behaviour.
* **Time**: DB `TIMESTAMP(3)` columns hold **UTC** (Prisma), so `app.timezone = UTC` and models
  read/write UTC. Business calendar logic (attendance day, payroll month) uses
  `config('app.business_timezone')` = `Asia/Kolkata` explicitly — same as the Node code
  (`COMPANY_TZ`). Never rely on the default timezone for business days.
* **Money**: `App\Support\Money` mirrors `common/money.ts` (same names, camelCase): `money, round2, add,
  sub, mul, div, percentOf, sum, sumBy, max, min, nonNegative, toNumber, toNumberOrNull, toDb,
  toDbOrNull, toFixed2, serializeMoney`. HALF_UP to 2dp, 20-significant-digit emulation of
  decimal.js, null/garbage → 0. `Money::toPlain()` gives decimal.js-style `toString()` (no
  trailing zeros). DECIMAL columns use the `MoneyCast` (BigDecimal in, 2dp string out). Never use floats
  for money. `Float` Prisma columns (leave days etc.) are plain `float` casts.
* **IDs**: Prisma `cuid()` is generated client-side; the DB has no default. `BaseModel` uses
  `HasCuid` (`App\Support\Cuid`) so `Model::create()` works. When inserting with the query
  builder, call `Cuid::generate()` yourself.
* **Column names**: models use snake_case DB columns as attributes; API output is camelCase
  via `toApi()`. `created_at` / `updated_at` are NOT NULL **without DB default** for most tables — Eloquent
  sets them; with raw inserts set them yourself. Tables without `updated_at` set `UPDATED_AT = null`.
* **Prisma enums** are real PG enum types; assign plain strings. `String[]` columns use `PgTextArray`.
* **Auth**: `config/auth.php` has no guards (stateless; no Laravel `users` table/provider).
  The auth port should add a JWT guard + `refresh_tokens` handling mirroring Nest.
* **CORS**: `config/cors.php`, origins from `CORS_ORIGINS` (comma list), credentials on.

## Structure

```
app/Casts/            MoneyCast (DECIMAL <-> BigDecimal), PgTextArray (text[])
app/Exceptions/       ApiException, ApiExceptionRenderer (Nest error shape)
app/Http/Controllers/ Controller (respond()), Api/V1/HealthController
app/Models/           BaseModel + core models
app/Support/          Money, Cuid
bootstrap/app.php     routing (apiPrefix api/v1), JSON exception rendering for api/*
database/schema.sql   Prisma baseline;  database/migrations/ baseline + laravel_* tables
routes/api.php        all HTTP routes (/api/v1)
tests/                Unit (Money port), Feature (health, error format, models)
```

## Models done (core tables only; the other ~70 are not ported yet)

Table → model: `companies` Company, `company_settings` CompanySetting, `users` User (hides
password_hash/totp_secret), `roles` Role, `user_roles` UserRole, `refresh_tokens` RefreshToken,
`otp_challenges` OtpChallenge, `audit_logs` AuditLog, `employees` Employee, `holidays` Holiday,
`shifts` Shift, `shift_assignments` ShiftAssignment, `attendance_records` AttendanceRecord,
`attendance_punches` AttendancePunch, `leave_types` LeaveType, `leave_balances` LeaveBalance,
`leave_applications` LeaveApplication, `leave_approval_steps` LeaveApprovalStep, `leave_ledger`
LeaveLedgerEntry, `salary_components` SalaryComponent, `employee_salary_structures`
EmployeeSalaryStructure, `employee_salary_lines` EmployeeSalaryLine, `employee_payroll_configs`
EmployeePayrollConfig, `payroll_runs` PayrollRun, `payroll_lines` PayrollLine (= payslip lines),
`statutory_rule_sets` StatutoryRuleSet.

Schema notes: there are **no departments/designations tables** — `employees.department` and
`designation` are plain strings. A "payslip" is a `payroll_lines` row (`earnings_json` /
`deductions_json`). Add further models the same way (extend `BaseModel`, set `$table`, casts).

## Shared foundation for module ports (read before porting a module)
- **PHP version:** run everything with PHP 8.2 to match Bluehost: `/opt/homebrew/opt/php@8.2/bin/php` (e.g. `/opt/homebrew/opt/php@8.2/bin/php vendor/bin/phpunit`). PHP 8.6 deprecations break tests.
- **Routes:** one file per module, `routes/api/<module>.php`, auto-loaded by `routes/api.php`. Never edit another module's route file.
- **Auth:** `Route::middleware('auth.jwt')` (JwtAuthenticate) and `->middleware('roles:HR,ADMIN,SUPER_ADMIN')` (RequireRoles, Nest @Roles semantics, 403 `Forbidden resource`). Current user: `App\Support\AuthUser::of($request)` (id, companyId, roles, employeeId, moduleAccess, forcePasswordChange).
- **Tokens:** `App\Services\Auth\AccessToken` (HS256, `{sub, companyId, roles}`, JWT_ACCESS_SECRET), the same as Node.
- **Settings:** `App\Support\Settings::get/bool/number/put` (company_settings JSON).
- **Audit:** `App\Support\Audit::log(...)` (sanitised like Node).
- **Tests:** `use DatabaseTransactions;` plus `Tests\Support\Fixtures::company()/user()/employee()` and `$this->authHeaders($user)`.

## B4 port: company, employees, employee-import, holidays, shifts
Routes `routes/api/{company,employees,employee-import,holidays,shifts}.php`; services under `app/Services/{Company,Employees,EmployeeImport,Holidays,Shifts}`.
- DTO validation: `App\Http\Requests\NestRequest` + `NestValidator` reproduce class-validator (`whitelist`/`forbidNonWhitelisted`) messages and ordering; reuse them for other modules (schema DSL documented in `NestValidator`). They read the raw body so Laravel's TrimStrings / ConvertEmptyStringsToNull do not alter input.
- `App\Services\Employees\Payroll\{PayrollCalculator,Statutory}` are a port of the preview/statutory engine (payroll-calculator.ts + payroll/statutory) needed by `employees/:id/payroll-config`; the payroll module can adopt or replace them.
- Node quirks kept: employee password DTO min length is 8 (service text says 5); `GET /me/shift` with no assignment returns an empty 200 body; POST routes return 201; `employees` list query rejects unknown params with 400.
