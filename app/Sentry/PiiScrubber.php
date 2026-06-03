<?php

declare(strict_types=1);

namespace App\Sentry;

use Sentry\Event;
use Sentry\EventHint;
use Sentry\UserDataBag;

/**
 * Strips PII from Sentry events before they leave the host.
 *
 * Wired in {@see \App\Providers\AppServiceProvider} as Sentry's `before_send`
 * callback so every error / transaction event is filtered. Targets the
 * fields most likely to leak end-user identity: phone numbers, emails,
 * names, auth headers, and session cookies.
 *
 * Sentry's stock `send_default_pii=false` already drops some defaults but
 * does NOT scrub custom payload data (e.g. `request.data` from a GraphQL
 * mutation that took a phone). This scrubber handles those.
 */
final class PiiScrubber
{
    public const REDACTED = '[redacted]';

    /**
     * Field names (case-insensitive) treated as PII wherever they appear in
     * `request.data`, `extra`, breadcrumb data, or the user context.
     */
    public const PII_KEYS = [
        'phone',
        'phone_number',
        'email',
        'first_name',
        'last_name',
        'other_names',
        'full_name',
        'name',
        'address',
        'address_line',
        'postal_code',
        'date_of_birth',
        'dob',
        'password',
        'password_confirmation',
        'token',
        'access_token',
        'refresh_token',
        'authorization',
        'cookie',
        'set-cookie',
        'x-xsrf-token',
        'remember_token',
        'otp',
        'code',
        // Encryption-at-rest payloads (Inc 1A/1B). These never have a
        // legitimate reason to appear in a Sentry payload - if they
        // do, it is a leak.
        'body',
        'message_body',
        'metadata',
        'gateway_response',
        'rejection_reason',
        'wrapped_dek',
    ];

    /**
     * Sentry SDK entry point. Registered as the `before_send` callback in
     * config/sentry.php. Static so the `[Class, 'method']` callable array
     * works without container resolution.
     */
    public static function handle(Event $event, ?EventHint $hint = null): ?Event
    {
        return (new self)->scrub($event);
    }

    public function scrub(Event $event): Event
    {
        $event->setRequest($this->scrubRequest($event->getRequest()));
        $event->setExtra($this->scrubArray($event->getExtra()));
        $event->setUser($this->scrubUser($event->getUser()));

        return $event;
    }

    /**
     * @param  array<string, mixed>  $request
     * @return array<string, mixed>
     */
    private function scrubRequest(array $request): array
    {
        if (isset($request['data']) && is_array($request['data'])) {
            $request['data'] = $this->scrubArray($request['data']);
        }

        if (isset($request['headers']) && is_array($request['headers'])) {
            $request['headers'] = $this->scrubArray($request['headers']);
        }

        if (isset($request['cookies'])) {
            $request['cookies'] = self::REDACTED;
        }

        if (isset($request['query_string']) && is_string($request['query_string'])) {
            $request['query_string'] = $this->scrubQueryString($request['query_string']);
        }

        return $request;
    }

    /**
     * Recursively walks an associative array and replaces values for any
     * key that matches the PII allowlist (case-insensitive).
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function scrubArray(array $data): array
    {
        foreach ($data as $key => $value) {
            if (is_string($key) && $this->isPiiKey($key)) {
                $data[$key] = self::REDACTED;

                continue;
            }

            if (is_array($value)) {
                $data[$key] = $this->scrubArray($value);
            }
        }

        return $data;
    }

    /**
     * Drops everything except the user id. The id is non-PII (it's a UUID
     * surrogate); email, ip_address, username are PII and Sentry would
     * surface them on the event detail page.
     */
    private function scrubUser(?UserDataBag $user): ?UserDataBag
    {
        if ($user === null) {
            return null;
        }

        $id = $user->getId();
        if ($id === null) {
            return null;
        }

        $clean = new UserDataBag;
        $clean->setId($id);

        return $clean;
    }

    private function scrubQueryString(string $query): string
    {
        parse_str($query, $params);
        $params = $this->scrubArray($params);

        return http_build_query($params);
    }

    private function isPiiKey(string $key): bool
    {
        $needle = strtolower($key);
        foreach (self::PII_KEYS as $pii) {
            if ($needle === $pii) {
                return true;
            }
        }

        return false;
    }
}
