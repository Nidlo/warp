# QA Roadmap Gap Audit — 2026-05-04

> Owner: Snad. Auditor: Claude. Trigger: QA testing CSV generation across all four codebases (frontend, backend, fitscan, admin). Goal: identify realistic app flows, edge cases, and failure modes that the existing roadmaps either miss or under-specify, so the QA CSVs ship with maximum scenario coverage.

## Methodology

Scanned every roadmap, audit, and journey doc for the QA inventory:

| Source | Lines | Status |
|---|---|---|
| `frontend/ROADMAP.md` (~278 FE-NIDLO tasks) | 1107 | Full read |
| `backend/TASKS.md` (~165 BE-NIDLO tasks) | ~1100 | Read (chunked, key sections) |
| `backend/ROADMAP_ADMIN.md` (~115 AD-NIDLO tasks) | 375 | Full read |
| `fitscan/TASKS.md` (~75 FS-NIDLO tasks) | 266 | Full read |
| `docs/journeys/00-cross-cutting.md` | ~700 | Read first 400 lines (auth, CSRF, country, network, device, a11y, payments-cross-cutting) |
| `docs/journeys/01-client.md` | ~900 | Read first 450 lines (discovery, signup, onboarding, browse, commission, measurements, payment) |
| `docs/journeys/05-failure-modes.md` | 740 | Full read — most useful single source for blind-spot flows |
| `audits/<repo>/99_FINDINGS.md` × 3 | — | Cross-referenced inline in roadmap docs (audit IDs prefixed with module + severity) |

Coverage of existing roadmap is strong on **what to build**. Coverage of **how it can break or be exercised in unusual ways** lives mostly in `05-failure-modes.md` and the journey docs — which are not directly task-tracked. The gaps below either:

- (A) Identify behaviors worth a roadmap task (would need code changes to land — these get appended as new ⬜ entries to the relevant roadmap), OR
- (B) Identify QA scenarios that span / extend existing tasks (no new task; these become rows in the QA CSVs at CP-2/CP-3).

Numbering: `QA-GAP-A-NN` for the (A) set, `QA-GAP-B-NN` for the (B) set. Cross-repo scenarios are tagged in (C).

---

## Section A — Roadmap gaps (warrant new ⬜ task entries)

These are behaviors the codebase doesn't fully model today AND that QA needs as a target. They will be appended to the relevant ROADMAP file with `(audit gap, 2026-05-04)`.

### A-FE — Frontend (PWA) — 8 gaps

| ID | Repo task to add | Module | Description | Why it matters for QA |
|---|---|---|---|---|
| QA-GAP-A-01 | `FE-NIDLO-AUTH-22` | AUTH | Multi-tab logout sync — when user logs out in tab A, tab B should detect via `storage` event and bounce to `/auth/phone` instead of waiting for the next 401. | Today there's a "brief visual lag (≤1 mutation)" residual (failure-modes §1.7); QA can't currently assert this — the fix is a one-line `window.addEventListener('storage', ...)` listener in `auth-store.ts`. |
| QA-GAP-A-02 | `FE-NIDLO-AUTH-23` | AUTH | Backend-down banner — when `errorLink` sees N consecutive network errors (not auth errors), show a global "Trying to reconnect…" banner. Currently the user gets per-component toasts only (failure-modes §2.1 residual). | UAT testers on flaky 3G need a clear signal vs guessing why mutations are silent. |
| QA-GAP-A-03 | `FE-NIDLO-PAY-18` | PAY | Idempotency-key on `initiatePayment` — client sends `Idempotency-Key: <uuid>` header so a double-tap during gateway latency reuses the existing intent instead of creating a parallel `pending` row (audit-residual BE-H4 / failure-modes §3.11). | Real-world double-tap is the most common payment QA bug; current "10-min stale sweep" mitigation lets two pending rows coexist for up to 10 min. |
| QA-GAP-A-04 | `FE-NIDLO-MEAS-08` | MEAS | Fitscan upload progress + cancel — `ImageUpload.tsx` shows "Uploading…" but no determinate progress bar and no cancel button (failure-modes §2.4 residual). | A 10MB upload on 3G can take 30+ s. QA on regional networks needs cancellation + progress reasserted. |
| QA-GAP-A-05 | `FE-NIDLO-OPS-20` | OPS | Service-worker update prompt — when a new SW activates while user has the app open, show "A new version is available — reload" toast. Today `skipWaiting` updates silently (failure-modes §9.1 — has component but not wired into a user-visible affordance). | QA between deploys can't currently verify the user is on the new build without hard-refresh. |
| QA-GAP-A-06 | `FE-NIDLO-MSG-19` | MSG | Mid-conversation typing indicator — Reverb broadcasts a `typing` event that the conversation page renders ("Designer is typing…"). | Spec'd in `02-designer.md` but not in roadmap; QA needs an assertion target. |
| QA-GAP-A-07 | `FE-NIDLO-A11Y-06` | A11Y | Reduced-motion sweep — components using `animate-*` classes need `motion-reduce:` variants. Cross-cutting §6 flags this as a gap. | Accessibility-focused testers + apple-watch / iPhone "reduce motion" users need this verified. |
| QA-GAP-A-08 | `FE-NIDLO-PWA-01` | OPS | iOS A2HS install instructions banner — Safari on iOS doesn't expose `beforeinstallprompt`; need a separate iOS-only instruction sheet ("Tap the share icon → Add to Home Screen"). FE-NIDLO-OPS-05 explicitly defers this. | Ghana iOS user share is real; QA on iOS Safari should confirm the install path is discoverable. |

