# EITF HRMS: Core API Contract (v1)

Frozen contract for the PHP (Laravel) rewrite and the Flutter app. Source of truth is the NestJS API in `apps/api/src`. Every endpoint below was read from its `*.controller.ts`, its DTO classes (class-validator rules) and the service method that handles it.

Conventions in this document:
- Paths are full paths including the global prefix `/api/v1`.
- `(verify)` marks a field, status or behaviour I could not confirm line by line. See section 17.
- "ALL" in the Roles column means no `@Roles` decorator: any authenticated, active user (any role, including EMPLOYEE).
- "PUBLIC" means `@Public()`: no token required.
- Roles: `SUPER_ADMIN`, `HR`, `ADMIN`, `EMPLOYEE`. Several controllers repeat the same role in `@Roles`; the duplicates are ignored here.

## Table of contents

1. Cross-cutting rules
2. Auth (incl. OTP login and 2FA)
3. Health
4. Company (settings, policies)
5. Employees (incl. employee profile and per-employee payroll config)
6. Holidays
7. Shifts
8. Leave
9. Attendance
10. Payroll (salary structures, runs, payslips, ESD, loans, reimbursements, statutory rules, tax opening, exports)
11. Reports and balance sheets
12. Employee self-service (`/me/*` and related)
13. SMS (service only)
14. Out of scope, referenced by this contract
15. Enums and constants
16. Endpoint count
17. Unverified items

---

## 1. Cross-cutting rules

### 1.1 Base URL and prefix
- Global prefix is `api/v1` (`API_PREFIX`, default), so every path is `/api/v1/...`.
- Swagger UI exists only when `NODE_ENV != production` at `/api/docs`. Not part of the contract.
- JSON body limit 4 MB; urlencoded limit 12 MB.
- Health: `GET /api/v1/health` (section 3).

### 1.2 Authentication
- Header: `Authorization: Bearer <accessToken>`. Access token is a JWT (HS256, `JWT_ACCESS_SECRET`). Its payload is `{ sub: userId, companyId, roles }`, but the server does not trust the roles in the token: `JwtStrategy.validate` reloads the user from the database on every request.
- The user must exist with `status` in `ACTIVE` or `PENDING_PASSWORD_CHANGE`, otherwise 401.
- Access token lifetime = `security.session_timeout_minutes` (default 480), returned as `expiresInMinutes`.
- Request user object (`req.user`) used by every controller:
  `{ id, companyId, email, mobile, displayName, roles: string[], employeeId | null, moduleAccess: string[], forcePasswordChange }`.
- Missing or invalid bearer token: 401 with message `Unauthorized` (passport default) (verify).

### 1.3 Guard chain (applies to every route, in this order)
1. `ThrottlerGuard`: per IP. General limit `THROTTLE_LIMIT_PER_MINUTE` (default 1200/min). Route-specific limits are in section 2. Exceeded: 429.
2. `JwtAuthGuard`: skipped for `@Public()`. Otherwise requires a valid bearer token (401).
3. `PasswordChangeGuard`: if the user has `forcePasswordChange = true`, every route returns 403 `{ code: "PASSWORD_CHANGE_REQUIRED" }` except routes marked `@AllowDuringPasswordChange()`. Those are: `POST /auth/password/change`, `POST /auth/logout`, `POST /auth/refresh`, `GET /auth/me`. Only the password change clears the block, so a flagged user must call it first.
4. `RolesGuard`: if the route has `@Roles(...)`, the user must hold at least one listed role (403). Routes with no `@Roles` allow any authenticated user.
5. `IpAllowlistGuard`: for authenticated users, the company's IP allowlist (`security.*` settings) is enforced against `req.ip` (behind a proxy set via `TRUST_PROXY`). Blocked: 403.
6. `Require2faGuard`: if `security.require_2fa_for_admins` is true and the user is SUPER_ADMIN, HR or ADMIN without TOTP enabled, every route returns 403 with message `2FA is required for Super Admin/HR. Complete setup via POST /auth/2fa/setup and /auth/2fa/confirm.` Exempt by URL substring: `/auth/2fa`, `/auth/me`, `/auth/logout`, `/auth/password`.

Note: the guards run in global `APP_GUARD` order listed above; `@Public()` bypasses 2, 3, 4 and 6.

### 1.4 Session transport: web vs mobile
Login, OTP verify, setup, and refresh return the same session object. Transport differs by client:

| Client | How it identifies itself | Refresh token location |
|---|---|---|
| Mobile / API | Sends nothing extra | `refreshToken` in JSON body (in session response and in refresh/logout request body) |
| Web | Sends `X-Client: web` on login/OTP/setup | Set in httpOnly cookie `eitf_rt`, Path `/api/v1/auth`, SameSite=Strict, Secure unless `COOKIE_SECURE=false`, max age = `JWT_REFRESH_TTL` (default 7d). Omitted from the JSON body. |

- On `POST /auth/refresh` and `POST /auth/logout`, if the refresh token is read from the cookie, the request MUST send header `X-CSRF: 1`. Otherwise 403 `{ code: "CSRF_HEADER_REQUIRED", message: "Missing X-CSRF header." }`. Body token takes precedence over the cookie.
- A web refresh always rotates the cookie. A failed web refresh clears the cookie.
- Refresh tokens rotate: each successful refresh revokes the presented token and returns a new one.

### 1.5 Request validation
- Global `ValidationPipe({ whitelist: true, forbidNonWhitelisted: true, transform: true })`.
- Any JSON body field not declared in the DTO returns 400 (`"property X should not exist"`). Clients must not send extra keys.
- Routes that take the body without a DTO class (`PUT /company/logo` and `PUT /payroll/tax-opening-balances`) are not validated by class-validator. Only the service checks apply.
- Validation error messages are arrays, joined with `", "` in the error body (see 1.6).
- Money fields accept JSON numbers; see 1.8.

### 1.6 Error format
All errors (including validation) use one shape:

```json
{
  "statusCode": 404,
  "message": "Employee not found",
  "code": "OPTIONAL_MACHINE_CODE",
  "requestId": "1a2b3c4d",
  "timestamp": "2026-11-30T10:00:00.000Z",
  "path": "/api/v1/employees/abc"
}
```
- `code` is present only for some errors (see 1.3 and section 2).
- `message` is a string. Validation failures join messages with `, `.
- 5xx messages are generic (`Server error (ref <requestId>). Please try again.`) unless the thrown error carries a safe message.
- Extra fields that some exceptions carry (for example `retryAfterSeconds` on OTP rate limits) are DROPPED by the filter. Clients receive only `statusCode`, `message`, optional `code`, `requestId`, `timestamp`, `path`.

Status codes used: 200 for GET, PUT, PATCH and DELETE. POST routes return Nest's default 201 because no in-scope controller sets `@HttpCode` (verify, see section 17). 400 validation or business rule, 401 missing or bad credentials or session, 403 role, permission or guard, 404 not found or out of tenant, 429 rate limit, 503 OTP or SMTP not configured or database unavailable. 409 is not used.

### 1.7 Dates and times
- Date-only values (leave dates, holiday dates, attendance `date`, shift assignment `date`, payroll `effectiveFrom`) are sent and accepted as `YYYY-MM-DD`. Prisma `@db.Date` columns serialize in JSON as ISO datetimes at UTC midnight (`2026-11-30T00:00:00.000Z`). Clients must accept both forms (verify per endpoint).
- Timestamps are ISO 8601 UTC strings (`createdAt`, `checkInAt`, etc.).
- Attendance day boundary and weekly-off logic: day keys are UTC dates. Weekly off in `markForEmployee` uses the server local `getDay()` (verify); calendars use UTC. Keep the server TZ UTC or Asia/Kolkata consistently.
- Scheduled jobs run in `Asia/Kolkata`: system logout at 21:00 daily, hourly catch-up at minute 8.

### 1.8 Money and numbers
- Money columns are `DECIMAL(14,2)`. A global interceptor (`MoneySerializeInterceptor`) converts every Prisma `Decimal` in every response to a JSON number rounded to 2 decimal places. Clients receive numbers, never strings.
- `Float` columns (leave `days`, `opening`, `accrued`, `used`, `latitude`, `longitude`, `accuracyM`) are plain JSON numbers.
- IDs are strings (cuid). Employee code is a string like `EITF001`.

### 1.9 Pagination
- Only `GET /employees` is paginated: query `page` (default 1), `pageSize` (default 20, max 100). Response: `{ total, page, pageSize, items: [...] }`.
- All other list endpoints return a bare JSON array with no paging. Some accept a `limit` (holiday audit default 100 max 500; reports audit default 200; attendance audit fixed 500; ESD ledger in ESS fixed 50).

### 1.10 File downloads
Excel, CSV, PDF-as-HTML and text exports return `Content-Disposition: attachment; filename="..."` with the content type listed per endpoint. The PDF "export" returns an HTML document (`text/html; charset=utf-8`) to print, not a PDF binary.

### 1.11 Roles and scope conventions
- `SUPER_ADMIN`: full access. Payroll runs, payroll generation, approval and payment are SUPER_ADMIN only.
- `HR`: people operations (employees, holidays, shifts, leave approvals, attendance corrections, loans and reimbursement queues).
- `ADMIN`: manager-level. Sees attendance and team views, approves leave at step 1 (reporting-line approver), can review loans, sees reports. Service helpers often treat ADMIN like HR (for example `isHr` includes ADMIN). Controller `@Roles` decides the outer gate; the service decides fine detail (verify per endpoint).
- `EMPLOYEE`: self-service only. Services scope every read to `user.employeeId`. An EMPLOYEE with no linked employee profile gets 403 `No employee profile` on self-service routes.

### 1.12 Known quirks (keep or fix deliberately)
- `PUT /me/profile` and `PATCH /me/profile` (ESS alias) ALWAYS return 403 `Employees cannot edit their profile...`. Self-service profile edits are disabled by design today.
- `POST /employees` password minimum is 8 in the DTO but 5 in the service check. The DTO wins at the HTTP layer.
- `GET /attendance/team` is decorated for SUPER_ADMIN, HR, ADMIN only, but the service also handles a manager (EMPLOYEE) path. The EMPLOYEE path is unreachable over HTTP.
- `POST /shifts/assign` returns the full Employee row (`include: { employee: true }`) to HR. Sensitive fields are included (verify and trim in the rewrite).
- Payroll status `APPROVED` is checked in several places but the code never writes it. Approval writes `LOCKED` directly. Treat `APPROVED` as legacy (verify).

---

## 2. Auth

Controller: `apps/api/src/auth/auth.controller.ts`, prefix `/api/v1/auth`.

### 2.0 Session response (shared)
Returned by `POST /auth/otp/verify`, `POST /auth/login`, `POST /auth/refresh`, `POST /auth/setup/super-admin`.

```json
{
  "accessToken": "jwt",
  "refreshToken": "string (omitted for web clients; sent in eitf_rt cookie instead)",
  "forcePasswordChange": false,
  "mustEnable2fa": false,
  "expiresInMinutes": 480,
  "user": {
    "id": "cuid",
    "companyId": "cuid",
    "loginId": "EITF001 | SA001 | HR001",
    "email": "string | null",
    "mobile": "string | null",
    "displayName": "string",
    "roles": ["EMPLOYEE"],
    "employeeId": "cuid | null",
    "moduleAccess": ["string"],
    "totpEnabled": false,
    "forcePasswordChange": false
  }
}
```
- `mustEnable2fa` is true when the user is SUPER_ADMIN, HR or ADMIN, has no TOTP, and `security.require_2fa_for_admins` is on.
- Refresh tokens are opaque strings. Store only a hash server side.

### 2.1 Endpoints

