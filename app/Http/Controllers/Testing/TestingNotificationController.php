<?php

declare(strict_types=1);

namespace App\Http\Controllers\Testing;

use App\Enums\OrderStatus;
use App\Http\Controllers\Controller;
use App\Models\DesignerInvitation;
use App\Models\Notification;
use App\Models\Order;
use App\Models\User;
use App\Services\Auth\AuthService;
use App\Services\Messaging\DeepLink;
use App\Services\Order\OrderNotificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * E2e helper: give the signed-in client an order from a test designer and
 * send them the real "order is now Sewing" update. Reachable only when
 * APP_ENV is testing.
 */
class TestingNotificationController extends Controller
{
    public function __construct(
        private readonly AuthService $authService,
        private readonly OrderNotificationService $orderNotifications,
    ) {}

    public function notify(Request $request): JsonResponse
    {
        $client = $request->user();
        if (! $client instanceof User) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $designer = $this->designer();

        $order = Order::query()->create([
            'client_id' => $client->id,
            'designer_id' => $designer->id,
            'blueprint' => ['garment_type' => 'dress'],
            'status' => OrderStatus::Sewing,
            'budget_min' => 20000,
            'budget_max' => 40000,
            'deadline' => now()->addDays(14),
            'is_rush' => false,
        ]);

        $this->orderNotifications->notifyStatusUpdate($order, OrderStatus::Sewing, $designer);

        $notification = Notification::query()
            ->where('user_id', $client->id)
            ->where('action_url', '/orders/'.$order->id)
            ->latest()
            ->firstOrFail();

        return response()->json([
            'orderId' => $order->id,
            'notificationId' => $notification->id,
            'link' => DeepLink::for($notification->id, 'push'),
        ]);
    }

    private function designer(): User
    {
        $domain = (string) config('auth.otp.test_email_domain', 'test.nidlo.local');
        /** @var User $designer */
        $designer = $this->authService->findOrCreateByEmail('e2e-designer@'.$domain)['user'];

        if (! $designer->isDesigner()) {
            $this->authService->becomeDesigner($designer, DesignerInvitation::issue(null, 'e2e')['code']);
        }

        return $designer;
    }
}