### A-BE — Backend (Laravel) — 7 gaps

| ID | Repo task to add | Module | Description | Why it matters for QA |
|---|---|---|---|---|
| QA-GAP-A-09 | `BE-NIDLO-PAY-15` | PAY | Idempotency-key validation on `initiatePayment` mutation — pair with QA-GAP-A-01. Backend reads `Idempotency-Key` header, returns the existing payment row if seen within TTL. | Closes the BE-H4 race window from the server side. |
| QA-GAP-A-10 | `BE-NIDLO-AUTH-10` | AUTH | "Logout all sessions" mutation — admin can do this via Filament (AD-NIDLO-USER-04) but the user themselves can't. Cross-cutting §5 documents this as a known gap. | QA scenario: phone stolen → user wants to revoke all sessions from the laptop. |
| QA-GAP-A-11 | `BE-NIDLO-NOTIF-07` | NOTIF | Notification preference enforcement test surface — currently there's `quietHoursStart/End` but no end-to-end test that an in-quiet-hours notification is suppressed for push but still arrives in-app. | QA needs to exercise the matrix (push×SMS×email × in-quiet × out-quiet); right now only frontend `isInQuietHours()` is tested. |
| QA-GAP-A-12 | `BE-NIDLO-WALLET-04` | WALLET | Wallet-change cooldown — designer can't change primary wallet within 24 h of last change (anti-fraud). Failure-modes §3.8 residual. | QA scenario for fraud testing: rapid wallet rotation. |
| QA-GAP-A-13 | `BE-NIDLO-ORDER-13` | ORDER | Order-deadline validation server-side — frontend disables past dates but backend doesn't strictly enforce (client-journey §5 edge case). | QA bypass scenario: devtools-edited deadline. |
| QA-GAP-A-14 | `BE-NIDLO-MEDIA-02` | MEDIA | HEIC → JPEG conversion path — iOS uploads HEIC by default. Today ImageKit handles client-side, but no test confirms the conversion succeeds for an HEIC posted as multipart. | QA scenario: iPhone user uploads portfolio image straight from camera. |
| QA-GAP-A-15 | `BE-NIDLO-AUTH-11` | AUTH | Phone-account ↔ OAuth-account collision merge prompt — today the OAuth path silently logs into the phone account if email matches (client-journey §2.6 + cross-cutting §1 edge case). Should surface a "Link these accounts?" prompt instead. | UAT scenario: user signs up by phone, later "Sign in with Google" with same email — current behavior is undocumented + magical. |

### A-FS — Fitscan — 4 gaps

