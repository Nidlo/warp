# Auth and messaging progress

One section per phase. Each lists status, files changed, tests added, env keys added and manual steps. Repos: warp (API) and weft (PWA), branch `dev-snad`.

Status: not started · in progress · done.

## Phase 0: audit

- **Status:** done
- **Files:** `docs/messaging/AUDIT.md`, `docs/messaging/PROGRESS.md`
- **Tests:** none (docs)
- **Env keys:** none
- **Manual steps:** run the phone-only count on staging and note the number here (command in AUDIT.md).

## Phase 1: email, Google and Apple login

- **Status:** in progress
- **Before deploying this phase:** set `AUTH_LEGACY_PHONE_LOGIN=true` in the staging and production `.env`. The default is `false`, which ends phone sign-in at once and would lock out every phone-only account.
- **Turning off phone login:** set `AUTH_LEGACY_PHONE_LOGIN=false`, then run `php artisan config:cache`. Do it once the phone-only count reaches 0.
- **Behaviour while the flag is on:** only an existing account with a phone and no verified email gets a code. An unknown number gets the same "code sent" answer with no SMS, and no account is ever created by phone. After a phone sign-in the app asks for an email; once it is verified, phone sign-in is refused for that number.

## Phase 2: contact channels and phone verification

- **Status:** not started

## Phase 3: notification layer

- **Status:** not started

## Phase 4: Telegram bot

- **Status:** not started

## Phase 5: WhatsApp Cloud API

- **Status:** not started

## Phase 6: designer "Send update on WhatsApp"

- **Status:** not started

## Phase 7: social links on profiles

- **Status:** not started (fields and profile icons already built; portfolio sharing remains)

## Later (flags only)

- **Status:** not started
