<?php

declare(strict_types=1);

namespace App\Domain\Packing\Enums;

/** What a camera over the table looks at. */
enum CameraRole: string
{
    case Overview = 'overview';
    case Label = 'label';

    public function label(): string
    {
        return match ($this) {
            self::Overview => 'Over the table (video and parcel photos)',
            self::Label => 'Close on the label (label photo)',
        };
    }

    /** @return list<array{value: string, label: string}> */
    public static function options(): array
    {
        return array_map(fn (self $r) => ['value' => $r->value, 'label' => $r->label()], self::cases());
    }
}
