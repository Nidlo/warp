<?php

declare(strict_types=1);

namespace App\Http\Controllers\Notifications;

use App\Enums\DeliveryStatus;
use App\Http\Controllers\Controller;
use App\Models\DeliveryLog;
use App\Models\Notification;
use App\Services\Messaging\DeepLink;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Opens a link sent on any channel: marks the notification read and lands
 * on its screen. A changed, expired or unknown link lands on the
 * notification list and marks nothing.
 */
final class DeepLinkController extends Controller
{
    public function __invoke(Request $request, string $notification): RedirectResponse
    {
        $frontend = rtrim((string) config('app.frontend_url', config('app.url')), '/');
        $channel = (string) $request->query('c', '');
        $signature = (string) $request->query('s', '');

        $record = Str::isUuid($notification) ? Notification::query()->find($notification) : null;

        if ($record === null || ! DeepLink::isValid($record, $channel, $signature)) {
            return redirect()->away($frontend.'/notifications');
        }

        $record->markAsRead();
        DeliveryLog::query()
            ->where('notification_id', $record->id)
            ->where('channel', $channel)
            ->first()
            ?->advanceTo(DeliveryStatus::Read);

        return redirect()->away($frontend.(DeepLink::safePath($record->action_url) ?? '/notifications'));
    }
}
