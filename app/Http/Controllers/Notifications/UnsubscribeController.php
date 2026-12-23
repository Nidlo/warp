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
 * Email unsubscribe from the signed link in every notification email.
 *
 * GET only asks for confirmation, because mail scanners and link previews
 * open links on their own. POST turns email off for every category and
 * records the opt-out; mail providers' RFC 8058 one-click POST lands here
 * too. Per-category choices live in the in-app preferences page.
 */
final class UnsubscribeController extends Controller
{
    public function __construct(private readonly ConsentRecorder $consents) {}

    public function show(Request $request, User $user): Response
    {
        $html = view('emails.unsubscribe-confirm', [
            'action' => $request->fullUrl(),
            'frontendUrl' => (string) config('app.frontend_url', config('app.url')),
        ])->render();

        return response($html, 200);
    }

    public function store(Request $request, User $user): Response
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