| # | Method and path | Roles | Request | Response | Errors and notes |
|---|---|---|---|---|---|
| AU1 | GET `/api/v1/auth/otp/status` | PUBLIC | none | `{ enabled: bool, channel: "sms" \| "email" \| null, codeLength: 6, expiresInSeconds: 300, resendAfterSeconds, configurationError?: string }` | Tells the login page whether mobile OTP login is available. `configurationError` appears only when disabled. |
| AU2 | POST `/api/v1/auth/otp/request` | PUBLIC. Throttle 30/min per IP. | body: `mobile` string 10 to 15 chars (normalized to a 10-digit Indian mobile); `companyId?` string | `{ message: string, channel: "sms" \| "email" \| null, expiresInSeconds, resendAfterSeconds }` | Same response whether or not the number is registered (no enumeration). 400 invalid mobile or unknown `companyId`. 429 per IP per hour (`OTP_MAX_PER_IP_PER_HOUR`, default 300) or resend cooldown (`Please wait N seconds...`). 503 if neither SMS nor SMTP configured. Only EMPLOYEE accounts with an active linked employee get a code. |
| AU3 | POST `/api/v1/auth/otp/verify` | PUBLIC. Throttle 60/min per IP. | body: `mobile` string 10 to 15; `code` string 4 to 8 (the code is 6 digits); `companyId?`; `totpCode?` | Session response (2.0) | 401 `Invalid or expired OTP.`, `This OTP has expired. Please request a new OTP.`, `No active OTP for this number...`, `Too many incorrect attempts...`, or the "incorrect, N attempts left" message. 401 `Invalid 2FA code` if TOTP is enabled and the code is missing or wrong. 401 generic invalid if the account became ineligible. 403 if the account is locked. Wrong codes are counted per challenge; after the limit, the challenge is dead and a new OTP is required (the limit is 5 per the rate-limit comments; verify). |
| AU4 | GET `/api/v1/auth/setup/status` | PUBLIC | none | `{ needsSetup: bool, webSetupAllowed: bool }` | `needsSetup` is true when no active SUPER_ADMIN exists. Uses the first active company. |
| AU5 | POST `/api/v1/auth/setup/super-admin` | PUBLIC. Throttle 3/min per IP. | body: `email` string min 5 (not checked as email); `mobile` string 10 to 15; `displayName?`; `password` min 8; `confirmPassword` min 8; `companyId?` | Session response (2.0), `forcePasswordChange: true` | 403 `System is already configured.`. 403 if production and `ALLOW_WEB_SETUP` is not `true` (use the server console instead). 400 passwords do not match. 400 password rejected by company password policy (`security.validatePassword`). 400 email already in use. |
| AU6 | POST `/api/v1/auth/login` | PUBLIC. Throttle 60/min per IP. | body: `identifier?` string min 3 (login ID or email); `email?` string min 3 (legacy alias for identifier); `password` string min 5; `companyId?`; `totpCode?` | Session response (2.0) | Provide `identifier` or `email`, else 400 `Provide a User ID or email address`. 401 `Invalid User ID/Email or Password.` (also used for unknown user). 401 `Employee profile is inactive. Contact HR or Super Admin.` 401 `Invalid 2FA code`. 403 account locked (lockout after repeated failures, `security.lockout_minutes`, default 30) or `This account is inactive...`. Repeated failures per IP are throttled in memory and return 429 (verify message). |
| AU7 | POST `/api/v1/auth/refresh` | PUBLIC; AllowDuringPasswordChange. Throttle 120/min per IP. | body: `refreshToken?` string (mobile). Web: cookie `eitf_rt` plus header `X-CSRF: 1`. | Session response (2.0). Web gets a rotated cookie. | 401 `Missing refresh token` if neither body nor cookie. 401 `Invalid refresh token` (unknown, revoked, expired, or user not ACTIVE/PENDING). 403 `CSRF_HEADER_REQUIRED` for cookie refresh without `X-CSRF: 1`. |
| AU8 | POST `/api/v1/auth/logout` | ALL (bearer); AllowDuringPasswordChange | body: `refreshToken?` string | `{ message: "Logged out" }` | Revokes the presented refresh token, or all refresh tokens of the user if none is given. Marks login sessions offline. Clears the web cookie. Web cookie path requires `X-CSRF: 1`. |
| AU9 | GET `/api/v1/auth/me` | ALL; AllowDuringPasswordChange | none | `{ id, companyId, loginId, email, mobile, displayName, roles: string[], employeeId, moduleAccess: string[], totpEnabled, forcePasswordChange }` | 401 if the user no longer exists in the company. This is the bootstrap call for clients. |
| AU10 | POST `/api/v1/auth/2fa/setup` | ALL | none | `{ secret: string, otpauth: string, qrDataUrl: string }` | Starts TOTP enrolment. Blocked by PasswordChangeGuard while a password change is pending. |
| AU11 | POST `/api/v1/auth/2fa/confirm` | ALL | body: `totpCode` string, exactly 6 chars | `{ totpEnabled: true }` | 400 or 401 on a wrong code (verify status). |
| AU12 | POST `/api/v1/auth/password/change` | ALL; AllowDuringPasswordChange | body: `currentPassword` string; `newPassword` string min 8; `confirmPassword` string min 8 | `{ message: "Password updated" }` | 400 passwords do not match. 400 `Current password is incorrect`. 400 `New password must be different from the current password.` 400 company password policy violation. Clears `forcePasswordChange`. |
| AU13 | POST `/api/v1/auth/username/change` | ALL | body: `username` string min 5 (login ID); `currentPassword` string | `{ message: "User ID updated" \| "User ID unchanged", username }` | Verifies the current password. |
| AU14 | GET `/api/v1/auth/admin-users` | SUPER_ADMIN | none | Array of HR and SUPER_ADMIN login accounts without an employee link: `{ id, loginId, email, displayName, roles, status, ... }` (verify exact projection) | Lists HR/SUPER_ADMIN accounts (not employee logins). |
| AU15 | POST `/api/v1/auth/admin-users` | SUPER_ADMIN | body: `email` string min 5; `mobile` string 10 to 15; `displayName` string; `password` string min 8; `confirmPassword` string min 8; `role` must be the literal `"HR"` | `{ id, loginId, email, displayName, roles: ["HR"] }` | Creates an HR login. Only role `HR` is accepted by the DTO. Audited. |
| AU16 | DELETE `/api/v1/auth/admin-users/:id` | SUPER_ADMIN | path `id` | `{ id, status: "INACTIVE" }` | Deactivates (soft). The protected primary SUPER_ADMIN cannot be deactivated (verify message). |

Login, OTP, refresh and setup are the only public auth routes. The 2FA guard exempts `/auth/2fa/*`, `/auth/me`, `/auth/logout` and `/auth/password*` by URL.

---

## 3. Health

Controller: `apps/api/src/health/health.controller.ts`, prefix `/api/v1/health`.

| # | Method and path | Roles | Request | Response | Errors and notes |
|---|---|---|---|---|---|
| H1 | GET `/api/v1/health` | PUBLIC | none | `{ status: "ok" \| "degraded", service: "eitf-hrms-api", version: string, db: "ok" \| "error", redis: "ok" \| "skipped" \| "error", uptimeSec: int, memoryMb: { rss: int, heapUsed: int }, ts: ISO8601 }` | `db` is required. Redis is optional; `skipped` when `REDIS_URL` is unset. 503 with the same body when the database check fails. |

---

## 4. Company

Controller: `apps/api/src/company/company.controller.ts`, prefix `/api/v1/company`.

### 4.1 Endpoints

| # | Method and path | Roles | Request | Response | Errors and notes |
|---|---|---|---|---|---|
| C1 | GET `/api/v1/company` | SUPER_ADMIN, HR, ADMIN | none | `Company` row: `id, name, legalName, registrationNo, gstin, pan, email, phone, website, addressLine1, addressLine2, city, state, country, pincode, logoUrl, timezone, currency, isActive, createdAt, updatedAt` | 404 `Company not found`. |
| C2 | GET `/api/v1/company/details` | ALL | none | Public company card: `id` always, then each field included only if visible. Fields: `name, legalName, email, phone, website, addressLine1, addressLine2, city, state, country, pincode` (address group), `logoUrl, gstin, pan, registrationNo, timezone, currency, cin, industry, companyType, foundedDate, description, branches, contactNumbers, socialLinks, bankDetails, upi`. | Visibility comes from setting `company.field_visibility` (object of booleans, default visible). Note `bankDetails` is exposed to every employee if visible (verify intent). |
| C3 | PUT `/api/v1/company` | SUPER_ADMIN, HR | body (all optional strings unless noted): `name` (max 200), `legalName`, `registrationNo`, `gstin`, `pan`, `email`, `phone`, `website`, `addressLine1`, `addressLine2`, `city`, `state`, `country`, `pincode`, `timezone`, `currency`, `logoUrl` | `Company` row (as C1) | Unknown keys 400. `email` is not format-checked. Audited. |
| C4 | PUT `/api/v1/company/logo` | SUPER_ADMIN, HR | body: `{ logoUrl: string }` (no DTO class, not class-validated) | `Company` row | Same as C3 for `logoUrl` only. |
| C5 | GET `/api/v1/company/settings` | SUPER_ADMIN, HR | query: `group?` string | Array of `CompanySetting`: `{ id, companyId, key, value (any JSON), label, group, updatedBy, createdAt, updatedAt }`, sorted by group then key | Full settings. Use `group` to filter. |
| C6 | GET `/api/v1/company/settings/public` | ALL | query: `group?` string | Same shape as C5, restricted to groups `attendance`, `holidays`, `leave`. Key `attendance.qr_secret` is always removed. | Safe settings for the employee UI. |
| C7 | PUT `/api/v1/company/settings` | SUPER_ADMIN, HR | body: `{ settings: { [key]: any } }` (must be an object) | Array of upserted `CompanySetting` rows | Upserts each key one by one. Audited as `SETTINGS_CHANGE`. |
| C8 | PUT `/api/v1/company/settings/:key` | SUPER_ADMIN, HR | path `key`; body: `value` (any JSON, required in practice), `label?` string, `group?` string | `CompanySetting` row | Creates or updates. `group` defaults to `general`, `label` defaults to the key on create. Audited. |
| C9 | GET `/api/v1/company/policies` | ALL | none | Array of `CompanyPolicy`: `{ id, companyId, code, title, description, content, isEnabled, version, createdAt, updatedAt }` sorted by `code` | Any employee can read company policies. |
| C10 | PUT `/api/v1/company/policies/:code` | SUPER_ADMIN, HR | path `code`; body: `title?`, `description?`, `content?` (strings), `isEnabled?` bool | `CompanyPolicy` row with `version` incremented | 404 `Policy not found`. Audited. |

### 4.2 Settings keys read by the code (names are contract)
These keys live in `CompanySetting` (key, value JSON). Defaults apply when a key is missing.

| Key | Default in code | Used by |
|---|---|---|
| `attendance.methods_enabled` | `["MANUAL","SELFIE","WEB"]` | attendance mark (BIOMETRIC always allowed) |
| `attendance.geofence_lat`, `attendance.geofence_lng` | `0`, `0` (0 and 0 means not configured) | GEOFENCE marking |
| `attendance.geofence_radius_m` | `200` | GEOFENCE marking |
| `attendance.qr_secret` | `""` | QR marking (never exposed publicly) |
| `weekly_off.days` | `[0]` (Sunday) | attendance calendar, mark |
| `leave.probation_months` | `7` | PL lock, accrual |
| `leave.credit_at_probation_end` | `6` | accrual |
| `leave.monthly_credit_after` | `1` | accrual |
| `security.session_timeout_minutes` | `480` | access token lifetime |
| `security.require_2fa_for_admins` | `false` | Require2faGuard, mustEnable2fa |
| `security.lockout_minutes` | `30` | account lockout |
| `integrations.biometric_webhook_secret` | `""` (empty means webhook disabled) | biometric webhook |
| `company.field_visibility` | none (all visible) | C2 |
| `company.bank_details`, `company.branches`, `company.cin`, etc. | empty values | C2 |

