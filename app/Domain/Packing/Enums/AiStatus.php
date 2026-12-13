<?php

declare(strict_types=1);

namespace App\Domain\Packing\Enums;

/**
 * The visual check. It never approves a parcel on its own: a doubtful or
 * blocked view sends the parcel to a person.
 */
enum AiStatus: string
{
    case Off = 'off';
    case Pending = 'pending';
    case Passed = 'passed';
    case Discrepancy = 'discrepancy';
    case NeedsReview = 'needs_review';
    case Reviewed = 'reviewed';

    public function label(): string
    {
        return match ($this) {
            self::Off => 'Off',
            self::Pending => 'Checking',
            self::Passed => 'Matches',
            self::Discrepancy => 'Mismatch seen',
            self::NeedsReview => 'Unsure: look',
            self::Reviewed => 'Checked by a person',
        };
    }

    public function holds(): bool
    {
        return in_array($this, [self::Pending, self::Discrepancy, self::NeedsReview], true);
    }
}
