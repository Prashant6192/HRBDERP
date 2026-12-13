<?php

declare(strict_types=1);

namespace App\Domain\Packing\Models;

use App\Domain\Packing\Enums\EvidenceKind;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A video or photograph of a packing, kept with its SHA-256 checksum.
 *
 * @property int $id
 * @property int $session_id
 * @property int|null $camera_id
 * @property EvidenceKind $kind
 * @property string $disk
 * @property string $path
 * @property string $mime
 * @property int $bytes
 * @property string $sha256
 * @property Carbon|null $started_at
 * @property Carbon|null $ended_at
 * @property int|null $duration_ms
 * @property list<array{from: string, to: string}>|null $gaps
 * @property array<string, mixed>|null $meta
 * @property Carbon|null $verified_at
 * @property Carbon|null $purged_at
 */
class PackingEvidence extends Model
{
    /**
     * Times are kept to the millisecond: they cut the video and are hashed
     * into the record of steps, so the stored time must be the true one.
     */
    protected $dateFormat = 'Y-m-d H:i:s.v';

    protected $table = 'packing_evidence';

    protected $fillable = ['session_id', 'camera_id', 'kind', 'disk', 'path', 'mime', 'bytes', 'sha256', 'started_at', 'ended_at', 'duration_ms', 'gaps', 'meta', 'verified_at', 'purged_at'];

    protected function casts(): array
    {
        return [
            'kind' => EvidenceKind::class,
            'bytes' => 'integer',
            'duration_ms' => 'integer',
            'gaps' => 'array',
            'meta' => 'array',
            'started_at' => 'datetime',
            'ended_at' => 'datetime',
            'verified_at' => 'datetime',
            'purged_at' => 'datetime',
        ];
    }

    public function session(): BelongsTo
    {
        return $this->belongsTo(PackingSession::class, 'session_id');
    }

    public function camera(): BelongsTo
    {
        return $this->belongsTo(PackingCamera::class, 'camera_id');
    }

    public function isPurged(): bool
    {
        return $this->purged_at !== null;
    }

    public function filename(): string
    {
        return $this->kind->value.($this->camera_id ? "-cam{$this->camera_id}" : '').'.'.$this->kind->extension();
    }
}
