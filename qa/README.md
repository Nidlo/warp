# Nidlo backend QA test checklists

Canonical QA test checklists for the Laravel backend. Two files because the admin panel (Filament) is a separate operational surface with its own access controls + workflow.

## Files

| File | Source | Rows | Purpose |
|---|---|---|---|
| [QA_TEST_CHECKLIST.csv](QA_TEST_CHECKLIST.csv) | canonical | 283 | API + GraphQL + webhook + business-rule QA |
| [QA_TEST_CHECKLIST_ADMIN.csv](QA_TEST_CHECKLIST_ADMIN.csv) | canonical | 132 | Filament admin panel — mostly Blocked until Phase 0 install |

Mirrored to:
- `../qa/backend.csv` — workspace mirror of public/API tests
- `../qa/admin.csv` — workspace mirror of admin tests

## Quick-start

1. Open the relevant CSV in Google Sheets.
2. Filter by `feature_area` (Auth / Webhooks / Payments / Payouts / Wallet / Orders / Messaging / Media / Notifications / Reviews / Lookups / Designer / Profile / Measurements / Security / Database / Reverb / Network / Operations / Tests).
3. Run each row's `test_steps` (Pest invocations, curl commands, GraphQL playground checks, code grep audits, manual smoke).
4. Update `status`, `tester`, `tested_on`, `notes_or_bug_link`.

Full schema reference: [../../qa/README.md](../../qa/README.md).

## Backend coverage

| Feature area | Rows |
|---|---|
| Auth (OTP, social, Sanctum, sessions) | 32 |
| Operations (Lighthouse, deploys, runbooks, secrets, observability) | 24 |
| Webhooks (Moolre + Paystack idempotency, signature, throttle) | 10 |
| Payments (gateway manager, OTP, fallback, idempotency, refund metadata) | 30 |
| Payouts (Moolre/Paystack transfer, fee, clawback, auto-refund) | 14 |
| Wallet (resolve, add, primary, impersonation guard) | 7 |
| Orders (lifecycle, state machine, snapshot, walk-in linkage) | 30 |
| Messaging (Reverb broadcast, channel auth) | 6 |
| Media (mime sniff, EXIF, HEIC, ImageKit, orphan cleanup) | 8 |
| Notifications (FCM, SMS, email, quiet hours, prefs) | 15 |
| Reviews (window, aggregate refresh, validation) | 6 |
| Lookups (countries, cities, specs, fashion interests) | 10 |
| Designer (search, public projection, slug, scope guards) | 8 |
| Profile / KYC (self-edit, verification status machine, soft-delete) | 8 |
| Measurements (Fitscan handoff, consent forwarding) | 8 |
| Security (S/A/D rules, B-LV-* Laravel module rules) | 22 |
| Database (UUID PKs, JSONB, migrations, casts) | 7 |
| Reverb (channel auth, worker, broadcasts, metrics) | 10 |
| Network / Outages (failure runbooks, infra) | 8 |
| Tests (Pest discipline, factories, env=testing, Lighthouse cache) | 20 |

## Admin coverage

132 rows across:
- Phase 0 (install, panel skeleton) — 8 rows
- Auth (admin guard, 2FA, throttle, recovery codes) — 10 rows
- Permissions (Spatie roles + matrix per role) — 10 rows
- Audit log (table, trait, Resource, B2 backup, export) — 7 rows
- Verification queue (approve/reject, queue depth alert) — 8 rows
- Users (suspend, force-logout, merge, GDPR export, RTBF, sessions, impersonate, T&C history) — 15 rows
- Designers (toggle accepting, edit pricing, portfolio moderation, hard-delete) — 8 rows
- Orders (force status change, force-cancel, evidence) — 6 rows
- Payments / refunds (manual refund, replay investigation) — 7 rows
- Payouts (retry, manual override, wallet re-resolve, fee override) — 7 rows
- Disputes (workflow, evidence, resolution cascade) — 6 rows
- Moderation (hide message/portfolio, warn, fraud signals) — 9 rows
- Lookups (country activation wizard, spec/city merge) — 7 rows
- Reports (revenue, leaderboard, geo, funnel, Fitscan usage) — 6 rows
- Dashboard widgets (active users, orders, payouts, system health, schedule monitor) — 7 rows
- Production hardening (Cloudflare Access, rate limit, CSP, health endpoint, maintenance mode) — 11 rows

**~95% of admin rows have status `Blocked`** because Filament isn't installed yet. They will flip to `Not Tested` once Phase 0 lands (`composer require filament/filament:^3.2` + `php artisan filament:install --panels` + Spatie HasRoles trait applied to User model).

## Pre-beta blockers explicitly tracked

| Row | What it tests | Status |
|---|---|---|
| QA-BE-AUTH-011 | `HasRoles` trait applied to User | Today fails — pre-beta blocker |
| QA-BE-AUTH-009 | `signOutAllDevices` mutation | ✅ shipped |
| QA-BE-AUTH-005..008 | `terms_accepted_version` plumbing | ✅ shipped |
| QA-BE-SEC-017 | `audit_logs` table exists | ⬜ — pre-beta blocker |
| QA-BE-PAY-012 | Idempotency-key on initiate | ⬜ — gap (NEW) |
| QA-AD-PHASE0-* | Filament install + admin guard | ⬜ All Blocked |

These rows will stay `Not Tested` / `Blocked` until the underlying tasks land.

## Cross-repo integration rows

Many backend rows have `cross_repo_ref` populated for cross-system traceability:
- BE → FE pairings: ~50 rows (mutations + guards + Reverb broadcasts)
- BE → FS pairings: ~10 rows (Fitscan handoff, consent, RTBF)
- BE → AD pairings: ~25 rows (admin Filament dependencies on backend services)

When you fix a row that has `cross_repo_ref`, also update the linked row in the other repo's CSV (or rely on the PR description to flag both).

## When to update

- A new GraphQL mutation/query lands → add a row testing it.
- A new audit finding closes → flip the related row's `expected_result` to reflect closed state, bump `last_updated`.
- A migration lands that changes a column meaning → bump `last_updated` on every row depending on that column.
- A new vendor or gateway is added → mirror the existing Moolre/Paystack rows for the new gateway.

## Sync command

```bash
cp backend/qa/QA_TEST_CHECKLIST.csv qa/backend.csv
cp backend/qa/QA_TEST_CHECKLIST_ADMIN.csv qa/admin.csv

# Regen MASTER from workspace root:
{
  head -1 qa/frontend.csv
  tail -n +2 qa/frontend.csv
  tail -n +2 qa/backend.csv
  tail -n +2 qa/fitscan.csv
  tail -n +2 qa/admin.csv
} > qa/MASTER.csv
```

---

**See also:** [../../qa/README.md](../../qa/README.md) for the full schema, status workflow, and project-wide context.