---

## 5. Employees

Controller: `apps/api/src/employees/employees.controller.ts` (no prefix; routes are `/api/v1/employees/...` and `/api/v1/me/...`). Payroll-config routes use `EmployeePayrollService`.

Role groups used below: `HR_SA` = SUPER_ADMIN, HR. `STAFF` = SUPER_ADMIN, HR, ADMIN.

### 5.1 Employee object (detail)
Returned by `GET /employees/:id`, `PUT /employees/:id`, `PATCH /employees/:id/status`, `DELETE /employees/:id`, `GET /me/profile`. It is the Prisma `Employee` row (all scalar columns including `employeeCode, firstName, middleName, lastName, displayName, email, mobile, workEmail, personalEmail, dateOfBirth, gender, maritalStatus, bloodGroup, photoUrl, status, isActive, joinedAt, probationEndAt, confirmationAt, exitAt, department, designation, reportingToId, taxRegime, oldRegimeDeclaredDeductions, ptState, createdAt, updatedAt`) plus relations:
- `personal` (nationality, religion, fatherName, motherName, spouseName, addressLine1, addressLine2, city, state, country, pincode, permanentLine1, permanentLine2, permanentCity, permanentState, permanentCountry, permanentPincode)
- `employment` (employmentType, workLocation, grade, band, costCenter, shiftCode, noticePeriodDays, offerDate, contractEndAt, notes)
- `bank` (accountHolder, bankName, accountNumber, ifsc, branch, accountType)
- `government` (aadhaarNumber, panNumber, passportNumber, uan, pfNumber, esicNumber)
- `familyMembers[]` (id, name, relation, dateOfBirth, isDependent)
- `emergencyContacts[]` (id, name, relation, phone, email, address, isPrimary)
- `statusHistory[]` (latest 20: fromStatus, toStatus, reason, changedBy, effectiveAt)
- `user`: `{ id, loginId, email, mobile, status, lockedAt, failedLoginAttempts }` or null
- `reportingTo`: `{ id, employeeCode, firstName, lastName }` or null

Sensitive fields (bank account number, Aadhaar, PAN, UAN, ESIC, passport) are returned to HR and SUPER_ADMIN and to ADMIN through `GET /employees/:id`. The mobile client must not display them to EMPLOYEE users except on `GET /me/profile`, which returns the full row for the own record (verify the self-view projection in the rewrite).

### 5.2 Endpoints

| # | Method and path | Roles | Request | Response | Errors and notes |
|---|---|---|---|---|---|
| E1 | GET `/api/v1/employees` | STAFF | query (DTO `EmployeeQueryDto`, validated): `search?` string (matches code, first name, last name, email, mobile, department, designation), `department?` string, `status?` EmploymentStatus, `isActive?` string `"true"` or `"false"`, `page?` string number (default 1), `pageSize?` string number (default 20, max 100) | `{ total, page, pageSize, items: [{ id, employeeCode, firstName, lastName, email, mobile, department, designation, status, isActive, joinedAt, reportingToId, user: { id, status } \| null, reportingTo: { id, employeeCode, firstName, lastName } \| null }] }` | Photo and profile blobs are not returned in the list. Unknown query keys: 400 (whitelist). |
| E2 | POST `/api/v1/employees` | HR_SA | body: `CreateEmployeeDto`. Required: `employeeCode` string; `firstName` string; `email` valid email (lowercased, trimmed); `mobile` 10-digit Indian mobile starting 6 to 9 (spaces and dashes stripped). Optional: `middleName, lastName, displayName, workEmail, personalEmail` (email), `dateOfBirth` date, `gender` one of `Male, Female, Transgender`, `maritalStatus, bloodGroup` strings, `status` EmploymentStatus, `joinedAt, probationEndAt` dates, `department, designation, reportingToId` strings, `personal` (PersonalDto), `employment` (EmploymentDto: `employmentType` `Full Time` or `Part Time`, `workLocation, grade, band, costCenter, shiftCode, notes`, `noticePeriodDays` int, `offerDate, contractEndAt` dates), `bank` (BankDto), `government` (GovernmentDto), `familyMembers[]`, `emergencyContacts[]` (phone required), `createLogin?` bool (default true), `username?` string, `password?` string min 8 (DTO), `confirmPassword?` string, `temporaryPassword?` string min 8 (deprecated alias) | Employee row. When a password is set and `createLogin` is not false, also `loginCredentials: { employeeCode, loginId, username, email, passwordDelivered: true }`. The password is never returned. | 403 `Only Super Admin or HR can add employees` for non-HR callers. 400 employee code already exists. 400 mobile or email already used by employee X. 400 `Username must be at least 5 characters.`. 400 password required when login is created (service minimum is 5 chars, DTO minimum is 8). 400 passwords do not match. |
| E3 | GET `/api/v1/employees/next-code` | HR_SA | none | `{ employeeCode: "EITF001" }` | Next free `EITF` + 3-digit code. Advisory. |
| E4 | GET `/api/v1/employees/check-code` | HR_SA | query: `code` string (required); `excludeId?` string | `{ available: bool, employeeCode }` | Case-insensitive uniqueness. |
| E5 | GET `/api/v1/employees/:id` | STAFF | path `id` | Employee detail (5.1) | 404 `Employee not found` (also for other companies). |
| E6 | PUT `/api/v1/employees/:id` | HR_SA | path `id`; body `UpdateEmployeeDto`, all optional: `employeeCode, firstName, middleName, lastName, displayName, email, mobile, workEmail, personalEmail, dateOfBirth, gender, maritalStatus, bloodGroup, photoUrl, joinedAt, probationEndAt, confirmationAt, department, designation, reportingToId` (string or null), plus nested `personal, employment, bank, government, familyMembers[], emergencyContacts[]` (same shapes as E2). No `status` or `isActive` here; use E7. `email` and `mobile` may change but cannot be cleared (null or empty rejected). | Employee detail (5.1) | 400 employee code already used. 400 mobile or email already registered to another employee. 400 `Employee Code is required.` 403 non-HR. Audited. |
| E7 | PATCH `/api/v1/employees/:id/status` | HR_SA | body: `status` EmploymentStatus (required); `reason?` string; `effectiveAt?` date; `isActive?` bool | Employee detail (5.1) | Writes `EmployeeStatusHistory`. Some transitions are restricted (verify). |
| E8 | POST `/api/v1/employees/:id/credentials/reset` | HR_SA | body: `username?` string; `password?` string min 8 (DTO); `generatePassword?` bool | `{ employeeId, employeeCode, loginId, username, email, userId, message }` (no password) | 400 `Password required — set explicitly for security (auto-generate disabled)` if no password. 400 password under 5 chars (service). 400 role EMPLOYEE missing. Deliver the password out of band. |
| E9 | GET `/api/v1/employees/:id/login-info` | HR_SA | path `id` | `{ employeeId, employeeCode, hasLogin, loginId, username, email, accountStatus, lockedAt, failedLoginAttempts, forcePasswordChange, employeeActive }` | Never includes password data. |
| E10 | PATCH `/api/v1/employees/:id/username` | HR_SA | body: `username` string min 5 | Login-info object (E9) | 400 `User ID / username already in use`. 400 `Employee has no login account yet`. |
| E11 | POST `/api/v1/employees/:id/account/lock` | HR_SA | path `id` | Login-info object (E9) | 400 `Employee has no login account`. Sets `lockedAt`. |
| E12 | POST `/api/v1/employees/:id/account/unlock` | HR_SA | path `id` | Login-info object (E9) | Clears lock and failed-login counter. |
| E13 | DELETE `/api/v1/employees/:id` | HR_SA | path `id`; query `reason?` string | Employee detail (5.1) | Soft remove: deactivates the employee and disables login. 403 cannot remove the protected SUPER_ADMIN. 400 cannot remove your own record. Already RESIGNED records return unchanged. |
| E14 | GET `/api/v1/me/profile` | ALL | none | Employee detail (5.1) for the caller | 403 `No employee profile linked to this account`. Self-service read. |
| E15 | PUT `/api/v1/me/profile` | ALL | body `UpdateMyProfileDto`: `personalEmail?`, `personal?` (PersonalDto), `emergencyContacts?[]` | Never succeeds | ALWAYS 403 `Employees cannot edit their profile. Contact HR or Super Admin to request changes.` (see 1.12). The ESS alias `PATCH /me/profile` does the same. |
| E16 | GET `/api/v1/me/salary-tracker` | ALL | query: `year?` number, `month?` number | Salary tracker object (see 5.3) | 403 `No employee profile`. |
| E17 | GET `/api/v1/employees/:id/payroll-config` | HR_SA, ADMIN, EMPLOYEE (EMPLOYEE only for own id) | path `id` | Payroll config (5.3) | 403 for an EMPLOYEE viewing another employee. |
| E18 | PUT `/api/v1/employees/:id/payroll-config` | HR_SA | body: `PayrollConfigBodyDto` (5.4) | Saved config (5.3) | Writes the salary config and any tax fields (`taxRegime, oldRegimeDeclaredDeductions, ptState`) to the Employee. Audited. |
| E19 | POST `/api/v1/employees/:id/payroll-config/preview` | HR_SA | body: `PayrollConfigBodyDto` (5.4) | Payroll preview object (section 10.5) | Writes nothing. Use it before saving. |
| E20 | GET `/api/v1/employees/:id/payroll-history` | HR_SA, ADMIN, EMPLOYEE (own only) | path `id` | Array of past payroll lines for the employee mapped to a summary (verify projection) | 403 for another employee. |
| E21 | GET `/api/v1/employees/:id/salary-tracker` | HR_SA, ADMIN, EMPLOYEE (own only) | path `id`; query `year?`, `month?` | Salary tracker (5.3) | 403 for another employee. |

### 5.3 Payroll config and salary tracker shapes
Payroll config (GET E17) returns the `EmployeePayrollConfig` row, or a default object if none exists:
- Saved row: `{ id, companyId, employeeId, grossMonthly, dailySalary, hourlySalary, salaryType: "MONTHLY" \| "DAILY", effectiveFrom, workingDays, configJson, createdAt, updatedAt, taxRegime, oldRegimeDeclaredDeductions, ptState, config, preview }`.
- No row yet: `{ employeeId, grossMonthly: 0, dailySalary: null, hourlySalary: null, salaryType: "MONTHLY", effectiveFrom: today, workingDays: 30, config: <default config JSON>, preview, taxRegime, oldRegimeDeclaredDeductions, ptState }` (verify the tax view names).
- `config` is the normalized allowances and deductions structure (see 5.4). `preview` is section 10.5.

Salary tracker (E16, E21): `{ year, month, workingDays, presentDays, absentDays, halfDays, lateMarks, paidLeaves, weekOffs, holidays, currentGrossEarnings, currentTotalDeductions, currentNetSalary, attendanceIncentive, expectedMonthEndSalary, daily: [...], preview, config }`.

### 5.4 PayrollConfigBodyDto (E18, E19)
- `grossMonthly` number >= 0 (required)
- `dailySalary?` number >= 0; `hourlySalary?` number >= 0
- `salaryType?` `MONTHLY` or `DAILY`
- `effectiveFrom` date (required)
- `workingDays?` integer >= 1 (default: calendar days of the effective month)
- `allowances` (required object): `basic, hra, medical, travel, internet, overtime, bonus, incentive, special` (numbers, optional), `custom[]` of `{ name: string, amount: number >= 0 }`
- `deductions` (required object): `pf, tds, esi, professionalTax` each `{ enabled?: bool, mode?: "percent" \| "fixed" \| "statutory", value?: number, amount?: number }`; `esd` `{ enabled?, amount? >= 0, value?, type?: "monthly" \| "one_time" \| "custom", totalAmount? >= 0, deductedToDate? >= 0 }`; `custom[]` of `{ name: string, amount >= 0, description? }`
- `taxRegime?` `NEW` or `OLD`
- `oldRegimeDeclaredDeductions?` number >= 0
- `ptState?` one of the state codes in `PT_STATE_CODES` (for example `MH, KA, WB, TN, TS, AP, GJ, NONE`)

