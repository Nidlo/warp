# Nidlo Admin (Filament) — Completion Roadmap

**Owner:** Snad
**Started:** 2026-05-01
**Goal:** Ship a Filament-based super-admin panel mounted on the Nidlo Laravel backend at `/admin`. Replace today's "ops via SSH + tinker + raw SQL" runbook (see [docs/journeys/03-admin.md](../docs/journeys/03-admin.md)) with a discoverable, role-gated, audit-logged web UI. Different look from the client/designer PWA — it's a separate panel with Filament's own design system. Companion to [frontend/ROADMAP.md](../frontend/ROADMAP.md). Backend tasks tracked in [backend/TASKS.md](TASKS.md).

> **Rebrand note (2026-04-30):** product is **Nidlo**; the repo + code identifiers still say `stitchub`/`StitchHub`. Use **Nidlo** in admin UI copy + login screen + meta titles + emails sent from the panel.
>
> **Filament is NOT installed yet.** Phase 0 covers the install + panel skeleton + admin guard wiring. Until Phase 0 lands, no `/admin` route exists. Every checkbox below is `⬜` by default; flip as work lands.

---

## Principles

- **Filament Resources mirror Eloquent models 1:1** unless explicitly documented otherwise. No bespoke admin tables — every screen is a `Resource`, `RelationManager`, custom `Page`, or `Widget`.
- **Spatie Permission gates every action.** No `if ($user->isAdmin())` checks inside Resource methods — gate via Laravel `Policies` and Filament's `authorize()` callbacks. The role enum is **super-admin / finance / support / moderator**.
- **Reuse before create** — Filament ships extensive `Form`, `Table`, `Filter`, `Action`, and `Notification` builders. Do not hand-roll Blade for what `Forms\Components\TextInput::make()` already does (rule Q-11 from [.claude/rules.md](../.claude/rules.md)).
- **Every destructive action leaves an `audit_logs` row.** Suspend, force-refund, force-payout-retry, hard-delete, role-change, country-activate, fee-override — all writes via the `LogsAdminActions` trait. Super-admin alone can read the audit log.
- **Bulk actions OFF by default.** Each Resource opts in per-action after a pair-review. Mass refund / mass suspend are deliberately not exposed in v1.
- **PII export ≠ list view export.** List pages render summarized fields. Phone/email/location only render on detail screens, gated by `super-admin` or `support`. Bulk PII export is an explicit `Action` (`Export users CSV`) that creates an `audit_logs` row keyed on actor + filter + count.
- **Money in pesewas integers in DB; display as `GHS X.XX`** via Filament currency formatters / a shared `Forms\Components\TextInput::formatStateUsing()`. No floats in domain code (CLAUDE.md).
- **Filament Schedule Monitor surfaces every artisan schedule.** Already running today: `payouts:refund-unclaimed --hours=24` (every 4h) and `sanctum:prune-expired --hours=24` (daily). Fitscan Celery jobs (`cleanup_old_avatars`, `reset_api_key_quotas`) surface via the OPS resource.
- **Admin guard is SEPARATE from SPA cookie auth.** Admins sign in at `/admin/login` (Filament default Login page) with email + password + 2FA. They do NOT share `EnsureFrontendRequestsAreStateful` middleware with the GraphQL route. Sanctum SPA cookies stay scoped to the PWA.
- **Production hardening (Phase 12):** `admin.nidlo.com` subdomain (when domain bought) behind Cloudflare Access — IP allowlist + 2FA. Sentry breadcrumbs include actor id + action.
- **Phase 2 deferrals are NOT planned here:** designer-to-designer messaging admin UI, public review reply UI, French/Yoruba/Mooré localization, multi-country activation beyond GH/NG/CI/TG/BF as automated workflows. The country activation **toggle** itself IS a v1 admin feature — flipping `is_active` per row — even though we won't actually flip beyond the 5 in beta.
- **Admin queries Eloquent directly, not GraphQL.** The `UserPrivateField` resolver gating phone/email/location on the public `User` GraphQL type (BE-NIDLO-AUTH-12 / audit BE-C1, A2) does NOT apply in Filament. That's correct (admin needs to see PII to do support work) but every PII-render Resource page documents this in a Filament `Notification` ribbon ("PII visible — actions are audit-logged").

---

## Status legend

| Icon | Meaning |
|---|---|
| ✅ | Done and verified on `/admin` against a real prod-mirror snapshot |
| 🟡 | Partially done — Resource scaffolded, some Actions missing or untested |
| ⬜ | Not started |
| 📐 | Needs Snad's design / policy decision before implementation (e.g. retention windows, fee schedules) |
| 🔒 | Phase 2 — explicitly deferred |
| 🐛 | Broken / blocks dependent admin tasks |

---

## ID convention

`AD-NIDLO-<MODULE>-<NN>` for admin tasks. Modules:
`ADMIN`, `AUTH`, `DASHBOARD`, `USER`, `DESIGNER`, `CLIENT`, `VERIFY`, `ORDER`, `PAY`, `PAYOUT`, `REFUND`, `MSG`, `NOTIF`, `REVIEW`, `MOD`, `DISPUTE`, `COUNTRY`, `SPEC`, `CITY`, `INTEREST`, `FEE`, `RPT`, `AUDIT`, `OPS`.

Backend dependencies cross-reference as `→ BE-NIDLO-<MODULE>-NN` (precise numbers owned by [backend/TASKS.md](TASKS.md)). Fitscan dependencies as `→ FS-NIDLO-<MODULE>-NN`.

---

## Phase 0 — Filament install + admin foundation

**Status:** ⬜ · **Unlocks:** every other phase

### 0.1 Install + panel skeleton

