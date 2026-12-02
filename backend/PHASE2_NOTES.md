# Phase 2 — Auth / Identity / KYC: design notes, PRD conflicts, open questions

Sources: Detailed Endpoints PRD v1.1 §1–§2 · Backend API-First PRD §1.2, §2, §3, §5–§8 ·
Database Schema PRD (`personal_identity`, `audit_log`, `notification`).

No payout, level or KYC business rule was added. KYC stays `PENDING` until an admin
changes it, and no member route can change it (the admin routes are Phase 5).

## 1. Stack (API-First PRD §1.2: "lightweight custom or slim, PSR-compliant")

| Concern | Choice |
|---|---|
| HTTP messages | `nyholm/psr7` (PSR-7/17) |
| Middleware | PSR-15 interfaces (`psr/http-server-*`) with a small in-house `Pipeline` |
| Routing | `nikic/fast-route`; each route declares its own middleware (auth, rate limit) |
| JWT | `lcobucci/jwt` 5.x, HS256. The algorithm is pinned (rejects `alg: none` and algorithm swaps) and `iss`, `aud`, `iat`, `nbf` and `exp` are enforced |
| Passwords | PHP `password_hash(PASSWORD_ARGON2ID)`, 64 MiB, t=4, p=1 by default (`ARGON2_*` env) |
| Email | `PhpMailAdapter` → native `mail()` + inline-HTML templates (no mail package) |
| Composition | `Http\Application`. Plain constructor wiring, no DI container |

`src/` layers: `Http` (kernel, middleware, controller) → `Application/Auth`
(use cases, validation) → `Infrastructure` (PDO repositories, JWT, hashing, rate limiting,
queue, clock, config). `Notifications` is the PRD adapter module.

## 2. Security decisions

- **Access token:** 15 minutes. Claims: `sub` = PersonalIdentity **Uuid** (never the numeric Id), `Role` = `MEMBER`, `sid` = session Uuid.
  Each request also checks that the session is live and the account is `ACTIVE`. Logout, password reset and token reuse therefore kill access tokens **immediately**, not after 15 minutes.
- **Refresh token:** opaque 256-bit random value, 30 days, **single use**. Only its SHA-256 is stored.
  - Each use rotates it: the old row is marked used and the new row is linked in the same session.
  - **Reuse detection:** presenting a spent token revokes the whole session (both the attacker's and the holder's tokens) and is audit-logged.
  - Side effect: two genuinely simultaneous refreshes from one client also trip this. Clients must serialise refresh calls (Phase 7/8 note).
- **Password reset token:**
  - 256-bit random, single use, 60 minutes (`PASSWORD_RESET_TTL_MINUTES`). Only the SHA-256 is stored.
  - A new request invalidates the previous token. Success revokes every session.
  - The link is `PASSWORD_RESET_URL#token=…`. The fragment never reaches servers, logs or `Referer` headers; Member Web (Phase 7) must read it from `location.hash`.