| ID | Repo task to add | Module | Description | Why it matters for QA |
|---|---|---|---|---|
| QA-GAP-A-16 | `FS-NIDLO-MEAS-19` | MEAS | Camera permission denied UX — when the user denies camera access on the upload step, the form should fall through to file-picker mode + show "use a saved photo from your gallery" guidance. Today the path silently fails. | QA scenario: Safari user denies camera mid-flow. |
| QA-GAP-A-17 | `FS-NIDLO-MEAS-20` | MEAS | Pose-quality preview — show a silhouette overlay on the upload preview so the user can pre-adjust before submitting (today they only see the rejection after upload). Failure-modes §4.3. | Reduces error rates; QA needs target for "good vs bad" pose detection feedback. |
| QA-GAP-A-18 | `FS-NIDLO-OPS-12` | OPS | Per-key rate limit on `/measure*` (each call is 20–60 s of CPU). FS-NIDLO-AUTH-06 already exists ⬜ — flagging here for QA-CSV cross-link. | QA scenario: load test a single key to ensure it gets 429'd. |
| QA-GAP-A-19 | `FS-NIDLO-VALID-03` | VALID | Confidence-threshold response shape — when the rule + Claude validators disagree above a threshold, the response should include `degraded_modes: ["validators_disagree"]` so the frontend can show a "manual review recommended" badge. Audit M16 / fitscan-tasks Phase 2.2. | QA scenario: feed a known-bad pose and verify the disagreement signal surfaces. |

### A-AD — Admin (Filament) — 6 gaps

Note: admin is largely ⬜ (Filament not installed). Gaps here are mostly "scenarios admin needs to handle on launch day that aren't yet drafted as Resources."

| ID | Repo task to add | Module | Description | Why it matters for QA |
|---|---|---|---|---|
| QA-GAP-A-20 | `AD-NIDLO-IMPERSONATE-01` | OPS | Impersonate-user `Action` (super-admin only, audit-logged with explicit "X impersonated Y for Z minutes" record). Today admin support is "ssh + tinker" + the user describing what they see. | QA & support handoff scenario: reproduce a user-only bug. |
| QA-GAP-A-21 | `AD-NIDLO-NOTIFY-01` | NOTIF | Send-arbitrary-notification `Action` — admin sends a one-off in-app + email + push to a user (e.g. "Your verification expired, please re-upload"). Most ad-hoc notifications today require a code change. | QA scenario: admin manually re-engages a stuck-in-onboarding user. |
| QA-GAP-A-22 | `AD-NIDLO-DEPLOY-01` | OPS | Maintenance-mode toggle (🟡 in AD-NIDLO-OPS-12 — explicitly 📐 deferred). Admin clicks → frontend reads flag → "Nidlo is briefly offline" banner. | QA scenario: blue/green deploy guidance. |
| QA-GAP-A-23 | `AD-NIDLO-FRAUD-01` | MOD | Fraud-signal dashboard widget — surface users with: many failed payments, high refund rate, multiple wallets in 7 d, suspended-then-unsuspended pattern. | QA scenario: fraud-team review path. |
| QA-GAP-A-24 | `AD-NIDLO-EXPORT-01` | OPS | Audit-log export — daily JSONL → Backblaze B2 (AD-NIDLO-OPS-04) blocked on B2 wiring. Add a manual-trigger Action so finance can export a date range on demand pre-B2. | QA scenario: finance requests "all admin actions on payments in March". |
| QA-GAP-A-25 | `AD-NIDLO-CONSENT-01` | USER | View user's GDPR consent history — date of T&C acceptance, version, IP at time of accept. FE-NIDLO-SETTINGS-05 + BE-NIDLO-LEGAL-01 close half the loop; admin needs the read-side. | QA scenario: legal request "prove this user accepted v3 of the T&C". |

---

## Section B — QA-only scenarios (no roadmap task; rows in QA CSVs)

These are realistic test scenarios that exercise existing (✅ / 🟡) features in ways the roadmap doesn't explicitly call out. They become rows in the QA CSVs at CP-2/CP-3 — no roadmap update needed.

### B-AUTH — Authentication (≈18 scenarios)

