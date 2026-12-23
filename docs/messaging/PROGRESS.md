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

- **Status:** done.
- **What changed:**
  - The `contact_channels` table and its API (list, disconnect, make primary).
  - A phone can be verified for free by sharing it with the Telegram bot (Phase 4) or by sending one WhatsApp message (Phase 5).
  - "Get a code instead" sends the code through the first sender in `MESSAGING_VERIFICATION_DRIVERS` that is configured and succeeds: the WhatsApp `verification_code` template, the Telegram Gateway, then SMS. If they all fail, the user sees "We couldn't send a code right now. Try again in a few minutes." Phone sign-in under the legacy flag still uses SMS only.
  - weft: Settings > "Phone & messaging apps" shows the verified phone and the connected chat apps, and offers "Connect Telegram", "Verify on WhatsApp" and "Get a code instead". While it waits for the bot or WhatsApp it polls every 3 seconds, for up to 10 minutes, and only while the screen is open. It opens only `https://t.me/` and `https://wa.me/` links from the server.
  - Client and designer onboarding have an optional "Phone" step with "Skip for now". The client's first step no longer asks for a phone.
- **Files (warp):** `database/migrations/2026_12_12_120000_create_contact_channels_table.php`, `app/Models/ContactChannel.php`, `app/Enums/ContactChannelType.php`, `graphql/{types,queries,mutations}/messaging.graphql`, `app/GraphQL/{Queries/ContactChannels,Mutations/DisconnectContactChannel,Mutations/MakePrimaryContactChannel,Types/MessagingChannelField}.php`, `app/Services/Messaging/PhoneVerification/*`, `app/Services/Auth/OtpService.php`, `app/GraphQL/Mutations/RequestContactChange.php`
- **Files (weft):** `src/components/messaging/{phone-verify-options,phone-step}.tsx`, `src/app/(private)/settings/messaging/page.tsx`, `src/app/(private)/settings/page.tsx`, `src/app/(private)/onboarding/{page,client/page,client/step-basic-info}.tsx`, `src/components/shared/onboarding-shell.tsx`, `src/lib/graphql/{queries,mutations}/messaging.ts`
- **Tests added:** `tests/Feature/Messaging/ContactChannelsTest.php`, `tests/Feature/Auth/PhoneCodeFallbackTest.php`; weft `src/components/messaging/phone-verify-options.test.tsx`, `src/app/(private)/settings/messaging/page.test.tsx`
- **Env keys used:** `MESSAGING_VERIFICATION_DRIVERS`, `TELEGRAM_GATEWAY_TOKEN` (already in `.env.example`)
- **Manual steps for Snad:**
  1. To use the Telegram Gateway, open an account at gateway.telegram.org, add funds and set `TELEGRAM_GATEWAY_TOKEN`. Leave it empty to skip that sender.
  2. The WhatsApp sender needs the approved `verification_code` authentication template (Phase 5).

## Phase 3: notification layer

- **Status:** done.
- **What changed:**
  - Preferences are stored per category (orders, payments, messages, reminders, marketing) and channel; existing choices were carried over.
  - Every opt-in and opt-out is kept in `notification_consents`, shown read-only on the admin user page.
  - All senders sit behind one channel interface (`app/Services/Messaging/Channels`).
  - Delivery runs in `DeliverNotification` on the `messaging` queue after the transaction commits: one row per channel in `delivery_logs`, with no text and no recipient. If every chosen channel fails for an order or payment message, it falls back through `MESSAGING_FALLBACK_ORDER`.
  - Push and SMS carry a signed `/n/<id>` link that marks the item read.
  - Order messages name the order (`NID-XXXXXXXX`). Linked clients hear through their own choices; walk-in clients keep the direct SMS.
  - `notificationMatrix` returns categories by channels with whether each is on and can reach the user. `setNotificationPreference` saves one cell (in-app stays on; a channel must be connected first) and records consent. `sendTestMessage` sends a test on one channel, three an hour, logged in `delivery_logs` as category `test`. The per-type `myNotificationPreferences` / `updateNotificationPreferences` API is gone.
  - The email unsubscribe link now shows a confirm page; only the POST (the page's button or a mail provider's one-click) turns email off. That POST is CSRF-exempt and still needs the signature.
  - Notification SMS end with ` Stop: <API host>/p`, a short link to the notification settings.
  - weft: Settings > Notifications is a grid of categories by In-app, Push, Email, SMS, Telegram and WhatsApp. Each switch saves on its own. Channels that aren't connected are disabled with "Connect". Below it are the connected apps (test, make primary, disconnect) and the saved quiet hours.
