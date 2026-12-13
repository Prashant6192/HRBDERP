<?php

declare(strict_types=1);

namespace App\Domain\Packing\Services;

use App\Domain\Packing\Enums\AiStatus;
use App\Domain\Packing\Enums\CameraRole;
use App\Domain\Packing\Enums\EvidenceKind;
use App\Domain\Packing\Enums\EvidenceStatus;
use App\Domain\Packing\Enums\SessionState;
use App\Domain\Packing\Exceptions\PackingException;
use App\Domain\Packing\Models\PackingAgent;
use App\Domain\Packing\Models\PackingCamera;
use App\Domain\Packing\Models\PackingEvidence;
use App\Domain\Packing\Models\PackingSession;
use App\Domain\Packing\Models\PackingUpload;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

/**
 * The proof arriving from a recording service: a file in pieces, checked
 * against the SHA-256 the service worked out before sending it, then kept.
 * Once the service says it has sent all it has for a packing, what is
 * missing or interrupted is written down and the verdict worked out again.
 */
final class EvidenceService
{
    public function __construct(
        private readonly EvidenceStore $store,
        private readonly PackingEventLog $log,
        private readonly PackingVerifier $verifier,
    ) {}

    /**
     * A file is about to be sent. The same file sent again (after a lost
     * connection) carries on with the pieces already here.
     *
     * @param  array{kind: string, camera_id: int|null, bytes: int, sha256: string, mime?: string|null, started_at?: string|null, ended_at?: string|null, duration_ms?: int|null, gaps?: array<int, mixed>|null, meta?: array<string, mixed>|null}  $file
     */
    public function begin(PackingAgent $agent, PackingSession $session, array $file): PackingUpload
    {
        $this->assertAgentRecords($agent, $session, $file['camera_id']);
        $kind = EvidenceKind::from($file['kind']);

        if ($file['bytes'] < 1 || $file['bytes'] > (int) config('packing.max_upload_bytes')) {
            throw new PackingException('The file is empty or larger than allowed.');
        }

        $kept = PackingEvidence::query()->where('session_id', $session->id)->where('kind', $kind->value)->where('camera_id', $file['camera_id'])->first();

        if ($kept !== null && $kept->sha256 !== strtolower($file['sha256'])) {
            throw new PackingException('Evidence is written once: a different file is already kept for this packing.');
        }

        $existing = PackingUpload::query()
            ->where('session_id', $session->id)->where('kind', $kind->value)->where('camera_id', $file['camera_id'])
            ->where('sha256', strtolower($file['sha256']))->where('status', 'receiving')
            ->first();

        return $existing ?? PackingUpload::create([
            'agent_id' => $agent->id,
            'session_id' => $session->id,
            'camera_id' => $file['camera_id'],
            'kind' => $kind->value,
            'mime' => $kind->mime(),
            'total_bytes' => $file['bytes'],
            'sha256' => strtolower($file['sha256']),
            'chunk_bytes' => (int) config('packing.chunk_bytes'),
            'received' => [],
            'meta' => [
                'started_at' => $file['started_at'] ?? null,
                'ended_at' => $file['ended_at'] ?? null,
                'duration_ms' => $file['duration_ms'] ?? null,
                'gaps' => $file['gaps'] ?? null,
                'extra' => $file['meta'] ?? null,
            ],
            'status' => $kept !== null ? 'complete' : 'receiving',
        ]);
    }

    public function chunk(PackingUpload $upload, int $index, string $body): PackingUpload
    {
        if ($upload->status !== 'receiving') {
            return $upload;
        }

        if ($index < 0 || $index >= $upload->chunkCount()) {
            throw new PackingException('No such piece.');
        }

        $expected = $index === $upload->chunkCount() - 1 ? $upload->total_bytes - $index * $upload->chunk_bytes : $upload->chunk_bytes;

        if (strlen($body) !== $expected) {
            throw new PackingException("Piece {$index} should be {$expected} bytes, got ".strlen($body).'.');
        }

        File::ensureDirectoryExists($upload->directory());
        file_put_contents($upload->directory()."/{$index}.part", $body);

        return DB::transaction(function () use ($upload, $index): PackingUpload {
            $fresh = PackingUpload::query()->lockForUpdate()->findOrFail($upload->id);
            $fresh->received = array_values(array_unique([...($fresh->received ?? []), $index]));
            $fresh->save();

            return $fresh;
        });
    }

