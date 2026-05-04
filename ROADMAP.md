# Backend (Laravel) — Roadmap

> Last updated 2026-05-01. Companion to `audits/backend/99_FINDINGS.md` and `docs/journeys/`.

## What this is

Operational roadmap for the **Nidlo backend** repo (Laravel 12 + Lighthouse GraphQL v6 + PostgreSQL + Redis + Sanctum SPA cookie auth + Reverb). Tracks shipped state, closed audit findings, open backlog, pre-beta blockers, Phase 2 deferrals, tech debt, and direction.

This is NOT the spec — `docs/section-*` is. This is what's *in code* today and what's next.

---

## Status today

- **192 PHP files** in `app/`, **44 GraphQL schema files** in `graphql/`, **47 migrations**, **6 seeders**, **38 tests** (Pest).
- **Stage**: private beta, 5 active markets (GH/NG/CI/TG/BF). Curated designers + open client signup.
- **Test status**: 301 passing / 4 failing (PaymentLifecycleTest Moolre-mock issues — pre-existing, unrelated to recent work).
- **Architectural decisions** (canonical in `CLAUDE.md`):
  - GraphQL via Lighthouse — single endpoint, schema in `graphql/`
  - Sanctum SPA cookie auth (httpOnly), 60-min expiry, no localStorage tokens
  - **UUID primary keys on every table** (HasUuids trait + `$table->uuid('id')->primary()`)
  - **Money in pesewas** (integer, 1 GHS = 100 pesewas) — convert to GHS decimal only at gateway boundary
  - Capabilities model — no `role` enum; roles = relationship existence (`designer_profiles` row → designer)
  - Multi-gateway payments — Moolre primary, Paystack fallback, transparent fallback in `PaymentGatewayManager`
  - Instant payout (no escrow) — `PayoutService::processInstantPayout` triggered by `PaymentStatusChanged`
  - Service / Repository pattern; no raw SQL — Eloquent everywhere
  - Database-driven lookup tables (specializations, cities, countries, fashion_interests) — extensible at runtime

---

## Closed audit findings (A1–A7)

11 Critical + 2 High closed across the backend. See `~/.claude/projects/-Users-mac-Projects-mine-stitchub/memory/project_audits.md` for the full sprint summary.

| ID | Sprint | Fix |
|----|--------|-----|
| BE-C1 | A2 | Public `designer(slug)` query no longer leaks `phone`/`email`/`locationLat`/`locationLng` — `UserPrivateField` field-level resolver returns null unless `Auth::id() === $user->id` |
| BE-C2 | A1 | `App.Models.User.{id}` broadcast channel uses string equality on UUID (was `(int)===` always-`0`) |
| BE-C3 | A3 | `addWalletAccount` re-resolves account name via Paystack — client-supplied `accountName` ignored |
| BE-C4 | A1 | `LIGHTHOUSE_DEBUG` defaults to `NONE` in prod (was leaking stack traces if `APP_DEBUG=true`) |
| BE-C5 | A1 | GraphQL introspection disabled by default in prod |
| BE-C6 | A1 | Sanctum tokens now expire at 60 min default; `sanctum:prune-expired --hours=24` daily schedule added |
| BE-C7 | A1 | Max query complexity 300 + depth 10 (was DISABLED) |
| BE-C8 | A6 | `MyOrders` + `OrderDetail` eager-load `payments` + `externalPayments` (kills N+1 on `paymentSummary`) |
| BE-C9 | A6 | `searchClients` scoped to designer's own clients (was ILIKE-searching whole users table) |
| BE-H1 | A3 + A7 | Webhook status-machine: only `pending → success`, `pending → failed`, `success → refunded`. Event-id idempotency via `metadata.applied_event_ids`. 3 new Pest tests cover replay + out-of-order. |
| BE-H2 | A6 | `/api/webhooks/{moolre,paystack}` throttled at 60/min |

---

## Open audit findings — backlog

Filtered to backend-relevant items still on the list. Severity from `audits/backend/99_FINDINGS.md`.

### High

- **BE-H3 — Refund on cancellation does not reverse already-paid-out money.** Designer marks delivered → instant payout → order cancelled → designer's MoMo wallet keeps the money. Manual reverse-charge today. Phase 2 needs a payout clawback path or hold/escrow option for high-value orders.
- **BE-H10 — Cancel-flow status-matrix quirk** (per audit). Specific transitions still allowed that shouldn't be. Tighten the order-status state machine the same way A3 did for payments.

### Medium

- **BE-M7 — EXIF stripping on ImageKit uploads not verified** (CLAUDE.md historically claimed this happened on Cloudinary). Either confirm ImageKit strips by default or do it server-side before upload.
- **15+ medium findings** in `audits/backend/99_FINDINGS.md` covering smells, duplication, magic numbers, inconsistent error responses. Pick off opportunistically alongside feature work.

### Test coverage gaps

- **17+ critical paths uncovered**: payment OTP resume flow, webhook signature edge cases, full payout pipeline including `wallet_pending` state, channel auth for each Reverb channel type, `searchClients` scoping (added in A6 but no test asserts the scope), the `UserPrivateField` field-level guard from A2.
- 4 pre-existing PaymentLifecycleTest Moolre-mock failures need separate attention.

