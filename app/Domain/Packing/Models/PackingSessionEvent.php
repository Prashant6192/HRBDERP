<?php

declare(strict_types=1);

namespace App\Domain\Packing\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * One step of a packing, chained to the step before it: its hash covers
 * its own content and the previous hash, so a row changed or removed
 * afterwards breaks the chain from there on. The database refuses changes
 * outright; the chain shows it if they were ever forced.
 *
 * @property int $id
 * @property int $session_id
 * @property int $seq
 * @property string $type
 * @property int|null $item_id
 * @property string|null $code
 * @property array<string, mixed>|null $data
 * @property int|null $user_id
 * @property int|null $agent_id
 * @property Carbon $occurred_at
 * @property string $prev_hash
 * @property string $hash
 */
class PackingSessionEvent extends Model
{
    /**
     * Times are kept to the millisecond: they cut the video and are hashed
     * into the record of steps, so the stored time must be the true one.
     */
    protected $dateFormat = 'Y-m-d H:i:s.v';

    public const UPDATED_AT = null;

    public const GENESIS = '0000000000000000000000000000000000000000000000000000000000000000';

    protected $fillable = ['session_id', 'seq', 'type', 'item_id', 'code', 'data', 'user_id', 'agent_id', 'occurred_at', 'prev_hash', 'hash'];

    protected function casts(): array
    {
        return [
            'data' => 'array',
            'occurred_at' => 'datetime',
            'seq' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Packing events are never changed.'));
        static::deleting(fn () => throw new LogicException('Packing events are never removed.'));
    }

    /**
     * The hash of an event's content after the previous hash.
     *
     * @param  array<string, mixed>|null  $data
     */
    public static function digest(string $prevHash, int $sessionId, int $seq, string $type, ?int $itemId, ?string $code, ?array $data, ?int $userId, ?int $agentId, string $occurredAtIso): string
    {
        return hash('sha256', implode('|', [
            $prevHash, $sessionId, $seq, $type, $itemId ?? '', $code ?? '',
            json_encode(self::canonical($data ?? []), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            $userId ?? '', $agentId ?? '', $occurredAtIso,
        ]));
    }

    /** Keys sorted at every level, so the same content always hashes the same. */
    private static function canonical(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        if (! array_is_list($value)) {
            ksort($value);
        }

        return array_map(self::canonical(...), $value);
    }

    public function recomputedHash(): string
    {
        return self::digest($this->prev_hash, $this->session_id, $this->seq, $this->type, $this->item_id, $this->code, $this->data, $this->user_id, $this->agent_id, $this->occurred_at->utc()->format('Y-m-d\TH:i:s.v\Z'));
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function session(): BelongsTo
    {
        return $this->belongsTo(PackingSession::class, 'session_id');
    }
}
