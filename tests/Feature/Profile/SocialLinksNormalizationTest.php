<?php

declare(strict_types=1);

use App\Models\DesignerProfile;
use App\Models\User;
use App\Services\Profile\ProfileService;
use App\Services\Profile\SocialLinks;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('strips @ and pasted URL prefixes from handle-style platforms', function () {
    $clean = SocialLinks::normalize([
        'instagram' => ['value' => '@adwoa', 'public' => true],
        'tiktok' => ['value' => 'https://www.tiktok.com/@adwoastudio', 'public' => false],
        'twitter' => ['value' => 'x.com/adwoa', 'public' => true],
        'linkedin' => ['value' => 'https://linkedin.com/in/adwoa-boateng', 'public' => false],
    ]);

    expect($clean['instagram'])->toBe(['value' => 'adwoa', 'public' => true])
        ->and($clean['tiktok'])->toBe(['value' => 'adwoastudio', 'public' => false])
        ->and($clean['twitter'])->toBe(['value' => 'adwoa', 'public' => true])
        ->and($clean['linkedin'])->toBe(['value' => 'adwoa-boateng', 'public' => false]);
});

it('keeps the website URL but adds https when the scheme is missing', function () {
    $clean = SocialLinks::normalize([
        'website' => ['value' => 'adwoastudio.com', 'public' => true],
    ]);

    expect($clean['website'])->toBe([
        'value' => 'https://adwoastudio.com',
        'public' => true,
    ]);
});

it('preserves an already-correct https URL on the website field', function () {
    $clean = SocialLinks::normalize([
        'website' => ['value' => 'https://adwoastudio.com/portfolio', 'public' => true],
    ]);

    expect($clean['website']['value'])->toBe('https://adwoastudio.com/portfolio');
});

it('reduces a WhatsApp link or formatted number to digits only', function () {
    $clean = SocialLinks::normalize([
        'whatsapp' => ['value' => '+233 24 555 0101', 'public' => true],
    ]);

    expect($clean['whatsapp']['value'])->toBe('233245550101');
});

it('drops an empty value entirely (link not provided)', function () {
    $clean = SocialLinks::normalize([
        'instagram' => ['value' => '', 'public' => true],
        'tiktok' => ['value' => '   ', 'public' => true],
    ]);

    expect($clean)->toBe([]);
});

it('drops unknown platform keys silently', function () {
    $clean = SocialLinks::normalize([
        'mastodon' => ['value' => '@adwoa@example.social', 'public' => true],
        'instagram' => ['value' => 'adwoa', 'public' => true],
    ]);

    expect($clean)->toHaveKey('instagram')
        ->and($clean)->not->toHaveKey('mastodon');
});

it('defaults public to false when the FE omits the flag (privacy-first)', function () {
    $clean = SocialLinks::normalize([
        'instagram' => ['value' => 'adwoa'],
    ]);

    expect($clean['instagram'])->toBe(['value' => 'adwoa', 'public' => false]);
});

it('accepts a legacy bare-string shape and defaults public to false', function () {
    $clean = SocialLinks::normalize([
        'instagram' => '@adwoa',
    ]);

    expect($clean['instagram'])->toBe(['value' => 'adwoa', 'public' => false]);
});

it('persists normalized social_links through the updateProfile mutation surface', function () {
    $user = User::factory()->designer()->create();
    DesignerProfile::factory()->create(['user_id' => $user->id]);

    $profile = app(ProfileService::class)->updateProfile($user, [
        'social_links' => [
            'instagram' => ['value' => '@adwoa', 'public' => true],
            'tiktok' => ['value' => 'https://tiktok.com/@adwoastudio', 'public' => false],
            'mastodon' => ['value' => '@adwoa@x.social', 'public' => true],
            'website' => ['value' => 'adwoastudio.com', 'public' => true],
        ],
    ]);

    expect($profile->social_links)->toMatchArray([
        'instagram' => ['value' => 'adwoa', 'public' => true],
        'tiktok' => ['value' => 'adwoastudio', 'public' => false],
        'website' => ['value' => 'https://adwoastudio.com', 'public' => true],
    ])->and($profile->social_links)->not->toHaveKey('mastodon');
});

it('builds the public URL from a stored handle for every supported platform', function () {
    foreach (SocialLinks::platforms() as $platform) {
        $sample = $platform === 'whatsapp' ? '233245550101'
            : ($platform === 'website' ? 'https://adwoastudio.com' : 'adwoa');

        $url = SocialLinks::publicUrl($platform, $sample);
        expect($url)->not->toBeNull()
            ->and($url)->toStartWith('https://');
    }
});

it('returns null publicUrl for an empty handle', function () {
    expect(SocialLinks::publicUrl('instagram', ''))->toBeNull()
        ->and(SocialLinks::publicUrl('instagram', '   '))->toBeNull();
});