---

## Pre-beta must-fix (backend slice)

Surfaced in `docs/journeys/` cross-cutting blind spots. Not in the original audit but real beta blockers:

1. **`HasRoles` trait NOT applied to `User.php`** despite `spatie/laravel-permission` package + migration being installed. Admin authorization in-app is currently nonexistent — only SSH/DB credentials. Either apply `HasRoles` and gate admin mutations with permissions, or formally accept the "SSH-only admin" model in writing.
2. **`terms_accepted_version` column** missing from `users`/`client_profiles`/`designer_profiles`. When T&C is updated post-launch, there's no way to identify users who accepted the old version vs. the new. Add column + migration + capture on signup.
3. **No idempotency-key on payment-initiate path**. Webhook side is fully idempotent post-A3, but a client double-clicking "Pay" creates two `Payment` rows for the same order. Add `idempotency_key` form field + `Payment::firstOrCreate` against `(order_id, type, idempotency_key)`.
4. **`is_accepting_orders=false` not server-side enforced**. `CreateOrder` doesn't check the designer's flag — a client with a deep link can create an order against a paused designer. Add the guard in `CreateOrder` resolver / `OrderService`.
5. **`referral_code` / `invitation_token` column** missing from `users`. Curated beta acquisition is fully out-of-band. When open designer signup launches, the invitation primitive needs to exist.

---

## Phase 2 — deliberately deferred

Documented in `~/.claude/projects/-Users-mac-Projects-mine-stitchub/memory/project_phase_and_scope.md`:

- **Organizations / multi-member designer studios** — schema exists (`organizations`, `organization_members`), no UI, no membership invites, no org-scoped resources.
- **Escrow / hold-funds-until-completion** — current model is instant payout. Disputes handled out-of-band in beta.
- **In-app dispute resolution flow** — admin manually issues refunds via `PaymentService::initiateRefund` or directly in Moolre/Paystack dashboard.
- **Multi-country activation beyond GH/NG/CI/TG/BF** — 250 countries seeded, only 5 active. Don't request French/Yoruba localization until those flip.
- **Designer-to-designer messaging**, **public review reply UI**, **full admin panel** — explicitly out-of-scope for private beta.

---

## Tech-debt backlog

Items that aren't audit findings but are clearly load-bearing for maintainability:

- **No `terms_accepted_version` history** on user records (overlaps with #2 above).
- **No "sign out all devices" tool** — logout invalidates only the current session/token. Compromised account → user has to wait for `sanctum:prune-expired` daily schedule.
- **Phone-account ↔ OAuth-account merge unhandled.** If a user signs up by phone, then later signs in with Google using the same email, the system creates a duplicate. Phase 2 needs an admin-side merge tool.
- **`OrderStatus` state-machine validation** — like the payment status machine added in A3, the order status transitions should be guarded. Currently any status → any status is allowed at the model level.
- **GraphQL fragment colocation drift** — schema is large; some types shadow each other (User vs. DesignerCard vs. ClientSearchResult). Document the naming convention or rationalize.
- **Webhook event_id format inconsistency** — Paystack `data.id`, Moolre `transactionid`. Future gateways will add their own. Consider a normalized `provider_event_id` column on `payments` instead of buried in `metadata.applied_event_ids`.
- **Test data factories** — some tests still hardcode model fields rather than using factories with traits. Pick off as you write new tests.
- **`payments.metadata` JSONB grows unbounded** — gateway response payloads + applied_event_ids accumulate. Consider a separate `payment_events` table for event-id audit trail.

---

## Direction (next 6–8 weeks of backend work)

- **Pre-beta hardening**: items #1–5 above
- **Order status machine**: mirror the payment status machine (A3) — guarded transitions + audit trail
- **Payout clawback** (BE-H3): hold-on-cancellation + admin-issued reversal flow
- **Test coverage expansion**: target the 17 untested critical paths from the audit, prioritizing payment + webhook + channel-auth
- **Admin permissions wiring**: apply `HasRoles` + define `admin` / `support` / `finance` roles; gate dispute / refund / verification mutations
- **Lighthouse cache discipline**: every schema change deploy must run `lighthouse:clear-cache` — automate via deploy hook so it can't be forgotten
- **Webhook observability**: when 60/min throttle trips, fire a Sentry breadcrumb so we know whether it's a real attack or a misconfigured retry storm

After private beta:
- Backblaze B2 wiring for media-and-receipts long-term storage
- Postgres read replica + connection pooling (pgbouncer) when load justifies it
- Backup + point-in-time recovery — currently no formal strategy
- Multi-region (probably Phase 3, but worth scoping early)

---

## Cross-references

- **Audit findings**: `audits/backend/99_FINDINGS.md` (Critical + High + Medium + Test gaps)
- **Sprint summary**: `~/.claude/projects/-Users-mac-Projects-mine-stitchub/memory/project_audits.md`
- **Architecture decisions**: `CLAUDE.md` at project root
- **Journey docs that touch backend**: `docs/journeys/00-cross-cutting.md`, `01-client.md`, `02-designer.md`, `03-admin.md`, `05-failure-modes.md`
- **Vendors / infra**: `~/.claude/projects/-Users-mac-Projects-mine-stitchub/memory/project_vendors.md`