- **No account enumeration:**
  - Login: an unknown phone and a wrong password return the same 401, with equal timing (a dummy Argon2id verify for unknown phones).
  - 403 for SUSPENDED/CLOSED is only revealed after the password is proven.
  - Forgot-password: always the same 200, and the email is sent **after** the response (`DeferredQueue`).
    - This relies on `fastcgi_finish_request()`, which exists under PHP-FPM (the production target) but not under `php -S` or Apache mod_php (Laragon's default).
    - On those setups `mail()` still runs before the connection closes, so response timing can hint whether an account exists. A Redis queue + worker (Q10) removes this everywhere.
  - Register **does** return 409 for a taken Phone/GovIdNumber, because the PRD requires it.
- **Rate limits (REQ-SEC-03):**
  - 10/min per IP on register, login, refresh, password/forgot and password/reset.
  - Login and forgot are also limited to 10/min **per phone number**, which slows distributed guessing against one account.
  - 120/min per member on authenticated routes.
  - Fixed window in MySQL (`rate_limit` table, keys stored as SHA-256). Exceeding a limit returns 429 with `Retry-After`.
- **Mass assignment:** register reads only the documented fields. `KycStatus`, `AccountStatus`, `WalletBalance` etc. in the body are ignored (tested).
- **Errors:** PRD envelope. 500s never expose internals; the detail goes to the PHP error log with the request id.
- **Headers:** `X-Request-Id` (echoed only if it is a UUID), `Cache-Control: no-store`, `nosniff`, `X-Frame-Options: DENY`, CSP `default-src 'none'`, `Referrer-Policy: no-referrer`. `X-Powered-By` is removed.
- **Email:**
  - The recipient must be one valid address. CR/LF is stripped from all header values (header injection).
  - Template values are escaped with `htmlspecialchars(ENT_QUOTES|ENT_SUBSTITUTE, 'UTF-8')` (REQ-SEC-05).
  - `notification.Body` holds a plain summary, never the rendered email, so reset tokens are not stored.
- **Audit (`audit_log`):** `MEMBER_REGISTERED`, `LOGIN_SUCCEEDED`, `LOGIN_FAILED`, `TOKEN_REFRESHED`, `REFRESH_TOKEN_REUSE_DETECTED`, `LOGOUT`, `PASSWORD_RESET_REQUESTED`, `PASSWORD_RESET_COMPLETED`.
  - Rows carry IP + User-Agent. No passwords, tokens or hashes are ever logged.
  - `sp_CreatePersonalIdentity` still writes its own `IDENTITY_CREATED` (SYSTEM) row, per the Phase 1 PRD.
- **Config safety:** refuses to boot if `JWT_SECRET` is shorter than 32 bytes, or is still the `.env.example` placeholder outside local/testing. A bootstrap failure returns 503 with no details.

## 3. PRD conflicts and how they were resolved

| # | Conflict | Resolution |
|---|---|---|
| C1 | Field-validation status: Detailed Endpoints PRD says **422** `VALIDATION_ERROR`; the API-First PRD §3.1 table lists `400 VALIDATION_ERROR` | Followed the Detailed Endpoints PRD (v1.1, the Phase 2 source): **422** for invalid fields, **400** (`VALIDATION_ERROR`) only for malformed or non-object JSON. |
| C2 | API-First §2.10/§8 needs notification `Status` (QUEUED/SENT/FAILED), provider id and error; the Schema PRD `notification` table has none of these | Migration **0026** adds `TemplateKey`, `Recipient`, `Status`, `Attempts`, `ProviderMessageId`, `ErrorMessage` and `UpdatedAt`. Channel keeps the Schema values (`EMAIL`…); adapters use `email`. |
| C3 | Sessions, refresh tokens, reset tokens and rate limits are required but have no tables in the Schema PRD | Additive migrations **0022–0025**: `auth_session`, `refresh_token`, `password_reset_token`, `rate_limit` (snake_case tables, PascalCase columns). |
| C4 | API-First §5 wants password-reset mail "pushed to a Redis queue" with workers; no phase owns the queue yet | `QueueInterface` with `DeferredQueue` (runs after the response is flushed) as the default. A Redis driver + worker can plug in without touching callers (Q10). |
| C5 | PRD code sample uses the namespace `App\Notifications` | The project's PSR-4 root is `Adashe\` (Phase 0), so it is `Adashe\Notifications`. Interface, DTOs and method signatures are as the PRD specifies. |
| C6 | 405 is not in the PRD status list | Wrong method on a known path → `405 METHOD_NOT_ALLOWED` with an `Allow` header (standard HTTP). Unknown path → 404. |

## 4. Input rules (security/format only; please confirm, see Q7–Q9 and Q12)

- `Phone` / `NextOfKinPhone`: spaces, dashes, dots and brackets are removed, then the value must be E.164 (`+` and 8–15 digits). Local `080…` is **rejected**, not converted.
- `GovIdType` ∈ {NIN, Passport, DriversLicense} (Schema PRD). `GovIdNumber`: trimmed, upper-cased, 5–50 of `A–Z 0–9 -`.
- `Email`: optional, lower-cased, ≤150 characters, valid format, unique (Schema `uq_pi_email` → 409).
- `FullName` / `NextOfKinName`: 2–150 characters, no control characters, no `<` or `>`.
- `Password`: 8–128 characters, not only whitespace, must equal `PasswordConfirmation`. No composition rules (NIST 800-63B style).

## 5. Open questions (decide before the phase named)

| # | Phase | Question |
|---|---|---|
| Q6 | 2 / 8 | Forgot-password only works for members **with an email**: the MVP has only the email adapter. Members without one get the same 200, but nothing is sent (audit `NO_EMAIL_ON_FILE`). Is that acceptable until an SMS adapter exists? |
| Q7 | 2 | Should local numbers (`08012345678`) be accepted and converted to `+234…`? Today they are rejected, which avoids guessing country rules. |
| Q8 | 2 | Per-type `GovIdNumber` formats (e.g. NIN = 11 digits) are not in the PRD, so only a generic format check is applied. |
| Q9 | 9 | **Shared IPs:** Nigerian mobile carriers use CGNAT, so 10/min **per IP** can block many real users behind one address. Decide on trusted-proxy handling (X-Forwarded-For is ignored today) and whether per-account limits should replace per-IP ones. |
| Q10 | 5 / 9 | Which phase delivers the Redis queue + worker (and `RetryFailedNotificationJob`, which needs the template data stored without secrets)? |
| Q11 | 9 | `personal_identity.Uuid` comes from MySQL `UUID()` (v1, time + host based) via the PRD procedure, so it reveals the creation time. Consider v4 UUIDs. |
| Q12 | 2 | Password policy is length-only (8–128). Confirm, or name the policy the PRD wants. |
| Q1 | **4** | (From Phase 1) Possible L9 double credit between `sp_ProcessReinsertion` and mark-paid. Still open; must be decided before Phase 4. |

## 6. Environment notes

- Needs PHP extensions `pdo_mysql`, `mbstring`, `sodium`, `openssl` (lcobucci/jwt) and Argon2 support in the PHP build. Official Windows/Laragon builds include it.
- `mail()` on Windows/Laragon only delivers if Laragon's mail sender is configured. Otherwise it returns false: the notification row becomes `FAILED` and the API response is unaffected.
- The AI sandbox could not reach Packagist, so tests ran against Ubuntu-packaged versions of the same libraries (lcobucci/jwt 5.2, nyholm/psr7 1.8, fast-route 1.3, PHPUnit 9.6). The two PSR-15 interface files came from a local stand-in. None of that sandbox scaffolding is in the repo. On your machine `composer install` resolves the real packages, so re-run the suite there.
