<?php

declare(strict_types=1);

use App\Enums\DisputeStatus;
use App\Enums\DocumentStatus;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\PayoutStatus;
use App\Enums\ReportStatus;

it('colours every order status from the status mapping', function (OrderStatus $status, string $color): void {
    expect($status->color())->toBe($color);
})->with([
    [OrderStatus::Pending, 'gray'],
    [OrderStatus::Confirmed, 'info'],
    [OrderStatus::FabricReady, 'info'],
    [OrderStatus::Cutting, 'info'],
    [OrderStatus::Sewing, 'info'],
    [OrderStatus::Finishing, 'info'],
    [OrderStatus::Ready, 'success'],
    [OrderStatus::Delivered, 'success'],
    [OrderStatus::Cancelled, 'danger'],
    [OrderStatus::Declined, 'danger'],
    [OrderStatus::Paused, 'warning'],
]);

it('colours every payment status from the status mapping', function (PaymentStatus $status, string $color): void {
    expect($status->color())->toBe($color);
})->with([
    [PaymentStatus::Pending, 'info'],
    [PaymentStatus::Success, 'success'],
    [PaymentStatus::Failed, 'danger'],
    [PaymentStatus::Refunded, 'warning'],
]);

it('colours every document status from the status mapping', function (DocumentStatus $status, string $color): void {
    expect($status->color())->toBe($color);
})->with([
    [DocumentStatus::Pending, 'info'],
    [DocumentStatus::Approved, 'success'],
    [DocumentStatus::Rejected, 'danger'],
]);

it('colours every dispute status from the status mapping', function (DisputeStatus $status, string $color): void {
    expect($status->color())->toBe($color);
})->with([
    [DisputeStatus::Open, 'warning'],
    [DisputeStatus::Investigating, 'info'],
    [DisputeStatus::Resolved, 'success'],
    [DisputeStatus::Closed, 'gray'],
]);

it('colours every report status from the status mapping', function (ReportStatus $status, string $color): void {
    expect($status->color())->toBe($color);
})->with([
    [ReportStatus::Open, 'warning'],
    [ReportStatus::Resolved, 'success'],
    [ReportStatus::Dismissed, 'gray'],
]);

it('colours every payout status from the status mapping', function (PayoutStatus $status, string $color): void {
    expect($status->color())->toBe($color);
})->with([
    [PayoutStatus::Pending, 'gray'],
    [PayoutStatus::Processing, 'info'],
    [PayoutStatus::WalletPending, 'info'],
    [PayoutStatus::Success, 'success'],
    [PayoutStatus::Failed, 'danger'],
    [PayoutStatus::Refunded, 'warning'],
]);