    /** Every piece is in: put together, checked, kept. */
    public function finish(PackingAgent $agent, PackingUpload $upload): PackingEvidence
    {
        $session = PackingSession::query()->findOrFail($upload->session_id);
        $kept = PackingEvidence::query()->where('session_id', $session->id)->where('kind', $upload->kind)->where('camera_id', $upload->camera_id)->first();

        if ($kept !== null) {
            if ($kept->sha256 !== $upload->sha256) {
                throw new PackingException('Evidence is written once: a different file is already kept for this packing.');
            }

            $this->cleanUp($upload);

            return $kept;
        }

        $missing = array_diff(range(0, $upload->chunkCount() - 1), $upload->received ?? []);

        if ($missing !== []) {
            throw new PackingException('Pieces still to send: '.implode(', ', array_slice($missing, 0, 20)));
        }

        $whole = $upload->directory().'/whole';
        $out = fopen($whole, 'wb');

        for ($i = 0; $i < $upload->chunkCount(); $i++) {
            $in = fopen($upload->directory()."/{$i}.part", 'rb');
            stream_copy_to_stream($in, $out);
            fclose($in);
        }

        fclose($out);

        $sha = hash_file('sha256', $whole);

        if ($sha !== $upload->sha256 || filesize($whole) !== $upload->total_bytes) {
            $upload->forceFill(['status' => 'failed', 'received' => []])->save();
            File::deleteDirectory($upload->directory());

            throw new PackingException('The file arrived damaged (its checksum does not match). Send it again.');
        }

        $kind = EvidenceKind::from($upload->kind);
        $evidence = new PackingEvidence([
            'session_id' => $session->id,
            'camera_id' => $upload->camera_id,
            'kind' => $kind,
            'mime' => $upload->mime,
            'bytes' => $upload->total_bytes,
            'sha256' => $sha,
        ]);
        $path = $this->store->pathFor($session, $evidence->filename());
        $this->store->put($whole, $path);

        $meta = $upload->meta ?? [];
        $evidence->fill([
            'disk' => $this->store->diskName(),
            'path' => $path,
            'started_at' => $this->time($meta['started_at'] ?? null),
            'ended_at' => $this->time($meta['ended_at'] ?? null),
            'duration_ms' => isset($meta['duration_ms']) ? (int) $meta['duration_ms'] : null,
            'gaps' => $meta['gaps'] ?? null,
            'meta' => $meta['extra'] ?? null,
            'verified_at' => now(),
        ])->save();

        $upload->forceFill(['status' => 'complete'])->save();
        $this->cleanUp($upload);

        $this->log->append($session, 'evidence_stored', [
            'kind' => $kind->value, 'camera_id' => $upload->camera_id, 'bytes' => $upload->total_bytes, 'sha256' => $sha,
            'gaps' => $meta['gaps'] ?? null,
        ], agentId: $agent->id);

        return $evidence;
    }

    /**
     * The recording service has sent everything it has for a packing, and
     * says what it could not record.
     *
     * @param  list<string>  $problems
     */
    public function closeOut(PackingAgent $agent, PackingSession $session, array $problems): PackingSession
    {
        $this->assertAgentRecords($agent, $session, null);

        // A file still arriving would land after the verdict: finish it first.
        if (PackingUpload::query()->where('session_id', $session->id)->where('status', 'receiving')->exists()) {
            throw new PackingException('A file for this packing is still being uploaded. Finish it, then close the packing.');
        }

        return DB::transaction(function () use ($agent, $session, $problems): PackingSession {
            $session = PackingSession::query()->lockForUpdate()->with(['station.activeCameras', 'evidence'])->findOrFail($session->id);

            if ($session->state === SessionState::Open) {
                throw new PackingException('This packing is still open.');
            }

            $missing = $this->missingEvidence($session);
            $gaps = $session->evidence->filter(fn (PackingEvidence $e) => ! empty($e->gaps))->map(fn (PackingEvidence $e) => $e->kind->label().' has a break in the recording')->values()->all();
            $all = array_values(array_unique([...$missing, ...$gaps, ...array_map(fn ($p) => mb_substr((string) $p, 0, 200), $problems)]));

            $session->forceFill([
                'evidence_status' => $all === [] ? EvidenceStatus::Complete : EvidenceStatus::Incomplete,
                'evidence_completed_at' => now(),
            ])->save();

            $this->log->append($session, 'evidence_closed', ['missing' => $all], agentId: $agent->id);

            return $this->verifier->settle($session);
        });
    }

