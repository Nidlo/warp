<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Concerns\LogsAdminActions;
use App\Http\Controllers\Controller;
use App\Models\User;
use Filament\Notifications\Notification as FilamentNotification;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * QA-AD-AUTH-007 — Revoke all OTHER admin sessions + Sanctum tokens, leaving
 * the current one intact. Password-less variant: the admin is already
 * authenticated, so we don't gate behind a re-prompt. Audit-logged.
 */
final class LogoutOtherDevicesController extends Controller
{
    use LogsAdminActions;

    public function __invoke(Request $request): RedirectResponse
    {
        /** @var User|null $admin */
        $admin = Auth::user();

        if ($admin === null) {
            return redirect()->to('/admin/login');
        }

        $tokensRevoked = 0;
        $sessionsRevoked = 0;

        try {
            DB::transaction(function () use ($request, $admin, &$tokensRevoked, &$sessionsRevoked): void {
                // Revoke OTHER Sanctum tokens (the current request may carry one
                // via bearer; preserve it if present, else revoke all tokens).
                $currentTokenId = $request->user()?->currentAccessToken()?->id;
                $tokenQuery = $admin->tokens();
                if ($currentTokenId !== null) {
                    $tokenQuery->where('id', '!=', $currentTokenId);
                }
                $tokensRevoked = (int) $tokenQuery->delete();

                // Revoke OTHER database-driven sessions for this admin.
                $currentSessionId = $request->session()->getId();
                $sessionsRevoked = (int) DB::table('sessions')
                    ->where('user_id', $admin->id)
                    ->where('id', '!=', $currentSessionId)
                    ->delete();
            });

            $this->logAdminAction('admin.logout_other_devices', $admin, [
                'tokens_revoked' => $tokensRevoked,
                'sessions_revoked' => $sessionsRevoked,
            ]);

            FilamentNotification::make()
                ->title('Other sessions revoked')
                ->body(sprintf('Revoked %d session(s) and %d token(s). Your current session is preserved.', $sessionsRevoked, $tokensRevoked))
                ->success()
                ->send();
        } catch (Throwable $e) {
            Log::error('LogoutOtherDevices failed', [
                'admin_id' => $admin->id,
                'exception' => $e->getMessage(),
            ]);

            FilamentNotification::make()
                ->title('Could not revoke other sessions')
                ->danger()
                ->send();
        }

        return redirect()->back();
    }
}
