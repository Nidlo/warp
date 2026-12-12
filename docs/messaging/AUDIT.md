# Auth and messaging audit (2026-12-12)

State of sign-in, contact verification and notifications in warp (Laravel API) and weft (Next.js PWA) before the move to email-first login and chat-app channels. There is no Flutter app. Paths are relative to each repo.

Status: **done** works as needed · **partial** exists but needs changes · **missing** not built · **conflicts** built in a way that contradicts the target.

## Sign-in

| Item | Status | File paths | Notes |
|---|---|---|---|
| Phone OTP login | done (to retire) | warp `graphql/mutations/auth.graphql`, `app/GraphQL/Mutations/RequestOtp.php`, `VerifyOtp.php`, `app/Services/Auth/OtpService.php`, `AuthService::findOrCreateByPhone` | Creates accounts by phone. Target: phone is no longer a login method; existing phone-only users get one legacy path behind `AUTH_LEGACY_PHONE_LOGIN`. |
| Email OTP login | partial | warp `RequestEmailOtp.php`, `VerifyEmailOtp.php`, `OtpService::requestEmailOtp/verifyEmailOtp`, `EmailOtpSender.php`; weft `src/app/auth/email/*`, `src/app/auth/verify/page.tsx` | Works. Code lives 300 s and locks after 3 wrong tries; target is 600 s and 5. Sends only through Resend. |
| Google sign-in | partial | warp `SocialLogin.php`, `app/Services/Auth/SocialAuthService.php`; weft `src/app/auth/phone/google-sign-in-button.tsx`, `src/providers/google-oauth-provider.tsx` | warp verifies the token audience and links an existing account only when both emails are verified. weft hides the button (`SOCIAL_LOGIN_ENABLED = false`) and does not mount the provider. |
| Apple sign-in | partial | warp `SocialAuthService.php` (JWKS, `iss`, `aud`); weft `src/app/auth/phone/phone-form.tsx` (Apple JS loader) | Same flag hides it in weft. |
| Password or magic-link login | missing (not wanted) | - | No passwords for app users. |
| Session | done | warp `AuthService::loginSession`, `config/lighthouse.php`, `app/Http/Middleware/StatefulFrontendRequests.php` | Sanctum SPA cookie; no bearer token to the PWA. |
| OTP generation | done | warp `OtpService` | `random_int`, 6 digits. |
| OTP storage | done | warp `OtpService` | sha256 hash in Redis (`otp:{channel}:{handle}`), deleted on success. |
| OTP verification | done | warp `OtpService` | `hash_equals`; atomic Lua failure counter; 15-minute lockout. |
| OTP rate limits | done | warp `RequestOtp.php`, `RequestEmailOtp.php`, `app/Providers/AppServiceProvider.php` (named limiters), `OtpService` | Three layers: resolver 3/h, `@throttle` limiters per IP and per handle, service counters. |
| Role selection and onboarding | done (keep) | weft `src/app/auth/role/page.tsx`, `src/app/(private)/onboarding/*`; warp `becomeDesigner` (invite only), `completeOnboarding`, `completeClientOnboarding` | Unchanged by this work. |
| Verified phone and email change | done | warp `RequestContactChange.php`, `ConfirmContactChange.php`, `AuthService::applyVerifiedContact`; weft `src/components/shared/verified-contact-field.tsx` | Phone code goes out by SMS today. Orphan orders and measurements are claimed only through verified contacts. |

## SMS and mail

| Item | Status | File paths | Notes |
|---|---|---|---|
| SMS gateways | done | warp `app/Services/Sms/{SmsGateway,ArkeselSmsGateway,HubtelSmsGateway,MoolreSmsGateway,NullSmsGateway,SmsGatewayResolver,SmsService}.php`, `app/Providers/SmsServiceProvider.php` | Arkesel primary, Hubtel failover by default; switchable in the admin. Credentials from system settings, then `config/services.php`. |
| Mail sending | partial | warp `app/Services/Notification/ResendMailer.php`, `MailProviderSettings.php`, `resources/views/emails/*` | Resend SDK only; no Brevo; no driver switch for login codes. |
| Outbound message log | done (keep) | warp `app/Models/OutboundMessage.php`, `app/Services/Messaging/OutboundMessageLogger.php`, `config/messaging.php` | SMS and email only, encrypted body for resend, login codes redacted, 30-day prune. Push and chat sends are not logged. |

## Notifications

