<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\DocumentStatus;
use App\Enums\DocumentType;
use App\Services\Media\ImageKitService;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;

class VerificationDocument extends Model
{
    use HasFactory, HasUuids;

    protected $fillable = [
        'user_id',
        'type',
        'document_url',
        'document_public_id',
        'document_file_hash',
        'status',
        'rejection_reason',
        'reviewed_at',
        'reviewed_by',
    ];

    protected function casts(): array
    {
        return [
            'type' => DocumentType::class,
            'status' => DocumentStatus::class,
            'reviewed_at' => 'datetime',
        ];
    }

    /** Disk holding identity documents uploaded since they went private. */
    public const PRIVATE_DISK = 'local';

    /**
     * Private documents have no public URL; older ones still live on the CDN.
     */
    public function isPrivate(): bool
    {
        return $this->document_url === null || $this->document_url === '';
    }

    /**
     * Remove the stored file: private uploads from the private disk, older
     * ones from ImageKit.
     */
    public function deleteStoredFile(ImageKitService $imageKit): void
    {
        if (! $this->document_public_id) {
            return;
        }

        if ($this->isPrivate()) {
            Storage::disk(self::PRIVATE_DISK)->delete($this->document_public_id);
        } else {
            $imageKit->delete($this->document_public_id);
        }
    }

    /**
     * A URL to view the document: a 10-minute signed link for private
     * documents, the stored CDN URL for older ones. The owner's link opens
     * in the app's session; adminFileUrl() opens in the admin session.
     */
    public function fileUrl(): string
    {
        return $this->signedFileUrl('verification-documents.file');
    }

    public function adminFileUrl(): string
    {
        return $this->signedFileUrl('admin.verification-documents.file');
    }

    private function signedFileUrl(string $route): string
    {
        return $this->isPrivate()
            ? URL::temporarySignedRoute($route, now()->addMinutes(10), ['document' => $this->id])
            : (string) $this->document_url;
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }
}