- **Files (warp):** `app/Enums/{NotificationCategory,ConsentSource,DeliveryStatus}.php`, `app/Models/{NotificationConsent,DeliveryLog}.php`, `app/Services/Messaging/{ConsentRecorder,DeepLink}.php`, `app/Services/Messaging/Channels/*`, `app/Services/Notification/NotificationService.php`, `app/Jobs/DeliverNotification.php`, `app/Http/Controllers/Notifications/DeepLinkController.php`, `app/Filament/Resources/DeliveryLogResource.php`, `app/Filament/Resources/UserResource/RelationManagers/NotificationConsentsRelationManager.php`, `app/Services/Order/OrderNotificationService.php`, three migrations dated 2026-12-12
- **Files (weft):** `src/components/notifications/{preference-grid,connected-channels}.tsx`, `src/app/(private)/notifications/preferences/page.tsx`, `src/providers/realtime-provider.tsx`, `src/lib/hooks/use-push-notifications.ts`
- **Tests added:** `tests/Feature/Notifications/{NotificationMatrixTest,NotificationMatrixApiTest,NotificationDispatchTest,SignedDeepLinkTest}.php`, weft `src/components/notifications/preference-grid.test.tsx`, `src/app/(private)/notifications/preferences/page.test.tsx`, `tests/Feature/Messaging/{ConsentRecordsTest,ChannelDriversTest,DeliveryLogTest}.php`, order edit and reference cases in `tests/Feature/Order/StatusNotificationTest.php`
- **Env keys used:** `MESSAGING_FALLBACK_ORDER`, `MESSAGING_DEEP_LINK_TTL_DAYS` (already in `.env.example`)
- **Manual steps for Snad:**
  1. Horizon must be running with the `messaging` supervisor before this deploys: push, email and SMS for notifications now go only through the queue. Run `sudo make deploy-configs` on each server first (Phase 1, step 4).
  2. Let the queue drain before deploying. Push jobs queued by the old code use a class that no longer exists and would fail.
  3. `APP_URL` must be the public API host, because the `/n/` and `/p` links in push and SMS point at it.
  4. Deploy warp and weft together: the old preferences API is removed, so an older weft build would show an empty settings page.

## Phase 4: Telegram bot

- **Status:** done. "Connect Telegram" is in Settings > Phone & messaging apps (Phase 2).
- **What changed:**
  - `telegram:set-webhook` points the bot at `APP_URL/api/webhooks/telegram`.
  - The webhook accepts a call only with the right `X-Telegram-Bot-Api-Secret-Token` header, and handles each update once.
  - `startTelegramLink` returns a one-time `t.me` link (ten minutes, five an hour). Pressing Start links the chat; sharing your own contact verifies the phone. Forwarded cards and numbers held by another account are refused.
  - Linked chats get `/orders`, `/order NID-XXXXXXXX`, `/help` and `/stop`; unlinked chats get only the sign-up link.
  - Telegram is a notification channel: on by default for orders and payments when it is the user's primary chat app. Blocking the bot marks the chat stopped.
  - Order references now use the last 8 characters of the id. Ids are time-ordered, so the first 8 repeated across orders created in the same minute.
- **Files (warp):** `app/Services/Telegram/{TelegramClient,TelegramException,TelegramLinkService,TelegramUpdateHandler}.php`, `app/Console/Commands/TelegramSetWebhook.php`, `app/Http/Controllers/TelegramWebhookController.php`, `app/Http/Controllers/Testing/TestingWebhookController.php`, `app/GraphQL/Mutations/StartTelegramLink.php`, `app/Services/Messaging/PhoneVerificationService.php`, `app/Services/Messaging/Channels/TelegramChannel.php`, `graphql/{types,mutations}/messaging.graphql`, `routes/{api,testing}.php`
- **Tests added:** `tests/Feature/Telegram/{TelegramClientTest,SetWebhookCommandTest,TelegramWebhookTest,TelegramConnectTest,TelegramCommandsTest}.php`, `tests/Feature/Messaging/TelegramChannelTest.php`
- **Env keys used:** `TELEGRAM_BOT_TOKEN`, `TELEGRAM_BOT_USERNAME`, `TELEGRAM_WEBHOOK_SECRET` (already in `.env.example`)
- **Manual steps for Snad:**
  1. Create the bot with @BotFather and set its name, picture and the command list (`orders`, `order`, `help`, `stop`).
  2. Set the three env keys on each server. The secret is any 32 or more random letters and digits.
  3. After each deploy that changes `APP_URL`, run `php artisan telegram:set-webhook`.

## Phase 5: WhatsApp Cloud API

