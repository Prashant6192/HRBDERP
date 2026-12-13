<?php

declare(strict_types=1);

namespace App\Domain\Packing\Services;

use App\Domain\Packing\Models\PackingSession;
use App\Domain\Packing\Models\PackingSessionEvent;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Writes a packing's steps, each chained to the one before by SHA-256.
 */
final class PackingEventLog
{
    /**
     * @param  array<string, mixed>|null  $data
     */
    public function append(PackingSession $session, string $type, ?array $data = null, ?int $userId = null, ?int $itemId = null, ?string $code = null, ?int $agentId = null, ?CarbonImmutable $at = null): PackingSessionEvent
    {
        return DB::transaction(function () use ($session, $type, $data, $userId, $itemId, $code, $agentId, $at): PackingSessionEvent {
            // The session row is the lock: two steps of one packing are
            // numbered one after the other, never both as the same step.
            DB::table('packing_sessions')->where('id', $session->id)->lockForUpdate()->first(['id']);

            $last = PackingSessionEvent::query()->where('session_id', $session->id)->orderByDesc('seq')->first(['seq', 'hash']);
            $seq = ($last?->seq ?? 0) + 1;
            $prev = $last?->hash ?? PackingSessionEvent::GENESIS;
            // Whole milliseconds: what the column keeps is what was hashed.
            $occurred = CarbonImmutable::createFromTimestampMsUTC(($at ?? CarbonImmutable::now())->getTimestampMs());
            $iso = $occurred->format('Y-m-d\TH:i:s.v\Z');
            $code = $code === null ? null : mb_substr($code, 0, 255);

            return PackingSessionEvent::create([
                'session_id' => $session->id,
                'seq' => $seq,
                'type' => $type,
                'item_id' => $itemId,
                'code' => $code,
                'data' => $data,
                'user_id' => $userId,
                'agent_id' => $agentId,
                'occurred_at' => $occurred,
                'prev_hash' => $prev,
                'hash' => PackingSessionEvent::digest($prev, $session->id, $seq, $type, $itemId, $code, $data, $userId, $agentId, $iso),
            ]);
        });
    }

    /**
     * Walks the chain: the first step whose hash does not follow, or null
     * when the whole chain holds.
     */
    public function firstBreak(PackingSession $session): ?int
    {
        $prev = PackingSessionEvent::GENESIS;
        $expected = 1;

        foreach (PackingSessionEvent::query()->where('session_id', $session->id)->orderBy('seq')->cursor() as $event) {
            if ($event->seq !== $expected || $event->prev_hash !== $prev || $event->recomputedHash() !== $event->hash) {
                return $event->seq;
            }

            $prev = $event->hash;
            $expected++;
        }

        return null;
    }
}
