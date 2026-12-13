<?php

declare(strict_types=1);

namespace App\Domain\Packing\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Something asked of a recording service from the ERP's screens ("test this
 * camera"). The service picks it up on its next call.
 *
 * @property int $id
 * @property int $agent_id
 * @property int|null $camera_id
 * @property string $type
 * @property string $status
 * @property array<string, mixed>|null $result
 */
class PackingAgentCommand extends Model
{
    protected $fillable = ['agent_id', 'camera_id', 'type', 'status', 'result', 'requested_by', 'sent_at', 'done_at'];

    protected function casts(): array
    {
        return [
            'result' => 'array',
            'sent_at' => 'datetime',
            'done_at' => 'datetime',
        ];
    }

    public function camera(): BelongsTo
    {
        return $this->belongsTo(PackingCamera::class, 'camera_id');
    }
}
