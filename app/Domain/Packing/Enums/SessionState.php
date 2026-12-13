<?php

declare(strict_types=1);

namespace App\Domain\Packing\Enums;

/** Where one parcel's packing stands at the table. */
enum SessionState: string
{
    case Open = 'open';
    case Sealed = 'sealed';
    case Abandoned = 'abandoned';

    public function label(): string
    {
        return match ($this) {
            self::Open => 'Packing',
            self::Sealed => 'Sealed',
            self::Abandoned => 'Put aside',
        };
    }
}
