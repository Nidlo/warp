<?php

declare(strict_types=1);

namespace App\Providers;

use App\Console\Commands\MakeFilamentUserCommand;
use App\Models\User;
use App\Policies\RolePolicy;
use App\Services\Auth\EmailOtpSender;
use App\Services\Auth\PhoneValidationService;
use App\Services\Mail\BrevoMailer;
use App\Services\Mail\MailChannel;
use App\Services\Media\ImageKitService;
use App\Services\Messaging\Channels\EmailChannel;
use App\Services\Notification\FcmService;
use App\Services\Notification\ResendMailer;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use ImageKit\ImageKit;
use Kreait\Firebase\Contract\Messaging;
use Spatie\Permission\Models\Role;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->when(EmailOtpSender::class)
            ->needs(MailChannel::class)
            ->give(fn (): MailChannel => config('mail.otp_driver') === 'brevo'
                ? $this->app->make(BrevoMailer::class)
                : $this->app->make(ResendMailer::class));

        $this->app->when(EmailChannel::class)
            ->needs(MailChannel::class)
            ->give(fn (): MailChannel => $this->app->make(ResendMailer::class));

        $this->app->singleton(FcmService::class, function (): FcmService {
            try {
                $messaging = app(Messaging::class);
            } catch (\Throwable) {
                // Firebase not configured - FcmService will gracefully skip sends
                $messaging = null;
            }

            return new FcmService($messaging);
        });

        $this->app->singleton(ImageKitService::class, function (): ImageKitService {
            $publicKey = config('imagekit.public_key');
            $privateKey = config('imagekit.private_key');
            $urlEndpoint = config('imagekit.url_endpoint');

            if (empty($publicKey) || empty($privateKey)) {
                // Return service with null SDK - uploads will fail gracefully in dev
                return new ImageKitService(null);
            }

            $imageKit = new ImageKit($publicKey, $privateKey, $urlEndpoint);

            return new ImageKitService($imageKit);
        });

        // Encryption KEK provider. Driver-class map lives in
        // config/encryption.php so swapping to KMS / Vault later is
        // one config change. Providers receive their constructor args
        // explicitly from config so they never read env() at runtime.
        $this->app->singleton(\App\Services\Security\KekProvider::class, function () {
            $driver = config('encryption.driver', 'app_key');
            $map = config('encryption.drivers', []);
            $class = $map[$driver] ?? null;
            if ($class === null) {
                throw new \RuntimeException("encryption: unknown KEK driver '{$driver}'");
            }
            if ($class === \App\Services\Security\AppKeyKekProvider::class) {
                return new \App\Services\Security\AppKeyKekProvider((string) config('app.key'));
            }
            if ($class === \App\Services\Security\FileKekProvider::class) {
                return new \App\Services\Security\FileKekProvider((string) config('encryption.kek_file_path'));
            }

            return $this->app->make($class);
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // QA-BE-SEC-019 - N+1 detector on every non-prod env. Fails fast
        // in tests / dev when an iterable accesses a relationship that
        // wasn't eager-loaded; production keeps lazy-loading on so a
        // missed `with(...)` doesn't 500 a real user. Sentry still
        // catches anything that slips through in prod.
        Model::preventLazyLoading(! app()->isProduction());

        // super-admin bypasses all permission checks
        Gate::before(function (User $user, string $ability): ?bool {
            return $user->hasRole('super-admin') ? true : null;
        });

        // Spatie\Permission\Models\Role lives outside App\Models, so Laravel's
        // policy auto-discovery can't map it to App\Policies\RolePolicy.
        Gate::policy(Role::class, RolePolicy::class);

        // Override Filament's make:filament-user with our role-prompting variant.
        if ($this->app->runningInConsole()) {
            $this->commands([MakeFilamentUserCommand::class]);
        }

        // QA-AD-OPS-003 - Panel-wide 60/min/IP throttle for /admin/*. Sensitive
        // Actions (refund, payout-retry, hard-delete, etc.) inherit this limit;
        // they don't need a tighter per-Action throttle because Policy + super-
        // admin gating already filters callers. Login throttle is separate
        // (Filament's built-in $this->rateLimit(5) on Login::authenticate).
        RateLimiter::for('admin-panel', fn (Request $request) => Limit::perMinute(60)->by(
            $request->user()?->getAuthIdentifier() ?? $request->ip(),
        ));

        // paymentLinkByToken is an UNAUTHENTICATED query (Slice 3a) - clients
        // can land on /pay/<token> without an app account. The throttle keys
        // off the token AND the IP: 60 lookups/min/IP keeps the endpoint
        // affordable, and 30 lookups/hour/token blocks token enumeration
        // (an attacker scanning random tokens hits the IP cap fast, but
        // even if they pivot IPs the per-token cap blocks them on any
        // single guessed token).
        RateLimiter::for('payment-link-lookup', function (Request $request): array {
            $limits = [Limit::perMinute(60)->by('plink-ip:'.$request->ip())];

            $token = self::tokenArg($request);
            if ($token !== null) {
                $limits[] = Limit::perHour(30)->by('plink-token:'.$token);
            }

            return $limits;
        });

        // initiatePaymentByLink is the matching UNAUTHENTICATED mutation
        // (Slice 3b). Pay-attempts are an order of magnitude rarer than
        // lookups, and each one costs a gateway round-trip + maybe SMS
        // OTP - so the caps are tighter: 10/hour/token (a single user
        // shouldn't need that many retries) and 30/hour/IP (anti-spray
        // ceiling for shared CGNAT pools).
        RateLimiter::for('payment-link-initiate', function (Request $request): array {
            $limits = [Limit::perHour(30)->by('plink-init-ip:'.$request->ip())];

            $token = self::tokenArgFromInput($request);
            if ($token !== null) {
                $limits[] = Limit::perHour(10)->by('plink-init-token:'.$token);
            }

            return $limits;
        });

        // verifyPaymentLinkPayment is the post-checkout verify the FE
        // /pay/{token}/done page calls when the gateway redirects the
        // browser back with a ?reference= query param. It's a single
        // hit per successful payment in the happy path but the FE may
        // double-fire on a rerender, so 20/hour/token is comfortable
        // without exposing the gateway-verify endpoint to spam.
        RateLimiter::for('payment-link-verify', function (Request $request): array {
            $limits = [Limit::perHour(60)->by('plink-verify-ip:'.$request->ip())];

            $token = self::tokenArgFromInput($request);
            if ($token !== null) {
                $limits[] = Limit::perHour(20)->by('plink-verify-token:'.$token);
            }

            return $limits;
        });

        $this->registerAuthRateLimiters();
    }

    /**
     * Pull the `token` variable off a GraphQL paymentLinkByToken request.
     * Apollo always sends operationName + variables; bare inline queries
     * (curl debugging only) fall through to the IP-only limit.
     */
    private static function tokenArg(Request $request): ?string
    {
        $token = $request->input('variables.token');

        return is_string($token) && $token !== '' ? $token : null;
    }

    /**
     * Same idea but for mutations that wrap the token inside an input
     * object: `variables.input.token`.
     */
    private static function tokenArgFromInput(Request $request): ?string
    {
        $token = $request->input('variables.input.token');

        return is_string($token) && $token !== '' ? $token : null;
    }

    /**
     * CGNAT-safe auth limiters (BE-NIDLO-AUTH-RL-01).
     *
     * Ghana's mobile carriers (MTN / Telecel / AT) run carrier-grade NAT:
     * thousands of unrelated subscribers egress through a tiny pool of
     * public IPs. Lighthouse's bare `@throttle` keys purely on
     * `$request->ip()`, so one user tripping a low IP limit locks out
     * everyone else on that NAT pool - the exact bug reported in the field
     * ("different phone, same IP, still restricted").
     *
     * Each named limiter returns an ARRAY of Limits: a TIGHT
     * phone/identity-keyed limit (the binding constraint a real user
     * feels) plus a LOOSE IP-keyed backstop set high enough that a shared
     * NAT pool never reaches it under legitimate use, while a single IP
     * spraying thousands of distinct phones (SMS-bomb / brute-force) is
     * still stopped. Lighthouse evaluates every Limit and all must pass.
     *
     * GraphQL variables arrive at `variables.<name>` (Apollo always sends
     * the operationName + variables form). When the identity arg is
     * absent - hand-crafted inline-query clients only, never the PWA - we
     * fall back to the loose IP backstop alone so weird clients still get
     * some protection without ever gating real app users by IP.
     */
    private function registerAuthRateLimiters(): void
    {
        // requestOtp: per-phone 3/hr is enforced earlier in the
        // RequestOtp resolver (BE-H7) and emits the friendly message -
        // this phone limit (5/hr) is defence-in-depth, and the 100/hr
        // IP backstop is the anti-spray ceiling (one IP can't blast OTPs
        // across many phones to burn SMS budget).
        RateLimiter::for('otp-request', function (Request $request): array {
            $limits = [Limit::perHour(100)->by('otp-req:ip:'.$request->ip())];

            $phone = self::normalizedPhone($request);
            if ($phone !== null) {
                $limits[] = Limit::perHour(5)->by('otp-req:phone:'.$phone);
            }

            return $limits;
        });

        // verifyOtp: the real per-phone gate is OtpService's failed-
        // attempt lockout (3 wrong codes -> 15min). 20 verify calls per
        // phone / 15min is generous (legit users do <=3). 150/IP/15min
        // is the anti-brute-force-spray backstop.
        RateLimiter::for('otp-verify', function (Request $request): array {
            $limits = [Limit::perMinutes(15, 150)->by('otp-vfy:ip:'.$request->ip())];

            $phone = self::normalizedPhone($request);
            if ($phone !== null) {
                $limits[] = Limit::perMinutes(15, 20)->by('otp-vfy:phone:'.$phone);
            }

            return $limits;
        });

        // requestEmailOtp: same structure as the phone path. The
        // per-email 3/hr is enforced earlier in RequestEmailOtp itself
        // and emits the friendly message; this 5/hr limiter is
        // defence-in-depth, and the 100/hr IP backstop is the anti-
        // spray ceiling (one IP can't blast OTPs across many emails
        // to fold us into spam in many inboxes).
        RateLimiter::for('email-otp-request', function (Request $request): array {
            $limits = [Limit::perHour(100)->by('email-otp-req:ip:'.$request->ip())];

            $email = self::normalizedEmail($request);
            if ($email !== null) {
                $limits[] = Limit::perHour(5)->by('email-otp-req:email:'.$email);
            }

            return $limits;
        });

        // verifyEmailOtp: the real per-email gate is OtpService's
        // failed-attempt lockout (3 wrong codes -> 15min). 20 verify
        // calls per email / 15min is generous (legit users do <=3).
        // 150/IP/15min is the anti-brute-force-spray backstop.
        RateLimiter::for('email-otp-verify', function (Request $request): array {
            $limits = [Limit::perMinutes(15, 150)->by('email-otp-vfy:ip:'.$request->ip())];

            $email = self::normalizedEmail($request);
            if ($email !== null) {
                $limits[] = Limit::perMinutes(15, 20)->by('email-otp-vfy:email:'.$email);
            }

            return $limits;
        });

        // socialLogin: no phone yet. The Google/Apple ID token is
        // effectively single-use and distinct per sign-in, so keying on
        // hash(provider+token) makes abuse = token replay while legit
        // distinct-token logins sail through. 60/IP/hr loose backstop.
        RateLimiter::for('social-login', function (Request $request): array {
            $limits = [Limit::perHour(60)->by('social:ip:'.$request->ip())];

            $provider = (string) $request->input('variables.provider', '');
            $token = (string) $request->input('variables.token', '');
            if ($provider !== '' && $token !== '') {
                $limits[] = Limit::perHour(10)->by(
                    'social:tok:'.hash('sha256', $provider.'|'.$token),
                );
            }

            return $limits;
        });

        // restoreAccount: session-marker gated (verifyOtp sets the
        // pendingRestore marker), so the session id is the natural
        // per-user key. Low traffic; a single 60/IP/15min loose backstop
        // covers the no-session edge.
        RateLimiter::for('account-restore', function (Request $request): array {
            $limits = [Limit::perMinutes(15, 60)->by('restore:ip:'.$request->ip())];

            $sessionId = $request->hasSession() ? $request->session()->getId() : null;
            if ($sessionId !== null && $sessionId !== '') {
                $limits[] = Limit::perMinutes(15, 10)->by('restore:sess:'.$sessionId);
            }

            return $limits;
        });
    }

    /**
     * Pull the GraphQL `phone` variable off the HTTP request and run it
     * through the same normaliser the OTP resolver uses, so the limiter
     * bucket matches regardless of how the caller formatted the number
     * (0557..., +233557..., 233557...). Returns null when absent/blank.
     */
    private static function normalizedPhone(Request $request): ?string
    {
        $raw = $request->input('variables.phone');
        if (! is_string($raw) || trim($raw) === '') {
            return null;
        }

        return PhoneValidationService::normalize(trim($raw));
    }

    /**
     * Email twin of normalizedPhone: pull the GraphQL `email` variable
     * off the request and lowercase it so the limiter bucket matches
     * regardless of how the caller cased the address. Returns null
     * when absent/blank or when the input isn't a syntactically valid
     * email (limiter buckets should never key on garbage).
     */
    private static function normalizedEmail(Request $request): ?string
    {
        $raw = $request->input('variables.email');
        if (! is_string($raw) || trim($raw) === '') {
            return null;
        }
        $trimmed = trim($raw);
        if (filter_var($trimmed, FILTER_VALIDATE_EMAIL) === false) {
            return null;
        }

        return mb_strtolower($trimmed);
    }
}
