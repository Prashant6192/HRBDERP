<?php

declare(strict_types=1);

namespace App\Domain\Packing\Models;

use App\Domain\Warehousing\Models\Facility;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * The recording service on a PC in the warehouse. It signs in with its key
 * and only ever calls the ERP: no camera and no port is opened to the
 * internet.
 *
 * @property int $id
 * @property string $name
 * @property int|null $facility_id
 * @property string $token_hash
 * @property string $token_hint
 * @property bool $is_active
 * @property Carbon|null $last_seen_at
 * @property string|null $version
 * @property int|null $clock_offset_ms
 * @property array<string, mixed>|null $status
 */
class PackingAgent extends Model
{
    protected $fillable = ['name', 'facility_id', 'token_hash', 'token_hint', 'is_active', 'last_seen_at', 'last_ip', 'version', 'clock_offset_ms', 'status', 'created_by'];

    protected $hidden = ['token_hash'];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'last_seen_at' => 'datetime',
            'clock_offset_ms' => 'integer',
            'status' => 'array',
        ];
    }

    /**
     * A new key: the plain key to show once, and what is kept of it.
     *
     * @return array{0: string, 1: string, 2: string}
     */
    public static function newKey(): array
    {
        $plain = 'pka_'.Str::random(48);

        return [$plain, hash('sha256', $plain), substr($plain, -4)];
    }

    public static function findByKey(string $plain): ?self
    {
        return $plain === '' ? null : self::query()->where('token_hash', hash('sha256', $plain))->first();
    }

    /** Heard from in the last minute. */
    public function isOnline(): bool
    {
        return $this->last_seen_at !== null && $this->last_seen_at->gt(now()->subSeconds(60));
    }

    public function facility(): BelongsTo
    {
        return $this->belongsTo(Facility::class);
    }

    /** @return HasMany<PackingStation, $this> */
    public function stations(): HasMany
    {
        return $this->hasMany(PackingStation::class, 'agent_id');
    }

    /** @return HasMany<PackingAgentCommand, $this> */
    public function commands(): HasMany
    {
        return $this->hasMany(PackingAgentCommand::class, 'agent_id');
    }
}