- B-01 Phone signup with leading-zero local format (`0244…` for Ghana) → must internationalize correctly to `+233244…`.
- B-02 Phone signup with country-prefix already typed (`+233244…`) → must NOT double-prefix.
- B-03 Phone signup with whitespace / dashes / parens (`+233-24 4 (123) 4567`) → strips to E.164.
- B-04 Phone in inactive country (e.g. South Africa `+27…`) → blocked with friendly error.
- B-05 OTP enter — 6 digits typed one at a time (auto-advance).
- B-06 OTP enter — 6 digits pasted at once (paste-aware).
- B-07 OTP enter — wrong code 3× → 15-min lockout banner with countdown.
- B-08 OTP resend — 60 s cooldown timer visible.
- B-09 OTP request rate limit — 5 in 1 hr → backend rejects, UI shows "too many requests".
- B-10 OTP expired (5+ min idle on /auth/verify) → "Resend code" affordance.
- B-11 OTP requested from device A, verified on device B (same phone) → both work.
- B-12 OTP race — request OTP twice in 30 s → second request overwrites first → only the latest code verifies.
- B-13 Google sign-in → pop-up blocked → toast + fall-back to phone OTP.
- B-14 Google sign-in → existing phone account same email → silently logs into phone account (B-15 `QA-GAP-A-15` should change this; today verify it does NOT create a duplicate).
- B-15 Apple sign-in with `APPLE_CLIENT_ID` unset → "Apple Sign-In not configured" toast.
- B-16 Sanctum 60-min idle → next mutation 401 → logout cascade → redirect to /auth/phone.
- B-17 CSRF cookie cleared (Safari ITP) → mutation 419 → `csrfLink` retries once → success.
- B-18 CSRF re-warm fails twice → user logged out (no infinite-retry loop).

### B-ONB — Onboarding (≈10 scenarios)

- B-19 Designer onboarding wizard — drop-off at step 2 → reload → resume from step 2 (Zustand persist).
- B-20 Client onboarding wizard — drop-off at step 3 → reload → resume.
- B-21 Onboarding stores leak PII (FE-M24 residual) — verify `localStorage` clears on `completeClientOnboarding` success.
- B-22 LocationPicker — geolocation denied → falls back to free-text city.
- B-23 LocationPicker — Google Maps API quota exceeded → manual entry fallback.
- B-24 LocationPicker — pin dragged to ocean → reverse-geocoder returns no city → form-level validation catches.
- B-25 Designer onboarding — terms-not-accepted → submit blocked.
- B-26 Onboarding submitted twice (network retry) → backend idempotent on `onboarded_at`.
- B-27 Become-designer mutation idempotent — calling twice doesn't create duplicate `designer_profiles` row.
- B-28 Onboarding submit while backend down → toast generic error → user can retry without losing input.

### B-DESIGNER — Discovery, profile, search (≈14 scenarios)

- B-29 Search empty state — 0 results for unusual query.
- B-30 Search filter sheet — apply 5 filters → URL persists state? (today: state only in component).
- B-31 Quick-filter chip → updates result list without full reload.
- B-32 Sort by `nearest` without geolocation permission → toast "enable location" + falls back to recommended.
- B-33 Designer profile public — verified badge visible.
- B-34 Designer profile public — not-accepting-orders → CTA visible but order-create rejects with friendly error.
- B-35 Designer profile SSR — slug doesn't exist → Next 404.
- B-36 Designer profile share button → native share sheet OR copy-link fallback.
- B-37 Designer profile portfolio — image lightbox → focus-trapped → ESC closes → focus returns.
- B-38 Designer profile rating breakdown — bars sum to 100%.
- B-39 Designer profile reviews — pagination loads more.
- B-40 Slug change mid-flow — old slug → 404 OR redirect (verify which).
- B-41 Designer XSS attempt — bio with `<script>alert(1)</script>` → renders escaped, no execution (post-A5).
- B-42 Designer profile with extremely long display name → CSS truncation + ellipsis.

### B-COMM — Commission / blueprint (≈10 scenarios)

