<?php

declare(strict_types=1);

namespace App\Domain\Packing\Models;

use App\Domain\Audit\Concerns\RecordsAuditTrail;
use App\Domain\Packing\Enums\CameraHealth;
use App\Domain\Warehousing\Models\Warehouse;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A packing table in a store, and the cameras over it.
 *
 * @property int $id
 * @property string $code
 * @property string $name
 * @property int $warehouse_id
 * @property int|null $agent_id
 * @property bool $is_active
 * @property bool $require_evidence
 * @property bool $block_when_camera_offline
 * @property bool $ai_enabled
 * @property bool $weight_check
 * @property int $weight_tolerance_grams
 * @property int $pre_roll_seconds
 * @property int $post_roll_seconds
 */
class PackingStation extends Model
{
    use RecordsAuditTrail;

    protected $fillable = [
        'code', 'name', 'warehouse_id', 'agent_id', 'is_active', 'require_evidence', 'block_when_camera_offline',
        'ai_enabled', 'weight_check', 'weight_tolerance_grams', 'pre_roll_seconds', 'post_roll_seconds', 'created_by', 'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'require_evidence' => 'boolean',
            'block_when_camera_offline' => 'boolean',
            'ai_enabled' => 'boolean',
            'weight_check' => 'boolean',
            'weight_tolerance_grams' => 'integer',
            'pre_roll_seconds' => 'integer',
            'post_roll_seconds' => 'integer',
        ];
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    public function agent(): BelongsTo
    {
        return $this->belongsTo(PackingAgent::class, 'agent_id');
    }

    /** @return HasMany<PackingCamera, $this> */
    public function cameras(): HasMany
    {
        return $this->hasMany(PackingCamera::class, 'station_id');
    }

    /** @return HasMany<PackingCamera, $this> */
    public function activeCameras(): HasMany
    {
        return $this->cameras()->where('is_active', true);
    }

    /** @return HasMany<PackingSession, $this> */
    public function sessions(): HasMany
    {
        return $this->hasMany(PackingSession::class, 'station_id');
    }

    /** Records anything at all: an active camera and a recording service. */
    public function records(): bool
    {
        return $this->agent_id !== null && $this->activeCameras->isNotEmpty();
    }

    /**
     * The cameras that are not recording right now, by name.
     *
     * @return list<string>
     */
    public function downCameras(): array
    {
        return $this->activeCameras
            ->filter(fn (PackingCamera $c) => $c->currentHealth() !== CameraHealth::Online)
            ->map(fn (PackingCamera $c) => $c->name)
            ->values()
            ->all();
    }
}
