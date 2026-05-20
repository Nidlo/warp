<?php

declare(strict_types=1);

namespace App\Services\Profile;

use App\Models\DesignerProfile;
use App\Models\User;
use Illuminate\Validation\ValidationException;

class PortfolioService
{
    private const MAX_PORTFOLIO_IMAGES = 20;

    /**
     * Add an image to the designer's portfolio.
     *
     * @param  array{url: string, thumbnail_url: string, public_id: string, tags: string[], caption?: string, file_hash?: string}  $imageData
     */
    public function addImage(User $user, array $imageData): DesignerProfile
    {
        $profile = $this->ensureDesignerProfile($user);
        $images = $profile->portfolio_images ?? [];

        if (count($images) >= self::MAX_PORTFOLIO_IMAGES) {
            throw ValidationException::withMessages([
                'portfolio_images' => ['Portfolio cannot exceed '.self::MAX_PORTFOLIO_IMAGES.' images.'],
            ]);
        }

        $images[] = [
            'url' => $imageData['url'],
            'thumbnail_url' => $imageData['thumbnail_url'],
            'public_id' => $imageData['public_id'],
            'tags' => $imageData['tags'] ?? [],
            'caption' => $imageData['caption'] ?? null,
            'order' => count($images),
            'file_hash' => $imageData['file_hash'] ?? null,
        ];

        $profile->update(['portfolio_images' => $images]);
        $profile->recalculateCompleteness();

        return $profile->refresh();
    }

    /**
     * Look up an existing portfolio entry for this designer that has the
     * given file_hash. Returns null when no match. Powers the upload-time
     * dedup so the same image isn't stored twice.
     *
     * @return array<string, mixed>|null
     */
    public function findByHash(User $user, string $hash): ?array
    {
        $profile = $user->designerProfile;
        if ($profile === null) {
            return null;
        }
        $images = $profile->portfolio_images ?? [];
        foreach ($images as $image) {
            if (is_array($image) && ($image['file_hash'] ?? null) === $hash) {
                return $image;
            }
        }

        return null;
    }

    /**
     * Remove an image from the portfolio by index.
     */
    public function removeImage(User $user, int $index): DesignerProfile
    {
        $profile = $this->ensureDesignerProfile($user);
        $images = $profile->portfolio_images ?? [];

        if ($index < 0 || $index >= count($images)) {
            throw ValidationException::withMessages([
                'index' => ['Invalid portfolio image index.'],
            ]);
        }

        array_splice($images, $index, 1);

        // Re-index order values
        foreach ($images as $i => &$image) {
            $image['order'] = $i;
        }
        unset($image);

        $profile->update(['portfolio_images' => $images]);
        $profile->recalculateCompleteness();

        return $profile->refresh();
    }

    /**
     * Reorder portfolio images by providing the new order of indices.
     *
     * @param  int[]  $order  Array of current indices in the desired new order
     */
    public function reorderImages(User $user, array $order): DesignerProfile
    {
        $profile = $this->ensureDesignerProfile($user);
        $images = $profile->portfolio_images ?? [];

        if (count($order) !== count($images)) {
            throw ValidationException::withMessages([
                'order' => ['Order array must contain exactly '.count($images).' indices.'],
            ]);
        }

        // Validate all indices are valid and unique
        $sorted = $order;
        sort($sorted);
        $expected = range(0, count($images) - 1);

        if ($sorted !== $expected) {
            throw ValidationException::withMessages([
                'order' => ['Order array must contain each index exactly once.'],
            ]);
        }

        $reordered = [];
        foreach ($order as $newPosition => $oldIndex) {
            $image = $images[$oldIndex];
            $image['order'] = $newPosition;
            $reordered[] = $image;
        }

        $profile->update(['portfolio_images' => $reordered]);

        return $profile->refresh();
    }

    /**
     * Update the caption of a portfolio image.
     */
    public function updateCaption(User $user, int $index, ?string $caption): DesignerProfile
    {
        $profile = $this->ensureDesignerProfile($user);
        $images = $profile->portfolio_images ?? [];

        if ($index < 0 || $index >= count($images)) {
            throw ValidationException::withMessages([
                'index' => ['Invalid portfolio image index.'],
            ]);
        }

        $images[$index]['caption'] = $caption;

        $profile->update(['portfolio_images' => $images]);

        return $profile->refresh();
    }

    /**
     * Ensure the user is a designer with a profile.
     *
     * @throws \RuntimeException
     */
    private function ensureDesignerProfile(User $user): DesignerProfile
    {
        if (! $user->isDesigner()) {
            throw new \RuntimeException('Only designers can manage portfolios.');
        }

        $profile = $user->designerProfile;

        if (! $profile) {
            throw new \RuntimeException('Designer profile not found.');
        }

        return $profile;
    }
}
