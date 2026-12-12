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

- **Status:** done
- **Files (warp):** `config/auth.php` (`otp` block), `config/mail.php`, `config/services.php`, `config/messaging.php`, `app/Services/Auth/{OtpService,EmailOtpSender,AuthService,SocialAuthService}.php`, `app/Services/Mail/{MailChannel,BrevoMailer}.php`, `app/Services/Notification/ResendMailer.php`, `app/GraphQL/Mutations/{RequestOtp,VerifyOtp}.php`, `app/GraphQL/Queries/AuthOptions.php`, `app/GraphQL/Types/AuthPayloadField.php`, `graphql/{types,queries}/auth.graphql`, `routes/testing.php`, `app/Http/Controllers/Testing/TestingAuthController.php`, Horizon (`config/horizon.php`, `app/Providers/HorizonServiceProvider.php`, `deploy/supervisor/nidlo-queue-*.conf`, `Makefile`, `docs/deploy-runbook.md`)
- **Files (weft):** `src/app/auth/{page,sign-in-options,apple-sign-in,google-sign-in-button}.tsx`, `src/app/auth/add-email/*`, `src/app/auth/phone/*` (legacy only), `src/lib/hooks/use-auth-guard.ts`, `src/lib/utils/safe-next.ts`, `src/lib/graphql/error-code.ts` (`serverErrorMessage`), `playwright.config.ts`, `e2e/helpers/auth.ts`, `e2e/auth/*`
- **Tests added:** warp `tests/Feature/{Messaging/MessagingConfigTest,Admin/HorizonAccessTest,Testing/TestingRoutesTest,Mail/OtpMailDriverTest,Auth/TestEmailDomainTest,Auth/LegacyPhoneLoginTest}.php` plus email OTP limits in `EmailOtpTest`; weft `src/app/auth/page.test.tsx`, `src/app/auth/add-email/page.test.tsx`, guard and verify cases; e2e `e2e/auth/{login-directly,email-signup,legacy-phone}.spec.ts`
- **Env keys added:** `AUTH_LEGACY_PHONE_LOGIN`, `TEST_EMAIL_DOMAIN`, `TEST_OTP_CODE`, `MAIL_DRIVER_OTP`, `BREVO_API_KEY`, plus every messaging key (see `.env.example`)
- **Manual steps for Snad:**
  1. Set `AUTH_LEGACY_PHONE_LOGIN=true` on staging and production before deploying.
  2. Set `NEXT_PUBLIC_GOOGLE_CLIENT_ID` and `NEXT_PUBLIC_APPLE_CLIENT_ID` in weft, and `GOOGLE_CLIENT_ID` / `APPLE_CLIENT_ID` in warp (sign-in fails closed without them).
  3. For Brevo, set `MAIL_DRIVER_OTP=brevo` and `BREVO_API_KEY`; the sender address must be verified in Brevo.
  4. After deploying, run `sudo make deploy-configs` once on each server, so supervisor runs Horizon instead of `queue:work`.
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
