<?php

declare(strict_types=1);

namespace App\Domain\Packing\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A file coming in from a recording service, piece by piece, so that a
 * long video crosses a slow connection and resumes where it stopped.
 *
 * @property string $id
 * @property int $agent_id
 * @property int $session_id
 * @property int|null $camera_id
 * @property string $kind
 * @property string $mime
 * @property int $total_bytes
 * @property string $sha256
 * @property int $chunk_bytes
 * @property list<int>|null $received
 * @property array<string, mixed>|null $meta
 * @property string $status
 */
class PackingUpload extends Model
{
    use HasUuids;

    protected $fillable = ['agent_id', 'session_id', 'camera_id', 'kind', 'mime', 'total_bytes', 'sha256', 'chunk_bytes', 'received', 'meta', 'status'];

    protected function casts(): array
    {
        return [
            'received' => 'array',
            'meta' => 'array',
            'total_bytes' => 'integer',
            'chunk_bytes' => 'integer',
        ];
    }

    public function chunkCount(): int
    {
        return max(1, (int) ceil($this->total_bytes / $this->chunk_bytes));
    }

    /** Where the pieces wait, on the server's own disk. */
    public function directory(): string
    {
        return storage_path("app/packing-uploads/{$this->id}");
    }

    public function session(): BelongsTo
    {
        return $this->belongsTo(PackingSession::class, 'session_id');
    }
}
