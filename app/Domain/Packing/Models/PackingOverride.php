<?php

declare(strict_types=1);

namespace App\Domain\Packing\Models;

use App\Domain\Marketplace\Models\Shipment;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * A supervisor letting a parcel go to the courier without its full proof,
 * with the reason. Kept for good: never changed, never removed.
 *
 * @property int $id
 * @property int $shipment_id
 * @property int|null $session_id
 * @property int $user_id
 * @property string $reason
 * @property list<string>|null $missing
 * @property Carbon $created_at
 */
class PackingOverride extends Model
{
    /**
     * Times are kept to the millisecond: they cut the video and are hashed
     * into the record of steps, so the stored time must be the true one.
     */
    protected $dateFormat = 'Y-m-d H:i:s.v';

    public const UPDATED_AT = null;

    protected $fillable = ['shipment_id', 'session_id', 'user_id', 'reason', 'missing', 'created_at'];

    protected function casts(): array
    {
        return [
            'missing' => 'array',
            'created_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('An override is never changed.'));
        static::deleting(fn () => throw new LogicException('An override is never removed.'));
    }

    public function shipment(): BelongsTo
    {
        return $this->belongsTo(Shipment::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
