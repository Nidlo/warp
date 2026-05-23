<?php

declare(strict_types=1);

namespace App\Services\Profile;

/**
 * Off-platform link catalog for the designer profile. Drives the FE
 * editor, the public-profile renderer, and the server-side normalizer
 * that turns "@adwoa" or "adwoa" or "https://instagram.com/adwoa" into
 * the canonical stored handle / URL.
 *
 * Storage shape (in `designer_profiles.social_links` JSONB):
 *
 *     {
 *       "instagram": {"value": "adwoa",                "public": true},
 *       "tiktok":    {"value": "adwoastudio",          "public": false},
 *       "website":   {"value": "https://example.com",  "public": true}
 *     }
 *
 * Missing key or empty `value` = link not provided. `public` defaults
 * to false (privacy-first); the designer opts each one in.
 */
final class SocialLinks
{
    /**
     * Catalog of supported platforms in display order. Each entry has:
     *  - host_patterns: prefixes that should be stripped if a designer
     *    pastes the full URL (so we always store the bare handle)
     *  - is_url: true for the website platform (handle = the URL itself)
     *  - is_phone: true for whatsapp (handle = digits only)
     *
     * @var array<string, array{
     *     host_patterns: list<string>,
     *     is_url?: bool,
     *     is_phone?: bool,
     * }>
     */
    private const PLATFORMS = [
        'website' => [
            'host_patterns' => [],
            'is_url' => true,
        ],
        'instagram' => [
            'host_patterns' => ['instagram.com/', 'www.instagram.com/'],
        ],
        'tiktok' => [
            'host_patterns' => ['tiktok.com/@', 'www.tiktok.com/@', 'tiktok.com/', 'www.tiktok.com/'],
        ],
        'facebook' => [
            'host_patterns' => ['facebook.com/', 'www.facebook.com/', 'm.facebook.com/'],
        ],
        'twitter' => [
            'host_patterns' => ['x.com/', 'www.x.com/', 'twitter.com/', 'www.twitter.com/'],
        ],
        'youtube' => [
            'host_patterns' => ['youtube.com/@', 'www.youtube.com/@', 'youtube.com/c/', 'youtube.com/'],
        ],
        'linkedin' => [
            'host_patterns' => ['linkedin.com/in/', 'www.linkedin.com/in/', 'linkedin.com/company/'],
        ],
        'pinterest' => [
            'host_patterns' => ['pinterest.com/', 'www.pinterest.com/'],
        ],
        'snapchat' => [
            'host_patterns' => ['snapchat.com/add/', 'www.snapchat.com/add/'],
        ],
        'whatsapp' => [
            'host_patterns' => ['wa.me/', 'api.whatsapp.com/send?phone='],
            'is_phone' => true,
        ],
        'behance' => [
            'host_patterns' => ['behance.net/', 'www.behance.net/'],
        ],
        'dribbble' => [
            'host_patterns' => ['dribbble.com/', 'www.dribbble.com/'],
        ],
        'threads' => [
            'host_patterns' => ['threads.net/@', 'www.threads.net/@', 'threads.net/'],
        ],
    ];

    /**
     * Platform keys in display order, for the FE editor + public render.
     *
     * @return list<string>
     */
    public static function platforms(): array
    {
        return array_keys(self::PLATFORMS);
    }

    /**
     * Normalize an incoming social_links map into the canonical storage
     * shape. Unknown platform keys are dropped silently (FE can't smuggle
     * arbitrary JSON into the column). Empty / unparseable values become
     * "not provided" (the platform key is omitted entirely). Each entry
     * is coerced to {value: string, public: bool}.
     *
     * @param  array<string, mixed>  $incoming
     * @return array<string, array{value: string, public: bool}>
     */
    public static function normalize(array $incoming): array
    {
        $clean = [];

        foreach (self::PLATFORMS as $platform => $config) {
            if (! array_key_exists($platform, $incoming)) {
                continue;
            }
            $raw = $incoming[$platform];
            if ($raw === null) {
                continue;
            }

            // Accept the new shape {value, public} OR the legacy bare-
            // string shape "@adwoa": coerce both to {value, public}.
            if (is_string($raw)) {
                $value = $raw;
                $public = false;
            } elseif (is_array($raw)) {
                $value = isset($raw['value']) && is_string($raw['value']) ? $raw['value'] : '';
                $public = isset($raw['public']) ? (bool) $raw['public'] : false;
            } else {
                continue;
            }

            $cleanedValue = self::normalizeValue($value, $config);
            if ($cleanedValue === '') {
                continue;
            }

            $clean[$platform] = [
                'value' => $cleanedValue,
                'public' => $public,
            ];
        }

        return $clean;
    }

    /**
     * Build a renderable public URL for a stored handle. Returns null
     * when the handle is empty (caller can then skip the row).
     */
    public static function publicUrl(string $platform, string $value): ?string
    {
        $value = trim($value);
        if ($value === '') {
            return null;
        }

        return match ($platform) {
            'website' => self::ensureScheme($value),
            'instagram' => 'https://instagram.com/'.$value,
            'tiktok' => 'https://tiktok.com/@'.$value,
            'facebook' => 'https://facebook.com/'.$value,
            'twitter' => 'https://x.com/'.$value,
            'youtube' => 'https://youtube.com/@'.$value,
            'linkedin' => 'https://linkedin.com/in/'.$value,
            'pinterest' => 'https://pinterest.com/'.$value,
            'snapchat' => 'https://snapchat.com/add/'.$value,
            'whatsapp' => 'https://wa.me/'.$value,
            'behance' => 'https://behance.net/'.$value,
            'dribbble' => 'https://dribbble.com/'.$value,
            'threads' => 'https://threads.net/@'.$value,
            default => null,
        };
    }

    /**
     * @param  array{host_patterns: list<string>, is_url?: bool, is_phone?: bool}  $config
     */
    private static function normalizeValue(string $value, array $config): string
    {
        $value = trim($value);
        if ($value === '') {
            return '';
        }

        if (! empty($config['is_url'])) {
            return self::ensureScheme($value);
        }

        // Strip scheme and any matching host prefix, then strip a leading
        // '@', then anything from the first slash onwards (so a pasted
        // "instagram.com/adwoa/photos/123" becomes "adwoa").
        $without = preg_replace('#^https?://#i', '', $value) ?? $value;
        foreach ($config['host_patterns'] as $prefix) {
            if (str_starts_with(strtolower($without), strtolower($prefix))) {
                $without = substr($without, strlen($prefix));
                break;
            }
        }
        $without = ltrim($without, '@');
        $without = explode('/', $without)[0];
        $without = explode('?', $without)[0];
        $without = trim($without);

        if (! empty($config['is_phone'])) {
            $digits = preg_replace('/\D+/', '', $without) ?? '';

            return strlen($digits) >= 7 ? $digits : '';
        }

        return $without;
    }

    private static function ensureScheme(string $url): string
    {
        $url = trim($url);
        if ($url === '') {
            return '';
        }
        if (preg_match('#^https?://#i', $url)) {
            return $url;
        }

        return 'https://'.ltrim($url, '/');
    }
}
