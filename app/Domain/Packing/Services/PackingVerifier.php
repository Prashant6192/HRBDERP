<?php

declare(strict_types=1);

namespace App\Domain\Packing\Services;

use App\Domain\Packing\Enums\AiStatus;
use App\Domain\Packing\Enums\EvidenceStatus;
use App\Domain\Packing\Enums\SessionState;
use App\Domain\Packing\Enums\Verification;
use App\Domain\Packing\Models\PackingOverride;
use App\Domain\Packing\Models\PackingSession;

/**
 * The verdict on a sealed packing, worked out again whenever something
 * about it changes: the evidence arrives, the visual check answers, a
 * person reviews it, a supervisor overrides it.
 *
 * Verified needs every piece scanned (the seal refuses otherwise), the
 * label matched, and — at a table with cameras — the whole proof in. The
 * visual check and the scale can only hold a parcel for a person; they
 * never pass one on their own.
 */
final class PackingVerifier
{
    public function settle(PackingSession $session): PackingSession
    {
        if ($session->state !== SessionState::Sealed) {
            return $session;
        }

        $session->loadMissing('station');
        $issues = [];
        $failed = false;
        $hold = false;
        $waiting = false;

        $byEye = collect($session->expected)->whereIn('item_id', $session->by_eye ?? []);

        // A product with no barcode on file can only be checked by eye; a
        // barcode that would not scan waits for a supervisor to watch it.
        if ($byEye->isNotEmpty()) {
            $issues[] = 'Checked by eye, not by barcode: '.$byEye->pluck('name')->implode(', ');
            $hold = $hold || $byEye->contains(fn (array $row): bool => (bool) ($row['has_barcode'] ?? false));
        }

        if ($session->wrong_scans > 0) {
            $issues[] = "{$session->wrong_scans} wrong product scan(s) stopped";
        }

        if ($session->excess_scans > 0) {
            $issues[] = "{$session->excess_scans} extra piece(s) stopped";
        }

        if ($session->actual_weight_grams !== null && $session->expected_weight_grams !== null) {
            $tolerance = $session->station?->weight_tolerance_grams ?? 50;
            $off = $session->actual_weight_grams - $session->expected_weight_grams;

            if (abs($off) > $tolerance) {
                $issues[] = sprintf('Weighed %d g, expected %d g (%+d g)', $session->actual_weight_grams, $session->expected_weight_grams, $off);
                $hold = true;
            }
        }

        switch ($session->evidence_status) {
            case EvidenceStatus::Awaiting:
                $waiting = true;
                break;
            case EvidenceStatus::Incomplete:
                $issues[] = 'Camera evidence missing or interrupted';
                $failed = (bool) $session->station?->require_evidence;
                break;
            default:
                break;
        }

        if ($session->ai_status === AiStatus::Pending) {
            $waiting = true;
        } elseif (in_array($session->ai_status, [AiStatus::Discrepancy, AiStatus::NeedsReview], true)) {
            $issues = [...$issues, ...array_map(fn ($f) => 'Visual check: '.$f, (array) ($session->ai_result['findings'] ?? ['not sure of what it saw']))];
            $hold = true;
        }

        // A person looked at it and found it right.
        if ($session->reviewed_at !== null) {
            $hold = false;
        }

        $verdict = match (true) {
            PackingOverride::query()->where('shipment_id', $session->shipment_id)->exists() => Verification::Overridden,
            $failed => Verification::Failed,
            $hold => Verification::NeedsReview,
            $waiting => Verification::Pending,
            default => Verification::Verified,
        };

        $session->forceFill(['verification' => $verdict, 'discrepancies' => $issues === [] ? null : array_values($issues)])->save();

        return $session;
    }
}
