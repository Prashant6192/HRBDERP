<?php

declare(strict_types=1);

namespace App\Domain\Packing\Enums;

/**
 * The verdict on one packing: verified (every piece scanned, label matched,
 * proof complete), waiting for the proof, held for a person to look, failed,
 * or let through by a supervisor.
 */
enum Verification: string
{
    case Pending = 'pending';
    case Verified = 'verified';
    case NeedsReview = 'needs_review';
    case Failed = 'failed';
    case Overridden = 'overridden';

    public function label(): string
    {
        return match ($this) {
            self::Pending => 'Waiting for evidence',
            self::Verified => 'Verified',
            self::NeedsReview => 'Needs review',
            self::Failed => 'Failed',
            self::Overridden => 'Overridden',
        };
    }

    public function tone(): string
    {
        return match ($this) {
            self::Pending => 'info',
            self::Verified => 'success',
            self::NeedsReview => 'warning',
            self::Failed => 'danger',
            self::Overridden => 'neutral',
        };
    }

    /** Fit to hand to the courier. */
    public function letsDispatch(): bool
    {
        return in_array($this, [self::Verified, self::Overridden], true);
    }

    /** @return list<array{value: string, label: string}> */
    public static function options(): array
    {
        return array_map(fn (self $v) => ['value' => $v->value, 'label' => $v->label()], self::cases());
    }
}