| Item | Status | File paths | Notes |
|---|---|---|---|
| Notification service | partial | warp `app/Services/Notification/NotificationService.php` | Custom (not Laravel Notifications). Writes the in-app row, broadcasts `NotificationCreated`, then push, SMS (dormant users only) and email inline. No channel interface. |
| Notification types | partial | warp `app/Enums/NotificationType.php` | 13 types, no category grouping. |
| Preferences | conflicts | warp `users.notification_preferences` (jsonb), `User::wantsChannel`, `UpdateNotificationPreferences.php`, `MyNotificationPreferences.php`; weft `src/app/(private)/notifications/preferences/page.tsx` | Per type by push, SMS and email; GraphQL exposes 8 types with push and SMS only. Target is category by channel. |
| Quiet hours | partial | warp `User::isInQuietHours`, `app/Jobs/DeliverNotification.php`, `UpdateQuietHours.php`; weft same page | Deferred, not dropped. Evaluated in UTC. weft never loads the saved times into the inputs. |
| Push (FCM) | done | warp `app/Services/Notification/FcmService.php`, `app/Jobs/SendPushNotification.php`, `RegisterFcmToken.php` | One token per user. |
| Order notifications | conflicts | warp `app/Services/Order/OrderNotificationService.php` | Sends SMS straight to `SmsService`, skipping preferences and quiet hours. Uses `$order->reference`, which has no column, so texts read "order #". |
| Email composer | partial | warp `app/Services/Notification/NotificationEmailComposer.php` | No `ReviewReminder` arm; those emails throw and are skipped. |
| Delivery log per channel | missing | - | Nothing records push or chat delivery, status or cost. |
| Deep links | partial | warp `NotificationService::absolutizeUrl`, `config/app.php` (`frontend_url`) | Absolute links to the PWA; not signed, not tracked. |
| Unsubscribe | partial | warp `app/Http/Controllers/Notifications/UnsubscribeController.php`, `routes/web.php` | Signed link; changes state on GET. |
| Queue | partial | warp `config/queue.php`, `deploy/supervisor/*` | Redis with supervisor `queue:work`. Horizon is not installed. |

## Contact channels and chat apps

| Item | Status | File paths | Notes |
|---|---|---|---|
| WhatsApp | missing | - | No code or env keys. Only `wa.me` profile links. |
| Telegram | missing | - | No code or env keys. |
| Messenger and Instagram DM | missing | - | No code or env keys. |
| Contact channels table | missing | - | Email and phone live on `users`. |
| Profile social links | done | warp `app/Services/Profile/SocialLinks.php`, `designer_profiles.social_links`; weft `src/lib/utils/social-links.ts`, `src/components/profile/social-links-editor.tsx`, `src/components/designer-profile/social-links-section.tsx` | 13 platforms including instagram, tiktok, facebook, X (`twitter` key), snapchat and whatsapp, each with a public toggle. |
| Share buttons | partial | weft `src/components/shared/share-buttons.tsx`, `src/lib/utils/share-link.ts` | Profile and payment links share; portfolio items do not. |
| Webhook pattern | done (reuse) | warp `routes/api.php`, `PaystackWebhookController.php`, `PaystackService.php`, `LogWebhookThrottleTrips` | HMAC with `hash_equals`, `throttle:60,1`, provider event ids kept for idempotency. |
| Encrypted columns | done (reuse) | warp `app/Casts/EnvelopeEncrypted.php` | Used for message and outbound bodies. |

## Users table

| Item | Status | File paths | Notes |
|---|---|---|---|
| `phone` | done | warp `database/migrations/0001_01_01_000000_create_users_table.php` | varchar(20), unique, nullable. |
| `email` | done | same | unique, nullable; index is case-sensitive, lookups use `LOWER(email)`. |
| `email_verified_at`, `phone_verified_at` | done | same | |
| `google_id`, `apple_id` | done | same | unique, nullable, hidden from serialization. |
| Phone-only users (phone set, no verified email) | pending | - | Count not taken: there is no local warp `.env` or dev database. Run on staging and record the number only: `php artisan tinker --execute="echo App\Models\User::whereNotNull('phone')->whereNull('email_verified_at')->count();"` |

## Testing

| Item | Status | File paths | Notes |
|---|---|---|---|
| Test-phone bypass | missing | - | Feature tests mock `SmsService` and read the code from the message. |
| Test-email bypass | missing | - | |
| Testing-only routes (`/__testing`) | missing | - | |
| Playwright auth helpers | missing | weft `e2e/` (public specs only), `playwright.config.ts` | No `loginDirectly`, no auth project, no `test:unit` or `test:e2e:auth` scripts. |
| Seeders depending on phone login | none | warp `database/seeders/*`, `database/factories/UserFactory.php` | No seeder creates phone users; the factory gives every user a `+233` phone. |
| Test database | done | warp `.env.testing`, `phpunit.xml` | `stitchhub_testing`, separate from the dev database. |

## Rules for the new work

- WhatsApp goes through the official Meta Cloud API only. Unofficial clients (Baileys, whatsapp-web.js and similar) are not allowed.
- Webhooks verify their signature before parsing anything.
- Login codes and verification codes are hashed at rest, compared in constant time, and never logged.
