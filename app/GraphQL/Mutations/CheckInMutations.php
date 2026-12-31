<?php

declare(strict_types=1);

namespace App\GraphQL\Mutations;

use App\Models\Order;
use App\Models\OrderUpdate;
use App\Models\User;
use App\Services\Media\MediaValidator;
use App\Services\Order\CheckInService;
use App\Services\Order\OrderService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

final readonly class CheckInMutations
{
    public function __construct(
        private CheckInService $checkIns,
        private OrderService $orders,
        private MediaValidator $validator,
    ) {}

    /**
     * @param  array{orderId: string, note: string, photos?: list<UploadedFile>|null}  $args
     */
    public function post(mixed $root, array $args): OrderUpdate
    {
        $photos = $args['photos'] ?? [];
        if (count($photos) > UpdateOrderStatus::MAX_PROGRESS_PHOTOS) {
            throw ValidationException::withMessages([
                'photos' => ['You can attach up to '.UpdateOrderStatus::MAX_PROGRESS_PHOTOS.' photos per check-in.'],
            ]);
        }
        foreach ($photos as $i => $photo) {
            $this->validator->validateImage($photo, "photos.{$i}");
        }

        return $this->checkIns->post($this->checkIns->find($args['orderId']), $this->viewer(), $args['note'], $photos);
    }

    /**
     * @param  array{orderId: string}  $args
     */
    public function approve(mixed $root, array $args): OrderUpdate
    {
        return $this->checkIns->approve($this->checkIns->find($args['orderId']), $this->viewer());
    }

    /**
     * @param  array{orderId: string, note: string}  $args
     */
    public function requestChanges(mixed $root, array $args): OrderUpdate
    {
        return $this->checkIns->requestChanges($this->checkIns->find($args['orderId']), $this->viewer(), $args['note']);
    }

    public function pendingCheckIn(Order $order): ?OrderUpdate
    {
        $viewer = Auth::user();

        return $viewer instanceof User && $this->checkIns->isTeam($order, $viewer)
            ? $this->orders->pendingCheckIn($order)
            : null;
    }

    public function viewerCanCheckIn(Order $order): bool
    {
        $viewer = Auth::user();

        return $viewer instanceof User && $this->checkIns->canPost($order, $viewer);
    }

    private function viewer(): User
    {
        /** @var User $user */
        $user = Auth::user();

        return $user;
    }
}