- **Status:** done. "Verify on WhatsApp" is in Settings > Phone & messaging apps (Phase 2).
- **What changed:**
  - One client for the official Cloud API, sending text, templates and authentication codes. Template names, languages and categories and the per-category costs live in `config/messaging.php`.
  - `GET /api/webhooks/whatsapp` answers Meta's subscription check only for `WHATSAPP_VERIFY_TOKEN`. `POST` accepts only a valid `X-Hub-Signature-256`.
  - Delivery statuses move the delivery log forward only. Each inbound message is handled once.
  - `startWhatsappVerification` returns a `wa.me` link with `VERIFY <8 characters>` typed in (ten minutes, five an hour). Sending it verifies the number it was sent from and connects WhatsApp. Five wrong codes an hour per number are allowed.
  - `STOP` turns WhatsApp off and records consent. Numbers that aren't linked get only the sign-up link.
  - WhatsApp is a notification channel: on by default for orders and payments when it is the user's primary chat app.
    - Within 24 hours of the user's last message it sends free text.
    - After that it sends the approved template for the message type, logged with the template's cost. Types with no template fail with `template_missing` and fall back.
- **Files (warp):** `app/Services/Whatsapp/{WhatsappClient,WhatsappException,WhatsappWebhookHandler,WhatsappInboundHandler,WhatsappVerificationService}.php`, `app/Http/Controllers/WhatsappWebhookController.php`, `app/GraphQL/Mutations/StartWhatsappVerification.php`, `app/Services/Messaging/Channels/WhatsappChannel.php`, `app/Services/Messaging/Channels/OutboundMessage.php` (`templateHint`), `app/Services/Messaging/DeepLink.php` (`suffix`), `graphql/mutations/messaging.graphql`, `routes/{api,testing}.php`
- **Tests added:** `tests/Feature/Whatsapp/{WhatsappClientTest,WhatsappWebhookTest,WhatsappVerifyTest}.php`, `tests/Feature/Messaging/WhatsappChannelTest.php`
- **Env keys used:** `WHATSAPP_PHONE_NUMBER_ID`, `WHATSAPP_BUSINESS_NUMBER`, `WHATSAPP_ACCESS_TOKEN`, `WHATSAPP_APP_SECRET`, `WHATSAPP_VERIFY_TOKEN`, `WHATSAPP_GRAPH_VERSION`, `WHATSAPP_COST_*` (already in `.env.example`)
- **Manual steps for Snad:**
  1. In Meta Business: create the app, the WhatsApp Business Account and the phone number. Make a permanent system-user token with `whatsapp_business_messaging`.
  2. Submit the utility templates `order_accepted`, `order_stage_changed`, `order_ready`, `payment_received` and `deadline_reminder`. Each has one body variable `{{1}}` (the whole update text) and one URL button `https://<API host>/n/{{1}}`. Also submit the authentication template `verification_code` with a copy-code button. If Meta approves a different name, change it in `config/messaging.php`.
  3. In the app's WhatsApp settings, set the callback URL to `https://<API host>/api/webhooks/whatsapp` with `WHATSAPP_VERIFY_TOKEN`, then subscribe to `messages`.
  4. Set the env keys on each server.

## Phase 6: designer "Send update on WhatsApp"

- **Status:** done.
- **What changed:**
  - `Order.clientWhatsappNumber` gives the order's designer, and nobody else, the client's number as digits. For a walk-in client it is the phone on the order. For a linked client it is their phone only when it is verified and they take order updates on WhatsApp.
  - `logManualWhatsappSend` logs each tap in `delivery_logs` as `whatsapp_manual`, cost 0. Walk-in taps have no user, so `delivery_logs.user_id` is now nullable. Limited to 30 an hour per designer.
  - weft: the designer's order page has "Send update on WhatsApp". It opens their own WhatsApp with "Hi <name>, your Nidlo order NID-XXXXXXXX is now <status>. Track it here: <link>" typed in. The order header now shows the same `NID-` reference as messages.
- **Files (warp):** `app/GraphQL/Types/OrderWhatsappField.php`, `app/GraphQL/Mutations/LogManualWhatsappSend.php`, `database/migrations/2026_12_13_090000_make_delivery_logs_user_id_nullable.php`, `graphql/{types,mutations}/order.graphql`
- **Files (weft):** `src/components/order/whatsapp-update-button.tsx`, `src/lib/utils/{share-link,order}.ts`, `src/app/(private)/orders/[id]/page.tsx`
- **Tests added:** `tests/Feature/Order/ClientWhatsappNumberTest.php`; weft `src/components/order/whatsapp-update-button.test.tsx`, `src/lib/utils/share-link.test.ts`
- **Manual steps for Snad:** run `php artisan migrate` on each server.

## Phase 7: social links on profiles

- **Status:** done.
- **What changed:**
  - The social fields (Instagram, TikTok, Facebook, X, Snapchat, WhatsApp) and their profile icons were already in place.
  - weft: a portfolio piece opened on a designer's page has WhatsApp, Copy Link and share-sheet buttons for that piece. The link is `/designer/<slug>?item=<public_id>`, and opening it shows the same piece.
