<?php

declare(strict_types=1);

namespace App\Domain\Packing\Support;

use App\Domain\Contract\Enums\ArtworkStatus;
use App\Domain\Contract\Models\ClientArtwork;
use App\Domain\Contract\Services\ArtworkService;
use App\Domain\Marketplace\Support\ProductPhotos;
use App\Domain\MasterData\Models\Item;
use App\Domain\MasterData\Models\Product;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * The product master's pictures, handed to the visual check as what each
 * product looks like: the approved artwork when there is one, else the
 * catalogue photo.
 */
final class ProductReferences
{
    private const string ARTWORK_DISK = ArtworkService::DISK;

    /** @return list<array<string, mixed>> */
    public function all(): array
    {
        return Product::query()
            ->where('is_active', true)
            ->whereNull('pack_of_item_id')
            ->orderBy('name')
            ->get(['id', 'code', 'name', 'barcode'])
            ->map(fn (Item $p) => [
                'item_id' => $p->id,
                'code' => $p->code,
                'name' => $p->name,
                'barcode' => $p->barcode,
                'has_image' => $this->source($p) !== null,
            ])
            ->values()
            ->all();
    }

    /** @return array{bytes: string, mime: string}|null */
    public function image(Item $item): ?array
    {
        $source = $this->source($item);

        if ($source === null) {
            return null;
        }

        try {
            return $source['artwork'] !== null
                ? ['bytes' => (string) Storage::disk(self::ARTWORK_DISK)->get($source['artwork']->document_path), 'mime' => (string) $source['artwork']->document_mime]
                : ['bytes' => (string) file_get_contents($source['file']), 'mime' => $this->mimeOf($source['file'])];
        } catch (Throwable) {
            return null;
        }
    }

    /** @return array{artwork: ClientArtwork|null, file: string|null}|null */
    private function source(Item $item): ?array
    {
        $artwork = ClientArtwork::query()
            ->where('product_id', $item->id)
            ->where('status', ArtworkStatus::Approved->value)
            ->where('document_mime', 'like', 'image/%')
            ->whereNotNull('document_path')
            ->latest('id')
            ->first();

        if ($artwork !== null) {
            return ['artwork' => $artwork, 'file' => null];
        }

        $photo = ProductPhotos::forName($item->name);
        $file = $photo === null ? null : public_path(ltrim($photo, '/'));

        return $file !== null && is_file($file) ? ['artwork' => null, 'file' => $file] : null;
    }

    private function mimeOf(string $file): string
    {
        return match (strtolower(pathinfo($file, PATHINFO_EXTENSION))) {
            'png' => 'image/png',
            'webp' => 'image/webp',
            default => 'image/jpeg',
        };
    }
}