- B-43 Blueprint wizard — drop-off at step 4 → reload → resume.
- B-44 Blueprint step 5 — budget min > max → form rejects.
- B-45 Blueprint step 5 — deadline in past → calendar disables; URL-edited deadline → backend should reject (currently QA-GAP-A-13 catches the gap).
- B-46 Blueprint step 6 — confirm → mutation succeeds → redirect /dashboard → recent orders shows new pending.
- B-47 Blueprint with reference images — 5 images uploaded → all persist on submit.
- B-48 Blueprint with 0 reference images → submit allowed.
- B-49 Blueprint — designer toggles `is_accepting_orders=false` mid-wizard → submit fails with friendly message.
- B-50 Blueprint — measurement deleted between selection (step 4) and submit → backend rejects "Invalid measurement".
- B-51 Blueprint — client tries to order from themselves → backend rejects.
- B-52 Blueprint — designer slug renamed mid-flow → submit retries with new slug.

### B-MEAS — Measurements (≈10 scenarios)

- B-53 Manual entry — unit toggle (cm ↔ in) preserves values via conversion.
- B-54 Manual entry — required fields enforced.
- B-55 AI flow step 1 — instructions screen → "Continue" enabled.
- B-56 AI flow step 2 — front-only upload → backend accepts.
- B-57 AI flow step 2 — front + side upload → improves accuracy (visible in result).
- B-58 AI flow step 3 — Fitscan unreachable → toast "service unavailable" → fallback to manual.
- B-59 AI flow step 3 — image too large (>10 MB) → 413 → "image too big" toast.
- B-60 AI flow step 3 — pose detection finds no human → 422 → retake prompt.
- B-61 AI flow step 4 — review extracted values → user can edit before save.
- B-62 Measurement cap — 10 profiles → "add" buttons hide.

### B-PAY — Payments (≈22 scenarios)

- B-63 Pay deposit — Moolre MoMo MTN happy path.
- B-64 Pay deposit — Moolre MoMo Telecel.
- B-65 Pay deposit — Moolre MoMo AT.
- B-66 Pay deposit — Card via Paystack hosted page → return to callback.
- B-67 Pay deposit — Moolre OTP step (first-time payer) → enter OTP → success.
- B-68 Pay deposit — Moolre OTP wrong → 3× failure → "Send a new code" affordance.
- B-69 Pay deposit — Moolre OTP expired (5-min TTL) → "session expired" → resend.
- B-70 Pay deposit — Moolre 5xx → fallback to Paystack.
- B-71 Pay deposit — both gateways down → friendly error + retry CTA.
- B-72 Pay deposit — client double-taps "Pay" → second tap returns existing intent (current: 10-min stale sweep; targets QA-GAP-A-03/A-09).
- B-73 Pay deposit — webhook arrives BEFORE callback page render → callback page polls `paymentStatus` → flips to success.
- B-74 Pay deposit — webhook arrives twice (replay) → `applied_event_ids` dedupe → only first counts.
- B-75 Pay deposit — webhook arrives out-of-order (`failed` after `success`) → status-machine rejects.
- B-76 Pay deposit — attacker tampers callback URL (`?reference=THEIRS`) → cross-check `payment.orderId === orderId` → generic error.
- B-77 Pay balance — only allowed after deposit `paid_at` is set.
- B-78 Pay balance — order in `Ready` state → deposit + balance both due → both pay paths visible.
- B-79 Pay deposit — MoMo USSD declined → webhook → status `failed` → retry CTA.
- B-80 Pay deposit — network drop after gateway redirect → user navigates back → reload `/orders/[id]` → "deposit already paid" panel.
- B-81 Pay deposit — referenced amount differs from server-computed (devtools tampering) → backend rejects.
- B-82 Refund display — `payment.refundedAt !== null` → status pill renders.
- B-83 Currency rendering — `formatPesewas` everywhere — no inline `/100` (W-NEXT-11).
- B-84 Pesewas overflow — order at GHS 1,000,000 → still renders correctly.

### B-ORDER — Order lifecycle (≈14 scenarios)

