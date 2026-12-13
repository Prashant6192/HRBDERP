<?php

declare(strict_types=1);

namespace App\Domain\Packing\Services;

use App\Domain\Packing\Exceptions\PackingException;
use App\Domain\Packing\Models\PackingEvidence;
use App\Domain\Packing\Models\PackingSession;
use App\Domain\Packing\Models\PackingSessionEvent;
use Illuminate\Support\Facades\File;
use ZipArchive;

/**
 * One ZIP for a marketplace dispute or a customer complaint: the video, the
 * photographs, a summary anyone can read, every step with its time, and the
 * SHA-256 of each file so the copy can be shown to be the original.
 */
final class EvidencePackage
{
    public function __construct(
        private readonly EvidenceStore $store,
        private readonly PackingEventLog $log,
    ) {}

    /** The ZIP's path on the server's disk; delete it after sending. */
    public function build(PackingSession $session): string
    {
        if (! class_exists(ZipArchive::class)) {
            throw new PackingException('ZIP files cannot be made on this server.');
        }

        $session->loadMissing(['shipment.marketplace', 'shipment.brand', 'packer', 'station.warehouse', 'warehouse', 'evidence.camera', 'events.user', 'overrides.user', 'reviewer']);
        $dir = storage_path('app/packing-packages/'.$session->uuid.'-'.bin2hex(random_bytes(4)));
        File::ensureDirectoryExists($dir);
        $zipPath = $dir.'.zip';

        $zip = new ZipArchive;

        if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new PackingException('The evidence package could not be made.');
        }

        $sums = [];
        $files = [];

        foreach ($session->evidence as $evidence) {
            /** @var PackingEvidence $evidence */
            if ($evidence->isPurged()) {
                $files[] = ['file' => $evidence->filename(), 'kind' => $evidence->kind->label(), 'status' => 'removed after the keeping period', 'sha256' => $evidence->sha256];

                continue;
            }

            $local = $dir.'/'.$evidence->filename();

            if (! $this->store->copyToLocal($evidence, $local)) {
                $files[] = ['file' => $evidence->filename(), 'kind' => $evidence->kind->label(), 'status' => 'could not be read from storage', 'sha256' => $evidence->sha256];

                continue;
            }

            $now = hash_file('sha256', $local);
            $zip->addFile($local, 'evidence/'.$evidence->filename());
            $sums[] = "{$evidence->sha256}  evidence/{$evidence->filename()}";
            $files[] = [
                'file' => 'evidence/'.$evidence->filename(),
                'kind' => $evidence->kind->label(),
                'camera' => $evidence->camera?->name,
                'bytes' => $evidence->bytes,
                'sha256' => $evidence->sha256,
                'matches_upload' => $now === $evidence->sha256,
                'from' => $evidence->started_at?->toIso8601String(),
                'to' => $evidence->ended_at?->toIso8601String(),
                'breaks_in_recording' => $evidence->gaps,
            ];
        }

        $tz = (string) config('erp.company.timezone');
        $shipment = $session->shipment;
        $manifest = [
            'generated_at' => now()->toIso8601String(),
            'order_id' => $session->order_number,
            'awb' => $session->awb,
            'sales_channel' => $shipment?->marketplace?->name,
            'brand' => $shipment?->brand?->name,
            'courier' => $shipment?->courier,
            'packer' => ['name' => $session->packer?->name, 'employee_id' => $session->packer?->employee_code],
            'warehouse' => $session->warehouse?->name,
            'packing_station' => $session->station ? ['code' => $session->station->code, 'name' => $session->station->name] : null,
            'cameras' => $session->evidence->pluck('camera.name')->filter()->unique()->values()->all(),
            'started_at' => $session->started_at->toIso8601String(),
            'sealed_at' => $session->sealed_at?->toIso8601String(),
            'packing_seconds' => $session->packingSeconds(),
            'expected' => array_map(fn (array $r) => ['product' => $r['name'], 'pieces' => $r['pieces']], $session->expected),
            'scanned' => collect($session->expected)->map(fn (array $r) => ['product' => $r['name'], 'pieces' => (int) (((array) $session->scanned)[(string) $r['item_id']] ?? 0), 'by_eye' => in_array($r['item_id'], $session->by_eye ?? [], true)])->all(),
            'wrong_product_scans_stopped' => $session->wrong_scans,
            'extra_piece_scans_stopped' => $session->excess_scans,
            'label_scanned_at_seal' => $session->label_code,
            'label_matches' => $session->label_matches,
            'weight_grams' => ['expected' => $session->expected_weight_grams, 'actual' => $session->actual_weight_grams],
            'visual_check' => $session->ai_status->value === 'off' ? null : ['status' => $session->ai_status->label(), 'confidence' => $session->ai_confidence, 'findings' => $session->ai_result['findings'] ?? []],
            'verification' => $session->verification->label(),
            'discrepancies' => $session->discrepancies ?? [],
            'reviewed' => $session->reviewed_at ? ['by' => $session->reviewer?->name, 'at' => $session->reviewed_at->toIso8601String(), 'note' => $session->review_note] : null,
            'overrides' => $session->overrides->map(fn ($o) => ['by' => $o->user?->name, 'at' => $o->created_at->toIso8601String(), 'reason' => $o->reason])->all(),
            'complaint' => $session->disputed_at ? ['raised_at' => $session->disputed_at->toIso8601String(), 'note' => $session->dispute_note, 'resolved_at' => $session->dispute_resolved_at?->toIso8601String(), 'resolution' => $session->dispute_resolution] : null,
            'event_chain_intact' => $this->log->firstBreak($session) === null,
            'files' => $files,
            'events' => $session->events->map(fn (PackingSessionEvent $e) => [
                'seq' => $e->seq, 'type' => $e->type, 'at' => $e->occurred_at->toIso8601String(), 'by' => $e->user?->name,
                'item_id' => $e->item_id, 'code' => $e->code, 'data' => $e->data, 'hash' => $e->hash,
            ])->all(),
        ];

        $zip->addFromString('manifest.json', json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        $zip->addFromString('summary.html', view('pdf.packing-evidence', ['m' => $manifest, 'tz' => $tz])->render());
        $zip->addFromString('SHA256SUMS.txt', implode("\n", $sums)."\n");
        $zip->close();

        File::deleteDirectory($dir);

        return $zipPath;
    }

    public function filename(PackingSession $session): string
    {
        return 'packing-evidence-'.preg_replace('/[^A-Za-z0-9_-]+/', '-', $session->reference()).'.zip';
    }
}
