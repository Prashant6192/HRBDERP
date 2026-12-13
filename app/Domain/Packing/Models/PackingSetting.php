<?php

declare(strict_types=1);

namespace App\Domain\Packing\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * How long packing evidence is kept. One row.
 *
 * @property int $retention_days
 */
class PackingSetting extends Model
{
    /** The choices offered. */
    public const RETENTION_CHOICES = [30, 60, 90, 180];

    protected $fillable = ['retention_days', 'updated_by'];

    protected function casts(): array
    {
        return ['retention_days' => 'integer'];
    }

    public static function current(): self
    {
        return self::query()->first() ?? new self(['retention_days' => 90]);
    }
}