- B-85 Designer accepts pending order → status `Confirmed`, `confirmed_price` set.
- B-86 Designer counters → client sees counter offer panel + "Accept Counter" CTA.
- B-87 Designer declines → status `Declined`, terminal.
- B-88 Designer transitions through 7 stages with photos at each → Reverb broadcasts → client sees real-time updates.
- B-89 Order cancellation — client picks reason category + notes → backend records composed reason.
- B-90 Order cancellation — client cancels post-deposit → refund initiated.
- B-91 Order cancellation — designer cancels post-deposit → auto-refund + clawback (BE-H3 partial — verify clawback eligibility by status).
- B-92 Order cancellation — auto-refund of unclaimed payouts (24 h) → cron fires → client refunded.
- B-93 Order delivered — client confirms delivery → status `Delivered` → review prompt fires.
- B-94 Order delivered — client doesn't confirm → 24 h auto-refund → garment kept + money returned (failure-modes §6.3 — flagged ops gap).
- B-95 Order in production — Reverb disconnects mid-update → reconnect → `useEchoReconnect` refetches → latest status visible.
- B-96 Order detail page — N+1 sanity → 50 orders load in <2s (post-A6 BE-C8 closed).
- B-97 Order status invalid transition (cancelled → in_production) → backend rejects.
- B-98 Order created with `is_internal=true` (designer walk-in) → buyer phone match later → AuthService::linkOrdersByPhone fills client_id (BE-H15 partial).

### B-MSG — Messaging (≈10 scenarios)

- B-99 Send text message — appears optimistically → confirmed via Reverb.
- B-100 Send image — upload progress visible → "Uploading…" overlay → message sent.
- B-101 Send image — backend mime-sniff catches `<?php` masquerading as `.jpg` (post-B63 BE-NIDLO-MEDIA-01).
- B-102 Read receipts — `Check` (sent) → `CheckCheck` (read) on own messages.
- B-103 Reverb disconnect mid-conversation → reconnect → `useEchoReconnect` refetches → missed messages visible.
- B-104 Conversation lightbox — image preview → focus-trap → ESC closes.
- B-105 Conversation linkify — URL with trailing punctuation (`https://example.com.`) → period not part of link.
- B-106 Multi-tab open → message arrives → both tabs render via BroadcastChannel dedupe.
- B-107 Conversation empty state — role-aware copy (client vs designer).
- B-108 Conversation page — large message volume → virtualized (perf check).

### B-NOTIF — Notifications (≈12 scenarios)

- B-109 In-app bell unread count — increments on push receipt → marks read on click.
- B-110 In-app notification list — categories filter (orders / messages / payments / reviews / payouts).
- B-111 Push permission default → "Enable notifications" affordance on /notifications → user clicks → grant flow.
- B-112 Push permission denied → affordance hides → SMS fallback documented.
- B-113 Push permission granted → FCM token registered → server can push.
- B-114 Push received in foreground → toast appears (unless quiet hours).
- B-115 Push received in background → SW handles → notification banner.
- B-116 Quiet hours boundary — 22:00→07:00 same-day → push at 23:00 suppressed.
- B-117 Quiet hours overnight — push at 02:00 within 22→07 window → suppressed.
- B-118 Quiet hours edge — push at 06:59 vs 07:01 → boundary correctly handled.
- B-119 Multi-tab dedupe — push arrives → 3 open tabs → only one toast (BroadcastChannel).
- B-120 Notification preferences — toggles persist → backend respects on next dispatch.

### B-WALLET — Wallet & payouts (designer) (≈8 scenarios)

- B-121 Resolve MoMo account — phone + network → backend Paystack/Moolre returns holder name.
- B-122 Resolve MoMo account — wrong phone → resolve fails → retry.
- B-123 Add wallet — re-resolve at backend overrides client-asserted name (post-A3 BE-C3).
- B-124 Set primary wallet — payout routes to primary.
- B-125 Remove wallet — confirmation modal.
- B-126 Payout list — paginated, filterable by status.
- B-127 Payout failed — "Retry" button visible to designer (admin can also force-retry per AD-NIDLO-PAYOUT-02).
- B-128 Auto-refund pending pill — designer hasn't claimed within 24 h → display "Auto-refund pending" (FE-NIDLO-PAYOUT-04 ⬜).

### B-REVIEW — Reviews (≈6 scenarios)

- B-129 Post-delivery prompt fires within review window.
- B-130 5-star + tags + free-text + photos → submit → review on profile.
- B-131 Review window expired → form hidden → "Review window closed" label.
- B-132 Rating breakdown updates after new review (BE-NIDLO-REVIEW-02 aggregate refresh).
- B-133 Designer response UI — Phase 2; verify it's NOT exposed in beta.
- B-134 Review with banned word (auto-mod profanity) — Phase 2 deferral; verify no enforcement today.

