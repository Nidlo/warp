# Nidlo Backend — Implementation Tasks

**Owner:** Snad
**Started:** 2026-05-01
**Goal:** Source-of-truth task catalog for the Laravel backend. Every frontend / admin / fitscan dependency that needs backend work appears here as a `BE-NIDLO-*` task. Companion to [frontend/ROADMAP.md](../frontend/ROADMAP.md), [backend/ROADMAP_ADMIN.md](ROADMAP_ADMIN.md), [fitscan/TASKS.md](../fitscan/TASKS.md). The slim exec summary lives at [backend/ROADMAP.md](ROADMAP.md); this file is the granular catalog.

---

## Status legend

| Icon | Meaning |
|---|---|
| ✅ | Done — code lands in `main`, tests green, audit-checked |
| 🟡 | Partially done — code exists but gaps / stubs / known issues |
| ⬜ | Not started |
| 📐 | Spec ambiguous — needs Snad confirmation before code |
| 🔒 | Phase 2 — explicitly deferred; do NOT flag as missing in audits |
| 🐛 | Broken / regression — blocks downstream work |

---

## Conventions

- **Money in pesewas** (integer, 1 GHS = 100 pesewas). Convert to GHS decimal only at gateway boundary (`MoolreService::pesewasToGhs`).
- **UUID primary keys on every table** — `HasUuids` trait + `$table->uuid('id')->primary()`. Never auto-increment.
- **Lighthouse Validators** for input validation — never inline rules in resolvers when re-used.
- **Service / Repository pattern** — no raw SQL, no `DB::` calls outside migrations + console commands.
- After GraphQL schema changes: `php artisan lighthouse:clear-cache` (mandatory — automate in CI / deploy).
- Tests: `php artisan test --env=testing` or `./vendor/bin/pest --env=testing` (test DB: `stitchhub_testing`).
- Webhook routes are `throttle:60,1` (closed BE-H2). Never remove.
- `declare(strict_types=1)` at the top of every PHP file.
- User-friendly error messages in production. Detailed errors only when `app()->environment(['local', 'testing', 'staging'])`.
- **Capabilities model**: never reintroduce `role` enum on `users`. Designer = `designer_profiles` row exists. Client = always.
- Cross-references: `→ FE-NIDLO-AUTH-04` = frontend; `→ AD-NIDLO-VERIFY-01` = Filament admin (in [ROADMAP_ADMIN.md](ROADMAP_ADMIN.md)); `→ FS-NIDLO-MEAS-02` = fitscan.

---

## Phase 0 — Foundations (largely closed by A1–A7 audit sprints)

### 0.1 — Auth foundation

