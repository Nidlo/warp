<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\Models\MeasurementScanJob;
use App\Models\Message;
use App\Models\OutboundMessage;
use App\Models\User;
use App\Models\VerificationDocument;
use App\Services\Measurement\MeasurementPhotoStorage;
use App\Services\Measurement\MeasurementService;
use App\Services\Media\ImageKitService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Right to be forgotten. Removes everything that identifies the person and
 * keeps a tombstone user row, so the other party's orders, conversations,
 * payments, payouts, reviews and the audit trail stay intact. Body data,
 * photos, identity documents, payout accounts, message text and contact
 * logs are deleted.
 */
class AccountAnonymizer
{
    public function __construct(
        private readonly MeasurementService $measurements,
        private readonly MeasurementPhotoStorage $photos,
        private readonly ImageKitService $imageKit,
    ) {}

    public function anonymize(User $user): void
    {
        if ($user->anonymized_at !== null) {
            return;
        }

        foreach ($user->measurements()->get() as $measurement) {
            $this->measurements->delete($measurement);
        }

        /** @var MeasurementScanJob $job */
        foreach ($user->scanJobs()->get() as $job) {
            $job->purge($this->photos);
        }

        /** @var VerificationDocument $document */
        foreach ($user->verificationDocuments()->get() as $document) {
            $document->deleteStoredFile($this->imageKit);
            $document->delete();
        }

        $avatarPublicId = $user->avatar_public_id;

        DB::transaction(function () use ($user): void {
            $user->aiPhotoConsents()->delete();
            $user->walletAccounts()->delete();
            $user->notifications()->delete();
            $user->savedProfiles()->delete();
            $user->clientProfile()->delete();
            OutboundMessage::query()->where('user_id', $user->id)->delete();
            Message::query()->where('sender_id', $user->id)->update(['body' => '', 'media_url' => null, 'media_type' => null]);

            $user->designerProfile()->first()?->forceFill([
                'display_name' => 'Deleted designer',
                'bio' => null,
                'portfolio_images' => null,
                'workshop_name' => null,
                'workshop_address' => null,
                'workshop_lat' => null,
                'workshop_lng' => null,
                'social_links' => null,
                'certifications' => null,
                'training' => null,
                'education' => null,
                'is_accepting_orders' => false,
            ])->save();
            $user->designerProfile()->delete();

            $user->tokens()->delete();
            $user->forceFill([
                'first_name' => 'Deleted',
                'last_name' => 'user',
                'other_names' => null,
                'phone' => null,
                'email' => null,
                'password' => null,
                'avatar_url' => null,
                'avatar_public_id' => null,
                'avatar_file_hash' => null,
                'city' => null,
                'address_line' => null,
                'region' => null,
                'postal_code' => null,
                'formatted_address' => null,
                'location_lat' => null,
                'location_lng' => null,
                'google_id' => null,
                'apple_id' => null,
                'referral_code' => null,
                'invitation_token' => null,
                'fcm_token' => null,
                'notification_preferences' => null,
                'quiet_hours_start' => null,
                'quiet_hours_end' => null,
                'style_profile' => null,
                'style_profile_generated_at' => null,
                'tour_progress' => [],
                'height_cm' => null,
                'two_factor_secret' => null,
                'two_factor_recovery_codes' => null,
                'two_factor_confirmed_at' => null,
                'remember_token' => null,
                'anonymized_at' => now(),
            ])->save();
        });

        if ($avatarPublicId !== null) {
            $this->imageKit->delete($avatarPublicId);
        }

        Log::info('Account anonymised', ['user_id' => $user->id]);
    }
}
