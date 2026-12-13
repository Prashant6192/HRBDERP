<?php

declare(strict_types=1);

namespace App\Domain\Packing\Enums;

/** Whether the cameras' proof of a packing has arrived whole. */
enum EvidenceStatus: string
{
    case Awaiting = 'awaiting';
    case Complete = 'complete';
    case Incomplete = 'incomplete';
    case NotRequired = 'not_required';

    public function label(): string
    {
        return match ($this) {
            self::Awaiting => 'Uploading',
            self::Complete => 'Complete',
            self::Incomplete => 'Missing or interrupted',
            self::NotRequired => 'No camera',
        };
    }
}