- **Files (weft):** `src/app/designer/[slug]/{page,designer-profile-view}.tsx`, `src/components/shared/share-buttons.tsx` (`message`), `src/components/ui/image-lightbox.tsx` (`actions`)
- **Tests added:** weft `src/app/designer/[slug]/designer-profile-view.test.tsx` (two cases)

## Later (flags only)

- **Status:** done (flags and interfaces only; nothing runs and nothing is bound).
- **Files (warp):** `app/Services/Messaging/Later/{EmbeddedSignupProvider,InboxProvider,FlowHandler}.php`
- **Tests added:** none (no behaviour)
- **Env keys used:** `FEATURE_WHATSAPP_COEXISTENCE`, `FEATURE_META_INBOX`, `FEATURE_WHATSAPP_FLOWS` (all `false`, already in `.env.example`)
- **What each needs before it can start:**
  1. `EmbeddedSignupProvider` (`FEATURE_WHATSAPP_COEXISTENCE`): designers send updates from their own WhatsApp Business number through Embedded Signup v4. Nidlo must be an approved Meta Tech Provider; each designer adds a payment method in Meta; throughput is 20 messages a second per number.
  2. `InboxProvider` (`FEATURE_META_INBOX`): Messenger and Instagram DMs in one inbox. Replies are allowed within 24 hours of the last message; after that only through the human-agent path. Needs the page and Instagram account linked to the Meta app with messaging permissions approved.
  3. `FlowHandler` (`FEATURE_WHATSAPP_FLOWS`): WhatsApp Flows screens, starting with an AI support agent that can act in the chat. Needs Flows enabled on the WhatsApp Business Account and a Flow endpoint key pair.

## End-to-end tests

- **Status:** done.
- **What changed:** the `auth` e2e group covers phone verification through Telegram and through WhatsApp, a notification choice surviving a reload, and an order update reaching the bell and opening the order, both from the list and from its `/n/` link. It passes twice in a row.
- **Files (warp):** `routes/testing.php` (`/__testing/notify`, `/__testing/reset`), `app/Http/Controllers/Testing/{TestingNotificationController,TestingAuthController,TestingWebhookController}.php`. The webhook test routes answer the bot's replies locally, so no run reaches Telegram or Meta.
- **Files (weft):** `playwright.config.ts` (`auth-setup` project), `e2e/setup/reset.setup.ts`, `e2e/helpers/messaging.ts`, `e2e/auth/add-phone-{telegram,whatsapp}.spec.ts`, `e2e/notifications/{preferences,deep-link}.spec.ts`, `e2e/README.md`
- **Tests added:** `tests/Feature/Testing/TestingRoutesTest.php` (notify and reset cases)
- **Running them:** seed the testing database (`php artisan migrate --seed --env=testing`) and serve warp with `CACHE_STORE=file`, as in `weft/e2e/README.md`. The warp test suite empties the testing database, so seed again after running it.

## Manual steps before shipping

In this order, on staging first, then production:

1. Set `AUTH_LEGACY_PHONE_LOGIN=true` in the server `.env`, so phone-only accounts can still sign in.
2. Run `sudo make deploy-configs` once, so supervisor runs Horizon with the `messaging` queue. Let the old queue drain before deploying.
3. Deploy warp and weft together (the old notification preferences API is gone), then run `php artisan migrate`.
4. Check `APP_URL` is the public API host: the `/n/` and `/p` links in push, SMS and WhatsApp point at it.
5. Telegram: create the bot with @BotFather, set its name, picture and commands (`orders`, `order`, `help`, `stop`), set `TELEGRAM_BOT_TOKEN`, `TELEGRAM_BOT_USERNAME` and `TELEGRAM_WEBHOOK_SECRET`, then run `php artisan telegram:set-webhook`.
6. WhatsApp: in Meta Business, set up the WhatsApp Business Account, the phone number id and a permanent system-user token. Set the callback URL `https://<API host>/api/webhooks/whatsapp` with `WHATSAPP_VERIFY_TOKEN`, subscribe to `messages`, and submit the 6 templates (Phase 5). Set the `WHATSAPP_*` keys.
7. If `MAIL_DRIVER_OTP=brevo`, set `BREVO_API_KEY` and verify the sender address in Brevo.
8. Optional: open a Telegram Gateway account and set `TELEGRAM_GATEWAY_TOKEN` for the "Get a code instead" fallback.
9. Run the phone-only count (Phase 0, command in AUDIT.md) each week. When it reaches 0, set `AUTH_LEGACY_PHONE_LOGIN=false` and run `php artisan config:cache`.