- [✅] **BE-NIDLO-AUTH-00** — Sanctum SPA cookie config. `config/sanctum.php` `stateful` populated from `SANCTUM_STATEFUL_DOMAINS`; `EnsureFrontendRequestsAreStateful` middleware bound to `/graphql` route in `bootstrap/app.php`.
- [✅] **BE-NIDLO-AUTH-01** — Sanctum 60-min token expiry + daily `sanctum:prune-expired --hours=24` schedule. [config/sanctum.php#L50](config/sanctum.php) + [routes/console.php#L18](routes/console.php). (closed A1, BE-C6)
- [✅] **BE-NIDLO-AUTH-02** — CSRF endpoint `/sanctum/csrf-cookie` reachable; `EnsureFrontendRequestsAreStateful` on the GraphQL route so cookie session attaches.
- [✅] **BE-NIDLO-AUTH-03** — `terms_accepted_version` column on `users` shipped (closed B64). Migration `2026_05_01_194630` + `User::$fillable` + capture wired into [AuthService::findOrCreateByPhone](app/Services/Auth/AuthService.php) (OTP signup), `findOrCreateBySocialProvider` (Google/Apple signup), `completeOnboarding` (designer T&C re-affirmation), and `CompleteClientOnboarding` (client T&C checkbox step). New canonical config at [config/legal.php](config/legal.php) (`config('legal.terms_version')`, env `TERMS_VERSION`, default `2026-05-01`); legacy `config('app.terms_version')` removed. Returning logins do NOT clobber an existing acceptance. 4 new Pest tests cover signup stamping (phone + social), no-clobber on returning login, and `completeOnboarding` re-stamp. → FE-NIDLO-LEGAL-01 → AD-NIDLO-LEGAL-01
- [✅] **BE-NIDLO-AUTH-04** — `signOutAllDevices` mutation shipped (closed B61). `AuthService::signOutAllDevices()` revokes all Sanctum tokens AND deletes every `sessions` table row owned by the user (database session driver). Cookie-based SPA sessions on other devices fall back to `EnsureFrontendRequestsAreStateful` rejection on next request. Two new Pest tests verify both the deletion path and that other users' sessions are untouched. FE wired in [settings/page.tsx](../frontend/src/app/settings/page.tsx) — confirm Dialog → `useSignOutAllDevices()` → `clearStore` → redirect.
- [⬜] **BE-NIDLO-AUTH-05** — Phone-account ↔ OAuth-account merge admin tool. If user signs up by phone then later signs in with Google sharing the email, we currently create a duplicate. Manual merge resolver + Filament action. → AD-NIDLO-USER-04
- [⬜] **BE-NIDLO-AUTH-06** — `HasRoles` trait on `User` model + Spatie role/permission seeders (super-admin / support / finance / moderator). Tables exist (`2026_02_20_175010_create_permission_tables.php`) but trait NOT applied — admin authorization is currently nonexistent. → AD-NIDLO-ADMIN-02

### 0.2 — Lighthouse hardening (closed A1)

- [✅] **BE-NIDLO-OPS-01** — `max_query_complexity = 300` + `max_query_depth = 10`. [config/lighthouse.php#L234](config/lighthouse.php). (closed A1, BE-C7)
- [✅] **BE-NIDLO-OPS-02** — Introspection disabled by default in prod (`LIGHTHOUSE_SECURITY_DISABLE_INTROSPECTION=true`). (closed A1, BE-C5)
- [✅] **BE-NIDLO-OPS-03** — `LIGHTHOUSE_DEBUG=NONE` default in prod. `.env.example` documents the override. (closed A1, BE-C4)
- [⬜] **BE-NIDLO-OPS-04** — Per-resolver query timeout (Lighthouse `@complexity` tuning + a global `pdo timeout`). Pair with C7 to prevent slow-query DoS.
- [✅] **BE-NIDLO-OPS-05** — Lighthouse cache discipline: deploy hook auto-runs `php artisan lighthouse:clear-cache`. [Makefile deploy target](Makefile). (closed B6)

### 0.3 — Webhook safety (closed A3 + A6 + A7)

- [✅] **BE-NIDLO-PAY-WH-01** — Webhook status machine: only `pending → success`, `pending → failed`, `success → refunded`. Other transitions logged + rejected. [PaymentService.php](app/Services/Payment/PaymentService.php). (closed A3+A7, BE-H1)
- [✅] **BE-NIDLO-PAY-WH-02** — Event-id idempotency via `metadata.applied_event_ids` array on `payments`. Paystack `data.id`, Moolre `transactionid`. (closed A3+A7, BE-H1)
- [✅] **BE-NIDLO-PAY-WH-03** — `/api/webhooks/{moolre,paystack}` `throttle:60,1`. [routes/api.php#L11](routes/api.php). (closed A6, BE-H2)
- [✅] **BE-NIDLO-PAY-WH-04** — Both [MoolreWebhookController](app/Http/Controllers/MoolreWebhookController.php) and [PaystackWebhookController](app/Http/Controllers/PaystackWebhookController.php) now early-reject with `400` when `! $request->isJson()`, before the secret/signature verifier even sees the payload. Logs the source IP + offending Content-Type. 2 new Pest tests verify form-encoded replays bounce. (closed B65, BE-H14)
- [✅] **BE-NIDLO-PAY-WH-05** — Webhook throttle observer shipped (closed B69). [LogWebhookThrottleTrips](app/Http/Middleware/LogWebhookThrottleTrips.php) wraps the throttle on `/api/webhooks/*` so a 429 escalates to `Log::warning('Webhook throttle tripped', {path, ip, user_agent})` — Sentry picks up the warning via the log channel. Catches both the thrown `ThrottleRequestsException` and a converted-to-response 429 (belt + suspenders). 3 unit tests verify thrown / converted / no-op paths. Now we know whether a 429 is an attack, a misconfigured retry storm, or a real burst we need to size up for.
- [⬜] **BE-NIDLO-PAY-WH-06** — Normalized `provider_event_id` column on `payments` (drop the in-`metadata` array). Easier to index, easier to query, won't grow unbounded.

### 0.4 — Filament install + admin foundation

- [⬜] **BE-NIDLO-ADMIN-00** — `composer require filament/filament:"^3.2"` + `php artisan filament:install --panels` + `php artisan make:filament-user`. Phase 0 of admin. → AD-NIDLO-ADMIN-00
- [⬜] **BE-NIDLO-ADMIN-01** — Dedicated admin auth guard (`config/auth.php` `guards.admin`) so admin login is **separate** from the SPA cookie session. `panels/AdminPanelProvider.php` set to use it.
- [⬜] **BE-NIDLO-ADMIN-02** — `HasRoles` + permission seeders for super-admin/support/finance/moderator (cross-ref BE-NIDLO-AUTH-06). Roles defined: `super-admin`, `support` (verification + disputes), `finance` (payouts + refunds), `moderator` (content + reports).
- [⬜] **BE-NIDLO-ADMIN-03** — Admin audit-log table (`admin_actions`: actor_id, action, target_type, target_id, payload JSONB, ip, user_agent, created_at). Logged via Filament `mountedAction` hook. Compliance + dispute support.
- [⬜] **BE-NIDLO-ADMIN-04** — Admin 2FA enforced on super-admin + finance roles via Filament `MustVerifyEmail`-style trait. Pre-launch blocker.
- [⬜] **BE-NIDLO-ADMIN-05** — Admin IP allow-list (env-gated `ADMIN_IP_ALLOWLIST`). Stretch — pair with Cloudflare WAF.

### 0.5 — Cross-cutting safety

- [⬜] **BE-NIDLO-OPS-06** — Idempotency-key middleware for write paths (mutations like `initiatePayment`, `submitReview`, `sendMessage`, `recordExternalPayment`). 24h dedup against `Idempotency-Key` header. → FE-NIDLO-API-02 (client UUID generation)
- [✅] **BE-NIDLO-OPS-07** — Sentry PII scrubbing shipped (closed B71). [PiiScrubber](app/Sentry/PiiScrubber.php) registered as `before_send` in [config/sentry.php](config/sentry.php) — every event filtered before leaving the host. Redacts `phone` / `email` / `first_name` / `last_name` / `other_names` / `full_name` / address / DOB / password / token / OTP / OTP `code` keys (case-insensitive) anywhere in `request.data`, headers, query string, or `extra` (recursive walk). User context narrowed to `id` only — email/ip/username dropped. 7 Pest tests verify the redact / non-redact split. `send_default_pii=false` was already on; this catches custom GraphQL payload data the SDK doesn't know about. Breadcrumbs already auto-flow from `Log::warning(...)` via `breadcrumbs.logs=true`. Release tracking + DSN verification stay as deploy-time tasks (`SENTRY_DSN` + `SENTRY_RELEASE` envs).
- [⬜] **BE-NIDLO-OPS-08** — Backblaze B2 wiring via `league/flysystem-aws-s3-v3` for media + receipt long-term storage. ImageKit stays as CDN for designer portfolio; B2 stores raw + receipts. Disk config + retention policies.
- [✅] **BE-NIDLO-OPS-09** — `routes/ai.php` MCP guard: `abort_if(app()->isProduction(), 404)`. (closed B6, BE-M11)
- [✅] **BE-NIDLO-OPS-10** — CORS multi-origin shipped (closed B68). [config/cors.php](config/cors.php) reads two CSV envs: `CORS_ALLOWED_ORIGINS` (explicit hosts — staging / prod / admin) and `CORS_ALLOWED_ORIGINS_PATTERNS` (PCRE regex with `#...#` delimiters — used for Vercel preview hostnames like `nidlo-frontend-<hash>.vercel.app`). Falls back to legacy single `FRONTEND_URL` when both are unset so dev still works out of the box. `.env.example` documents the production form. 5 Pest tests verify CSV parsing, allowlist enforcement, pattern match, look-alike pattern rejection, and that `supports_credentials` stays on so Sanctum cookies survive. (closed BE-M19)
- [✅] **BE-NIDLO-OPS-11** — Health endpoint `/up` rewritten (closed B67). Replaced Laravel's default 1.8KB HTML view (which leaked the app name "StitchHub") with a lean [HealthController](app/Http/Controllers/HealthController.php) returning `{"status":"ok"}` JSON (~15 bytes). The route strips session / cookie / CSRF middleware so LB probes don't allocate session rows or hand out XSRF cookies on every poll. 4 Pest tests verify shape, no app-name leak, no cookies, and <200-byte payload. Webserver-level access-log exclusion documented in deploy notes (out of code scope). (closed BE-M18)
- [⬜] **BE-NIDLO-OPS-12** — Postgres backup + point-in-time recovery strategy. Currently nothing formal — daily `pg_dump` cron + offsite copy + restore drill quarterly.
- [✅] **BE-NIDLO-MEDIA-01** — Server-side mime-sniff on every upload mutation (closed B63, audit FE-H10). [MediaValidator.php](app/Services/Media/MediaValidator.php) reads detected mime via `UploadedFile::getMimeType()` (PHP `finfo` magic-byte sniff, not extension/header). Wired into `uploadReferenceImage`, `uploadVerificationDocument` (PDF allowed), `updateAvatar`, `addPortfolioImage`, `updateOrderStatus` photos, `submitReview` photos, and `extractAiMeasurements` (validated **before** Fitscan inference cost). Allowlists: image (jpeg/png/webp, 10MB cap) + document (image + pdf, 15MB cap). 7 unit tests + 2 integration tests verify hostile `<?php` files with `.jpg` extension are rejected. → FE-NIDLO-MSG-12

---

## Phase 1 — Auth & onboarding

### 1.1 — Phone OTP

- [✅] **BE-NIDLO-AUTH-10** — `requestOtp(phone)` mutation. Arkesel primary, Hubtel failover. [RequestOtp.php](app/GraphQL/Mutations/RequestOtp.php) + [SmsService.php](app/Services/Sms/SmsService.php). Throttled `5/60min`/IP via `@throttle`; per-phone capped at 3/hr inside `OtpService::isRateLimited`.
- [✅] **BE-NIDLO-AUTH-11** — `verifyOtp(phone, code)` mutation. [VerifyOtp.php](app/GraphQL/Mutations/VerifyOtp.php). Logs in via `Auth::login` + `Session::regenerate`. Returns `AuthPayload` with bearer (back-compat) + sets cookie.
- [✅] **BE-NIDLO-AUTH-12** — Per-phone throttle on `requestOtp`. `OtpService::isRateLimited` caps 3/hr per phone in Redis. (closed B6, BE-H7)
- [✅] **BE-NIDLO-AUTH-13** — Hash OTP value in Redis. `hash('sha256', $code)` stored, `hash_equals` on verify. (closed B6, BE-H6)
- [✅] **BE-NIDLO-AUTH-14** — Atomic OTP failure via Lua: single `Redis::eval` does INCR + conditional EXPIRE atomically. (closed B6, BE-H6)

### 1.2 — Social auth

- [✅] **BE-NIDLO-AUTH-15** — `socialLogin(provider, token)` mutation. [SocialLogin.php](app/GraphQL/Mutations/SocialLogin.php) + [SocialAuthService.php](app/Services/Auth/SocialAuthService.php). Google ID token verified against Google JWKS; Apple ID token verified against Apple JWKS; audience check, `sub` claim → `social_id`.
- [✅] **BE-NIDLO-AUTH-16** — Social-auth failure-path coverage shipped (closed B80). New [SocialAuthServiceTest](tests/Feature/Auth/SocialAuthServiceTest.php) drives 8 Pest tests across Google + Apple paths: aud mismatch, missing `sub`, userinfo 401, valid token happy path, JWKS endpoint 503, empty/malformed key set, malformed identity token (replay garbage), and unknown provider name. Added a `sub`-presence guard to the Google path so a tokeninfo response missing `sub` no longer mints a Nidlo account with `google_id=null`. Closes the test-coverage gap from 99_FINDINGS.

### 1.3 — Capability activation + onboarding

- [✅] **BE-NIDLO-AUTH-17** — `becomeDesigner` mutation. [BecomeDesigner.php](app/GraphQL/Mutations/BecomeDesigner.php). Creates `designer_profiles` row → `User::isDesigner()` returns true. Throws if already designer.
- [✅] **BE-NIDLO-AUTH-18** — `completeOnboarding` mutation (designer wizard finish). Sets `onboarded_at` on user.
- [✅] **BE-NIDLO-AUTH-19** — `completeClientOnboarding(input)` mutation. [CompleteClientOnboarding.php](app/GraphQL/Mutations/CompleteClientOnboarding.php). 4-step wizard data: name + interests + location + finish. Sets `onboarded_at`.
- [✅] **BE-NIDLO-AUTH-20** — T&C version capture on signup shipped (closed B64, rolled into BE-NIDLO-AUTH-03). `verifyOtp` (via `AuthService::findOrCreateByPhone`), `socialLogin` (via `findOrCreateBySocialProvider`), `completeOnboarding` (designer re-affirmation), and `completeClientOnboarding` all write `terms_accepted_version` from `config('legal.terms_version')`.
- [✅] **BE-NIDLO-AUTH-21** — Invitation token primitive shipped (closed B83). `referral_code` was already on users; migration `2026_05_03_160542_add_invitation_token_to_users` adds `invitation_token` (string 64, indexed, nullable). [VerifyOtp](app/GraphQL/Mutations/VerifyOtp.php) and [SocialLogin](app/GraphQL/Mutations/SocialLogin.php) now accept an optional `invitationToken: String` GraphQL argument and thread it through `AuthService::findOrCreateByPhone` / `findOrCreateBySocialProvider`. Invites are first-tap only — a returning login does NOT clobber an existing `invitation_token` (admins can audit which signup flow each user came in on). 4 new Pest tests cover phone signup capture, no-clobber on returning login, social signup capture, and null fallback. → FE-NIDLO-AUTH-08 → AD-NIDLO-INVITE-01

### 1.4 — Logout + recovery

- [✅] **BE-NIDLO-AUTH-22** — `logout` mutation revokes current token + flushes session. [Logout.php](app/GraphQL/Mutations/Logout.php).
- [⬜] **BE-NIDLO-AUTH-23** — Forgot-password / account-recovery flow. Currently there's no password — auth is OTP + social. If the user loses their phone number (SIM-swap, lost device) there is **no** recovery path. Add `accountRecovery(input)` mutation: client supplies email + identifying info + new phone, kicks off manual verification queue surfaced in admin. → AD-NIDLO-RECOVERY-01
- [✅] **BE-NIDLO-AUTH-24** — Failed-login lockout via `OtpService::isLockedOut` (5 wrong codes / 15 min triggers lockout). [OtpService.php#L184](app/Services/Auth/OtpService.php).

---

## Phase 2 — Discovery & marketplace

### 2.1 — Designer search

- [✅] **BE-NIDLO-SEARCH-01** — `designers(input, first, after)` query — `DesignerCard` shape (no PII). [Designers.php](app/GraphQL/Queries/Designers.php) + [DesignerSearchService.php](app/Services/Profile/DesignerSearchService.php). Filters by specialization, city, price range, rating.
- [✅] **BE-NIDLO-SEARCH-02** — `designer(slug)` query — full `User` type with `UserPrivateField` field-level guard on `phone`/`email`/`locationLat`/`locationLng` (returns `null` unless `Auth::id() === $user->id`). (closed A2, BE-C1)
- [✅] **BE-NIDLO-SEARCH-03** — `designerSlugs` query for sitemap. Public, returns `[DesignerSlugEntry!]!`. → FE-NIDLO-SEO-01
- [✅] **BE-NIDLO-SEARCH-04** — `searchClients(query, first)` scoped to designers' own clients. (closed A6, BE-C9)
- [✅] **BE-NIDLO-SEARCH-05** — Cursor pagination contract pinned with tests (closed B82). [DesignerSearchService](app/Services/Profile/DesignerSearchService.php) uses base64(user.id) cursors with `users.id` as secondary sort key — meaning an already-yielded designer can't reappear on a later page even if their primary sort dimension changes between fetches. 4 new Pest tests in [DesignerQueriesTest](tests/Feature/Designer/DesignerQueriesTest.php) cover: no-overlap across two pages, stability under a concurrent `rating_avg` edit on a page-1 row, graceful fallback on invalid-base64 cursor (no crash), and empty page (not error) when cursor points past the last row.
- [⬜] **BE-NIDLO-SEARCH-06** — Geographic / "near me" sort using `users.location_lat/lng` + Haversine. Stretch — depends on prod-data density.
- [✅] **BE-NIDLO-SEARCH-07** — Default-hide paused designers from search shipped (closed B73). [Designers query](app/GraphQL/Queries/Designers.php) now defaults `accepting_only=true`, so a paused designer is excluded from search results unless the client explicitly opts in via `acceptingOnly: false` (used by admin tooling and the "show paused too" toggle). 2 new Pest tests verify the default-hide / opt-in split; existing 12 designer-search tests still pass. → FE-NIDLO-DESIGNER-09
- [✅] **BE-NIDLO-SEARCH-08** — Both code paths verified + regression-tested (closed B81). [OrderDetail](app/GraphQL/Queries/OrderDetail.php) and [MyOrders](app/GraphQL/Queries/MyOrders.php) already eager-loaded `payments` + `externalPayments`; new Pest tests now use `DB::enableQueryLog()` to assert that requesting `paymentSummary` across 5 orders fires ≤ 1 SELECT per relation (not one-per-row). Pins the BE-C8 fix against silent regression.

### 2.2 — Lookup tables

- [✅] **BE-NIDLO-SEED-01** — 18 specializations seeded ([SpecializationSeeder.php](database/seeders/SpecializationSeeder.php)) — Kaba & Slit, Wedding Dress, Agbada, Ankara Styles, Suit/Tuxedo, Alterations, etc. `is_default` true, `is_quick_filter` for the home-screen chip set.
- [✅] **BE-NIDLO-SEED-02** — 10 Ghana cities seeded ([CitySeeder.php](database/seeders/CitySeeder.php)). Accra, Kumasi, Takoradi, Tema, Cape Coast, Tamale, Ho, Koforidua, Sunyani, Sekondi-Takoradi.
- [✅] **BE-NIDLO-SEED-03** — 250 countries seeded from `database/data/countries.json` ([CountrySeeder.php](database/seeders/CountrySeeder.php)). 5 active by default (GH/NG/CI/TG/BF).
- [✅] **BE-NIDLO-SEED-04** — 28 fashion interests across 4 categories ([FashionInterestSeeder.php](database/seeders/FashionInterestSeeder.php)). style/occasion/culture/fabric.
- [✅] **BE-NIDLO-SEED-05** — Blueprint options seeder ([BlueprintOptionSeeder.php](database/seeders/BlueprintOptionSeeder.php)) for garment fields (necklines, sleeves, lengths, etc.).
- [✅] **BE-NIDLO-LOOKUP-01** — `specializations` query (public). [Specializations.php](app/GraphQL/Queries/Specializations.php).
- [✅] **BE-NIDLO-LOOKUP-02** — `cities(countryCode?)` query (public). [Cities.php](app/GraphQL/Queries/Cities.php).
- [✅] **BE-NIDLO-LOOKUP-03** — `countries` query — only `is_active=true` returned to public; admin sees all.
- [✅] **BE-NIDLO-LOOKUP-04** — `fashionInterests` query.
- [✅] **BE-NIDLO-LOOKUP-05** — `createSpecialization(name)` + `createCity(name, countryCode)` mutations (designer-extensible). [CreateSpecialization.php](app/GraphQL/Mutations/CreateSpecialization.php).
- [✅] **BE-NIDLO-LOOKUP-06** — `createSpecialization` + `createCity` restricted to designers + rate-limited 2/user/day. (closed B6, BE-H8)
- [✅] **BE-NIDLO-LOOKUP-07** — Case-insensitive dedup: slug-based for specializations, `LOWER()` SQL for cities. Whitespace normalized. (closed B6)
- [✅] **BE-NIDLO-LOOKUP-08** — Lookup pending-approval workflow shipped (closed B79). Migration `2026_05_03_155533_add_is_pending_to_lookups` adds `is_pending` (default false, indexed) to `specializations` + `cities`. [Specialization](app/Models/Specialization.php) + [City](app/Models/City.php) models gain `is_pending` to fillable + casts and a public `scopeApproved()` builder method. [CreateSpecialization](app/GraphQL/Mutations/CreateSpecialization.php) + [CreateCity](app/GraphQL/Mutations/CreateCity.php) now stamp `is_pending=true` on user-suggested rows. [Specializations](app/GraphQL/Queries/Specializations.php) + [Cities](app/GraphQL/Queries/Cities.php) public queries call `->approved()` so pending rows stay invisible until admin tooling flips the flag. 5 new Pest tests cover create-as-pending (both lookup types), default-false on seeded rows, and the public-query filter. Default false on existing rows means no data backfill is needed for already-seeded values.

### 2.3 — Phone-validation gate

- [✅] **BE-NIDLO-COUNTRY-01** — `PhoneValidationService` validates against `countries.is_active` (5-min cache). [PhoneValidationService.php](app/Services/Auth/PhoneValidationService.php).
- [✅] **BE-NIDLO-COUNTRY-02** — `CountrySeeder::cleanPhoneCode()` strips verbose JSON (`+1-809 and 1-829` → `1`).
- [✅] **BE-NIDLO-COUNTRY-03** — Phone normalize-on-write closed end-to-end (closed B106). The audit's underlying concern (cross-format `0241234567` vs `+233241234567` link breakage) is fully covered by application-layer normalization: B64 (VerifyOtp / SocialLogin via AuthService), B74 (UpdateOrder), and pre-existing CreateInternalOrder all route through `PhoneValidationService::normalize` before any write. `users.phone` is unique-indexed, and `linkOrdersByPhone` now compares two normalized values. Backfill migration `2026_05_03_214202_normalize_existing_client_phone_in_orders` walks any pre-normalize internal-order rows and rewrites `client_phone` to canonical international form (idempotent — rows already normalized pass through unchanged). The original "phone_normalized GENERATED column" prescription doesn't fit because our normalize step is country-data-driven (Postgres can't compute it as a deterministic SQL expression); application-layer enforcement + backfill is the equivalent.
- [✅] **BE-NIDLO-COUNTRY-04** — Country cache auto-invalidation shipped (closed B78). [CountryObserver](app/Observers/CountryObserver.php) attached via Laravel 11+ `#[ObservedBy]` attribute on the [Country model](app/Models/Country.php) — `Cache::forget('active_countries')` fires on every save / delete. Backed by Redis (Predis), so the flush is effectively cluster-wide; an admin flipping `is_active` no longer waits for the 5-min TTL or runs `cache:clear` by hand. 5 Pest tests cover the activate / deactivate / delete / insert / unrelated-edit paths. Cheap to over-invalidate is the right tradeoff vs maintaining a column-level dirty check.

---

## Phase 3 — Commission & measurement

### 3.1 — Order creation

- [✅] **BE-NIDLO-ORDER-01** — `createOrder(input)` mutation. [CreateOrder.php](app/GraphQL/Mutations/CreateOrder.php) + [OrderService.php](app/Services/Order/OrderService.php). Validates blueprint JSON, designer existence, deadline future-date, budget min ≤ max. Initial status `Pending`.
- [✅] **BE-NIDLO-ORDER-02** — `uploadReferenceImage(file)` mutation. [UploadReferenceImage.php](app/GraphQL/Mutations/UploadReferenceImage.php) — ImageKit upload, returns `{url, thumbnailUrl}`.
- [✅] **BE-NIDLO-ORDER-03** — `createInternalOrder(input)` mutation (designer creates order for walk-in client by phone). [CreateInternalOrder.php](app/GraphQL/Mutations/CreateInternalOrder.php). Auto-links to existing user account if phone matches; otherwise stores `client_phone` + `client_name` on the order.
- [✅] **BE-NIDLO-ORDER-04** — `respondToOrder` (accept / counter / decline). [RespondToOrder.php](app/GraphQL/Mutations/RespondToOrder.php).
- [✅] **BE-NIDLO-ORDER-05** — `confirmOrder(orderId)` (client accepts counter-offer). [ConfirmOrder.php](app/GraphQL/Mutations/ConfirmOrder.php).
- [✅] **BE-NIDLO-ORDER-06** — `updateOrder(input)` (designer edits any field, client edits notes only). [UpdateOrder.php](app/GraphQL/Mutations/UpdateOrder.php).
- [✅] **BE-NIDLO-ORDER-07** — Server-side pause guard verified (closed B73). [CreateOrder::__invoke](app/GraphQL/Mutations/CreateOrder.php) (lines 39-43) already throws `ValidationException` with "not currently accepting orders" before any Order row writes. Two new Pest tests assert the rejection path — one keyed by UUID, one by slug — and both confirm zero `Order` rows are inserted. Internal-order path (designer creating their own offline order) is intentionally unguarded — a paused designer is paused against external clients, not against their own bookkeeping. Pre-beta blocker — closed.
- [✅] **BE-NIDLO-ORDER-08** — UpdateOrder phone normalization shipped (closed B74). [UpdateOrder](app/GraphQL/Mutations/UpdateOrder.php) now runs `clientPhone` through `PhoneValidationService::normalize()` before both the auto-link `User::where('phone', ...)` lookup AND the `client_phone` write — so a designer typing the bookkeeping entry as `0241234567` matches a self-signup stored as `+233241234567`. New Pest test verifies the cross-format auto-link path. CreateInternalOrder already normalized; this closes the gap on the update path. (closed BE-M13)
- [✅] **BE-NIDLO-ORDER-09** — Client-forbidden-fields exhaustive test coverage shipped (closed B76). [UpdateOrderTest](tests/Feature/Order/UpdateOrderTest.php) now drives a 12-row Pest dataset against the `[orderId, notes]` allowlist — every other field (`budgetMax`, `deadline`, `deadlineStart`, `garmentType`, `description`, `fabricTypes`, `additionalDetails`, `referenceImages`, `measurementId`, `clientId`, `clientName`, `clientPhone`) gets rejected with the friendly authz error AND the row is verified untouched (`fresh()` snapshot of budget/blueprint compared). Closes the test gap from 99_FINDINGS.

### 3.2 — Order status state machine

- [✅] **BE-NIDLO-ORDER-10** — `OrderStatus` enum. [OrderStatus.php](app/Enums/OrderStatus.php). Values: Pending, Counter, Confirmed, FabricReady, Cutting, Sewing, Finishing, Ready, Delivered, Cancelled.
- [✅] **BE-NIDLO-ORDER-11** — `updateOrderStatus(input)` mutation + `OrderService::transition()` allowed-transitions matrix. [OrderService.php#L34](app/Services/Order/OrderService.php). Photos on each transition uploaded via ImageKit + persisted on `order_updates`.
- [✅] **BE-NIDLO-ORDER-12** — `OrderUpdate` audit-trail model — every transition logs from/to status, notes, photos, who.
- [⬜] **BE-NIDLO-ORDER-13** — Tighten cancel-flow status matrix (BE-H10 open). Currently designer can cancel `Sewing`/`Finishing`/`Ready` after instant payout has fired → no clawback (BE-H3). Either disallow designer cancellation past `Cutting`, or route past-`Cutting` cancels through dispute workflow without auto-cancel. → AD-NIDLO-DISPUTE-01
- [✅] **BE-NIDLO-ORDER-14** — DB-level CHECK constraint on `orders.status` shipped (closed B77). Migration `2026_05_03_155028_add_status_check_constraint_to_orders` derives the allowed list from `App\Enums\OrderStatus::cases()` so the constraint stays in lock-step with the enum even when new statuses land. 11 Pest tests verify every enum value writes cleanly AND that a bad string typed straight into `DB::table('orders')->update(...)` (the failure mode that motivated the audit) gets caught by Postgres. (closed BE-M12)

### 3.3 — Order delivery + cost book

- [✅] **BE-NIDLO-ORDER-15** — `confirmDelivery(orderId)` (client final accept). [ConfirmDelivery.php](app/GraphQL/Mutations/ConfirmDelivery.php). Fires balance-payment requirement.
- [✅] **BE-NIDLO-ORDER-16** — `cancelOrder(orderId, reason)` mutation. [CancelOrder.php](app/GraphQL/Mutations/CancelOrder.php).
- [✅] **BE-NIDLO-ORDER-17** — `addMaterial` / `togglePurchased` / `removeMaterial` mutations for designer cost-book. [AddMaterial.php](app/GraphQL/Mutations/AddMaterial.php), etc.
- [✅] **BE-NIDLO-ORDER-18** — `orderProfitSummary(orderId)` query. [OrderProfitSummary.php](app/GraphQL/Queries/OrderProfitSummary.php). Returns `{totalMaterialCost, confirmedPrice, profit, marginPercent}`.

### 3.4 — Order querying

- [✅] **BE-NIDLO-ORDER-19** — `myOrders(status?, first, page)` query — `OrderConnection` with eager-loaded `payments` + `externalPayments` (fixed N+1 in A6, BE-C8).
- [✅] **BE-NIDLO-ORDER-20** — `order(id)` query — single order with full related data.
- [✅] **BE-NIDLO-ORDER-21** — `orderTimeline(orderId)` query — sequenced `OrderUpdate[]`.
- [✅] **BE-NIDLO-ORDER-22** — `clientMeasurements(clientId)` query — designer can pull a linked client's measurement profiles (authorized via order relationship).

### 3.5 — Measurements

- [✅] **BE-NIDLO-MEAS-01** — `createMeasurement(input)` / `updateMeasurement(id, input)` / `deleteMeasurement(id)` / `setDefaultMeasurement(id)`. [MeasurementService.php](app/Services/Measurement/MeasurementService.php).
- [✅] **BE-NIDLO-MEAS-02** — `extractAiMeasurements(frontImage, sideImage?, heightCm?)` mutation. [ExtractAiMeasurements.php](app/GraphQL/Mutations/ExtractAiMeasurements.php) + [AiMeasurementService.php](app/Services/Measurement/AiMeasurementService.php). HTTP call to Fitscan service (env: `AI_MEASUREMENTS_URL`). → FS-NIDLO-MEAS-01
- [✅] **BE-NIDLO-MEAS-03** — Streaming upload to Fitscan shipped (closed B70). [AiMeasurementService::extractMeasurements](app/Services/Measurement/AiMeasurementService.php) now hands Guzzle a `fopen($file->getRealPath(), 'rb')` resource for both front + side images instead of `getContent()`, so a 10MB upload no longer doubles into PHP memory before the HTTP client gets it. Existing 18 measurement tests pass; new test verifies the bytes survive the swap. (closed BE-M4)
- [✅] **BE-NIDLO-MEAS-04** — UpdateMeasurement partial-update semantics fixed (closed B75). [MeasurementService::update](app/Services/Measurement/MeasurementService.php) now uses `array_intersect_key` against an allowlist of `[label, unit, data]` and `array_key_exists` to detect explicit nulls — replacing the legacy `array_filter` that silently swallowed null patches. Explicit null on a NOT-NULL column (`label`, `data`) now throws a friendly `ValidationException` instead of bubbling up as a 500 from the DB. `data` is re-validated against the section taxonomy on every patch that touches it. 3 new Pest tests cover partial update, null rejection, and data re-validation. (closed BE-H9)
- [✅] **BE-NIDLO-MEAS-05** — `myMeasurements` query. [MyMeasurements.php](app/GraphQL/Queries/MyMeasurements.php).
- [⬜] **BE-NIDLO-MEAS-06** — Measurement encryption-at-rest (PII — body data). Phase 1: column-level encryption via Laravel `encrypted` cast on `data` JSONB. → FS-NIDLO-PRIVACY-01
- [✅] **BE-NIDLO-MEAS-07** — RTBF path on measurement delete (closed B101). [MeasurementService::delete](app/Services/Measurement/MeasurementService.php) now wipes the `data` JSONB to `[]` and replaces `label` with `[deleted]` BEFORE soft-deleting. The row stays so `orders.measurement_id` FK links don't break (orders use `nullOnDelete` for hard-delete safety, but soft-delete preserves the audit trail of "a measurement was attached" without exposing the body numbers). An admin reading the row directly sees no PII. New Pest test verifies that after delete the original `[shoulder, bust, waist, hips, thigh]` measurements are gone, the label is the tombstone, and `deleted_at` is set. 22 measurement tests pass.

---

## Phase 4 — Production & order tracking (real-time)

- [✅] **BE-NIDLO-RT-01** — Reverb channel auth: `order.{orderId}` checks `client_id === user.id || designer_id === user.id`. [routes/channels.php#L24](routes/channels.php).
- [✅] **BE-NIDLO-RT-02** — `App.Models.User.{id}` channel auth fixed (was `(int)===` always-`0` on UUIDs). (closed A1, BE-C2)
- [✅] **BE-NIDLO-RT-03** — `conversation.{conversationId}` channel auth — `Conversation::find($id)?->isParticipant($user)`.
- [✅] **BE-NIDLO-RT-04** — Channel-auth caching shipped (closed B115). [routes/channels.php](routes/channels.php) now caches the participant tuple `[client_id, designer_id]` under `conv-auth:{id}` / `order-auth:{id}` with 60s TTL — each Reverb subscribe past the first reads from Redis instead of hitting Postgres. Cached value is two UUIDs (~80 bytes), trivially cheap. Participant changes take effect within 60s; admin tooling that flips participants invalidates by deleting the cache key. The select projection (`select(['id', 'client_id', 'designer_id'])`) is hand-rolled so we don't pay model-hydration cost. 4 new Pest tests verify the cache populates correctly, deny decisions stay deny on cache hit, the cached tuple still authorizes legitimate participants, and missing rows are also cached for the TTL window. (closed BE-H12)
- [✅] **BE-NIDLO-RT-05** — All 5 broadcast events switched to `ShouldBroadcast` (queueable). Webhook handlers no longer block on Reverb. (closed B6, BE-H11)
- [✅] **BE-NIDLO-RT-06** — Events: `MessageSent`, `MessagesRead`, `PaymentStatusChanged`, `ReviewSubmitted`, `NotificationCreated`. [app/Events/](app/Events/).
- [⬜] **BE-NIDLO-RT-07** — Reverb worker process management — supervisord + restart-on-fail + log rotation. Currently the worker is `php artisan reverb:start` in tmux on Contabo. Pre-beta blocker.
- [✅] **BE-NIDLO-RT-08** — Channel-auth coverage shipped (closed B114). [ChannelAuthTest](tests/Feature/Broadcasting/ChannelAuthTest.php) reworked to invoke the registered channel callbacks directly via reflection — the previous HTTP-based approach silently passed because `BROADCAST_CONNECTION=null` in phpunit.xml turns `/broadcasting/auth` into a noop 200, masking actual authorization failures. New helper `invokeChannelAuth()` walks the Broadcaster's `$channels` array, regex-matches `{param}` placeholders, and runs the callback against the test user. 12 tests now pin the grant / deny contract for `App.Models.User.{id}`, `user.{userId}`, `order.{orderId}` (client + designer + stranger + missing-row), and `conversation.{conversationId}` (client + designer + stranger + missing-row).
- [✅] **BE-NIDLO-RT-09** — Channel-auth uses cookie session via custom `authorizer` (frontend sends `credentials: 'include'` + `X-XSRF-TOKEN`).
- [✅] **BE-NIDLO-RT-10** — Authorizer failure-path coverage shipped (closed B114). 3 new tests in [ChannelAuthTest](tests/Feature/Broadcasting/ChannelAuthTest.php): no-session-cookie hits the `auth:sanctum` middleware and gets a 401 (proves middleware fires before any callback); a non-participant calling the channel directly is denied (callback fires correctly when reached); a stale-but-still-equal user record (post-delete edge case) pins the documented contract that user-deletion does not auto-revoke channel access — consumer code must invoke the sign-out-all-devices path (BE-NIDLO-AUTH-04) on user delete.

---

## Phase 5 — Payments

### 5.1 — Multi-gateway initiation

- [✅] **BE-NIDLO-PAY-01** — `PaymentGateway` interface + `MoolreService` + `PaystackService` + `PaymentGatewayManager` (Moolre primary, Paystack fallback, transparent failover). [PaymentGatewayManager.php](app/Services/Payment/PaymentGatewayManager.php).
- [✅] **BE-NIDLO-PAY-02** — `initiatePayment(input)` mutation — type=deposit/balance, method=card/momo_mtn/momo_telecel/momo_at, OTP for Moolre first-time payers. [InitiatePayment.php](app/GraphQL/Mutations/InitiatePayment.php) + [PaymentService.php](app/Services/Payment/PaymentService.php).
- [✅] **BE-NIDLO-PAY-03** — `payments.provider` column + `PaymentProvider` enum (`moolre`/`paystack`).
- [✅] **BE-NIDLO-PAY-04** — `PaymentStatus` enum + state machine (closed BE-H1).
- [✅] **BE-NIDLO-PAY-05** — `paymentStatus(reference)` query (polling for MoMo result).
- [✅] **BE-NIDLO-PAY-06** — `orderPayments(orderId)` query.
- [✅] **BE-NIDLO-PAY-07** — Idempotency-key on `initiatePayment` mutation shipped (closed B66). Migration `2026_05_01_195945` added `payments.idempotency_key` (UUID) + unique `(order_id, type, idempotency_key)`. [PaymentService::initiatePayment](app/Services/Payment/PaymentService.php) short-circuits with the existing `Payment` when the same `(order_id, type, idempotency_key)` triple is seen, so a network retry / double-click returns the same row instead of creating duplicates. Schema field `idempotencyKey: String` on `InitiatePaymentInput` flows resolver → service → DB. Frontend [useInitiatePayment](../frontend/src/lib/hooks/use-payments.ts) hook auto-generates a `crypto.randomUUID()` per call (Apollo HTTP retries reuse the same body so the key is stable across the same network attempt). 4 Pest tests cover service-layer dedup + GraphQL-resolver double-tap. Pre-beta blocker — closed.
- [⬜] **BE-NIDLO-PAY-08** — `expireStalePendingPayments` race window (open BE-H4): wrap initiate flow in `DB::transaction` + `lockForUpdate` on order's pending payments. Or unique partial index `(order_id, type) where status='pending'`.
- [⬜] **BE-NIDLO-PAY-09** — Cancel upstream gateway transaction when expiring stale pending (open BE-M2). Paystack supports it; Moolre doesn't — set `metadata.expired=true` and reject in `handlePaymentSuccess` if `expired`.
- [✅] **BE-NIDLO-PAY-10** — `generateReference()` collision-resistant + pinned with tests (closed B109). [PaymentService::generateReference](app/Services/Payment/PaymentService.php) uses `microtime(true)` (microsecond resolution, not seconds) plus a 4-hex-char `mt_rand` suffix — the audit's `time()` concern was already addressed. New [PaymentReferenceCollisionTest](tests/Feature/Payments/PaymentReferenceCollisionTest.php) (3 tests) pins the format `NIDLO-<8 hex>-<microtime><4 hex>` and asserts 200 rapid sequential calls on the same order produce 200 distinct refs.
- [✅] **BE-NIDLO-PAY-11** — `payments` composite indexes `(order_id, type, status)` + `(payer_id, status)` added via migration. (closed B6, BE-H5)
- [✅] **BE-NIDLO-PAY-12** — Fallback customer email now config-driven (closed B91). New `app.fallback_customer_email_domain` config key (env `FALLBACK_CUSTOMER_EMAIL_DOMAIN`, default `customers.invalid` per RFC 6761) — both [PaymentService](app/Services/Payment/PaymentService.php) call sites and [PaystackService::initialize](app/Services/Payment/PaystackService.php) read from it. Drops the inconsistent `stitchhub.com` / `nidlo.com` / `stitchhub.placeholder` mix. The `.invalid` TLD guarantees the synthesized address never resolves to a mailbox even if it leaks. 68 payments tests pass. (closed BE-M8)
- [✅] **BE-NIDLO-PAY-14** — `refunded_at` + `refund_reason` columns on `payments`; both `PaymentService::initiateRefund` (admin path) and `handleRefundProcessed` (webhook path) stamp the timestamp; webhook preserves an existing `refunded_at` instead of overwriting. Exposed on `PaymentType` GraphQL as `refundedAt: DateTime` and `refundReason: String`. 3 new Pest tests. Unblocks FE-NIDLO-PAY-15. (closed B62)

### 5.2 — Webhooks (closed audit work)

- [✅] **BE-NIDLO-PAY-13** — `MoolreWebhookController` — secret-field comparison (intentional per Moolre contract). [MoolreWebhookController.php](app/Http/Controllers/MoolreWebhookController.php).
- [✅] **BE-NIDLO-PAY-14** — `PaystackWebhookController` — HMAC-SHA512 over raw body.
- [✅] **BE-NIDLO-PAY-15** — Throttled `60/min` (closed A6, BE-H2).
- [✅] **BE-NIDLO-PAY-16** — Status-machine + event-id idempotency (closed A3+A7, BE-H1).
- [✅] **BE-NIDLO-PAY-17** — Moolre webhook txstatus coverage filled (closed B110). `txstatus=2` (failed) was already covered. New tests: `txstatus=0` (pending) is a no-op — payment stays `pending`, no `success`/`failed` transition. `txstatus=99` (unknown / future-status stand-in) hits the default match arm — webhook acks 200 with `{status: ok}`, no DB change. Pinned so a future status-handling refactor doesn't accidentally start writing on unknown codes.

### 5.3 — External / offline payments

- [✅] **BE-NIDLO-PAY-18** — `recordExternalPayment(input)` (client) — cash/direct_momo/bank_transfer/other + proof images JSONB. [RecordExternalPayment.php](app/GraphQL/Mutations/RecordExternalPayment.php).
- [✅] **BE-NIDLO-PAY-19** — `confirmExternalPayment` / `rejectExternalPayment` (designer). [ConfirmExternalPayment.php](app/GraphQL/Mutations/ConfirmExternalPayment.php).
- [⬜] **BE-NIDLO-PAY-20** — Admin override on disputed external payment (designer rejected → client appeals). → AD-NIDLO-DISPUTE-02

### 5.4 — Refunds

- [✅] **BE-NIDLO-PAY-21** — `PaymentService::initiateRefund` — calls Paystack refund API. [PaymentService.php#L291](app/Services/Payment/PaymentService.php).
- [⬜] **BE-NIDLO-PAY-22** — Moolre refund path. Currently only Paystack-initiated payments can refund through API; Moolre refunds are manual. Document the manual flow in admin runbook + add gateway-aware refund routing. → AD-NIDLO-REFUND-01
- [⬜] **BE-NIDLO-REFUND-01** — `refundOrder(orderId, reason)` admin mutation (super-admin / finance only). Triggers gateway refund + payout clawback (BE-H3). → AD-NIDLO-REFUND-02

---

## Phase 6 — Wallet & payouts

### 6.1 — Wallet accounts

- [✅] **BE-NIDLO-WALLET-01** — `addWalletAccount(input)` mutation — re-resolves account name via Paystack (closed A3, BE-C3). [AddWalletAccount.php#L27](app/GraphQL/Mutations/AddWalletAccount.php). Client-supplied `accountName` is ignored.
- [✅] **BE-NIDLO-WALLET-02** — `resolveMomoAccount(input)` advisory mutation (Paystack Bank Resolve).
- [✅] **BE-NIDLO-WALLET-03** — `setWalletPrimary(walletAccountId)` + `removeWalletAccount(walletAccountId)`.
- [✅] **BE-NIDLO-WALLET-04** — `myWalletAccounts` / `myWalletBalance` / `myWalletTransactions(first, page)`.
- [✅] **BE-NIDLO-WALLET-05** — `removeWallet` pending-payout block coverage shipped (closed B111). 5 new Pest tests in [WalletServiceTest](tests/Feature/Wallet/WalletServiceTest.php): refuses removal of the only verified wallet when a pending payout exists; same block for `processing` + `wallet_pending` statuses (Pest dataset); allows removal once payouts are all settled (`success` / `failed`); allows removal of a non-only wallet even with pending payouts (other verified wallet remains). Pins the contract in [WalletService::removeWallet](app/Services/Wallet/WalletService.php) so a future refactor can't silently relax the guard and let designers yank the only wallet while money is in flight.
- [⬜] **BE-NIDLO-WALLET-06** — `WalletAccount` audit log — every add/remove/set-primary logs to `admin_actions` clone for designer self-actions (helpful for fraud forensics).

### 6.2 — Payouts (instant)

- [✅] **BE-NIDLO-PAYOUT-01** — `PayoutService::processInstantPayout` triggered by `PaymentStatusChanged` event via `ProcessInstantPayout` listener. [ProcessInstantPayout.php](app/Listeners/ProcessInstantPayout.php).
- [✅] **BE-NIDLO-PAYOUT-02** — `PayoutStatus` enum (pending, processing, success, failed). [PayoutStatus.php](app/Enums/PayoutStatus.php).
- [✅] **BE-NIDLO-PAYOUT-03** — `payouts` table — gross_amount, platform_fee, fee_rate, net_amount, recipient details, transfer status, `payment_id` FK.
- [✅] **BE-NIDLO-PAYOUT-04** — Moolre transfer (`POST /open/transact/transfer`) + Paystack transfer (two-step recipient + transfer). [PayoutService.php#L30](app/Services/Payment/PayoutService.php).
- [✅] **BE-NIDLO-PAYOUT-05** — `PaymentGatewayManager::initiateTransfer` primary/fallback (mirrors payment manager).
- [✅] **BE-NIDLO-PAYOUT-06** — `requestPayout(payoutId)` — designer manually retries failed payout. [RequestPayout.php](app/GraphQL/Mutations/RequestPayout.php).
- [✅] **BE-NIDLO-PAYOUT-07** — `orderPayouts(orderId)` + `myPayouts(status?, first, page)` queries.
- [✅] **BE-NIDLO-PAYOUT-08** — `RefundUnclaimedPayments` console command — every 4h, refund payouts where designer never added wallet account within 24h. [RefundUnclaimedPayments.php](app/Console/Commands/RefundUnclaimedPayments.php).
- [✅] **BE-NIDLO-PAYOUT-09** — `withoutOverlapping()` already in place (verified B90). [routes/console.php#L14](routes/console.php) — the `payouts:refund-unclaimed --hours=24` schedule (every 4h) is gated by `->withoutOverlapping()`. Audit was stale; protection is live. The same guard sits on the daily `sanctum:prune-expired` schedule. (closed BE-M5)
- [✅] **BE-NIDLO-PAYOUT-10** — `markPayoutFailed` edge-case coverage + `forceWithdraw` Sentry alert shipped (closed B112). [RefundUnclaimedPayments](app/Console/Commands/RefundUnclaimedPayments.php) now emits `Log::warning('Platform-absorbed loss on forceWithdraw', {...})` with designer id + payout id + reference + net_amount + designer_balance + computed `platform_loss` so finance can reconcile from the Sentry alert. 3 new Pest tests in [PayoutServiceTest](tests/Feature/Payments/PayoutServiceTest.php): markPayoutFailed is idempotent on already-failed (no double-credit reversal); markPayoutFailed returns null + logs when reference is unknown; forceWithdraw branch logs the warning with the correct loss amount.
- [✅] **BE-NIDLO-PAYOUT-11** — `retryPayout` branch coverage shipped (closed B113). 3 new tests in [PayoutServiceTest](tests/Feature/Payments/PayoutServiceTest.php): no-op when status is not `Failed`; insufficient-balance branch records `metadata.retry_error` and keeps status `Failed`; missing-recipient-phone branch returns the payout unchanged with no state mutation.
- [✅] **BE-NIDLO-PAYOUT-12** — `ProcessInstantPayout` branch coverage now complete (closed B113). The `auto_payout=false` branch was already covered ("skips payout when auto_payout is disabled"); the existing-payout branch was already covered ("prevents duplicate payout for same payment"); new test pins the `feeData['net'] <= 0` branch — a `100`-pesewa payment (= minimum_fee) gets fee capped to gross, net = 0 → service returns null without writing a Payout row.

### 6.3 — Fees

- [✅] **BE-NIDLO-FEE-01** — `FeeService::calculateFee` returns `{fee, rate, net}`. Default 10% / min 1 GHS via `config/fees.php`. Per-designer overrides via `platform_fee_overrides` table.
- [✅] **BE-NIDLO-FEE-02** — `AUTO_PAYOUT_ENABLED` env toggle (disabled in testing).
- [⬜] **BE-NIDLO-FEE-03** — Per-order fee override (high-value bespoke = different rate). Schema extension on `platform_fee_overrides`. → AD-NIDLO-FEE-01

### 6.4 — Clawback (BE-H3 open)

- [⬜] **BE-NIDLO-PAYOUT-13** — Refund-on-cancel does NOT reverse already-paid-out money. When refunding a payment whose payout is `Success`/`Processing`, decrement designer's wallet (`forceWithdraw` if needed) + create `Payout` reversal record. End deposit-refund window at `Confirmed` (the moment instant payout fired), not `FabricReady`. (open BE-H3)
- [⬜] **BE-NIDLO-PAYOUT-14** — Hold-on-cancellation flow option for high-value orders (admin policy). → AD-NIDLO-DISPUTE-03

---

## Phase 7 — Messaging

- [✅] **BE-NIDLO-MSG-01** — `Conversation` + `Message` models — order-scoped conversations.
- [✅] **BE-NIDLO-MSG-02** — `sendMessage(input)` mutation — auto-creates conversation if `orderId` given. [SendMessage.php](app/GraphQL/Mutations/SendMessage.php) + [MessageService.php](app/Services/Messaging/MessageService.php).
- [✅] **BE-NIDLO-MSG-03** — `markMessagesRead(conversationId)` + `startConversation(orderId)`.
- [✅] **BE-NIDLO-MSG-04** — `myConversations` / `conversationMessages(conversationId, first, page)` / `unreadMessagesCount` queries.
- [✅] **BE-NIDLO-MSG-05** — `MessageSent` + `MessagesRead` broadcast on `conversation.{id}` channel.
- [✅] **BE-NIDLO-MSG-06** — `Conversation::messages()` is now a plain `hasMany` (closed B87). Resolvers / services apply their own ordering — no surprise DESC default for callers wanting chronological iteration. The dedicated `latestMessage()` HasOne already covered the "most recent" case. ConversationMessages resolver, MarkMessagesRead, and the unread-count code paths all explicitly opt into their ordering or use `count()`/`update()` where ordering is irrelevant. New Pest test verifies the ASC ordering matches `array_reverse(DESC)` — proves no DESC is baked in. 23 existing messaging tests still pass. (closed BE-M20)
- [⬜] **BE-NIDLO-MSG-07** — Message moderation: `reportMessage(messageId, reason)` mutation + `messages.is_reported`/`reported_by` columns. → AD-NIDLO-MOD-01 → FE-NIDLO-MSG-04
- [⬜] **BE-NIDLO-MSG-08** — Block-user mutation: `blockUser(userId, reason)` + `blocked_users` table. Auto-rejects new conversation creation. → FE-NIDLO-MSG-05
- [⬜] **BE-NIDLO-MSG-09** — Image / attachment support in messages. Schema currently text-only. Pair with ImageKit upload. → FE-NIDLO-MSG-06
- 🔒 **Designer-to-designer messaging** — Phase 2 deferred. Do NOT flag as missing.

---

## Phase 8 — Notifications

### 8.1 — Notification model

- [✅] **BE-NIDLO-NOTIF-01** — `Notification` model + `notifications` table. `NotificationType` enum (order events, payment events, message, review, payout, verification).
- [✅] **BE-NIDLO-NOTIF-02** — `NotificationService::create` + `NotificationCreated` broadcast event.
- [✅] **BE-NIDLO-NOTIF-03** — `myNotifications(first, page)` / `unreadNotificationsCount` queries.
- [✅] **BE-NIDLO-NOTIF-04** — `markNotificationRead(id)` + `markAllNotificationsRead` mutations.
- [✅] **BE-NIDLO-NOTIF-05** — `myNotificationPreferences` + `updateNotificationPreferences(input)` + `updateQuietHours(start?, end?)`.
- [🟡] **BE-NIDLO-NOTIF-06** — Quiet-hours fields (`quietHoursStart` / `quietHoursEnd`) now exposed on `myNotificationPreferences` query so the FE can suppress in-app toasts during the window (closed B60, FE-NIDLO-NOTIF-09 unblocked). Per-category channel **enforcement** in `NotificationService` (skip dispatch when channel toggle is false) is the remaining piece — server still sends regardless of toggle, FE-side respect is honest until then.

### 8.2 — Email (Resend primary, Maileroo fallback)

- [⬜] **BE-NIDLO-NOTIF-07** — Resend driver wired as primary email channel. Currently SMTP; verify `MAIL_MAILER=resend` in production env.
- [⬜] **BE-NIDLO-NOTIF-08** — Maileroo failover driver — wrap mail send in try/catch + retry to fallback.
- [⬜] **BE-NIDLO-NOTIF-09** — Email templates (Blade): order-status-change, payment-success, payout-success, message-received, review-received, account-recovery. Branded "Nidlo".

### 8.3 — SMS (Arkesel primary, Hubtel fallback)

- [✅] **BE-NIDLO-NOTIF-10** — `SmsService` with `ArkeselSmsGateway` primary + `HubtelSmsGateway` failover. [SmsService.php](app/Services/Sms/SmsService.php).
- [✅] **BE-NIDLO-NOTIF-11** — OTP delivery via `SmsService::send`.
- [✅] **BE-NIDLO-NOTIF-12** — Verified + pinned with tests (closed B105). [NotificationService::send](app/Services/Notification/NotificationService.php) line 60 already routes to SMS when `wantsChannel($type, 'sms')` AND the user is dormant (last_active_at > 30 min ago). [OrderNotificationService::notifyStatusUpdate](app/Services/Order/OrderNotificationService.php) flows through this path with `NotificationType::OrderStatusChanged`. New Pest test pins the integration: a dormant client with default prefs gets the SMS body `Nidlo: Order Sewing — ...` when status flips to sewing. Key Ghana use case (client without app open / installed) verified.

### 8.4 — Push (FCM)

- [✅] **BE-NIDLO-PUSH-01** — `registerFcmToken(token)` mutation. [RegisterFcmToken.php](app/GraphQL/Mutations/RegisterFcmToken.php). Schema-only — no actual sender wired.
- [✅] **BE-NIDLO-PUSH-02** — `FcmService` skeleton + `users.fcm_token` column.
- [⬜] **BE-NIDLO-PUSH-03** — Wire FCM end-to-end pre-beta. Send on key events (order status change, message received, payment success, payout success). Uses `kreait/firebase-php` (already installed). → FE-NIDLO-PUSH-01
- [✅] **BE-NIDLO-PUSH-04** — `users.fcm_token` indexed (closed B84). Migration `2026_05_03_160903_add_index_to_users_fcm_token` adds a btree index so [FcmService](app/Services/Notification/FcmService.php) (`User::where('fcm_token', $token)->update(['fcm_token' => null])`) on UNREGISTERED callbacks runs as an indexed lookup instead of a sequential scan. The future `device_tokens(user_id, token)` multi-device table is a separate concern; the immediate DoS / push-failure-storm risk is closed. (closed BE-M16)
- [⬜] **BE-NIDLO-PUSH-05** — Multiple-device support (one user, multiple FCM tokens). Current schema is one-token-per-user — re-installing wipes the previous device's token.
- [✅] **BE-NIDLO-PUSH-06** — Quiet-hours skip already wired (verified + pinned with tests, closed B100). [NotificationService::send](app/Services/Notification/NotificationService.php) line 45 checks `$user->isInQuietHours()` before push / SMS dispatch — DB record still lands. Existing `NotificationServiceTest` covers the integration path; new [QuietHoursWindowTest](tests/Feature/Notifications/QuietHoursWindowTest.php) adds 13 unit tests pinning the same-day + overnight + boundary semantics, mirroring the FE [quiet-hours.test.ts](../frontend/src/lib/utils/quiet-hours.test.ts) suite — backend + frontend now provably agree byte-for-byte on the window logic.
- [✅] **BE-NIDLO-PUSH-07** — FcmService coverage shipped + production bug fixed (closed B99). The test-gap close uncovered that [FcmService::send](app/Services/Notification/FcmService.php) was calling `CloudMessage::withTarget('token', $token)` — a method that doesn't exist in the installed `kreait/firebase-php` SDK; the call would silently 500 every push attempt. Replaced with the correct `CloudMessage::new()->toToken($fcmToken)` API. 7 new Pest tests cover: messaging-null short-circuit, happy path, `not-registered` clear, `invalid-registration-token` variant clear, transient server-error preserves token, multi-user isolation (only the stale user's token is cleared), and the non-MessagingException catch-all. Existing tests previously mocked `FcmService` entirely so the broken API call slipped through.

---

## Phase 9 — Reviews

- [✅] **BE-NIDLO-REVIEW-01** — `submitReview(input)` mutation. [SubmitReview.php](app/GraphQL/Mutations/SubmitReview.php) + [ReviewService.php](app/Services/Review/ReviewService.php). 7-day window after `Delivered`. One review per order.
- [✅] **BE-NIDLO-REVIEW-02** — `respondToReview(reviewId, response)` (designer, immutable, one response).
- [✅] **BE-NIDLO-REVIEW-03** — `designerReviews(designerId, first, page)` / `ratingBreakdown(designerId)` queries.
- [✅] **BE-NIDLO-REVIEW-04** — Designer rating recalculation on `submitReview` (denorm to `designer_profiles.average_rating` / `review_count`).
- [✅] **BE-NIDLO-REVIEW-05** — `ReviewSubmitted` broadcast event + `CreateReviewNotification` listener.
- [✅] **BE-NIDLO-REVIEW-06** — `reportReview(reviewId, reason): Boolean!` mutation shipped (closed B108). [ReportReview](app/GraphQL/Mutations/ReportReview.php) records a row in new `review_reports` table (unique on `(review_id, reporter_id)` — same user can't double-count) wrapped in a transaction. Refuses self-report (reviewer === reporter), validates reason length 1–200. 6 new Pest tests cover happy path, idempotent double-report, self-report rejection, and reason validation. Admin moderation UI is its own ticket → AD-NIDLO-MOD-02.
- [✅] **BE-NIDLO-REVIEW-07** — Auto-hide threshold shipped (closed B108). When `report_count >= config('reviews.auto_hide_threshold')` (default 3, env `REVIEW_AUTO_HIDE_THRESHOLD`) the review is auto-hidden via `hidden_at = now()` + `hide_reason = 'auto_threshold'`. New `Review::scopeVisible()` filters `whereNull('hidden_at')`; [DesignerReviews](app/GraphQL/Queries/Designers.php) public query now calls it so hidden rows disappear from listings until admin restores. Migration `2026_05_03_214740_add_review_reporting` adds the columns + table.
- 🔒 **Public review reply UI / multi-thread reply** — Phase 2 deferred.

---

## Phase 10 — Profile & settings

### 10.1 — User profile

- [✅] **BE-NIDLO-PROFILE-01** — `me` query + `User` GraphQL type with `isDesigner` / `isOnboarded` computed.
- [✅] **BE-NIDLO-PROFILE-02** — `updateMyInfo(input)` (name, city, address fields) — works for any authenticated user.
- [✅] **BE-NIDLO-PROFILE-03** — `updateAvatar(file)` — ImageKit upload. [UpdateAvatar.php](app/GraphQL/Mutations/UpdateAvatar.php).
- [✅] **BE-NIDLO-PROFILE-04** — `UserPrivateField` resolver gates phone/email/locationLat/locationLng on public queries (closed A2, BE-C1).
- [✅] **BE-NIDLO-PROFILE-05** — Order-context PII isolation verified + pinned (closed B104). The audit's concern was that `OrderType.client.phone` / `OrderType.designer.email` could leak to the other party. [UserPrivateField](app/GraphQL/Types/UserPrivateField.php) already enforces `viewer === user.id` on every phone / email / location read — no carve-out exists for the order-side `client` / `designer` joins. 3 new Pest tests in [UserPrivateFieldTest](tests/Feature/Auth/UserPrivateFieldTest.php) pin the contract: designer fetching `order.client.phone` gets null, client fetching `order.designer.email` gets null, and a self-referencing `order.client { phone }` viewed by the client themselves still works. A future leaner `OrderParticipant` type could collapse this further; the privacy invariant is already correct.
- [✅] **BE-NIDLO-PROFILE-06** — `User->fullName` tightened (closed B92). [User.php#L92](app/Models/User.php) accessor now trims each part, drops whitespace-only entries, and only returns `null` when every part is empty after trimming — so stray padding from form input doesn't leak into greetings / receipts / push titles. Composition order (`first + other_names + last`) is unchanged and matches the Ghanaian convention. 6 new Pest tests pin the contract: basic join, other_names weave, null/empty handling, whitespace trim, and the all-empty → null path. (closed BE-M17)
- [⬜] **BE-NIDLO-PROFILE-07** — Change-phone flow: OTP-verify new phone → swap on user → invalidate sessions. → FE-NIDLO-SETTINGS-02
- [⬜] **BE-NIDLO-PROFILE-08** — Change-email flow: verify new email → swap. → FE-NIDLO-SETTINGS-03

### 10.2 — Designer profile

- [✅] **BE-NIDLO-DESIGNER-01** — `updateProfile(input)` — designer details (display_name, slug auto, bio, specializations[], location, pricing tier).
- [✅] **BE-NIDLO-DESIGNER-02** — `addPortfolioImage(file, caption?)` / `removePortfolioImage(index)` / `reorderPortfolioImages(order)`. [PortfolioService.php](app/Services/Profile/PortfolioService.php).
- [✅] **BE-NIDLO-DESIGNER-03** — `trackProfileView(slug)` (public, no auth) — increments `profile_views_count` on `designer_profiles`.
- [⬜] **BE-NIDLO-DESIGNER-04** — Anti-spam on `trackProfileView` (per-IP + per-slug throttle).
- [⬜] **BE-NIDLO-DESIGNER-05** — Designer pause / "not accepting orders" — `is_accepting_orders` boolean already exists on `designer_profiles`; ensure `UpdateProfile` exposes it + `CreateOrder` enforces (BE-NIDLO-ORDER-07).
- [⬜] **BE-NIDLO-DESIGNER-06** — Designer vacation mode — auto-decline + auto-respond messaging.

### 10.3 — Verification

- [✅] **BE-NIDLO-KYC-01** — `uploadVerificationDocument(file, type)` mutation. [UploadVerificationDocument.php](app/GraphQL/Mutations/UploadVerificationDocument.php). `DocumentType` enum (id_front, id_back, selfie, business_doc), status workflow.
- [✅] **BE-NIDLO-KYC-02** — `deleteVerificationDocument(id)` (only `pending` documents).
- [✅] **BE-NIDLO-KYC-03** — `myVerificationDocuments` query.
- [⬜] **BE-NIDLO-KYC-04** — Admin verification workflow: approve / reject + reason. → AD-NIDLO-VERIFY-01
- [⬜] **BE-NIDLO-KYC-05** — Auto-issue `verified_at` on `designer_profiles` once required document set is approved.
- [⬜] **BE-NIDLO-KYC-06** — Re-verification trigger when designer changes phone / display_name / national-id-number.

### 10.4 — Privacy + GDPR

- [⬜] **BE-NIDLO-SETTINGS-01** — Account deletion mutation (right-to-be-forgotten). Soft-delete user, anonymize messages/reviews, retain financial records (regulatory). 30-day grace period before hard delete. → FE-NIDLO-SETTINGS-05
- [⬜] **BE-NIDLO-SETTINGS-02** — Data export — JSON dump of all user-owned data emailed via Resend. Async via queue job. → FE-NIDLO-SETTINGS-06
- [⬜] **BE-NIDLO-SETTINGS-03** — Privacy preferences (visibility of profile in search, hide-from-recommendations).

---

## Phase 11 — Real-time / Reverb

(Most items already covered in Phase 4 — Production. Cross-references here only for non-order channels.)

- [✅] **BE-NIDLO-RT-11** — `user.{userId}` channel — per-user broadcast for notifications fan-out.
- [⬜] **BE-NIDLO-RT-12** — WebSocket reconnect / resume — verify Reverb's `presence` channel state survives client reconnect. → FE-NIDLO-RT-01
- [⬜] **BE-NIDLO-RT-13** — Reverb metrics endpoint — connections / msg-rate / lag for monitoring. Pre-beta blocker.
- [⬜] **BE-NIDLO-RT-14** — Drop `App.Models.User.{id}` channel entirely if no code uses it (current finding said the codebase doesn't actually use it; validate + remove to reduce surface).

---

## Phase 12 — Admin (Filament) — shared infra

The full admin task catalog lives in [ROADMAP_ADMIN.md](ROADMAP_ADMIN.md). Tasks below are backend-side dependencies that admin needs.

- [⬜] **BE-NIDLO-ADMIN-06** — Filament resource policies wired to Spatie permissions (depends on BE-NIDLO-AUTH-06 + BE-NIDLO-ADMIN-02).
- [⬜] **BE-NIDLO-ADMIN-07** — Admin-issued refund mutation (super-admin / finance only). Calls `PaymentService::initiateRefund` + clawback (BE-NIDLO-PAYOUT-13). → AD-NIDLO-REFUND-02
- [⬜] **BE-NIDLO-ADMIN-08** — Admin-suspend-user mutation. Soft-flags user as `suspended_at` + reason; blocks login. → AD-NIDLO-USER-01
- [⬜] **BE-NIDLO-ADMIN-09** — Admin verification approve/reject (BE-NIDLO-KYC-04).
- [⬜] **BE-NIDLO-ADMIN-10** — Admin lookup-table approval (BE-NIDLO-LOOKUP-08).
- [⬜] **BE-NIDLO-ADMIN-11** — Admin dispute creation flow (placeholder model + mutations) — disputes Phase 2 in product but Phase 1 in admin tooling. Schema: `disputes(order_id, opened_by, reason, status, resolution, resolved_at)`.
- [⬜] **BE-NIDLO-ADMIN-12** — Admin platform-fee override CRUD via Filament. → AD-NIDLO-FEE-01
- [⬜] **BE-NIDLO-ADMIN-13** — Admin webhook replay tool — find a `payment` by reference, manually re-fire `handlePaymentSuccess`/`handlePaymentFailed`. Debugging affordance for support.
- [⬜] **BE-NIDLO-ADMIN-14** — Admin metrics dashboard backend: `metricsDashboard` resolver — counts by status, GMV, fee revenue, payout volume, top designers. → AD-NIDLO-DASH-01
- [⬜] **BE-NIDLO-ADMIN-15** — Admin user-merge tool (BE-NIDLO-AUTH-05).
- [⬜] **BE-NIDLO-ADMIN-16** — Admin country toggle (`is_active` on `countries` table) — single-click activation.

---

## Phase 13 — Reporting

- [⬜] **BE-NIDLO-RPT-01** — `Order` GMV / fee-revenue daily aggregates table. Materialized via `php artisan reports:rebuild-daily` console.
- [⬜] **BE-NIDLO-RPT-02** — Designer leaderboard (top by orders / revenue / rating).
- [⬜] **BE-NIDLO-RPT-03** — Designer scorecard PDF export (downloadable from designer profile, pre-formatted for KPI / tax purposes).
- [⬜] **BE-NIDLO-RPT-04** — Mixpanel + GA4 event mirroring server-side (key conversions: order-created, payment-success, designer-signup, review-submitted).

---

## Phase 14 — Production launch

- [⬜] **BE-NIDLO-LAUNCH-01** — Sentry verified end-to-end with release tracking + source-maps for stack-trace symbolication. PII scrubbed. Verification one-liner: `php artisan sentry:smoke-test` (exits 0 with friendly skip when DSN unset; fires a tagged event when DSN set so the operator can confirm it lands in the dashboard within ~30s). Mirror exists on fitscan (`make sentry-smoke`).
- [⬜] **BE-NIDLO-LAUNCH-02** — Backblaze B2 buckets created + retention policies (7y for receipts, 90d for raw uploads). Disk config + tests.
- [⬜] **BE-NIDLO-LAUNCH-03** — Deploy pipeline auto-runs `php artisan migrate --force` + `lighthouse:clear-cache` + `optimize` + `queue:restart` + `reverb:restart`. Currently scripts in `deploy/` are manual.
- [⬜] **BE-NIDLO-LAUNCH-04** — Postgres backups: daily `pg_dump` + offsite copy + monthly restore drill. Currently no formal strategy.
- [⬜] **BE-NIDLO-LAUNCH-05** — Postgres MFA + connection over TLS. Verify `pg_hba.conf` doesn't allow plaintext from app server.
- [⬜] **BE-NIDLO-LAUNCH-06** — Production env var audit: confirm `APP_DEBUG=false`, `APP_ENV=production`, `LIGHTHOUSE_DEBUG=NONE`, `LIGHTHOUSE_SECURITY_DISABLE_INTROSPECTION=true`, all gateway secrets rotated to live keys.
- [✅] **BE-NIDLO-LAUNCH-07** — Legal version query + re-accept mutation shipped (closed B72). [legalVersions](app/GraphQL/Queries/LegalVersions.php) GraphQL query exposes `{termsVersion, privacyVersion}` from `config('legal.*')` — no auth required, so the re-accept prompt can fire before login state is established. [acceptUpdatedTerms](app/GraphQL/Mutations/AcceptUpdatedTerms.php) mutation lets an authed user re-accept the current terms without bouncing through onboarding. Pairs with `me.termsAcceptedVersion` (already on User type) so FE can compare and prompt on mismatch. 5 Pest tests cover query happy path / guest access / stale-version compare / mutation success / unauthed rejection. Frontend [TermsReacceptDialog](../frontend/src/components/legal/terms-reaccept-dialog.tsx) is wired into [AppShell](../frontend/src/components/layout/app-shell.tsx) and fires non-dismissibly when `me.termsAcceptedVersion !== legalVersions.termsVersion` — closes FE-NIDLO-SETTINGS-05.
- [⬜] **BE-NIDLO-LAUNCH-08** — Rate-limit audit: confirm production limits on auth (5 OTP/phone/hr) + GraphQL (120 req/min) + webhooks (60/min) — all wired via Laravel rate limiters.
- [⬜] **BE-NIDLO-LAUNCH-09** — Logging / observability: structured JSON logs, log shipping to Contabo log-collector, retention 30d hot + 90d cold.

---

## Cross-cutting open backlog (audit-driven, not phased)

These are open items from `audits/backend/99_FINDINGS.md` that don't slot cleanly into a phase but must be tracked.

### High

- **BE-H3** (open) — Refund-on-cancel does not reverse already-paid-out money. See BE-NIDLO-PAYOUT-13.
- **BE-H10** (open) — Cancel-flow status-matrix quirk. See BE-NIDLO-ORDER-13.
- **BE-H4** (open) — `expireStalePendingPayments` race window. See BE-NIDLO-PAY-08.
- **BE-H5** ~~(open)~~ ✅ — `payments` composite indexes added (B6). See BE-NIDLO-PAY-11.
- **BE-H6** ~~(open)~~ ✅ — OTP hashed in Redis + atomic Lua incr (B6). See BE-NIDLO-AUTH-13/14.
- **BE-H7** ~~(open)~~ ✅ — Per-phone throttle in `OtpService` (B6). See BE-NIDLO-AUTH-12.
- **BE-H8** ~~(open)~~ ✅ — `createSpecialization`/`createCity` designer-only + rate-limited (B6). See BE-NIDLO-LOOKUP-06.
- **BE-H9** (closed B75) — `UpdateMeasurement` now uses `array_intersect_key` + `array_key_exists` and rejects explicit-null patches on NOT-NULL columns. See BE-NIDLO-MEAS-04.
- **BE-H11** ~~(open)~~ ✅ — Switched to `ShouldBroadcast` (queueable) (B6). See BE-NIDLO-RT-05.
- **BE-H12** (closed B115) — Channel-auth now caches participant tuples 60s under `conv-auth:{id}` / `order-auth:{id}`. See BE-NIDLO-RT-04.
- **BE-H13** (closed B109) — `generateReference()` uses microtime + 4-char random; verified collision-free across 200 rapid calls. See BE-NIDLO-PAY-10.
- **BE-H14** (closed B65) — Webhooks now reject non-JSON content-type with `400`. See BE-NIDLO-PAY-WH-04.
- **BE-H15** (closed B106) — Application-layer normalize-on-write covers all phone write paths; backfill migration handles pre-normalize rows. See BE-NIDLO-COUNTRY-03.

### Medium (15+, see audits/backend/99_FINDINGS.md)

- **BE-M1** (closed B104) — Order-context PII isolation already enforced by `UserPrivateField`'s viewer-id check; new tests pin the invariant. See BE-NIDLO-PROFILE-05.
- **BE-M2** — `expireStalePendingPayments` doesn't cancel upstream gateway txn. See BE-NIDLO-PAY-09.
- **BE-M3** (closed B88) — Doc now matches reality. `Observers/` is populated (CountryObserver lives there since B78). Empty `Repositories/` directory deleted and the misleading "Service / Repository pattern" line in [CLAUDE.md](../CLAUDE.md) updated to call out the actual pattern: Eloquent Active Record as data layer, Services for orchestration. No separate Repository abstraction would be over-engineering on top of Eloquent.
- **BE-M4** (closed B70) — Streaming upload to Fitscan via `fopen() + 'rb'`. See BE-NIDLO-MEAS-03.
- **BE-M5** (closed B90) — `withoutOverlapping()` verified live on the schedule entry. See BE-NIDLO-PAYOUT-09.
- **BE-M6** (closed B85) — [`MoolreService::pesewasToGhs`](app/Services/Payment/MoolreService.php) now returns a byte-stable string (`"150.99"` format) via `intdiv` + modulo + `str_pad` — no float arithmetic in the wire payload, so `15099` always serialises as `"150.99"` and `15000` as `"150.00"` (vs the old float-cast `150` losing trailing zeros). The redundant `(string)` cast on the embed/payment-link endpoint is dropped. 5 new Pest unit tests pin the conversion contract.
- **BE-M7** (closed B86) — Server-side EXIF strip shipped. [ImageKitService::stripExif](app/Services/Media/ImageKitService.php) re-encodes JPEGs via GD (`imagecreatefromstring` + `imagejpeg(null, 90)`) before the ImageKit upload, so GPS / timestamp / camera-serial metadata never lands in their bucket — defense-in-depth even though their delivery transformations also strip on the wire. PNG / WebP pass through unchanged (no EXIF in our pipeline; PHP GD WebP encoder doesn't preserve EXIF either). 2 new Pest tests verify the JPEG strip path with a synthetic APP1 marker and the no-op passthrough for PNG. Pre-launch privacy gate closed.
- **BE-M8** (closed B91) — Fallback customer email now driven by `app.fallback_customer_email_domain` config (default `customers.invalid`). See BE-NIDLO-PAY-12.
- **BE-M9** — `permissions` / `roles` tables unused. Either remove package or wire admin (BE-NIDLO-AUTH-06).
- **BE-M10** (verified, awaiting decision) — Confirmed `spatie/laravel-medialibrary ^11.20` is installed but has zero usage in the codebase: no `HasMedia` interface, no `InteractsWithMedia` trait, no medialibrary migration tables. The project uses [ImageKitService](app/Services/Media/ImageKitService.php) directly. Action requires Snad approval (per project rule "Do not change the application's dependencies without approval"): either run `composer remove spatie/laravel-medialibrary` (saves ~30 transitive deps in the autoload path) OR refactor uploads through the package. Recommend remove.
- **BE-M11** — MCP tools = RCE if `routes/ai.php` exposed. See BE-NIDLO-OPS-09.
- **BE-M12** (closed B77) — `orders.status` now CHECK-constrained against `OrderStatus::cases()` at DB level. See BE-NIDLO-ORDER-14.
- **BE-M13** (closed B74) — `client_phone` now normalized on `UpdateOrder` write + auto-link. See BE-NIDLO-ORDER-08.
- **BE-M14** (closed B89) — Auto-discovery convention now documented in [CLAUDE.md](../CLAUDE.md). All four listeners (`CreateMessageNotification`, `CreatePaymentNotification`, `CreateReviewNotification`, `ProcessInstantPayout`) wire to their event via the type-hinted `handle(EventClass $event)` signature — Laravel 11+ reflects on this at boot. No manual `EventServiceProvider::$listen` registration is needed and adding one would duplicate intent. The directory comment in CLAUDE.md now spells this out so contributors don't go looking for missing wiring.
- **BE-M15** (closed B112) — `forceWithdraw` now emits `Log::warning('Platform-absorbed loss on forceWithdraw', {...})` with full reconciliation context. See BE-NIDLO-PAYOUT-10.
- **BE-M16** (closed B84) — `users.fcm_token` btree-indexed for FCM unregister lookups. See BE-NIDLO-PUSH-04.
- **BE-M17** (closed B92) — `User->fullName` now trims and drops whitespace-only parts. See BE-NIDLO-PROFILE-06.
- **BE-M18** (closed B67) — `/up` rewritten as lean JSON via HealthController. See BE-NIDLO-OPS-11.
- **BE-M19** (closed B68) — CORS now multi-origin via `CORS_ALLOWED_ORIGINS` + `CORS_ALLOWED_ORIGINS_PATTERNS`. See BE-NIDLO-OPS-10.
- **BE-M20** (closed B87) — `Conversation::messages()` is now a plain `hasMany`; resolvers / services apply their own ordering. See BE-NIDLO-MSG-06.

### Test coverage gaps (17+, see 99_FINDINGS.md)

- **BE-T-01** — `MoolreWebhookController` `txstatus=2` failed + unhandled statuses
- **BE-T-02** — `expireStalePendingPayments` race conditions (BE-H4)
- **BE-T-03** — `RefundUnclaimedPayments` console command (no console-test directory exists)
- **BE-T-04** — `ProcessInstantPayout` listener: `auto_payout=false`, existing-payout, `feeData['net'] <= 0`
- **BE-T-05** — `PayoutService::markPayoutFailed` reversal with `forceWithdraw`
- **BE-T-06** — `PayoutService::retryPayout` insufficient-balance branch
- **BE-T-07** — `WalletService::removeWallet` pending-payout block
- **BE-T-08** — `SocialAuthService` invalid-aud / Apple-JWKS / missing-sub
- **BE-T-09** — `OtpService` lockout reset after success
- **BE-T-10** — `UpdateOrder` authorization (client editing budget)
- **BE-T-11** — Cancel-flow clawback gap (BE-H3 / BE-H10)
- **BE-T-12** — `searchClients` PII boundary (BE-C9)
- **BE-T-13** — `designer(slug)` PII leak guard (BE-C1)
- **BE-T-14** — `App.Models.User.{id}` channel auth (BE-C2)
- **BE-T-15** — `addWalletAccount` mismatched accountName (BE-C3)
- **BE-T-16** — `MyOrders` N+1 assertion via `DB::listen` (BE-C8)
- **BE-T-17** — `FcmService` invalid-token clearing path (BE-M16)
- **BE-T-18** — `PaymentLifecycleTest` 4 pre-existing Moolre-mock failures — un-skipped, masking regressions
- **BE-T-19** — Pest 3 architecture invariants (`arch()->test('controllers')->extends('Controller')`)
- **BE-T-20** — Reverb channel-auth tests (none exist)
- **BE-T-21** — Seeder smoke tests (assert default specialization / city / country counts)

---

## QA roadmap-gap addendum (audit gap, 2026-05-04)

Sourced from [audits/qa-roadmap-gaps-2026-05-04.md](audits/qa-roadmap-gaps-2026-05-04.md). New ⬜ entries identified during QA CSV generation that warrant roadmap tracking.

- [ ] **BE-NIDLO-PAY-15** — Idempotency-key validation on `initiatePayment` mutation. Reads `Idempotency-Key` header, returns existing payment row if seen within TTL. Closes BE-H4 race window from server side. Pairs with `FE-NIDLO-PAY-18`. _(audit gap, 2026-05-04 — QA-GAP-A-09)_
- [ ] **BE-NIDLO-AUTH-10** — User-initiated "logout all sessions" mutation. Admin can already do this via Filament (`AD-NIDLO-USER-04`); user-side equivalent missing. Cross-cutting §5 documents the gap. _(audit gap, 2026-05-04 — QA-GAP-A-10)_
- [ ] **BE-NIDLO-NOTIF-07** — End-to-end test surface for notification preference enforcement (`quietHoursStart/End` × push×SMS×email matrix). Today only the frontend `isInQuietHours()` is unit-tested. _(audit gap, 2026-05-04 — QA-GAP-A-11)_
- [ ] **BE-NIDLO-WALLET-04** — 24 h cooldown between primary-wallet changes (anti-fraud). Failure-modes §3.8 residual. _(audit gap, 2026-05-04 — QA-GAP-A-12)_
- [ ] **BE-NIDLO-ORDER-13** — Server-side order-deadline validation (deadline must be future). Frontend disables past dates; backend should be the second line. (Client-journey §5 edge case.) _(audit gap, 2026-05-04 — QA-GAP-A-13)_
- [ ] **BE-NIDLO-MEDIA-02** — HEIC → JPEG conversion path verification. iOS uploads HEIC by default; ImageKit handles client-side but no test confirms multipart-posted HEIC works end-to-end. _(audit gap, 2026-05-04 — QA-GAP-A-14)_
- [ ] **BE-NIDLO-AUTH-11** — Phone-account ↔ OAuth-account collision merge prompt. Today silent-merge logs into phone account when emails match (cross-cutting §1 + client-journey §2.6). Should expose "Link these accounts?" UX path. Pairs with `BE-NIDLO-AUTH-05` (admin merge tool). _(audit gap, 2026-05-04 — QA-GAP-A-15)_

---

## Phase 2 — explicitly deferred (do NOT flag in audits)

| Area | Status | Notes |
|------|--------|-------|
| Organizations / multi-member studios | 🔒 | Schema exists (`organizations`, `organization_members`), no UI, no membership invites, no org-scoped resources. |
| Escrow / hold-funds-until-completion | 🔒 | Current model is instant payout. Disputes handled out-of-band in beta. |
| In-app dispute resolution flow | 🔒 | Admin-only via Filament — covered in [ROADMAP_ADMIN.md](ROADMAP_ADMIN.md). |
| Multi-country activation beyond GH/NG/CI/TG/BF | 🔒 | 250 countries seeded, only 5 active. |
| French / Yoruba / Mooré localization | 🔒 | English-only until those countries flip active. |
| Designer-to-designer messaging | 🔒 | Out of scope for private beta. |
| Public review reply UI | 🔒 | Out of scope. |
| Full marketing/landing site backend | 🔒 | Out of scope. |

---

## Cross-references

- Frontend tasks: [frontend/ROADMAP.md](../frontend/ROADMAP.md)
- Admin tasks (Filament): [backend/ROADMAP_ADMIN.md](ROADMAP_ADMIN.md)
- Fitscan tasks: [fitscan/TASKS.md](../fitscan/TASKS.md)
- Audit findings: [audits/backend/99_FINDINGS.md](../audits/backend/99_FINDINGS.md)
- Architecture: project-root [CLAUDE.md](../CLAUDE.md)
- Slim exec roadmap: [backend/ROADMAP.md](ROADMAP.md)
- Memory: `~/.claude/projects/-Users-mac-Projects-mine-stitchub/memory/`
- Journey docs: [docs/journeys/00-cross-cutting.md](../docs/journeys/00-cross-cutting.md), [01-client.md](../docs/journeys/01-client.md), [02-designer.md](../docs/journeys/02-designer.md), [03-admin.md](../docs/journeys/03-admin.md), [05-failure-modes.md](../docs/journeys/05-failure-modes.md)