### B-PROFILE / SETTINGS — (≈10 scenarios)

- B-135 View own profile → all PII visible.
- B-136 Edit profile → save button gated on dirty state.
- B-137 Avatar upload → ImageKit → cropped preview → save.
- B-138 Avatar upload mid-network drop → retry → success.
- B-139 Settings root — tile grid → designer-only tiles only visible to designers.
- B-140 T&C re-accept dialog — non-dismissible when version stale.
- B-141 T&C re-accept — accept → mutation → version updated.
- B-142 Verification documents — upload → status `pending` → admin approve → status `approved` (cross-system).
- B-143 Logout — `useLogout` clears Apollo cache + CSRF state + Zustand → no stale data on next login.
- B-144 Change phone (FE-NIDLO-PROFILE-07 ⬜) — Phase-2-deferred; verify not exposed.

### B-PWA — Offline / install (≈6 scenarios)

- B-145 Install prompt — desktop Chrome → custom card → click install → A2HS.
- B-146 Install prompt — iOS Safari → instruction sheet (QA-GAP-A-08).
- B-147 Install prompt dismissed → no re-prompt for 7 days.
- B-148 Offline page — disconnect network → navigate to a non-cached route → `/offline` page renders with "Try the home page" CTA.
- B-149 Service worker update — new build deploy → app open → reload prompt (QA-GAP-A-05).
- B-150 PWA manifest — installed app launches in standalone mode.

### B-LEGAL — Terms / Privacy / Contact / Unsubscribe (≈4 scenarios)

- B-151 /terms renders → version pinned in footer.
- B-152 /privacy renders.
- B-153 /unsubscribe with valid token → "we received your request" + CTA to preferences.
- B-154 /unsubscribe without token → manage-preferences fallback.

---

## Section C — Cross-system integration scenarios (MASTER.csv)

Multi-repo flows that need testing as integrated paths. All repo IDs cross-referenced; rows live in `qa/MASTER.csv` with `cross_repo_ref` populated.