- [⬜] **AD-NIDLO-ADMIN-00** · `composer require filament/filament:"^3.2"` (Spatie Permission already in [composer.json:27](composer.json) at `^7.2` — no install needed there).
- [⬜] **AD-NIDLO-ADMIN-01** · `php artisan filament:install --panels` — generates `app/Providers/Filament/AdminPanelProvider.php` and registers it via `bootstrap/providers.php` (Laravel 12 streamlined provider registration, not the old `app/Http/Kernel.php`).
- [⬜] **AD-NIDLO-ADMIN-02** · Configure `AdminPanelProvider`: panel id `admin`, path `/admin`, brand name "Nidlo Admin", default tenant null (Phase 2 organizations deferred).
- [⬜] **AD-NIDLO-ADMIN-03** · Brand colors via `Filament::registerTheme()` — Nidlo brand palette: primary, surface, danger (refund/suspend), success (verified/paid), warning (pending). Match brand wordmark accent. Wordmark per [project_rebrand_nidlo.md](../../../.claude/projects/-Users-mac-Projects-mine-stitchub/memory/project_rebrand_nidlo.md).
- [⬜] **AD-NIDLO-ADMIN-04** · Create initial super-admin via `php artisan make:filament-user --no-interaction --name=Snad --email=<snad-email>` then assign role manually (see 0.3).
- [⬜] **AD-NIDLO-ADMIN-05** · Custom favicon + login-screen logo (Nidlo wordmark; `tr:w-256` ImageKit transform).
- [⬜] **AD-NIDLO-ADMIN-06** · Wide-table mode (`->maxContentWidth('full')`) for list-heavy resources like `User`, `Order`, `Payment`.

### 0.2 Auth + admin guard