    /**
     * The visual check's answer. It holds a parcel for a person when it saw
     * something wrong or was not sure; it never approves one on its own.
     *
     * @param  array{status: string, confidence?: float|null, findings?: list<string>, details?: array<string, mixed>}  $result
     */
    public function recordAi(PackingAgent $agent, PackingSession $session, array $result): PackingSession
    {
        $this->assertAgentRecords($agent, $session, null);

        return DB::transaction(function () use ($agent, $session, $result): PackingSession {
            $session = PackingSession::query()->lockForUpdate()->with('station')->findOrFail($session->id);

            if ($session->ai_status === AiStatus::Off || $session->ai_status === AiStatus::Reviewed) {
                return $session;
            }

            $confidence = isset($result['confidence']) ? max(0.0, min(1.0, (float) $result['confidence'])) : null;
            $status = match ($result['status']) {
                'passed' => $confidence !== null && $confidence >= (float) config('packing.ai.min_confidence') ? AiStatus::Passed : AiStatus::NeedsReview,
                'discrepancy' => AiStatus::Discrepancy,
                default => AiStatus::NeedsReview,
            };

            $session->forceFill([
                'ai_status' => $status,
                'ai_confidence' => $confidence,
                'ai_result' => [
                    'findings' => array_values(array_map(fn ($f) => mb_substr((string) $f, 0, 300), $result['findings'] ?? [])),
                    'details' => $result['details'] ?? null,
                    'raw_status' => $result['status'],
                ],
            ])->save();

            $this->log->append($session, 'ai_result', ['status' => $status->value, 'confidence' => $confidence, 'findings' => $result['findings'] ?? []], agentId: $agent->id);

            return $this->verifier->settle($session);
        });
    }

    /**
     * What a complete proof is for this packing, less what came in.
     *
     * @return list<string>
     */
    public function missingEvidence(PackingSession $session): array
    {
        $session->loadMissing(['station.activeCameras', 'evidence']);
        $cameras = $session->station?->activeCameras ?? collect();
        $have = $session->evidence->map(fn (PackingEvidence $e) => $e->kind->value.'#'.$e->camera_id)->all();
        $missing = [];
        $overview = $cameras->where('role', CameraRole::Overview);
        $labelCams = $cameras->where('role', CameraRole::Label);

        foreach ($cameras as $camera) {
            /** @var PackingCamera $camera */
            if (! in_array(EvidenceKind::Video->value.'#'.$camera->id, $have, true)) {
                $missing[] = "Video from {$camera->name}";
            }
        }

        if ($session->state === SessionState::Sealed) {
            $first = $overview->first() ?? $cameras->first();

            if ($first !== null) {
                foreach ([EvidenceKind::OpenPhoto, EvidenceKind::SealedPhoto] as $kind) {
                    if (! in_array($kind->value.'#'.$first->id, $have, true)) {
                        $missing[] = $kind->label().' photo';
                    }
                }
            }

            $labelCam = $labelCams->first() ?? $first;

            if ($labelCam !== null && ! in_array(EvidenceKind::LabelPhoto->value.'#'.$labelCam->id, $have, true)) {
                $missing[] = EvidenceKind::LabelPhoto->label().' photo';
            }
        }

        return $missing;
    }

    private function assertAgentRecords(PackingAgent $agent, PackingSession $session, ?int $cameraId): void
    {
        $session->loadMissing('station');

        if ($session->station === null || $session->station->agent_id !== $agent->id) {
            throw new PackingException('This packing is not recorded by this service.');
        }

        if ($cameraId !== null && ! PackingCamera::query()->whereKey($cameraId)->where('station_id', $session->station_id)->exists()) {
            throw new PackingException('That camera is not at this packing table.');
        }
    }

    private function time(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value) && ! is_numeric($value)) {
            return null;
        }

        try {
            return is_numeric($value) ? CarbonImmutable::createFromTimestampMsUTC((int) $value) : CarbonImmutable::parse($value)->utc();
        } catch (\Throwable) {
            return null;
        }
    }

    private function cleanUp(PackingUpload $upload): void
    {
        File::deleteDirectory($upload->directory());
    }
}
