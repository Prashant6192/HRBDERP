<?php

declare(strict_types=1);

namespace App\Domain\Packing\Enums;

/** A camera as its recording service last reported it. */
enum CameraHealth: string
{
    case Unknown = 'unknown';
    case Online = 'online';
    case Stalled = 'stalled';
    case Offline = 'offline';

    public function label(): string
    {
        return match ($this) {
            self::Unknown => 'Not heard from',
            self::Online => 'Recording',
            self::Stalled => 'Picture frozen',
            self::Offline => 'Offline',
        };
    }
}