- [⬜] **AD-NIDLO-AUTH-01** · Verify `web` guard isolation: Filament uses Laravel's `web` session guard, GraphQL uses Sanctum cookie via `EnsureFrontendRequestsAreStateful`. They co-exist — but confirm the admin session cookie is namespaced (`SESSION_COOKIE` with admin-specific name optional via [bootstrap/app.php](bootstrap/app.php) middleware groups).
- [⬜] **AD-NIDLO-AUTH-02** · Implement `User::canAccessPanel(\Filament\Panel $panel): bool` returning `true` only when the user has at least one of: `super-admin`, `finance`, `support`, `moderator` role (Spatie). Returns `false` for everyone else. → BE-NIDLO-AUTH-06 (apply `HasRoles` trait — see 0.3.1).
- [⬜] **AD-NIDLO-AUTH-03** · 2FA enforcement. Filament v3.3 ships built-in 2FA via `MultiFactorAuthentication` profile feature; v3.2 uses Filament Breezy or [`stechstudio/filament-impersonate`](https://github.com/stechstudio/laravel-impersonate)-style plugin. Pick **`filament/filament` 2FA** if upgrading to v3.3, else `filament-breezy`. **Required for `super-admin` and `finance`**, recommended for `support` + `moderator`.
- [⬜] **AD-NIDLO-AUTH-04** · Login throttle (5/min/IP) — Filament respects `auth.password_throttle` / Laravel's `RateLimiter` config. Configure in `bootstrap/app.php`.
- [⬜] **AD-NIDLO-AUTH-05** · Magic-link login disabled. Phone-OTP login disabled. Admin only logs in with **email + password + 2FA**.
- [⬜] **AD-NIDLO-AUTH-06** · `LogoutOtherDevices` action on the admin profile dropdown (revokes all admin sessions except current).
- [⬜] **AD-NIDLO-AUTH-07** · Forgot-password flow with Filament's default `RequestPasswordReset` page; emails via Resend (existing transport).
- [⬜] **AD-NIDLO-AUTH-08** · Inactivity timeout: 30 minutes idle → forced re-login (configured in `config/session.php` for `admin` cookie name OR Filament middleware `ForceAdminReauth`). Different from PWA which is "session persists until logout".

### 0.3 Permissions (Spatie) — depends on `HasRoles` trait being applied to User

- [⬜] **AD-NIDLO-ADMIN-10** · Apply `HasRoles` trait to [app/Models/User.php](app/Models/User.php). Today the model uses `HasApiTokens, HasFactory, HasUuids, HasWallet, Notifiable, SoftDeletes` (verified in current source; CLAUDE.md confirms `HasRoles` not yet applied). → **BE-NIDLO-AUTH-06**.
- [⬜] **AD-NIDLO-ADMIN-11** · Confirm `2026_02_20_175010_create_permission_tables.php` is at `head` in prod (it's already migrated locally per audit memory). If not, `php artisan migrate --force`.
- [⬜] **AD-NIDLO-ADMIN-12** · Seeder [database/seeders/AdminRoleSeeder.php](database/seeders/AdminRoleSeeder.php) — inserts roles: `super-admin`, `finance`, `support`, `moderator`.
- [⬜] **AD-NIDLO-ADMIN-13** · Seeder [database/seeders/AdminPermissionSeeder.php](database/seeders/AdminPermissionSeeder.php) — inserts permissions per the matrix in §0.5 below.
- [⬜] **AD-NIDLO-ADMIN-14** · Filament Policies for every Resource that performs a write action: `UserPolicy`, `DesignerProfilePolicy`, `OrderPolicy`, `PaymentPolicy`, `PayoutPolicy`, `VerificationDocumentPolicy`, `CountryPolicy`, `FeeOverridePolicy`, `AuditLogPolicy`. Use `laravel-permission-development` skill conventions.
- [⬜] **AD-NIDLO-ADMIN-15** · `php artisan make:filament-user` extension: prompts for role at user-creation time (override the default to enforce role assignment).
- [⬜] **AD-NIDLO-ADMIN-16** · `Role` Resource (super-admin only) — list + edit roles, attach/detach permissions. Read-only for `support`/`finance`/`moderator`.

### 0.4 Audit log

- [⬜] **AD-NIDLO-AUDIT-01** · Migration `audit_logs` table — UUID PK, `actor_id` (FK `users.id`), `action` (string, e.g. `user.suspend`, `payment.force_refund`), `subject_type` (model class), `subject_id` (UUID), `metadata` (JSONB — old/new values, reason text, IP-resolved geo), `ip_address` (inet), `user_agent` (text), `created_at`. Append-only — no `updated_at`, no `deleted_at`.
- [⬜] **AD-NIDLO-AUDIT-02** · Trait `App\Filament\Concerns\LogsAdminActions` — provides `logAdminAction(string $action, ?Model $subject, array $metadata = [])`. Mounted on every Resource that performs writes via Filament's `Action::after(...)` callback.
- [⬜] **AD-NIDLO-AUDIT-03** · `AuditLog` Resource — read-only list (no edit, no delete). Filters: actor, action, subject_type, date range. Detail view renders metadata JSON pretty-printed. **Visible only to `super-admin`** via `AuditLogPolicy::viewAny()`.
- [⬜] **AD-NIDLO-AUDIT-04** · Daily backup of `audit_logs` to Backblaze B2 — depends on B2 wiring landing first (Phase 12 OPS-04). Until then, audit log relies on Postgres backup tape.
- [⬜] **AD-NIDLO-AUDIT-05** · Helper widget on Dashboard: "My recent admin actions" (last 10 by current actor) — gives every admin a quick "did I do this?" trail.
- [⬜] **AD-NIDLO-AUDIT-06** · Search action: "find all actions by actor X in date range Y" — super-admin-only investigation tool.

### 0.5 Permission matrix (canonical)

| Permission | super-admin | finance | support | moderator |
|---|---|---|---|---|
| View users | ✅ | ✅ | ✅ | ✅ (read-only) |
| Edit user fields (names, country) | ✅ | ⬜ | ✅ | ⬜ |
| Suspend / unsuspend user | ✅ | ⬜ | ✅ | ⬜ |
| Force-logout user (revoke sessions) | ✅ | ⬜ | ✅ | ⬜ |
| Hard-delete user (force-delete soft-deleted) | ✅ | ⬜ | ⬜ | ⬜ |
| GDPR export user data | ✅ | ⬜ | ✅ | ⬜ |
| Right-to-be-forgotten purge | ✅ | ⬜ | ⬜ | ⬜ |
| Approve / reject verification doc | ✅ | ⬜ | ✅ | ⬜ |
| View payments | ✅ | ✅ | ✅ (read-only) | ⬜ |
| Issue refund | ✅ | ✅ | ⬜ | ⬜ |
| View payouts | ✅ | ✅ | ✅ (read-only) | ⬜ |
| Force payout retry | ✅ | ✅ | ⬜ | ⬜ |
| Override platform fee per designer | ✅ | ✅ | ⬜ | ⬜ |
| Activate / deactivate country | ✅ | ⬜ | ⬜ | ⬜ |
| Manage specializations / cities / interests | ✅ | ⬜ | ✅ | ⬜ |
| Force-cancel order | ✅ | ⬜ | ✅ | ⬜ |
| Open / resolve dispute | ✅ | ✅ | ✅ | ⬜ |
| Hide message / portfolio item | ✅ | ⬜ | ✅ | ✅ |
| Warn / suspend user (moderation) | ✅ | ⬜ | ✅ | ✅ |
| View audit log | ✅ | ⬜ | ⬜ | ⬜ |
| Manage roles + permissions | ✅ | ⬜ | ⬜ | ⬜ |
| View Sentry / health widgets | ✅ | ✅ | ✅ | ✅ |

This matrix is the source of truth — `AdminPermissionSeeder` mirrors it row-for-row.

### 0.6 Smoke test
- [⬜] **AD-NIDLO-ADMIN-20** · `php artisan test --env=testing tests/Feature/Admin/PanelAccessTest.php` — green for: super-admin can access, regular user gets 403, suspended admin gets 403.
- [⬜] **AD-NIDLO-ADMIN-21** · CI workflow `.github/workflows/ci.yml` runs the admin Pest tests under `--env=testing`.

---

## Phase 1 — Dashboard + global widgets

**Status:** ⬜ · **Unlocks:** ergonomic ops day-1; replaces `psql` queries in [docs/journeys/03-admin.md](../docs/journeys/03-admin.md) §3, §12, §13.

- [⬜] **AD-NIDLO-DASHBOARD-01** · `ActiveUsersWidget` (`StatsOverviewWidget`) — DAU / WAU / MAU + total users. Caches 5 min via `getColumns()` callback.
- [⬜] **AD-NIDLO-DASHBOARD-02** · `OrdersByStatusWidget` (`ChartWidget`, donut) — `pending / accepted / in_production / fabric_ready / ready_for_delivery / delivered / cancelled / refunded`. Source: `App\Enums\OrderStatus`.
- [⬜] **AD-NIDLO-DASHBOARD-03** · `RevenueWidget` (today / 7d / 30d) — gross GHS, platform fees collected, payouts disbursed. Pesewas → GHS conversion at the boundary.
- [⬜] **AD-NIDLO-DASHBOARD-04** · `PayoutsHealthWidget` — count by status (`pending / processing / success / failed / wallet_pending`). Click-through to filtered Payout Resource.
- [⬜] **AD-NIDLO-DASHBOARD-05** · `VerificationQueueWidget` — count of `verification_documents` with `status='pending'`. Banner turns red if > 50 (per journey doc §2 alert threshold).
- [⬜] **AD-NIDLO-DASHBOARD-06** · `RecentFailedWebhooksWidget` — last 24h, top 10. Source: `webhook_events` table (or whichever table backs idempotent webhook handling — confirm name post-A3 fix).
- [⬜] **AD-NIDLO-DASHBOARD-07** · `SentryRecentIssuesWidget` — Sentry API issues with `level=error` last 24h, deduplicated. Pulls via `sentry/sentry-laravel` SDK keys (already in [composer.json:25](composer.json)). Cached 5 min.
- [⬜] **AD-NIDLO-DASHBOARD-08** · `ScheduleMonitorWidget` — surfaces `php artisan schedule:list` output: `payouts:refund-unclaimed --hours=24` (every 4h), `sanctum:prune-expired --hours=24` (daily), and pulls Fitscan Celery beat status from `OPS` resource (Phase 12). Red badge on any task that hasn't run in `interval × 2`.
- [⬜] **AD-NIDLO-DASHBOARD-09** · `SystemHealthWidget` — Reverb worker reachable (`/healthz` ping), Redis connection, DB connection, Fitscan reachable (`GET /api/v1/health`). 5-second timeout per check, cached 30 sec.
- [⬜] **AD-NIDLO-DASHBOARD-10** · `MyRecentActionsWidget` — last 10 admin actions by current actor (links to AD-NIDLO-AUDIT-05).
- [⬜] **AD-NIDLO-DASHBOARD-11** · `BetaCohortWidget` — total designers (verified vs pending), total clients, total orders this week, growth-vs-last-week deltas. Lightweight beta-progress KPI card.

---

## Phase 2 — Users

**Status:** ⬜ · **Unlocks:** support workflow ([journeys/03 §9](../docs/journeys/03-admin.md))

- [⬜] **AD-NIDLO-USER-01** · `UserResource` (list + view + edit) — columns: `phone` (read-only after creation), `email`, `first_name + last_name + other_names` → computed `fullName`, `country_code`, `roles` (Spatie pivot), `is_verified`, `trust_level`, `onboarded_at`, `last_active_at`, `created_at`. Default sort by `last_active_at desc`.
- [⬜] **AD-NIDLO-USER-02** · Suspend `Action` — sets `users.deactivated_at` (column exists per User fillable list), captures reason in `audit_logs.metadata.reason`, kicks active sessions (revoke all Sanctum tokens for this user via `tokens()->delete()` + invalidate web sessions). → `BE-NIDLO-USER-NN` for force-logout helper service.
- [⬜] **AD-NIDLO-USER-03** · Unsuspend `Action` — clears `deactivated_at`, audit-logged.
- [⬜] **AD-NIDLO-USER-04** · Force-logout-all-devices `Action` — calls `tokens()->delete()` + clears web session via `Auth::logoutOtherDevices()`-equivalent for arbitrary user. Different from Suspend (account stays active, just kicks sessions).
- [⬜] **AD-NIDLO-USER-05** · Merge accounts `Action` (super-admin only) — phone-account ↔ OAuth-account collision resolver. Migrates orders / payments / payouts / messages / verification docs / wallet refs from `loser_id` to `winner_id`, soft-deletes loser. → **BE-NIDLO-AUTH-05** (merge service must exist before this UI; in current backend it doesn't).
- [⬜] **AD-NIDLO-USER-06** · GDPR export `Action` — generates downloadable JSON of every user-owned record across all tables (orders, payments, payouts, messages, measurements, verification docs, etc.). Audit-logged with file size + record count.
- [⬜] **AD-NIDLO-USER-07** · Right-to-be-forgotten `Action` — soft-deletes user, force-deletes verification docs from ImageKit, calls `DELETE /api/v1/avatar/{id}` per measurement on Fitscan. → **FS-NIDLO-MEAS-DELETE** (per-avatar delete endpoint exists per [journeys/03 §4](../docs/journeys/03-admin.md), confirm CLI tool wraps to admin call).
- [⬜] **AD-NIDLO-USER-08** · Filters — country, role(s), `is_verified`, `onboarded_at` (range), `created_at` (range), suspended (yes/no), `trust_level` (>=, <=).
- [⬜] **AD-NIDLO-USER-09** · Bulk export `Action` (audit-logged) — explicit "Export filtered CSV" button. Adds row to `audit_logs` with the filter as `metadata`. No silent download from list page.
- [⬜] **AD-NIDLO-USER-10** · Detail-page `RelationManager`s: `OrdersRelationManager` (orders as client), `DesignerOrdersRelationManager` (orders as designer if applicable), `PaymentsRelationManager`, `PayoutsRelationManager`, `VerificationDocumentsRelationManager`, `WalletAccountsRelationManager`, `SessionsRelationManager` (active Sanctum tokens + last IP).
- [⬜] **AD-NIDLO-USER-11** · `Sessions` view — list active Sanctum tokens with `name`, `last_used_at`, IP, user-agent. Per-token revoke `Action`. Backed by `personal_access_tokens` table (post-A1 fix means stale ones are pruned daily by `sanctum:prune-expired`).
- [⬜] **AD-NIDLO-USER-12** · Trust-level edit `Action` — bumps `trust_level` 0–3. Used to flag known-good or known-bad accounts for downstream gating (rate limits, payout speed). 📐 Snad to confirm levels semantics.

---

## Phase 3 — Designers

**Status:** ⬜ · **Unlocks:** designer-side ops, replaces direct DB UPDATEs in [journeys/03 §7](../docs/journeys/03-admin.md)

- [⬜] **AD-NIDLO-DESIGNER-01** · `DesignerProfileResource` — extends `UserResource` data via 1:1 join. Fields: `display_name`, `slug` (read-only), `bio`, `specializations` (JSONB array of names), `pricing_min` / `pricing_max` (pesewas → GHS display), `years_of_experience`, `is_accepting_orders`, `is_verified`, `rating_avg`, `rating_count`, `profile_views_count`, `created_at`.
- [⬜] **AD-NIDLO-DESIGNER-02** · Toggle `is_accepting_orders` `Action` — manual pause/unpause (admin override; designer can still toggle from PWA).
- [⬜] **AD-NIDLO-DESIGNER-03** · Edit `pricing_min` / `pricing_max` — admin override for clearly-spam pricing (e.g. designer typed `pricing_min = 100` thinking GHS but stored as pesewas = 1 GHS). Audit-logged.
- [⬜] **AD-NIDLO-DESIGNER-04** · Edit `specializations` (chip editor backed by the `specializations` table) — adds/removes from JSONB array. Per CLAUDE.md decision #7, this is denormalized; merging duplicates remains a manual migration job.
- [⬜] **AD-NIDLO-DESIGNER-05** · Portfolio `RelationManager` — list portfolio images, preview via ImageKit signed URL, "Hide image" `Action` (sets `is_hidden=true`), "Force-delete" `Action` (super-admin) — calls ImageKit API to remove the file as well.
- [⬜] **AD-NIDLO-DESIGNER-06** · Profile-views analytics widget on detail page — line chart (last 30 days). Source: `designer_profile_views` table or equivalent (confirm name).
- [⬜] **AD-NIDLO-DESIGNER-07** · Hard-delete designer `Action` (super-admin only) — soft-deletes the designer profile (NOT the user; user keeps client capability per CLAUDE.md capability-model). Triggers refund + cancel chain on every active order. → BE-NIDLO-ORDER-NN (force-cancel cascade).
- [⬜] **AD-NIDLO-DESIGNER-08** · Verification-status badge on list view (✅ verified / 🟡 pending / ❌ rejected). Click-through filters Verification Resource on this user.
- [⬜] **AD-NIDLO-DESIGNER-09** · "Featured" toggle 📐 — Snad to confirm whether private beta has a `is_featured` column on `designer_profiles` for hand-curated home-screen placement.

---

## Phase 4 — Verification queue

**Status:** ⬜ · **Replaces:** [journeys/03 §2](../docs/journeys/03-admin.md) tinker workflow

- [⬜] **AD-NIDLO-VERIFY-01** · `VerificationDocumentResource` — list pending docs with thumbnails, oldest-first. Columns: designer, `document_type`, uploaded_at, `image_url` thumb, `status`.
- [⬜] **AD-NIDLO-VERIFY-02** · Image preview on detail — full-size ImageKit signed URL, side-by-side with the designer's `bio` + `display_name` for cross-check.
- [⬜] **AD-NIDLO-VERIFY-03** · Approve `Action` — sets `status='approved'`, `reviewed_at`, `reviewed_by` (current admin), updates `designer_profiles.is_verified=true`, fires notification via Resend (email) + FCM (push when wired). Audit-logged. → BE-NIDLO-NOTIF-NN (FCM verification-result notification template).
- [⬜] **AD-NIDLO-VERIFY-04** · Reject `Action` — required `rejection_reason` (free text or pick-list: `unreadable / expired / wrong_type / forged / other`). Designer can re-upload from PWA. Notification fired. Audit-logged.
- [⬜] **AD-NIDLO-VERIFY-05** · Daily queue-depth alert — Sentry breadcrumb fires when pending > 50 (matches journey-doc threshold). Configurable in [config/admin.php](config/admin.php).
- [⬜] **AD-NIDLO-VERIFY-06** · Bulk approve disabled (deliberate — see Principles). Bulk reject disabled.
- [⬜] **AD-NIDLO-VERIFY-07** · Filter: by `document_type`, by reviewer, by date range, by reject reason.
- [⬜] **AD-NIDLO-VERIFY-08** · Re-verification flow 📐 — Snad to confirm whether expired docs (e.g. ID with TTL) trigger automatic re-verify. Likely Phase 2.

---

## Phase 5 — Orders monitor

**Status:** ⬜ · **Replaces:** [journeys/03 §8](../docs/journeys/03-admin.md) dispute investigation

- [⬜] **AD-NIDLO-ORDER-01** · `OrderResource` (read-only list — admin doesn't create orders). Columns: order id (short UUID), client, designer, status (`OrderStatus` enum), GHS gross, created_at, updated_at. Filters: status, country, designer, date range.
- [⬜] **AD-NIDLO-ORDER-02** · Detail view — full state-transition history via `OrderUpdate` model `RelationManager` (chronological timeline with actor + payload diff). Includes payment + payout `RelationManager` for full money-flow context.
- [⬜] **AD-NIDLO-ORDER-03** · Force order status change `Action` (super-admin only) — emergency unblock for stuck orders (e.g. webhook race + designer offline). Audit-logged with old + new status. Inserts an `OrderUpdate` row noting it was admin-forced.
- [⬜] **AD-NIDLO-ORDER-04** · Force-cancel `Action` — wraps a service that: cancels order → refunds payment → claws back payout if applicable → notifies both parties. Depends on **BE-NIDLO-PAY-NN** (audit H3 partial fix means clawback only valid in `Confirmed`/`FabricReady`; for later statuses the platform absorbs the loss — admin sees a warning before confirming).
- [⬜] **AD-NIDLO-ORDER-05** · Messages `RelationManager` on order detail — chronological message thread between client + designer for that order. **PII visible — banner per Principles.**
- [⬜] **AD-NIDLO-ORDER-06** · "Pin to investigation" toggle 📐 — admin marks an order for follow-up. Filters surface in dashboard widget.

---

## Phase 6 — Payments + refunds

**Status:** ⬜ · **Replaces:** [journeys/03 §3](../docs/journeys/03-admin.md) reconciliation queries

- [⬜] **AD-NIDLO-PAY-01** · `PaymentResource` (list + view, no create). Columns: id, order id, payer, provider (`Moolre`/`Paystack` from `App\Enums\PaymentProvider`), amount (pesewas → GHS), status (`App\Enums\PaymentStatus`), `gateway_reference`, `paid_at`, `created_at`. Filters: provider, status, date range.
- [⬜] **AD-NIDLO-PAY-02** · Detail view — renders `metadata` JSON pretty-printed including `applied_event_ids` array. This surfaces audit BE-H1 (idempotent webhook event tracking) for replay-protection visibility — admin can see which webhook events touched this row.
- [⬜] **AD-NIDLO-PAY-03** · Manual refund `Action` — wraps `App\Services\Payment\PaymentService::initiateRefund($payment)`. Required reason field. Audit-logged. Surfaces async — refund row enters `processing` → success/failure state.
- [⬜] **AD-NIDLO-PAY-04** · `WebhookEventResource` (read-only) — list incoming webhook events with provider, signature-status (valid/invalid), idempotent-result (applied / duplicate-skipped / out-of-order-rejected). Filter: provider, status, date range, signature failures only. → BE-NIDLO-PAY-NN to confirm webhook-event table name post-A3 fix.
- [⬜] **AD-NIDLO-PAY-05** · "Open in provider dashboard" `Action` — links to Moolre / Paystack dashboard with `gateway_reference` pre-filled. URL templates in [config/admin.php](config/admin.php).
- [⬜] **AD-NIDLO-PAY-06** · "Investigate replay" `Action` — visible only when `jsonb_array_length(metadata->'applied_event_ids') > 1` (matches journey-doc §3 SQL). Opens the linked webhook events.
- [⬜] **AD-NIDLO-PAY-07** · `RefundResource` (list of refunds, separate from payments for finance-team workflow). Filters: success/failed/processing. Manual mark-as-success `Action` for "gateway accepted but never sent the completion webhook" edge case ([journeys/03 §3 edge cases](../docs/journeys/03-admin.md)).

---

## Phase 7 — Payouts

**Status:** ⬜ · **Replaces:** [journeys/03 §3](../docs/journeys/03-admin.md) `tinker` payout retry

- [⬜] **AD-NIDLO-PAYOUT-01** · `PayoutResource` — columns: payout id, payment id, designer, gross_amount, platform_fee, fee_rate, net_amount, recipient phone (last 4), provider, transfer_status (`App\Enums\PayoutStatus`), created_at, completed_at. Filters: status, designer, date range, provider.
- [⬜] **AD-NIDLO-PAYOUT-02** · Manual retry `Action` on `failed` payouts — wraps `App\Services\Payment\PayoutService::processInstantPayout($payout->payment)`. Required reason. Audit-logged.
- [⬜] **AD-NIDLO-PAYOUT-03** · Investigate `wallet_pending` — visible when designer has no wallet on file. Action: send in-app notification (FCM) + email (Resend) prompting wallet setup. Tied to `payouts:refund-unclaimed --hours=24` schedule (every 4h auto-refunds at 24h mark). Admin can manually trigger refund-now.
- [⬜] **AD-NIDLO-PAYOUT-04** · Manual override `Action` — for "both gateways down, paid manually via dashboard" edge case ([journeys/03 §3](../docs/journeys/03-admin.md)). Sets `status='success'`, `gateway_reference=<manual-id>`, `metadata.manual_override=true`, `completed_at=now()`. Super-admin or finance only. Audit-logged.
- [⬜] **AD-NIDLO-PAYOUT-05** · `WalletAccountResource` — list wallet_accounts for designers, view, "Re-resolve via Paystack" `Action` (audit C3 fix re-resolves account name; this surface lets admin force a re-resolve if the designer says the name is wrong). Audit-logged.
- [⬜] **AD-NIDLO-PAYOUT-06** · `PlatformFeeOverrideResource` — set per-designer fee rate (overrides default in `config/fees.php`). Fields: designer, fee_rate (decimal 0–1), reason, expires_at (optional). Audit-logged.
- [⬜] **AD-NIDLO-PAYOUT-07** · "Recompute fee" `Action` on a payout — for support cases where a fee override was added retroactively. Recalculates fee + net + queues a top-up payout if old net was less. 📐 Snad to confirm policy.

---

## Phase 8 — Disputes (manual flow until Phase 2 in-app)

**Status:** ⬜ · **Replaces:** [journeys/03 §8](../docs/journeys/03-admin.md) shared-Notion process

- [⬜] **AD-NIDLO-DISPUTE-01** · `DisputeResource` + migration `disputes` table — UUID PK, `order_id`, `opened_by` (client or designer or admin), `opened_at`, `assignee_id` (admin), `status` (open / investigating / resolved / closed), `resolution` (refund / designer_keeps / partial_refund / no_action), `resolution_amount` (pesewas, nullable), `resolution_reason` (text), `resolved_at`, `closed_at`. → BE-NIDLO-DISPUTE-01 (model + migration).
- [⬜] **AD-NIDLO-DISPUTE-02** · Workflow `Action`s: `OpenDispute` (admin-side; pre-fills order + parties), `Investigate` (state transition + assign), `Resolve` (with resolution + amount + reason), `Close`.
- [⬜] **AD-NIDLO-DISPUTE-03** · Evidence `RelationManager` — attachments (ImageKit) + linked messages (snapshot at dispute time so subsequent edits don't move the goalposts) + linked payments + linked payouts.
- [⬜] **AD-NIDLO-DISPUTE-04** · Resolution → triggers refund and/or payout-clawback chain via PaymentService + PayoutService. **Depends on BE-NIDLO-PAY-NN payout-clawback** (audit H3 — partial fix only on `Confirmed`/`FabricReady`; later statuses cause platform loss). Admin sees the clawback-eligibility before confirming.
- [⬜] **AD-NIDLO-DISPUTE-05** · Notification fanout on resolution — both parties get email + push. Templates in `App\Notifications\DisputeResolved`.
- [⬜] **AD-NIDLO-DISPUTE-06** · Filter: status, assignee, resolution, date range.

---

## Phase 9 — Content moderation

**Status:** ⬜ · **Replaces:** [journeys/03 §7](../docs/journeys/03-admin.md) DB UPDATEs + ImageKit dashboard work

- [⬜] **AD-NIDLO-MOD-01** · `MessageResource` (read-only list, filtered by `reported_at IS NOT NULL`). Columns: conversation, sender, recipient, snippet, reported_at, reporter. Detail view shows full thread context (5 messages before + after). **PII banner** per Principles.
- [⬜] **AD-NIDLO-MOD-02** · `ReportedDesignerProfileResource` (filtered view of `DesignerProfileResource`, where `reported_at IS NOT NULL`). Detail shows the bio + portfolio + reporter + reason.
- [⬜] **AD-NIDLO-MOD-03** · `HideMessage` `Action` — sets `is_hidden=true` (does NOT delete; users still see "this message was removed by moderation"). Audit-logged.
- [⬜] **AD-NIDLO-MOD-04** · `WarnUser` `Action` — sends in-app notification + email warning. Increments `users.warning_count` (📐 Snad to confirm column added). 3 warnings → auto-suspend 24h.
- [⬜] **AD-NIDLO-MOD-05** · `SuspendUser` `Action` — same as USER-02 but originated from moderation context (different audit-log action label).
- [⬜] **AD-NIDLO-MOD-06** · `HidePortfolioItem` `Action` — sets `is_hidden=true` on the portfolio image row. Image stays in ImageKit (for evidence) but no longer displayed publicly. Audit-logged.
- [⬜] **AD-NIDLO-MOD-07** · `ReviewResource` (read-only) — list reviews (clients on designers). Action: hide review (super-admin / moderator). **No reply UI — Phase 2 deferral per principles.**
- [⬜] **AD-NIDLO-MOD-08** · "Reported user" filter on UserResource — surfaces users with any open reports (messages or profile or reviews).
- [⬜] **AD-NIDLO-MOD-09** · Auto-moderation 📐 — pluggable profanity/keyword filter. Snad to decide if v1 includes a static blocklist or defers entirely.

---

## Phase 10 — Lookup tables (DB-driven catalog management)

**Status:** ⬜ · **Replaces:** [journeys/03 §10–11](../docs/journeys/03-admin.md) `tinker` + raw SQL workflow

- [⬜] **AD-NIDLO-COUNTRY-01** · `CountryResource` — list all 250 countries; toggle `is_active`; edit `phone_code`; toggle `is_default`. Filters: active, region. **Activation toggle is a v1 admin feature — even though we won't flip beyond GH/NG/CI/TG/BF in beta** (Snad's call). Audit-logged.
- [⬜] **AD-NIDLO-COUNTRY-02** · "Activate country" wizard — confirms prereqs from [journeys/03 §10](../docs/journeys/03-admin.md): payment-gateway support, SMS coverage, legal compliance. Multi-step Filament `Wizard` form. Logs the prereq-checklist response in `audit_logs.metadata`.
- [⬜] **AD-NIDLO-COUNTRY-03** · Default-cities seed `Action` per country — admin enters list of 3–10 default city names, creates `cities` rows with `is_default=true`. Used during country activation.
- [⬜] **AD-NIDLO-COUNTRY-04** · "Phone validation cache bust" `Action` — clears the 5-min PhoneValidationService cache after toggling `is_active`. → BE-NIDLO-AUTH-NN (cache key documentation).
- [⬜] **AD-NIDLO-SPEC-01** · `SpecializationResource` — name, slug (auto from Spatie HasSlug), `is_default`, `is_quick_filter`, created_at. Bulk-edit `is_quick_filter` (the only bulk action in this resource). Audit-logged.
- [⬜] **AD-NIDLO-SPEC-02** · Merge-duplicate `Action` — admin picks two specializations, system rewrites every `designer_profiles.specializations` JSONB array to use the canonical name, deletes the loser. Heavy operation — runs as a queued job. → BE-NIDLO-SPEC-NN.
- [⬜] **AD-NIDLO-CITY-01** · `CityResource` — name, country_code (filter), `is_default`. Bulk-edit `is_default`.
- [⬜] **AD-NIDLO-CITY-02** · Merge-duplicate `Action` — same as SPEC-02 but rewrites `users.city` (string column).
- [⬜] **AD-NIDLO-INTEREST-01** · `FashionInterestResource` — name, slug, category (style / occasion / culture / fabric), is_default. 28 seeded; admin can add per onboarding feedback.
- [⬜] **AD-NIDLO-FEE-01** · See AD-NIDLO-PAYOUT-06 — `PlatformFeeOverrideResource` (covered in Phase 7).
- [⬜] **AD-NIDLO-LOOKUP-99** · Spam scrub `Action` on Spec/City/Interest — bulk-delete user-added entries < N days old that don't appear in any designer profile (cleans up "Akra" typos). Filters cover the journey-doc weekly query.

---

## Phase 11 — Reports & analytics

**Status:** ⬜ · **Unlocks:** investor-pack reporting + private-beta KPIs

- [⬜] **AD-NIDLO-RPT-01** · `DailyRevenueReport` (Filament Page) — date-range picker, table: date, gross GHS, fees collected GHS, net payouts GHS, refunds GHS, count of orders. Backed by a SQL view or daily aggregate job (depends on volume).
- [⬜] **AD-NIDLO-RPT-02** · `DesignerLeaderboard` Page — orders completed, rating_avg, on-time-rate, gross GHS earned, payout net. Filters by country + date range. Top-50 default.
- [⬜] **AD-NIDLO-RPT-03** · `GeographicDistributionReport` — orders by city, country. Choropleth (Filament chart plugin or custom Blade with Leaflet). Drill-down to city → orders list.
- [⬜] **AD-NIDLO-RPT-04** · `OnboardingFunnelReport` — signup → onboarded → first-commission-sent → first-payment-success. Cohort by signup-week.
- [⬜] **AD-NIDLO-RPT-05** · CSV / Excel export per report — wraps Filament's `ExportAction`. Audit-logged.
- [⬜] **AD-NIDLO-RPT-06** · Mixpanel + GA4 link-out tile on each report page (defer real embed; Phase 2).
- [⬜] **AD-NIDLO-RPT-07** · Fitscan-usage report — measurements/day, average latency, error rate, Anthropic spend (read-only — Anthropic console linked out per [journeys/03 §4](../docs/journeys/03-admin.md)).
- [⬜] **AD-NIDLO-RPT-08** · `ChurnReport` 📐 — Snad to define churn (e.g. designer with no orders 30d, client with no orders 60d). Resource pattern: list at-risk users with last-activity timestamp.

---

## Phase 12 — Production hardening

**Status:** ⬜ · **Unlocks:** public access (today admin = SSH only)

- [⬜] **AD-NIDLO-OPS-01** · `admin.nidlo.com` subdomain — when `nidlo.com` is purchased (per CLAUDE.md "Domain: not yet purchased"). Cloudflare DNS A record + Let's Encrypt cert via Caddy / nginx on Contabo VPS.
- [⬜] **AD-NIDLO-OPS-02** · Cloudflare Access policy — IP allowlist (Snad + 2 engineers + office IPs) + 2FA gate at the edge. Defense-in-depth: even if Filament 2FA is bypassed, edge denies.
- [⬜] **AD-NIDLO-OPS-03** · Filament panel-level rate limit — default 60 req/min/IP, custom 5 req/min on sensitive Action endpoints (refund, payout retry, suspend). Configured via Laravel `RateLimiter` in [bootstrap/app.php](bootstrap/app.php).
- [⬜] **AD-NIDLO-OPS-04** · Audit-log retention — forever (no auto-purge), daily backup to Backblaze B2 via `league/flysystem-aws-s3-v3` (already in [composer.json:20](composer.json)). Backup file: `audit_logs_YYYY-MM-DD.jsonl.gz` in B2 bucket `nidlo-admin-audit`.
- [⬜] **AD-NIDLO-OPS-05** · 2FA recovery codes — Filament generates 8 single-use codes at 2FA enrollment; admin downloads + stores offline.
- [⬜] **AD-NIDLO-OPS-06** · Sentry breadcrumbs in admin context — every Filament Action emits a Sentry breadcrumb with `actor_id`, `action`, `subject_id` so any post-action exception in the same request shows the action context.
- [⬜] **AD-NIDLO-OPS-07** · Health endpoint `/admin/health` returns 200 with admin-panel uptime metrics (queue worker alive, Reverb alive, DB write OK). For BetterUptime cron.
- [⬜] **AD-NIDLO-OPS-08** · Robots.txt blocks `/admin` (defense in depth — Cloudflare Access already blocks it for non-allowlisted IPs, but indexers shouldn't ever try).
- [⬜] **AD-NIDLO-OPS-09** · `X-Frame-Options: DENY` + strict CSP on `/admin/*` (no embedding the panel inside iframes, no inline scripts beyond Filament's own).
- [⬜] **AD-NIDLO-OPS-10** · Backup-restore drill quarterly — verify `audit_logs` B2 backup is restorable.
- [⬜] **AD-NIDLO-OPS-11** · Fitscan Celery beat status surfaced via `OPSResource` — calls `GET /api/v1/admin/celery/status` (→ FS-NIDLO-OPS-01 endpoint). Visible to super-admin only.
- [⬜] **AD-NIDLO-OPS-12** · Maintenance-mode toggle 📐 — admin flips a feature flag that the PWA reads to show "Nidlo is briefly offline for maintenance". Today done via Git commit ([journeys/03 §6](../docs/journeys/03-admin.md)).

---

## Audit-finding cross-references

**Closed (audit fixes already shipped — admin can rely on them):**

- **BE-C2** (broadcast-channel UUID coercion) — admin-broadcasted notifications are safe; admins won't accidentally subscribe across users.
- **BE-H1** (idempotent webhook event tracking) — `metadata.applied_event_ids` is reliable; AD-NIDLO-PAY-02 + AD-NIDLO-PAY-06 can trust it.
- **BE-C5** (GraphQL introspection off in prod) — admin doesn't depend on introspection; all admin reads go through Eloquent.
- **BE-C1 / A2** (`UserPrivateField` resolver gates phone/email/location on public `User` GraphQL type) — admin queries Eloquent so the gate doesn't apply, which is correct for support work. Documented in Principles + per-Resource banner.
- **BE-C9 / A6** (`searchClients` scoped to designer's own clients) — admin search of any user goes through Filament's own resource queries, NOT GraphQL. Documented in Principles.
- **BE-C6 / A1** (Sanctum tokens prune daily) — `personal_access_tokens` table stays small; AD-NIDLO-USER-11 lists current tokens reliably.
- **BE-C3** (wallet name re-resolves via Paystack) — AD-NIDLO-PAYOUT-05 surfaces this; admin can force re-resolve.
- **BE-C4** (Lighthouse `INCLUDE_DEBUG_MESSAGE | INCLUDE_TRACE` off in prod) — irrelevant to Filament; admin pages don't use Lighthouse.

**Open / blocking:**

- **BE-H3** (payout clawback partial — only on `Confirmed`/`FabricReady`) — AD-NIDLO-DISPUTE-04 + AD-NIDLO-ORDER-04 surface a warning when admin attempts force-cancel on later statuses; full clawback support depends on BE-NIDLO-PAY-NN.
- **BE-NIDLO-AUTH-05** (account merge service) — AD-NIDLO-USER-05 blocked until merge service exists.
- **BE-NIDLO-AUTH-06** (apply `HasRoles` trait to User) — AD-NIDLO-AUTH-02 + AD-NIDLO-ADMIN-10 blocked until trait is applied.
- **FS-NIDLO-MEAS-DELETE** (per-avatar delete admin endpoint) — AD-NIDLO-USER-07 partially works without it (CLI tool exists) but full UI flow needs the HTTP wrapper.

**Phase 2 deferrals (NOT planned in this roadmap, NOT a bug):**

- Designer-to-designer messaging admin UI 🔒
- Public review reply UI 🔒
- French / Yoruba / Mooré localization of the admin panel 🔒 (admin runs English-only beta)
- Multi-country activation beyond GH/NG/CI/TG/BF as automated workflow 🔒 (the toggle exists; no auto-onboarding past the 5)
- Escrow / hold-funds-until-completion 🔒 (instant-payout MVP per CLAUDE.md decision #13)

---

## QA roadmap-gap addendum (audit gap, 2026-05-04)

Sourced from [../audits/qa-roadmap-gaps-2026-05-04.md](../audits/qa-roadmap-gaps-2026-05-04.md). New ⬜ entries identified during QA CSV generation that warrant roadmap tracking. All gated on Phase 0 (Filament install).

- [⬜] **AD-NIDLO-IMPERSONATE-01** — Impersonate-user `Action` (super-admin only). Audit-logged with explicit "X impersonated Y for Z minutes" record. Replaces "ssh + tinker + the user describing what they see" support workflow. _(audit gap, 2026-05-04 — QA-GAP-A-20)_
- [⬜] **AD-NIDLO-NOTIFY-01** — Send-arbitrary-notification `Action`. Admin sends one-off in-app + email + push to a user (e.g. "Your verification expired, please re-upload"). Today most ad-hoc notifications need a code change. _(audit gap, 2026-05-04 — QA-GAP-A-21)_
- [⬜] **AD-NIDLO-DEPLOY-01** — Maintenance-mode toggle (promote `AD-NIDLO-OPS-12` 📐 to a definite task). Admin clicks → frontend reads flag → "Nidlo is briefly offline" banner across all PWA tabs. _(audit gap, 2026-05-04 — QA-GAP-A-22)_
- [⬜] **AD-NIDLO-FRAUD-01** — Fraud-signal dashboard widget. Surfaces users with: many failed payments, high refund rate, multiple wallets in 7 d, suspended-then-unsuspended pattern. _(audit gap, 2026-05-04 — QA-GAP-A-23)_
- [⬜] **AD-NIDLO-EXPORT-01** — Audit-log manual export `Action`. AD-NIDLO-OPS-04 (daily B2 backup) is blocked on B2 wiring; this is the manual-trigger interim so finance can export a date range on demand. _(audit gap, 2026-05-04 — QA-GAP-A-24)_
- [⬜] **AD-NIDLO-CONSENT-01** — User T&C consent history view. Date of acceptance, version, IP at time of accept. Pairs with `FE-NIDLO-SETTINGS-05` + `BE-NIDLO-LEGAL-01` (frontend re-accept dialog + backend version table) — admin needs the read-side for legal requests. _(audit gap, 2026-05-04 — QA-GAP-A-25)_

---

## Cross-references

- Backend tasks (precise BE-NIDLO-* numbers): [TASKS.md](TASKS.md)
- Frontend roadmap: [../frontend/ROADMAP.md](../frontend/ROADMAP.md)
- Fitscan tasks: [../fitscan/TASKS.md](../fitscan/TASKS.md)
- Operations runbook (today's manual workflow this Filament panel will replace): [../docs/journeys/03-admin.md](../docs/journeys/03-admin.md)
- Audit findings: [../audits/backend/99_FINDINGS.md](../audits/backend/99_FINDINGS.md)
- Project rules: [.claude/rules.md](../.claude/rules.md) — `/x-rules` to list
- Memory: [project_audits.md](../../../.claude/projects/-Users-mac-Projects-mine-stitchub/memory/project_audits.md), [project_phase_and_scope.md](../../../.claude/projects/-Users-mac-Projects-mine-stitchub/memory/project_phase_and_scope.md), [project_rebrand_nidlo.md](../../../.claude/projects/-Users-mac-Projects-mine-stitchub/memory/project_rebrand_nidlo.md)

---

## How to use this roadmap

1. **Phase 0 first** — Filament install + admin guard + permissions + audit log are foundations; nothing else lands without them.
2. **Pair-review every destructive Action** — refund, suspend, hard-delete, force-cancel — before merging.
3. **Run `/x-implement <task-id>`** — it reads this roadmap + audits + rules, drafts a scope contract, implements, self-checks.
4. **Flip the checkbox** when the Action is wired AND has a Pest test under `--env=testing` covering happy + permission-denied paths.
5. **Commit per phase**, not per Resource — keeps PR story coherent.
6. **`php artisan lighthouse:clear-cache`** is NOT needed for Filament work (admin uses Eloquent, not GraphQL) — but document in any task that touches a model also referenced by the GraphQL schema.

**Total tasks across all phases: ~115.**

**Build order:** 0 (foundation) → 1 (dashboard for situational awareness) → 4 (verification — most-frequent ops task) → 6 + 7 (payments + payouts — money-flow visibility) → 2 + 3 (users + designers — support workflow) → 5 (orders) → 8 (disputes) → 9 (moderation) → 10 (lookup tables) → 11 (reports) → 12 (production hardening, last because it requires domain + Cloudflare).