---

## 6. Holidays

Controller: `apps/api/src/holidays/holidays.controller.ts` (no prefix).

Holiday object: Prisma `Holiday` row with `date` as `YYYY-MM-DD`, plus `payment` (`"Paid"` or `"Unpaid"`), `statusLabel` (for example `Paid Holiday (PH)`, `Weekly Off (WO)`, `Half Day (HD)`, `Working Day`), `createdByName`, `createdById`. Columns: `id, companyId, name, date, type, scope, isOptional, isPaid, systemTag, dayStatus, repeatYearly, createdById, departments[], employeeIds[], notes, createdAt, updatedAt`.

| # | Method and path | Roles | Request | Response | Errors and notes |
|---|---|---|---|---|---|
| HO1 | GET `/api/v1/holidays` | HR_SA, ADMIN | query: `year?` number (default current year), `month?` number, `status?` string (matches label, dayStatus, or type), `paid?` `Paid`/`paid`/`Unpaid`/`unpaid`, `q?` string (name contains) | Array of holiday objects. Includes recurring entries (`repeatYearly`) in any year. | No paging. |
| HO2 | POST `/api/v1/holidays` | HR_SA, ADMIN | body: `name` string (required); `date` ISO date string (required); `type?` HolidayType; `scope?` HolidayScope; `isOptional?` bool; `isPaid?` bool; `lastSaturdayOverride?` bool; `repeatYearly?` bool; `dayStatus?` string; `departments?` string[]; `employeeIds?` string[]; `notes?` string | Holiday object | 400 `Invalid holiday date`. Audited. |
| HO3 | POST `/api/v1/holidays/quick` | HR_SA, ADMIN | body: `date` (required, date string); `status` (required) one of `PH, WO, FESTIVAL, OFFICE, HD, WORK, PAID_HOLIDAY, WEEKLY_OFF, FESTIVAL_HOLIDAY, OFFICE_HOLIDAY, HALF_DAY, WORKING_DAY`; `title` string (required); `payment` (required) `Paid`/`Unpaid` (any case); `repeat?` `ONE_TIME`/`YEARLY` (any case); `id?` string | `{ holiday, created: bool, message: "Attendance entry saved successfully." }` | Creates or updates the calendar entry for the date (`created` false means updated). 400 `Title is required`, `Invalid date`. |
| HO4 | POST `/api/v1/holidays/import` | HR_SA, ADMIN | body: `rows[]` (required, non-empty array). Each row: `date` (date string), `title` string, `status` string, `payment` `Paid`/`Unpaid`, `repeat?` `ONE_TIME`/`YEARLY` | `{ message, imported: int, failed: int, results: [{ ok: bool, ... }] }` | 400 `No rows to import`. Row failures are reported in `results`, not as an HTTP error. |
| HO5 | GET `/api/v1/holidays/audit` | SUPER_ADMIN | query: `limit?` number (default 100, max 500) | `[{ id, action, entityId, userName, role, date: "YYYY-MM-DD", time: "HH:MM:SS", oldValue, newValue, createdAt }]` | Super Admin only. Reads audit log rows for entity `Holiday`. |
| HO6 | PUT `/api/v1/holidays/:id` | HR_SA, ADMIN | path `id`; body: any subset of the fields in HO2 | Holiday object | 404 `Holiday not found`. Audited with old and new values. |
| HO7 | DELETE `/api/v1/holidays/:id` | HR_SA, ADMIN | path `id` | `{ message: "Holiday deleted" }` | 404 `Holiday not found`. |
| HO8 | GET `/api/v1/me/holidays` | ALL | query: `year?` number | `{ holidays: [holiday objects applicable to the caller], weeklyOffDays: [0], paidSaturday: bool, sundayPaidWeeklyOff: bool, lastSaturdayPaidWeeklyOff: bool }` | Applicability: `scope` ALL, or DEPARTMENT matching the caller's department, or EMPLOYEES listing the caller's id. If the caller has no employee profile: `{ holidays: [], weeklyOffDays: [0], paidSaturday: false }`. |
| HO9 | GET `/api/v1/employees/:employeeId/holidays` | HR_SA, ADMIN | path `employeeId`; query `year?` | Same shape as HO8 for that employee | 404 `Employee not found`. |

---

## 7. Shifts

Controller: `apps/api/src/shifts/shifts.controller.ts` (no prefix).

Shift object: `{ id, companyId, code, name, startTime ("HH:MM"), endTime ("HH:MM"), breakMinutes, graceMinutes, isOvernight, overtimeAfterMinutes, isActive, createdAt, updatedAt }`.
ShiftAssignment object: `{ id, companyId, employeeId, shiftId, date, notes, createdAt, updatedAt, shift }`.
ShiftChangeRequest object: `{ id, companyId, employeeId, date, fromShiftId, toShiftId, reason, status, reviewedBy, reviewedAt, reviewNote, createdAt, updatedAt, fromShift, toShift }`.

| # | Method and path | Roles | Request | Response | Errors and notes |
|---|---|---|---|---|---|
| S1 | GET `/api/v1/shifts` | HR_SA, ADMIN | none | Array of Shift objects sorted by `code` | |
| S2 | POST `/api/v1/shifts/seed-defaults` | HR_SA | none | Array of Shift objects | Creates default shifts only if none exist. |
| S3 | POST `/api/v1/shifts` | HR_SA | body: `code` string min 1 (required); `name` string; `startTime` string; `endTime` string (both required, `HH:MM`); `breakMinutes?` int; `graceMinutes?` int; `isOvernight?` bool; `overtimeAfterMinutes?` int | Shift object | Audited. |
| S4 | PUT `/api/v1/shifts/:id` | HR_SA | path `id`; body: `name?`, `startTime?`, `endTime?`, `breakMinutes?` int, `graceMinutes?` int, `isOvernight?` bool, `overtimeAfterMinutes?` int, `isActive?` bool | Shift object | 404 `Shift not found`. `code` cannot be changed. |
| S5 | GET `/api/v1/shifts/roster` | HR_SA, ADMIN | query: `from?` date, `to?` date (both default to today; `to` defaults to `from`) | Array of ShiftAssignment objects with `shift` and `employee: { id, employeeCode, firstName, lastName, department }`, sorted by date then employee | Date range is inclusive. |
| S6 | POST `/api/v1/shifts/assign` | HR_SA | body: `employeeId` string; `shiftId` string; `date` ISO date (required); `notes?` string | ShiftAssignment with `shift` and full `employee` row (see quirk 1.12) | 404 `Shift not found`, `Employee not found`. Upserts on (employee, date). |
| S7 | POST `/api/v1/shifts/assign/bulk` | HR_SA | body: `shiftId` string; `date` date; `employeeIds` string[] (required array) | Array of assignment results (same shape as S6) | Runs S6 per employee. Fails fast on the first missing employee or shift (404). |
| S8 | GET `/api/v1/me/shift` | ALL | query: `date?` date (default today) | ShiftAssignment with `shift`, or `null` if none | 403 `No employee profile`. The date is interpreted in server local time (verify). |
| S9 | POST `/api/v1/me/shift-change` | ALL | body: `date` date (required); `toShiftId` string (required, must be an active shift of the company); `reason?` string | ShiftChangeRequest (`status: "PENDING"`) with `fromShift` (from the current assignment, may be null) and `toShift` | 403 `No employee profile`. 404 `Target shift not found`. |
| S10 | GET `/api/v1/shift-changes` | HR_SA, ADMIN | query: `status?` ShiftChangeStatus | Array of ShiftChangeRequest with `employee: { id, employeeCode, firstName, lastName }`, `fromShift`, `toShift`, newest first | |
| S11 | POST `/api/v1/shift-changes/:id/review` | HR_SA, ADMIN | path `id`; body: `status` string (`APPROVED` or `REJECTED`, validated in the service, not by DTO enum); `reviewNote?` string | Updated ShiftChangeRequest | 400 `Request already reviewed`. 400 `Invalid status`. 404 `Request not found`. Approval updates the assignment for that date in a transaction (verify). |

---

## 8. Leave

