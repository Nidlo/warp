<?php

declare(strict_types=1);

namespace App\Http\Controllers\Notifications;

use App\Enums\ConsentSource;
use App\Enums\NotificationCategory;
use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\User;
use App\Services\Messaging\ConsentRecorder;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

/**
 * QA-BE-NOTIF-009 / BE-NIDLO-NOTIF-08 - One-click unsubscribe handler.
 *
 * The link is a Laravel signed URL stamped at email-render time, so
 * the route doesn't require auth - clicking from an email client
 * (where the user isn't logged in) still works. The HMAC-pinned
 * signature ensures only the intended recipient's record can be
 * modified by their token.
 *
 * Master toggle only - flips EVERY type's `email` channel off.
 * Per-type granularity lives in the in-app preferences page; this
 * route is the legal "one-click unsubscribe from everything" path
 * (CAN-SPAM, GDPR, RFC 8058).
 */
final class UnsubscribeController extends Controller
{
    public function __construct(private readonly ConsentRecorder $consents) {}

    public function __invoke(Request $request, User $user): Response
    {
        $prefs = is_array($user->notification_preferences) ? $user->notification_preferences : [];

        $changed = 0;
        $withdrawn = [];
        foreach (NotificationCategory::cases() as $category) {
            $existing = $prefs[$category->value] ?? [];
            if (($existing['email'] ?? null) !== false) {
                if ($user->wantsChannel($category, 'email')) {
                    $withdrawn[] = $category;
                }
                $existing['email'] = false;
                $prefs[$category->value] = $existing;
                $changed++;
            }
        }

        DB::transaction(function () use ($user, $prefs, $withdrawn): void {
            $user->forceFill(['notification_preferences' => $prefs])->save();

            foreach ($withdrawn as $category) {
                $this->consents->record($user, $category, 'email', false, ConsentSource::EmailUnsubscribe);
            }
        });

        AuditLog::create([
            'actor_id' => $user->getKey(),
            'action' => 'notification.unsubscribed_via_email',
            'subject_type' => $user->getMorphClass(),
            'subject_id' => $user->getKey(),
            'metadata' => [
                'channels_off' => $changed,
                'source' => 'email_link',
            ],
            'ip' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        $html = view('emails.unsubscribed', [
            'recipient' => $user,
            'frontendUrl' => (string) config('app.frontend_url', config('app.url')),
        ])->render();

        return response($html, 200);
    }
}
