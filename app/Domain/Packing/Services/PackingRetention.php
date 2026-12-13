<?php

declare(strict_types=1);

namespace App\Domain\Packing\Services;

use App\Domain\Packing\Enums\AiStatus;
use App\Domain\Packing\Enums\EvidenceStatus;
use App\Domain\Packing\Enums\SessionState;
use App\Domain\Packing\Models\PackingEvidence;
use App\Domain\Packing\Models\PackingSession;
use App\Domain\Packing\Models\PackingUpload;
use Illuminate\Support\Facades\File;

/**
 * The daily tidy: packings left open are closed, evidence that never came
 * is marked missing, and evidence past its keeping time is removed — never
 * while a complaint about the parcel is open.
 */
final class PackingRetention
{
    public function __construct(
        private readonly PackingSessionService $sessions,
        private readonly PackingEventLog $log,
        private readonly PackingVerifier $verifier,
        private readonly EvidenceStore $store,
    ) {}

    /** @return array{closed: int, overdue: int, purged: int, uploads: int} */
    public function run(): array
    {
        return [
            'closed' => $this->closeStale(),
            'overdue' => $this->markOverdue(),
            'purged' => $this->purgeExpired(),
            'uploads' => $this->dropStaleUploads(),
        ];
    }

    public function closeStale(): int
    {
        $n = 0;

        PackingSession::query()
            ->where('state', SessionState::Open->value)
            ->where('started_at', '<', now()->subMinutes((int) config('packing.stale_session_minutes')))
            ->eachById(function (PackingSession $s) use (&$n): void {
                $this->sessions->abandon($s, 'Left open: closed by the system', null);
                $n++;
            });

        return $n;
    }

    public function markOverdue(): int
    {
        $n = 0;
        $deadline = now()->subHours((int) config('packing.evidence_deadline_hours'));

        PackingSession::query()
            ->where('state', '!=', SessionState::Open->value)
            ->where('ended_at', '<', $deadline)
            ->where(fn ($q) => $q->where('evidence_status', EvidenceStatus::Awaiting->value)->orWhere('ai_status', AiStatus::Pending->value))
            ->eachById(function (PackingSession $s) use (&$n): void {
                $changes = [];

                if ($s->evidence_status === EvidenceStatus::Awaiting) {
                    $changes['evidence_status'] = EvidenceStatus::Incomplete;
                    $changes['evidence_completed_at'] = now();
                }

                if ($s->ai_status === AiStatus::Pending) {
                    $changes['ai_status'] = AiStatus::NeedsReview;
                    $changes['ai_result'] = ['findings' => ['the visual check never answered'], 'raw_status' => 'timeout'];
                }

                $s->forceFill($changes)->save();
                $this->log->append($s, 'evidence_overdue', ['hours' => (int) config('packing.evidence_deadline_hours')]);
                $this->verifier->settle($s);
                $n++;
            });

        return $n;
    }

    public function purgeExpired(): int
    {
        $n = 0;

        PackingSession::query()
            ->whereNull('evidence_purged_at')
            ->where('evidence_expires_at', '<', now())
            // A parcel under complaint keeps its proof until it is settled.
            ->where(fn ($q) => $q->whereNull('disputed_at')->orWhereNotNull('dispute_resolved_at'))
            ->with('evidence')
            ->eachById(function (PackingSession $s) use (&$n): void {
                foreach ($s->evidence as $evidence) {
                    /** @var PackingEvidence $evidence */
                    if (! $evidence->isPurged()) {
                        $this->store->delete($evidence);
                        $evidence->forceFill(['purged_at' => now()])->save();
                    }
                }

                $s->forceFill(['evidence_purged_at' => now()])->save();
                $this->log->append($s, 'evidence_purged', ['files' => $s->evidence->count()]);
                $n++;
            });

        return $n;
    }

    public function dropStaleUploads(): int
    {
        $n = 0;

        PackingUpload::query()->where('status', '!=', 'complete')->where('updated_at', '<', now()->subDays(3))->eachById(function (PackingUpload $u) use (&$n): void {
            File::deleteDirectory($u->directory());
            $u->delete();
            $n++;
        });

        return $n;
    }
}