Controller: `apps/api/src/leave/leave.controller.ts` (no prefix). Default approval chain: step 1 role `ADMIN` (the employee's reporting manager), step 2 role `HR`.

LeaveType object: `{ id, companyId, code, name, description, isPaid, requiresApproval, requiresAttachment, maxDaysPerRequest, allowHalfDay, isActive, sortOrder, createdAt, updatedAt }`. Seeded types: `CL` Casual Leave, `SL` Sick Leave (requires attachment), `EL` Earned Leave, `CO` Comp Off (paid), `OTHER` Other (requires approval; needs `otherTypeNote`).

LeaveBalance object: `{ id, companyId, employeeId, leaveTypeId, year, opening, accrued, used, encashed, carriedForward, adjusted, createdAt, updatedAt }` plus `leaveType` and `available`. `available = opening + accrued + carriedForward + adjusted - used - encashed`.

LeaveApplication object: `{ id, companyId, employeeId, leaveTypeId, fromDate, toDate, days (float), isHalfDay, halfDaySession ("FIRST" \| "SECOND" \| null), reason, otherTypeNote, attachmentUrl, status, currentStep, createdAt, updatedAt }`. `days` for a half day is 0.5; otherwise inclusive day count.

| # | Method and path | Roles | Request | Response | Errors and notes |
|---|---|---|---|---|---|
| L1 | GET `/api/v1/leave/types` | ALL | none | Array of LeaveType objects (seeds defaults on first call) | |
| L2 | POST `/api/v1/leave/types/seed` | HR_SA | none | Array of LeaveType objects | Idempotent. |
| L3 | GET `/api/v1/me/leave/balances` | ALL | query: `year?` number | Array of LeaveBalance objects (one per leave type, with `leaveType` and `available`) | 403 `No employee profile`. Creates missing balance rows. |
| L4 | GET `/api/v1/employees/:employeeId/leave/balances` | HR_SA, ADMIN | path `employeeId`; query `year?` | Same as L3 for that employee | 404 `Employee not found`. |
| L5 | POST `/api/v1/me/leave/apply` | ALL | body: `leaveTypeId` string (required); `fromDate` date (required); `toDate` date (required); `isHalfDay?` bool; `halfDaySession?` string (`FIRST` or `SECOND`); `reason?` string; `otherTypeNote?` string; `attachmentUrl?` string | LeaveApplication (`status: "PENDING"`) | 403 `No employee profile`. 404 `Leave type not found` (inactive or other company). 400 `Attachment required for this leave type`. 400 `Please describe the leave type (Other)`. 400 PL lock until probation months (`Paid Leave (PL) is locked...`, applies to codes PL, EL, EARNED). 400 `toDate must be on/after fromDate`. 400 `Max N days allowed`. 400 `Insufficient balance (X available, Y requested)` (not applied to OTHER or CO). Notifies HR; starts the workflow instance. |
| L6 | GET `/api/v1/me/leave/applications` | ALL | none | Array of LeaveApplication with `leaveType` and `steps[]` (`{ id, applicationId, stepOrder, approverRole, approverId, status, comment, actedAt }`), newest first | 403 `No employee profile`. |
| L7 | PUT `/api/v1/me/leave/applications/:id/withdraw` | ALL | path `id` | Updated LeaveApplication with `status: "WITHDRAWN"` (verify final status value) | 400 `Only pending applications can be withdrawn`. 404 if not the caller's application. |
| L8 | GET `/api/v1/leave/approvals` | HR_SA, ADMIN | none | Array of pending LeaveApplication with `leaveType`, `employee: { id, employeeCode, firstName, lastName, department }`, `steps[]`, oldest first | ADMIN sees only applications where the step is theirs or addressed to role ADMIN, and where the employee reports to them. HR and SUPER_ADMIN see all pending. |
| L9 | POST `/api/v1/leave/approvals/:id/review` | HR_SA, ADMIN | path `id`; body: `status` LeaveApplicationStatus (must be `APPROVED` or `REJECTED`); `comment?` string | Updated LeaveApplication | 400 `status must be APPROVED or REJECTED`. 400 `Application is not pending`. 400 `No pending step`. 403 not authorized for this step. 404 `Application not found`. Final approval deducts balance and writes a ledger entry. Mirrors into the workflow service (non-fatal). |
| L10 | GET `/api/v1/leave/calendar` | HR_SA, ADMIN, EMPLOYEE | query: `from?` date (default Jan 1 of current year), `to?` date (default Dec 31), `employeeId?` string, `status?` LeaveApplicationStatus or `ALL`, `department?` string, `search?` string (name or code) | Array of LeaveApplication with `leaveType` and `employee` subset, sorted by `fromDate` | An EMPLOYEE can only view their own (403 `You can only view your own leave calendar` for another id; 403 `No employee profile linked` if none). Overlap filter on the date range. |
| L11 | GET `/api/v1/leave/balance-sheet` | HR_SA, ADMIN | query: `year?` number | `{ year, sheet: [{ employee: { id, employeeCode, firstName, lastName, department }, balances: [LeaveBalance with leaveType and available] }] }` | Active employees only, ordered by employee code. |
| L12 | POST `/api/v1/leave/accrual/run` | HR_SA | none | `{ asOf: ISO date, results: [{ employeeId, credit, note, balance? }] }` | Monthly accrual of EL using `leave.probation_months`, `leave.credit_at_probation_end`, `leave.monthly_credit_after`. Writes ACCRUAL ledger entries. Not idempotent per month (verify). |
| L13 | POST `/api/v1/leave/carry-forward/run` | HR_SA | query: `fromYear?` number (default previous year) | `{ fromYear, toYear, moved, maxCf }` or `{ message: "Carry-forward disabled" \| "EL type missing", moved: 0 }` | Moves unused EL into the next year up to the company cap (verify setting key). |
| L14 | POST `/api/v1/leave/adjust` | HR_SA | body: `employeeId` string; `leaveTypeId` string; `days` number (any sign); `note?` string | Updated LeaveBalance with `available` | Writes an ADJUSTMENT ledger entry. Audited. |
| L15 | POST `/api/v1/leave/encash/:employeeId` | HR_SA | path `employeeId`; body: `leaveTypeId` string; `days` number >= 0.5; `note?` string | Updated LeaveBalance with `available` | 400 `Insufficient balance`. Writes ENCASHMENT ledger entry. |
| L16 | GET `/api/v1/employees/:employeeId/leave/ledger` | HR_SA, ADMIN | path `employeeId` | Array of LeaveLedgerEntry: `{ id, companyId, employeeId, leaveTypeId, applicationId, entryType, days, balanceAfter, note, createdBy, createdAt }`, newest first | Entry types: `ACCRUAL, DEBIT, CREDIT, ENCASHMENT, CARRY_FORWARD, ADJUSTMENT, LAPSE`. |

Leave `status` lifecycle: `PENDING` → `APPROVED` or `REJECTED` (or `WITHDRAWN` / `CANCELLED`). DRAFT exists in the enum but is not created by the endpoints.

---

## 9. Attendance

Controller: `apps/api/src/attendance/attendance.controller.ts` (no prefix).

Core objects:
- AttendanceRecord: `{ id, companyId, employeeId, date (YYYY-MM-DD), status (AttendanceDayStatus), checkInAt, checkOutAt, workMinutes, overtimeMinutes, todaysEarnings, isLate, lateMinutes, method, sourceNote, latitude, longitude, selfieUrl, checkInLatitude, checkInLongitude, checkInAddress, checkInSelfieUrl, checkInMapsUrl, checkOutLatitude, checkOutLongitude, checkOutAddress, checkOutSelfieUrl, checkOutMapsUrl, checkOutSource, correctedBy, correctionNote, createdAt, updatedAt }`.
- Selfie fields: a stored selfie is returned as a short-lived signed URL (valid 300 seconds). List endpoints never embed base64 selfies; they return `checkInSelfieUrl: null, checkOutSelfieUrl: null, selfieUrl: null` plus `hasCheckInSelfie` and `hasCheckOutSelfie` booleans. Clients load a selfie through `GET /attendance/records/:employeeId/:date`.
- `checkOutSource` values: `MANUAL_OUT`, `SYSTEM_LOGOUT`, `HR_MANUAL`. `checkOutLabel` is the display label for it.
- `method` values: `MANUAL, QR, GPS, GEOFENCE, SELFIE, WEB, BIOMETRIC`.
- `status` values: `P, A, L, HD, PL, ULOB, WO, H, PH, WFH, OD` (`L` is Late).

Mark rules (self mark AT1 and HR mark AT11):
- Self mark (`/me/attendance/mark`) always requires enterprise capture: `selfieUrl` (non-empty), `latitude`, `longitude` and `address`. Otherwise 400: `Selfie is required to mark attendance`, `GPS coordinates (latitude, longitude) are required to mark attendance`, or `Location permission denied or address unavailable; attendance cannot be submitted`.
- `selfieUrl` may be a `data:image/...` base64 data URL (max 2 MB, stored server side) or a previously stored value. Malformed data URL: 400 `Selfie must be a base64 image data URL`.
- `method` must be in `attendance.methods_enabled` (default MANUAL, SELFIE, WEB), except BIOMETRIC which is always allowed. 400 `Method X is not enabled`.
- GPS and GEOFENCE need `latitude` and `longitude` (400 `GPS coordinates required`). GEOFENCE checks distance against the company fence: 400 `Outside geofence (Nm > Rm)` or `Geofence not configured in Company Settings`. QR needs `qrPayload` equal to `attendance.qr_secret`: 400 `Invalid QR code`. SELFIE needs `selfieUrl` unless skipped.
- `punchType` is `IN` or `OUT`. If omitted: IN when no check-in today or the day already has a check-out; otherwise OUT. Errors: 400 `Already checked in. Check out first.`, `Already checked out.`, `No check-in found. Mark IN first.`
- `punchedAt` (date-time) back-dates or sets the punch time; default now.

| # | Method and path | Roles | Request | Response | Errors and notes |
|---|---|---|---|---|---|
| AT1 | POST `/api/v1/me/attendance/mark` | ALL | body `MarkAttendanceDto`: `method` AttendanceMethod (required); `punchType?` `IN`/`OUT`; `latitude?` number; `longitude?` number; `accuracyM?` number; `qrPayload?` string; `selfieUrl?` string; `deviceInfo?` string; `address?` string; `mapsUrl?` string; `requireGps?` bool (forced true for self mark); `punchedAt?` date-time | `{ record, counter, incentive }`: `record` is the AttendanceRecord (sanitized, signed selfie URLs), `counter` is EmployeeAttendanceCounter or null, `incentive` is the incentive eligibility object (verify shape) | 403 `No employee profile linked`. Rules above. |
| AT2 | GET `/api/v1/me/attendance/summary` | ALL | query: `year?` number, `month?` number (default current) | `{ year, month, records: [AttendanceRecord sanitized], counts: { [status]: int }, counter, incentive }` | 403 `No employee profile`. |
| AT3 | GET `/api/v1/me/attendance/calendar` | ALL | query: `year?`, `month?` | `{ year, month, days: [{ date, dayOfWeek (0 to 6), status (AttendanceDayStatus or "NONE"), isToday, isWeekOff, isHoliday, holidayName?, checkInAt, checkOutAt, checkOutSource, checkOutLabel, workMinutes, remarks }], summary: { present, absent, late, halfDays, paidLeaves, wfh, holidays, weekOffs, ulob, od, totalWorkingDays } }` | Late counts as present too. Empty days with a holiday show `H`; empty weekly-off days show `WO`. 403 without profile. |
| AT4 | GET `/api/v1/attendance/console` | HR_SA, ADMIN | query: `date` date (default today) | Array of `{ employee: { id, employeeCode, firstName, lastName, department }, record: null \| (attendance list fields + checkOutLabel, hasCheckInSelfie, hasCheckOutSelfie, checkInSelfieUrl: null, checkOutSelfieUrl: null, selfieUrl: null) }` for active employees | Day view for HR. |
| AT5 | GET `/api/v1/attendance/monthly` | HR_SA, ADMIN | query: `year?`, `month?` (default current) | `{ year, month, employees: [{ id, employeeCode, firstName, lastName }], records: [attendance list fields + companyId + hasCheckInSelfie, hasCheckOutSelfie, checkOutLabel] }` | Grid source for the month view. |
| AT6 | GET `/api/v1/attendance/sheet` | ALL (EMPLOYEE is forced to own id) | query: `employeeId?` string; `year?`; `month?` | `{ year, month, employeeId \| null, rows: [...] }`. Each row: `employeeId, employeeCode, employeeName, date, dayName, holidayName, holidayType, isPaid, inTime, inLocation, outTime, outLocation, status, workingHours, overtime, dailySalary, todaysEarnings, runningTotal, hasCheckInSelfie, hasCheckOutSelfie, checkInSelfieUrl: null, checkOutSelfieUrl: null, checkInMapsUrl, checkOutMapsUrl, checkInLatitude, checkInLongitude, checkOutLatitude, checkOutLongitude, workMinutes, overtimeMinutes, checkOutSource, checkOutLabel, isLate, lateMinutes, department, designation, grossMonthly` | Excel-style sheet. For HR without `employeeId` it covers all active employees. Location fields are null unless the viewer may see geo data. Salary fields (`dailySalary`, `todaysEarnings`, `runningTotal`, `grossMonthly`) are included; restrict in the rewrite if needed (verify). 404 `Employee not found` for an unknown `employeeId`. |
| AT7 | GET `/api/v1/attendance/sheet/export/excel` | ALL (EMPLOYEE gets own sheet only) | query: `employeeId?`, `year?`, `month?`, `scope?` (`all` or `one`, default `one`) | XLSX file (`application/vnd.openxmlformats-officedocument.spreadsheetml.sheet`), attachment | 403 `Only Admin, HR, and Super Admin can export all employees` for `scope=all` by non-HR. 400 `Select an employee to export` when no employee is chosen for one. |
| AT8 | GET `/api/v1/attendance/records/:employeeId/:date` | ALL (scoped) | path `employeeId`, `date` (YYYY-MM-DD) | `{ employee: { id, employeeCode, firstName, lastName }, date, record: AttendanceRecord \| null (sanitized, signed selfie URLs), punches: [AttendancePunch], auditLogs: [AttendanceAuditLog], formatted: object (verify) }` | Scope: self or HR. Geo and punch detail are for self and HR. 404 `Employee not found`. Selfie URLs expire in 300 seconds, so fetch just before display. |
| AT9 | POST `/api/v1/attendance/system-logout/run` | HR_SA, ADMIN | none | `{ scanned: int, closed: int, at: ISO8601 }` | Manual run of the 21:00 Asia/Kolkata job: closes open IN records with checkout source `SYSTEM_LOGOUT`. Idempotent. |
| AT10 | GET `/api/v1/attendance/audit` | HR_SA, ADMIN | query: `employeeId?`, `from?` date-time, `to?` date-time | Array (max 500, newest first) of AttendanceAuditLog rows | Employees cannot reach this route (role gate). Use AT6 or AT8 for own history. |
| AT11 | POST `/api/v1/attendance/manual` | HR_SA | body `ManualMarkDto`: `employeeId` string (required); `punchType` `IN`/`OUT` (required); `method?` AttendanceMethod (default MANUAL); `punchedAt?` date-time; `note?` string; `latitude?` number; `longitude?` number; `address?` string; `mapsUrl?` string | `{ record, counter, incentive }` (as AT1) | 404 `Employee not found` (active only). Uses `skipEnterprise` (no selfie or GPS required). `CHECK_OUT_SOURCE = HR_MANUAL` for OUT punches. |
| AT12 | PUT `/api/v1/attendance/:employeeId/:date` | HR_SA, ADMIN | path `employeeId`, `date`; body `CorrectAttendanceDto`: `status` AttendanceDayStatus (required); `checkInAt?` date-time; `checkOutAt?` date-time; `correctionNote?` string; `method?` AttendanceMethod; `overtimeMinutes?` number; `todaysEarnings?` number; `isLate?` bool; `lateMinutes?` number; `checkInAddress?`, `checkOutAddress?`, `checkInMapsUrl?`, `checkOutMapsUrl?`, `checkInSelfieUrl?`, `checkOutSelfieUrl?`, `checkOutSource?` strings | Sanitized AttendanceRecord (signed selfie URLs) | 403 `Only Admin, HR, and Super Admin can update attendance` (service gate). 404 `Employee not found`. Editing `isLate` triggers a month-wide late-cycle recalculation. Audited. |
| AT13 | GET `/api/v1/attendance/counters` | HR_SA | none | Array of EmployeeAttendanceCounter: `{ id, companyId, employeeId, lateMarkCount, ulobCount, windowStart, windowEnd, lastResetAt, updatedAt }` | |
| AT14 | GET `/api/v1/attendance/biometric-devices` | HR_SA, ADMIN | none | Array of BiometricDevice: `{ id, companyId, name, deviceCode, location, lastSyncAt, isOnline, createdAt, updatedAt }` | |
| AT15 | GET `/api/v1/attendance/team` | HR_SA, ADMIN | query: `date?` date (default today) | Array of `{ employee: { id, employeeCode, firstName, lastName }, record: sanitized AttendanceRecord \| null }` | HR and ADMIN see all active employees (service); the EMPLOYEE manager branch is unreachable over HTTP (see 1.12). |
| AT16 | POST `/api/v1/integrations/biometric/:companyId/webhook` | PUBLIC (shared-secret auth) | path `companyId`; body `BiometricWebhookDto`: `deviceCode` string; `employeeCode` string; `punchedAt` date-time; `secret` string (required); `punchType?` `IN`/`OUT` | Same as AT1 (`{ record, counter, incentive }`) | 403 `Invalid biometric webhook secret` (secret compared in constant time to `integrations.biometric_webhook_secret`; empty secret disables the endpoint). 404 `Employee code not found`. Marks with method BIOMETRIC. |

Note on `ADMIN` in attendance: `isHr` in the attendance service includes ADMIN, so ADMIN can run corrections (AT12), audits and exports for all employees within the company.

---

## 10. Payroll

Controllers: `payroll/payroll.controller.ts` (SALARY, RUNS, PAYSLIPS, ESD, LOANS, REIMBURSEMENTS), `payroll/exports/payroll-exports.controller.ts` (EXPORTS), `payroll/tax-opening/tax-opening.controller.ts` (TAX OPENING). Payroll runs, generation, approval and payment are SUPER_ADMIN only at the HTTP layer.

### 10.1 Salary components, templates and structures

Objects:
- SalaryComponent: `{ id, companyId, code, name, type ("EARNING" \| "DEDUCTION"), isTaxable, isStatutory, isActive, sortOrder, createdAt, updatedAt }`
- SalaryTemplate: `{ id, companyId, code, name, description, grade, isActive, createdAt, updatedAt, lines[] }`
- EmployeeSalaryStructure: `{ id, companyId, employeeId, effectiveFrom, ctcAnnual, currency, isActive, notes, createdAt, updatedAt, lines: [{ id, structureId, componentId, amount, component }] }`
- SalaryRevision: `{ id, companyId, employeeId, effectiveFrom, previousCtc, newCtc, reason, createdBy, snapshot, createdAt }`

| # | Method and path | Roles | Request | Response | Errors and notes |
|---|---|---|---|---|---|
| P1 | GET `/api/v1/salary/components` | SUPER_ADMIN | none | Array of SalaryComponent sorted as stored | Default components are seeded when generating payroll. |
| P2 | POST `/api/v1/salary/components` | SUPER_ADMIN | body: `code` string; `name` string; `type` SalaryComponentType (required); `isTaxable?` bool; `isStatutory?` bool; `sortOrder?` number | SalaryComponent | Duplicate code: 400 (verify). |
| P3 | GET `/api/v1/salary/templates` | SUPER_ADMIN | none | Array of SalaryTemplate with `lines` | |
| P4 | POST `/api/v1/salary/templates` | SUPER_ADMIN | body: `code` string; `name` string; `description?`; `grade?`; `lines[]` (required array): `{ componentId: string, amount: number, percentOfBasic?: number }` | SalaryTemplate | |
| P5 | POST `/api/v1/salary/structures` | SUPER_ADMIN | body: `employeeId` string; `effectiveFrom` date; `ctcAnnual` number >= 0; `lines[]` (required, same shape as P4); `notes?`; `reason?` | EmployeeSalaryStructure with lines (new active structure; previous deactivated) | Writes a SalaryRevision row and deactivates the previous structure (verify both in `payroll.service.ts`). Audited. |
| P6 | GET `/api/v1/salary/structures/:employeeId` | SUPER_ADMIN, HR, ADMIN, EMPLOYEE (own only) | path `employeeId` | Active EmployeeSalaryStructure with `lines[].component`, or `null` | 403 `You can only view your own salary structure` (EMPLOYEE, other id). |
| P7 | GET `/api/v1/salary/revisions/:employeeId` | SUPER_ADMIN | path `employeeId` | Array of SalaryRevision, newest first | |

### 10.2 Statutory rules (read-only)

| # | Method and path | Roles | Request | Response | Errors and notes |
|---|---|---|---|---|---|
| P8 | GET `/api/v1/payroll/statutory-rules` | SUPER_ADMIN, HR, ADMIN | query: `financialYear?` string `YYYY-YY` (for example `2026-27`; defaults to the current FY) | `{ financialYear, currentFinancialYear, availableYears: string[], source, verifyWithCA: bool, updatedAt \| null, ptStates: string[], rules: { ... } }` | Rule tables for income tax slabs, PF, ESI, professional tax. The exact `rules` structure is the `StatutoryRuleSet.rules` JSON (verify field names with `statutory/defaults.ts`). Financial year runs April to March. |

### 10.3 Payroll runs and payslips

PayrollRun: `{ id, companyId, year, month, status (DRAFT, REVIEW, LOCKED; APPROVED legacy), generatedAt, approvedAt, approvedBy, notes, createdAt, updatedAt }`, plus `lines[]` when fetched by id.
PayrollLine: `{ id, payrollRunId, companyId, employeeId, earningsJson, deductionsJson, grossEarnings, totalDeductions, netPay, attendanceDays, lopDays, notes, paidAt, paidAmount, paidBy, employerPfEps, employerPfEpf, employerEsi, statutoryJson, createdAt, updatedAt }`. `employee` (`{ id, employeeCode, firstName, lastName, department }`) when included.

Run lifecycle: `generate` creates or regenerates the run in `REVIEW` for `(year, month)`. `approve` writes `LOCKED`, stamps `approvedAt` and `approvedBy`, and finalises loan EMIs, reimbursements and damage charges. A run that is already `APPROVED` or `LOCKED` cannot be generated again.

| # | Method and path | Roles | Request | Response | Errors and notes |
|---|---|---|---|---|---|
| P9 | GET `/api/v1/payroll/runs` | SUPER_ADMIN | none | Array of PayrollRun with `_count: { lines }`, newest period first | |
| P10 | GET `/api/v1/payroll/runs/:id` | SUPER_ADMIN | path `id` | PayrollRun with `lines[]` (each line with `employee`) ordered by employee id | 404 `Payroll run not found`. |
| P11 | POST `/api/v1/payroll/generate` | SUPER_ADMIN | body: `year` number (required); `month` number integer >= 1 (no upper bound in DTO; use 1 to 12) | PayrollRun with `lines[]` (as P10) | 400 `Payroll already approved/locked for this month`. Computes lines from attendance, structures, payroll configs, loans, reimbursements and ESD. Which side effects (loan EMIs, reimbursement status, damage charges, ESD ledger) happen in generate and which in approve is (verify) in `payroll.service.ts`. |
| P12 | POST `/api/v1/payroll/runs/:id/approve` | SUPER_ADMIN | path `id` | PayrollRun with `lines[]` (status LOCKED) | 400 `Already approved/locked`. 404 when run is missing. |
| P13 | POST `/api/v1/payroll/lines/:id/paid` | SUPER_ADMIN | path: PayrollLine `id` | Updated PayrollLine (`paidAt`, `paidAmount`, `paidBy` set) (verify return) | 400 `Payroll run must be approved/locked before marking paid`. 400 `Already marked as paid`. 404 `Payroll line not found`. |
| P14 | GET `/api/v1/payroll/my-payslips` | EMPLOYEE, ADMIN, HR, SUPER_ADMIN | none | Array of the caller's PayrollLine for runs in APPROVED or LOCKED (verify include of `payrollRun`; `/me/payslips` includes it) | 403 `No employee profile`. |
| P15 | GET `/api/v1/payroll/my-payslips/:id` | EMPLOYEE, ADMIN, HR, SUPER_ADMIN | path PayrollLine `id` | One PayrollLine (own only) | 404 `Payslip not found` (also for another employee's line). |

Payslip earnings and deductions are JSON maps: `earningsJson` and `deductionsJson` keyed by component code (verify keys against `payroll.service.ts`).

### 10.4 ESD (employee security deposit)

EsdLedgerEntry: `{ id, companyId, employeeId, entryType ("DEPOSIT" \| "INTEREST" \| "REFUND" \| "ADJUSTMENT"), amount, balanceAfter, year, month, note, createdBy, createdAt }`.

| # | Method and path | Roles | Request | Response | Errors and notes |
|---|---|---|---|---|---|
| P16 | GET `/api/v1/esd/sheet` | SUPER_ADMIN, HR, ADMIN | none | Array of ESD balances per employee (verify projection) | |
| P17 | GET `/api/v1/esd/:employeeId` | SUPER_ADMIN, HR, ADMIN, EMPLOYEE (own only) | path `employeeId` | `{ balance: number, ledger: [EsdLedgerEntry] }` (ledger newest first) | 403 `You can only view your own ESD balance`. |

### 10.5 Payroll preview object (used by E19, E16, E21, payroll config)
`calcPayrollPreview` returns:

```json
{
  "grossSalary": 0,
  "totalAllowances": 0,
  "pf": 0,
  "tds": 0,
  "esi": 0,
  "esd": 0,
  "professionalTax": 0,
  "otherDeductions": 0,
  "totalDeductions": 0,
  "netSalary": 0,
  "esdRemainingBalance": 0,
  "esdDeductedToDate": 0,
  "employerPfEps": 0,
  "employerPfEpf": 0,
  "employerEsi": 0,
  "statutory": {
    "financialYear": "2026-27",
    "verifyWithCA": true,
    "taxRegime": "NEW | OLD",
    "monthlyGross": 0,
    "modes": {},
    "pf": {},
    "esi": {},
    "pt": {},
    "tds": {}
  }
}
```
Money fields are numbers rounded to 2 dp. The `statutory` sub-objects are explained in `payroll/statutory/*` (verify keys before freezing).

### 10.6 Loans and advances

LoanAdvance: `{ id, companyId, employeeId, type ("ADVANCE" \| "LOAN"), amount, interestRate (float), tenureMonths, emiAmount, outstanding, reason, status, approvedBy, approvedAt, startedAt, createdAt, updatedAt }`, plus `emis[]` (LoanEmiSchedule: `installmentNo`, due date, amount, status) and `recoveries[]` (LoanRecoveryEntry) when included. Status values: `PENDING, APPROVED, REJECTED, ACTIVE, CLOSED, CANCELLED`.

| # | Method and path | Roles | Request | Response | Errors and notes |
|---|---|---|---|---|---|
| P18 | POST `/api/v1/loans` | EMPLOYEE, HR, ADMIN | body: `type` LoanAdvanceType (required); `amount` number >= 1 (required); `tenureMonths` integer >= 1 (required); `interestRate?` number; `reason?` string | LoanAdvance (`status: "PENDING"`) | 403 `No employee profile`. |
| P19 | GET `/api/v1/loans/mine` | EMPLOYEE, ADMIN, HR, SUPER_ADMIN | none | Array of the caller's LoanAdvance, newest first | 403 without profile. |
| P20 | GET `/api/v1/loans/queue` | SUPER_ADMIN, HR, ADMIN | none | Array of PENDING LoanAdvance across the company | |
| P21 | GET `/api/v1/loans/sheet` | SUPER_ADMIN, HR, ADMIN | none | Loan and advance register across employees (verify projection) | |
| P22 | POST `/api/v1/loans/:id/review` | SUPER_ADMIN, HR, ADMIN | path `id`; body: `status` `APPROVED` or `REJECTED` (required, validated in service); `note?` string | Updated LoanAdvance (`APPROVED` schedules EMIs and sets `ACTIVE`; or `REJECTED`) | 400 `Not pending`. 404 when not found. |

### 10.7 Reimbursements

ReimbursementClaim: `{ id, companyId, employeeId, category, amount, description, receiptUrl, status ("PENDING" \| "APPROVED" \| "REJECTED" \| "PAID"), hrApprovedBy, rejectReason, createdAt, updatedAt }`.

| # | Method and path | Roles | Request | Response | Errors and notes |
|---|---|---|---|---|---|
| P23 | POST `/api/v1/reimbursements` | EMPLOYEE, HR, ADMIN | body: `category` string (must be one of the company's allowed categories; 400 lists them); `amount` number >= 1; `description?` string; `receiptUrl?` string | ReimbursementClaim (`status: "PENDING"`) | 403 without profile. 400 `Category must be one of: ...`. |
| P24 | GET `/api/v1/reimbursements/mine` | EMPLOYEE, ADMIN, HR, SUPER_ADMIN | none | Array of the caller's claims, newest first | |
| P25 | GET `/api/v1/reimbursements/queue` | SUPER_ADMIN, HR | none | Array of PENDING claims | |
| P26 | POST `/api/v1/reimbursements/:id/review` | SUPER_ADMIN only (service also allows HR) | path `id`; body: `status` ReimbursementStatus (required); `rejectReason?` string | Updated ReimbursementClaim | 404 when not found. Approved claims are paid during payroll approval. |

### 10.8 Tax opening balances (mid-year go-live)
TaxOpeningService works on `EmployeeTaxOpeningBalance` rows: `{ id, companyId, employeeId, financialYear, taxableGross, tdsDeducted, professionalTax, source, enteredBy, createdAt, updatedAt }`. SUPER_ADMIN only.

| # | Method and path | Roles | Request | Response | Errors and notes |
|---|---|---|---|---|---|
| P27 | GET `/api/v1/payroll/tax-opening-balances` | SUPER_ADMIN | query: `financialYear` string `YYYY-YY` | `{ financialYear, rows: [{ id, employeeCode, name, taxableGross, tdsDeducted, professionalTax, source, updatedAt }] }` | 400 if FY format wrong. |
| P28 | PUT `/api/v1/payroll/tax-opening-balances` | SUPER_ADMIN | body (no DTO class, not class-validated): `financialYear` string `YYYY-YY` (required; second part must be the next year, for example `2026-27`); `source` string min 3 chars (required, describe the source); `rows` array 1 to 5000 of `{ employeeCode: string, taxableGross: number, tdsDeducted: number, professionalTax?: number }` (amounts 0 to the maximum; comma, space and rupee-symbol strings are accepted); `dryRun?` bool | `{ saved: bool, summary, errors: [{ row, message }] }`. With `dryRun` or any error: `saved: false`. Otherwise `saved: true, errors: []`. | 400 invalid FY, source too short, row count outside 1 to 5000. Row-level problems are returned in `errors`. |
| P29 | DELETE `/api/v1/payroll/tax-opening-balances/:id` | SUPER_ADMIN | path `id` | `{ ok: true }` | 400 `Opening balance not found.` |

### 10.9 Payroll exports (statutory and bank files)
All exports are for runs in `APPROVED` or `LOCKED` only (other states: 400 `Exports are available only for APPROVED or LOCKED payroll runs`; missing run: 404 `Payroll run not found`). Each export writes an audit row. Available to SUPER_ADMIN and HR.

| # | Method and path | Roles | Request | Response | Errors and notes |
|---|---|---|---|---|---|
| X1 | GET `/api/v1/payroll/runs/:id/exports/validation` | SUPER_ADMIN, HR | path `id` | `{ missingUan: [ref], missingEsicNumber: [ref], missingPan: [ref], missingBank: [ref] }` where `ref` is `{ employeeCode, name }` | Run this before exporting. Empty arrays mean ready. |
| X2 | GET `/api/v1/payroll/runs/:id/exports/pf-ecr` | SUPER_ADMIN, HR | path `id` | `text/plain` attachment `pf_ecr_YYYY-MM.txt` (EPFO ECR format). Response headers: `X-Missing-UAN: <count>`, `X-Rows-Included: <count>`. | `X-Missing-UAN` counts employees with no UAN. Whether those rows are left out of the file is (verify) in `payroll-exports.service.ts`. |
| X3 | GET `/api/v1/payroll/runs/:id/exports/esi` | SUPER_ADMIN, HR | path `id` | XLSX attachment (ESI contribution sheet for the period) (filename per export engine: `<slug>.xlsx`, verify) | |
| X4 | GET `/api/v1/payroll/runs/:id/exports/bank` | SUPER_ADMIN, HR | path `id` | CSV attachment (bank transfer file, filename `<slug>.csv`, verify) | |
| X5 | GET `/api/v1/payroll/exports/tds` | SUPER_ADMIN, HR | query: `fy` string (required, `YYYY-YY`); `format?` `excel` (default) or `csv` | XLSX or CSV attachment (Form 16 and 24Q preparation data, not the official form) | 400 `fy must look like 2026-27`. |

---

## 11. Reports and balance sheets

Controller: `apps/api/src/reports/reports.controller.ts` (no prefix). Report `kind` values accepted by `:kind` routes: `attendance, leave, payroll, employee, department, cost, compliance, audit, performance, reimbursement(s), asset(s), exit, esd`. Balance `kind` values: `leave, salary, deposit, loan, advance, overtime, incentive, fnf`. Unknown kinds: 404 `Unknown report: X` or `Unknown balance sheet: X`.

Every report returns a JSON object whose primary list is `rows`. Shapes below are the top-level envelope; row objects are per report (verify exact row keys per report before freezing).

| # | Method and path | Roles | Request | Response | Errors and notes |
|---|---|---|---|---|---|
| R1 | GET `/api/v1/reports/attendance` | SUPER_ADMIN, HR, ADMIN | query: `year?`, `month?` | `{ year, month, rows: [{ date, employeeCode, name, department, status, lateMinutes }] }` | Defaults to the current month. |
| R2 | GET `/api/v1/reports/leave` | SUPER_ADMIN, HR, ADMIN | query: `year?` | `{ rows: [leave application rows] }` (verify envelope) | |
| R3 | GET `/api/v1/reports/payroll` | SUPER_ADMIN, HR, ADMIN | query: `year?`, `month?` | `{ year, month, status, rows }`, or `{ year, month, rows: [], note: "No payroll run for period" }` | |
| R4 | GET `/api/v1/reports/employee` | SUPER_ADMIN, HR, ADMIN | none | `{ rows }` employee directory | |
| R5 | GET `/api/v1/reports/department` | SUPER_ADMIN, HR, ADMIN | none | `{ rows }` headcount per department | |
| R6 | GET `/api/v1/reports/cost` | SUPER_ADMIN, HR, ADMIN | none | `{ rows, departmentMonthlyCost }` | |
| R7 | GET `/api/v1/reports/compliance` | SUPER_ADMIN, HR, ADMIN | query: `year?`, `month?` | `{ rows, ... }` (verify envelope) | |
| R8 | GET `/api/v1/reports/audit` | SUPER_ADMIN, HR | query: `limit?` number (default 200) | `{ rows: [audit log rows] }` | |
| R9 | GET `/api/v1/reports/:kind/export/excel` | SUPER_ADMIN, HR, ADMIN | path `kind`; query `year?`, `month?` | XLSX attachment | 404 unknown kind. Kinds listed above. |
| R10 | GET `/api/v1/reports/:kind/export/csv` | SUPER_ADMIN, HR, ADMIN | same | CSV attachment (`text/csv; charset=utf-8`) | |
| R11 | GET `/api/v1/reports/:kind/export/pdf` | SUPER_ADMIN, HR, ADMIN | same | HTML document (`text/html; charset=utf-8`), print-ready | Not a binary PDF. |
| R12 | POST `/api/v1/reports/:kind/export/email` | SUPER_ADMIN, HR | same | `{ ok: true, rows: int, channel: "EMAIL", sentTo: "masked address" }` | Sends to the caller's own email. 503 when SMTP is not configured or send fails. 400 when the caller has no email. |
| R13 | GET `/api/v1/balance-sheets/:kind` | SUPER_ADMIN, HR, ADMIN | path `kind`; query `year?`, `month?` | `{ title, rows }` (balances per employee for the kind) | 404 `Unknown balance sheet`. |
| R14 | GET `/api/v1/balance-sheets/:kind/export/excel` | SUPER_ADMIN, HR, ADMIN | same | XLSX attachment | |
| R15 | GET `/api/v1/balance-sheets/:kind/export/csv` | SUPER_ADMIN, HR, ADMIN | same | CSV attachment | |
| R16 | GET `/api/v1/balance-sheets/:kind/export/pdf` | SUPER_ADMIN, HR, ADMIN | same | HTML document | |
| R17 | POST `/api/v1/balance-sheets/:kind/export/email` | SUPER_ADMIN, HR | same | Same as R12 | Same errors as R12. |

---

## 12. Employee self-service (`/me/*` and related)

Mobile and web self-service calls. Every route is scoped to the caller's own employee record. Callers without an employee profile get 403 `No employee profile`.

### 12.1 Index of self-service routes (with their contract section)

| Route | Method | Contract |
|---|---|---|
| `/api/v1/auth/me` | GET | AU9 |
| `/api/v1/me` | GET | ESS home (12.2 E-1) |
| `/api/v1/me/profile` | GET | E14 |
| `/api/v1/me/profile` | PUT | E15 (always 403) |
| `/api/v1/me/salary-tracker` | GET | E16 |
| `/api/v1/me/attendance/mark` | POST | AT1 |
| `/api/v1/me/attendance/summary` | GET | AT2 |
| `/api/v1/me/attendance/calendar` | GET | AT3 |
| `/api/v1/me/shift` | GET | S8 |
| `/api/v1/me/shift-change` | POST | S9 |
| `/api/v1/me/holidays` | GET | HO8 |
| `/api/v1/me/leave/balances` | GET | L3 |
| `/api/v1/me/leave/apply` | POST | L5 |
| `/api/v1/me/leave/applications` | GET | L6 |
| `/api/v1/me/leave/applications/:id/withdraw` | PUT | L7 |
| `/api/v1/me/assets`, `/api/v1/me/documents`, `/api/v1/me/rewards`, `/api/v1/me/trainings` | GET | Out of scope (section 14) |
| `/api/v1/payroll/my-payslips` | GET | P14 |
| `/api/v1/payroll/my-payslips/:id` | GET | P15 |
| `/api/v1/salary/structures/:employeeId` | GET | P6 (self) |
| `/api/v1/esd/:employeeId` | GET | P17 (self) |
| `/api/v1/employees/:id/payroll-config` | GET | E17 (self) |
| `/api/v1/employees/:id/payroll-history` | GET | E20 (self) |
| `/api/v1/employees/:id/salary-tracker` | GET | E21 (self) |
| `/api/v1/loans` | POST | P18 |
| `/api/v1/loans/mine` | GET | P19 |
| `/api/v1/reimbursements` | POST | P23 |
| `/api/v1/reimbursements/mine` | GET | P24 |
| `/api/v1/attendance/records/:employeeId/:date` | GET | AT8 (self) |
| `/api/v1/attendance/sheet` | GET | AT6 (self forced) |
| `/api/v1/leave/calendar` | GET | L10 (self forced) |
| `/api/v1/company/details` | GET | C2 |
| `/api/v1/company/settings/public` | GET | C6 |
| `/api/v1/company/policies` | GET | C9 |
| `/api/v1/leave/types` | GET | L1 |
| `/api/v1/announcements` | GET | Out of scope |
| `/api/v1/notifications/mine` | GET | Out of scope |

### 12.2 ESS aggregation (`/api/v1/me/*` from `apps/api/src/aggregation/aggregation.controller.ts`)
These are the mobile "home" and alias routes. Roles: ALL role groups unless noted.

| # | Method and path | Request | Response | Errors and notes |
|---|---|---|---|---|
| E-1 | GET `/api/v1/me` | none | `{ profile: Employee detail (5.1), unreadNotifications: int, notifications: [newest 10 PENDING or SENT notifications for the employee or company-wide], announcements: [newest 5 unexpired announcements] }` | 403 `No employee profile`. The home screen payload. `unreadNotifications` counts notifications for the employee with `readAt` null. |
| E-2 | GET `/api/v1/me/attendance` | query: `year?`, `month?` | `{ year, month, records: [AttendanceRecord sanitized], counters: <AT2 summary object> }` | Same as AT2 plus the counters block. |
| E-3 | POST `/api/v1/me/attendance/punch` | body: `MarkAttendanceDto` (same as AT1) | Same as AT1 | Alias of AT1. Roles EMPLOYEE, ADMIN, HR. |
| E-4 | POST `/api/v1/me/leaves` | body: `ApplyLeaveDto` (same as L5) | LeaveApplication (same as L5) | Alias of L5. Roles EMPLOYEE, ADMIN, HR. |
| E-5 | GET `/api/v1/me/payslips` | none | Array of PayrollLine with `payrollRun` included, for runs APPROVED or LOCKED, newest first | Alias of P14 with the run included. |
| E-6 | GET `/api/v1/me/reports` | none | `{ links: [{ key: "attendance" \| "leaves" \| "payslips" \| "loans" \| "tickets", path, count: int }] }` | Counts only. Roles EMPLOYEE, ADMIN, HR, SUPER_ADMIN. |
| E-7 | PATCH `/api/v1/me/profile` | body: `UpdateMyProfileDto` | ALWAYS 403 (see E15 and 1.12). | |
| E-8 | GET `/api/v1/me/salary` | none | Active EmployeeSalaryStructure with `lines[].component`; 404 `No active salary structure` | Same as P6 for self. |
| E-9 | GET `/api/v1/me/deposits` | none | `{ balance: number, ledger: [last 50 EsdLedgerEntry, newest first] }` | Same data as P17. |
| E-10 | GET `/api/v1/me/loans` | none | Array of LoanAdvance with `type = LOAN` and `emis` (by `installmentNo`), newest first | |
| E-11 | GET `/api/v1/me/advances` | none | Array of LoanAdvance with `type = ADVANCE` and `emis`, newest first | |

---

## 13. SMS (service only)

`apps/api/src/sms/sms.service.ts` has no controller and no HTTP routes. It is used internally by OTP delivery (`auth/otp/otp.service.ts`) through `sendOtp(mobile, code)`, which returns an internal `SmsResult`. Delivery goes through an HTTP token-key gateway configured on the server. Do not expose it. The Laravel rewrite should provide the same behaviour as an internal service class.

---

## 14. Out of scope, referenced by this contract

These controllers exist in `apps/api/src` but are not part of the core contract. Names are listed so the rewrite does not break links from core screens: `admin`, `ai`, `aggregation` dashboards (`/dashboard/employee`, `/dashboard/hr`, `/dashboard/ceo`), `aggregation` notifications and announcements (`/notifications/*`, `/announcements`), `data-exchange`, `documents` (including `/me/documents`), `employee-import`, `growth` (including `/me/rewards`, `/me/trainings`), `help-docs`, `integrations`, `lifecycle` (including `/me/assets`), `mail`, `monitoring`, `security`, `studio`, `workflow`.

---

## 15. Enums and constants

| Enum | Values |
|---|---|
| RoleCode | `SUPER_ADMIN, ADMIN, HR, EMPLOYEE` |
| UserStatus | `ACTIVE, INACTIVE, LOCKED, PENDING_PASSWORD_CHANGE` |
| EmploymentStatus | `ACTIVE, PROBATION, NOTICE, INACTIVE, TERMINATED, RESIGNED` |
| AttendanceDayStatus | `P` (present), `A` (absent), `L` (late), `HD` (half day), `PL` (paid leave), `ULOB` (unauthorised leave without pay), `WO` (weekly off), `H` (holiday), `PH` (paid holiday), `WFH` (work from home), `OD` (on duty) |
| AttendanceMethod | `MANUAL, QR, GPS, GEOFENCE, SELFIE, WEB, BIOMETRIC` |
| HolidayType | `NATIONAL, FESTIVAL, OPTIONAL, COMPANY, OFFICE` |
| HolidayScope | `ALL, DEPARTMENT, EMPLOYEES` |
| ShiftChangeStatus | `PENDING, APPROVED, REJECTED, CANCELLED` |
| LeaveApplicationStatus | `DRAFT, PENDING, APPROVED, REJECTED, CANCELLED, WITHDRAWN` |
| LeaveLedgerType | `ACCRUAL, DEBIT, CREDIT, ENCASHMENT, CARRY_FORWARD, ADJUSTMENT, LAPSE` |
| SalaryComponentType | `EARNING, DEDUCTION` |
| PayrollRunStatus | `DRAFT, REVIEW, APPROVED, LOCKED` (see 1.12) |
| LoanAdvanceType | `ADVANCE, LOAN` |
| LoanAdvanceStatus | `PENDING, APPROVED, REJECTED, ACTIVE, CLOSED, CANCELLED` |
| ReimbursementStatus | `PENDING, APPROVED, REJECTED, PAID` |
| EsdEntryType | `DEPOSIT, INTEREST, REFUND, ADJUSTMENT` |
| TaxRegime | `NEW, OLD` |
| Check-out source | `MANUAL_OUT, SYSTEM_LOGOUT, HR_MANUAL` |
| Holiday day status (quick/import) | `PH, WO, FESTIVAL, OFFICE, HD, WORK, PAID_HOLIDAY, WEEKLY_OFF, FESTIVAL_HOLIDAY, OFFICE_HOLIDAY, HALF_DAY, WORKING_DAY` |
| Leave half-day session | `FIRST, SECOND` |
| Mobile number | 10 digits, first digit 6 to 9 |
| Employee code | `EITF` + 3-digit number (suggested by E3) |
| Login ID | `SA###` (super admin), `HR###` (HR), employee code for employees |

---

## 16. Endpoint count

Route decorators (Get, Post, Put, Patch, Delete) in the in-scope controllers, counted with grep:

| Module | Controller | Routes |
|---|---|---|
| Auth | `auth/auth.controller.ts` | 16 (AU1 to AU16) |
| Health | `health/health.controller.ts` | 1 (H1) |
| Company | `company/company.controller.ts` | 10 (C1 to C10) |
| Employees and profile | `employees/employees.controller.ts` | 21 (E1 to E21) |
| Holidays | `holidays/holidays.controller.ts` | 9 (HO1 to HO9) |
| Shifts | `shifts/shifts.controller.ts` | 11 (S1 to S11) |
| Leave | `leave/leave.controller.ts` | 16 (L1 to L16) |
| Attendance | `attendance/attendance.controller.ts` | 16 (AT1 to AT16) |
| Payroll | `payroll/payroll.controller.ts` | 26 (P1 to P26) |
| Payroll tax opening | `payroll/tax-opening/tax-opening.controller.ts` | 3 (P27 to P29) |
| Payroll exports | `payroll/exports/payroll-exports.controller.ts` | 5 (X1 to X5) |
| Reports | `reports/reports.controller.ts` | 17 (R1 to R17) |
| ESS `/me` aggregation | `aggregation/aggregation.controller.ts` (only `me` routes) | 11 (E-1 to E-11) |

Total: 162 in-scope endpoints. Aggregation dashboards and notifications are out of scope and not counted. Where a row is an alias of another route (for example E-3 and E-4), it is counted as its own route because it has its own path.

---

## 17. Unverified items (must be settled before the contract is frozen)

1. Response envelopes for R2 (leave report), R7 (compliance), R6 (cost detail), and row keys inside every report. Read `reports/reports.service.ts` per report.
2. `GET /auth/admin-users` projection (AU14) and `POST /auth/admin-users` response fields (AU15) match the code, but confirm `status`.
3. HTTP status for 2FA confirm errors (AU11) and the 201 vs 200 default: NestJS returns 201 for `@Post` unless `@HttpCode` is set. None of the controllers in scope set `@HttpCode`, so every POST returns 201. Confirm and state this explicitly in the rewrite.
4. `GET /payroll/my-payslips` (P14) includes or excludes `payrollRun` (verify the `include` in `payroll.service.ts` at `myPayslips`).
5. `POST /payroll/lines/:id/paid` (P13) return value.
6. `GET /esd/sheet` (P16), `GET /loans/sheet` (P21), `GET /employees/:id/payroll-history` (E20) projections.
7. `GET /payroll/statutory-rules` rule structure (P8): take it from `statutory/defaults.ts` and `statutory-rules.service.ts`.
8. Calculator output `statutory` sub-objects (10.5): `modes`, `pf`, `esi`, `pt`, `tds` keys.
9. Attendance `incentive` object (AT1, AT2) shape.
10. `POST /attendance/manual` and `POST /attendance/:employeeId/:date` behaviour when no record exists for the date (AT11 and AT12).
11. `PUT /payroll/tax-opening-balances` error row shape (P28) and the amount maximum constant.
12. Export filenames (X3, X4) depend on the `slug()` rule in `common/export.engine.ts`.
13. `PUT /employees/:id/payroll-config` tax-view field names (E17 and E18).
14. Leave withdraw final status value (L7): code sets it to `WITHDRAWN` or `CANCELLED` (verify).
15. Accrual idempotency (L12) and carry-forward cap setting key (L13).
16. `GET /me/shift` date interpretation (S8) uses server local time.
17. Login IP throttling response (AU6) and the message for account lockout.
18. Whether `GET /employees/:id` should hide bank and government identifiers from ADMIN (5.1 sensitivity note).