| ID | Flow | Touches | Why integration matters |
|---|---|---|---|
| C-01 | Phone OTP signup | FE+BE | Arkesel SMS path; BE rate-limit; FE sessionStorage handoff |
| C-02 | Designer search → CTA → login redirect → blueprint | FE+BE | `useGuestGuard` redirects + post-auth resume |
| C-03 | Blueprint submit → CreateOrder → Reverb broadcast → designer dashboard refresh | FE+BE | `private-user.{designerId}` channel + `OrderCreated` event |
| C-04 | Order accept → confirmed_price set → Reverb → client toast | FE+BE | OrderStatusChanged event coalescing |
| C-05 | Pay deposit → Moolre TP14 OTP → resume → TP17 → webhook → ProcessInstantPayout listener | FE+BE | OTP step + webhook race + auto-payout |
| C-06 | Pay deposit → fallback Paystack hosted page → callback → webhook | FE+BE | Gateway-manager fallback + idempotency |
| C-07 | Webhook arrives twice (replay) → idempotent dedupe | BE | applied_event_ids dedupe |
| C-08 | Auto-payout success → designer FCM push + email | BE+FE+Notif | Notification chain ordering |
| C-09 | Order cancellation → refund → payout clawback eligibility | BE | BE-H3 partial — clawback only valid in some statuses |
| C-10 | Auto-refund of unclaimed payouts (24h) | BE | `payouts:refund-unclaimed` cron + email to client |
| C-11 | AI measurement upload → Fitscan POST `/upload_images` → measurements returned → cached on backend | FE+BE+FS | Cross-service handoff; consent gate; failure fallback |
| C-12 | Fitscan service down → `extractAiMeasurements` mutation fails → toast → fallback to manual | FE+BE+FS | Graceful degradation |
| C-13 | Fitscan returns subject_id consent flag → photo NOT shipped to Anthropic | FS | Consent default safety |
| C-14 | Right-to-be-forgotten → User soft-deleted → ImageKit media cleanup → Fitscan avatar DELETE | BE+FS | Cross-service deletion fanout |
| C-15 | Real-time message — sender FE → BE persist → Reverb broadcast → recipient FE optimistic insert + dedupe | FE+BE | private-conversation channel |
| C-16 | Push notification — BE NotificationCreated event → FCM → SW → user FE click → deep-link to /orders/[id] | BE+FE+FCM | actionUrl routing |
| C-17 | Quiet hours — BE schedules push during user's 22:00→07:00 window → FE suppresses toast → unread badge still increments | FE+BE | Frontend `isInQuietHours()` + backend respect |
| C-18 | T&C re-accept — backend bumps `legalVersions.termsVersion` → all authed users next visit fires non-dismissible dialog | FE+BE | Cross-session enforcement |
| C-19 | Verification doc upload → admin approve in Filament → designer FE notification + `is_verified` badge | FE+BE+AD | Cross-panel workflow |
| C-20 | Admin force-cancel order → refund + clawback → FCM push to both parties | BE+AD+FE | Three-way notification |
| C-21 | Designer wallet change → backend re-resolves via Paystack → FE shows correct holder name | FE+BE | Wallet impersonation guard (BE-C3) |
| C-22 | Onboarding submitted → user `onboarded_at` set → guard redirects to dashboard → recent orders empty | FE+BE | First-time user handoff |
| C-23 | Multi-tab logout — tab A logout → tab B detects → bounces to /auth/phone | FE | Storage event listener (QA-GAP-A-01) |
| C-24 | Multi-device session — phone + laptop both authed → logout on phone → laptop session survives | FE+BE | Session-per-device (cross-cutting §5) |
| C-25 | Reverb worker crash → frontend reconnect → refetch → no missed events | FE+BE | useEchoReconnect coverage |
| C-26 | DST transition — order placed at 23:30 with deadline +1d → renders correctly the next day | FE+BE | Timezone handling (failure-modes §11.5) |
| C-27 | iOS HEIC upload → ImageKit conversion → backend stores JPEG URL | FE+BE | Image-format compatibility (QA-GAP-A-14) |
| C-28 | Account merge prompt — phone account + Google with same email → "Link these accounts?" (QA-GAP-A-15) | FE+BE | Today silent; gap to expose to user |
| C-29 | Admin impersonate user → audit-log entry → return to admin session | AD+BE | Support workflow (QA-GAP-A-20) |
| C-30 | Maintenance mode toggle → all PWA tabs show banner | AD+FE+BE | Coordinated deploy (QA-GAP-A-22) |
| C-31 | Webhook DoS → 60/min/IP throttle (post-A6) → distributed attack from 1000 IPs evades — Cloudflare Phase 2 | BE | Failure-modes §3.5 residual |
| C-32 | Sentry breadcrumb chain — admin Action → backend exception → fitscan trace_id correlation | AD+BE+FS | Observability cross-link |

---

## Suggested next steps

1. **Approve gaps Section A** (25 items) — these get appended to roadmap files at CP-1 final step. If any are out-of-scope or already planned under a different ID, redirect.
2. **Section B → CP-2/CP-3** — these become QA CSV rows directly, no roadmap change needed.
3. **Section C → MASTER.csv at CP-3** — cross-system integration test rows.
4. After QA CSVs land, sweep them against this gap report once more — any new scenarios that emerge while writing rows get added back here.

## Cross-references

- [frontend/ROADMAP.md](../frontend/ROADMAP.md)
- [backend/TASKS.md](../backend/TASKS.md)
- [backend/ROADMAP_ADMIN.md](../backend/ROADMAP_ADMIN.md)
- [fitscan/TASKS.md](../fitscan/TASKS.md)
- [docs/journeys/00-cross-cutting.md](../docs/journeys/00-cross-cutting.md)
- [docs/journeys/01-client.md](../docs/journeys/01-client.md)
- [docs/journeys/05-failure-modes.md](../docs/journeys/05-failure-modes.md) — most-cited source
- [audits/frontend/99_FINDINGS.md](frontend/99_FINDINGS.md)
- [audits/backend/99_FINDINGS.md](backend/99_FINDINGS.md)
- [audits/fitscan/99_FINDINGS.md](fitscan/99_FINDINGS.md)

---

**Report version:** 1.0 — 2026-05-04
