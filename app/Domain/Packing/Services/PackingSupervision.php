<?php

declare(strict_types=1);

namespace App\Domain\Packing\Services;

use App\Domain\Audit\Enums\AuditAction;
use App\Domain\Audit\Services\AuditLogger;
use App\Domain\Marketplace\Models\Shipment;
use App\Domain\Packing\Enums\AiStatus;
use App\Domain\Packing\Enums\SessionState;
use App\Domain\Packing\Exceptions\PackingException;
use App\Domain\Packing\Models\PackingOverride;
use App\Domain\Packing\Models\PackingSession;
use App\Domain\Packing\Models\PackingSetting;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * What a supervisor does to a packing: look at a held one and pass it, let
 * a parcel go without its proof, record a customer's complaint against it
 * and settle the complaint. Each needs a reason, and each is kept in the
 * packing's own chain of events and in the audit log.
 */
final class PackingSupervision
{
    public function __construct(
        private readonly PackingEventLog $log,
        private readonly PackingVerifier $verifier,
        private readonly PackingGate $gate,
        private readonly AuditLogger $audit,
    ) {}

    public function override(Shipment $shipment, User $user, string $reason): PackingOverride
    {
        $reason = trim($reason);

        if (mb_strlen($reason) < 10) {
            throw new PackingException('Write why this parcel may go without its proof (at least 10 characters).');
        }

        $missing = $this->gate->reasonFor($shipment);

        if ($missing === null) {
            throw new PackingException('This parcel is not held: it can be handed over as it is.');
        }

        return DB::transaction(function () use ($shipment, $user, $reason, $missing): PackingOverride {
            $session = PackingSession::query()->where('shipment_id', $shipment->id)->where('state', SessionState::Sealed->value)->latest('sealed_at')->first();

            $override = PackingOverride::create([
                'shipment_id' => $shipment->id,
                'session_id' => $session?->id,
                'user_id' => $user->id,
                'reason' => mb_substr($reason, 0, 500),
                'missing' => [$missing],
                'created_at' => now(),
            ]);

            if ($session !== null) {
                $this->log->append($session, 'override', ['reason' => $reason, 'missing' => $missing], $user->id);
                $this->verifier->settle($session);
            }

            $this->audit->log(AuditAction::PackingOverride, $shipment, newValues: ['reason' => $reason, 'missing' => $missing], description: "Let {$shipment->reference()} go to the courier without full packing proof", actor: $user);

            return $override;
        });
    }

    /** A person looked at a held packing (the video, the photos) and found it right. */
    public function review(PackingSession $session, User $user, string $note): PackingSession
    {
        $note = trim($note);

        if (mb_strlen($note) < 5) {
            throw new PackingException('Write what you checked (at least 5 characters).');
        }

        if ($session->state !== SessionState::Sealed) {
            throw new PackingException('Only a sealed packing can be reviewed.');
        }

        return DB::transaction(function () use ($session, $user, $note): PackingSession {
            $session->forceFill([
                'reviewed_by' => $user->id,
                'reviewed_at' => now(),
                'review_note' => mb_substr($note, 0, 500),
                'ai_status' => in_array($session->ai_status, [AiStatus::Discrepancy, AiStatus::NeedsReview, AiStatus::Pending], true) ? AiStatus::Reviewed : $session->ai_status,
            ])->save();

            $this->log->append($session, 'reviewed', ['note' => $note], $user->id);
            $this->audit->log(AuditAction::PackingReviewed, $session->shipment, newValues: ['note' => $note], description: 'Reviewed the packing evidence', actor: $user);

            return $this->verifier->settle($session);
        });
    }

    public function dispute(PackingSession $session, User $user, string $note): PackingSession
    {
        $note = trim($note);

        if (mb_strlen($note) < 5) {
            throw new PackingException('Write what the customer or marketplace says (at least 5 characters).');
        }

        return DB::transaction(function () use ($session, $user, $note): PackingSession {
            $session->forceFill([
                'disputed_at' => now(),
                'disputed_by' => $user->id,
                'dispute_note' => mb_substr($note, 0, 500),
                'dispute_resolved_at' => null,
                'dispute_resolution' => null,
            ])->save();

            $this->log->append($session, 'disputed', ['note' => $note], $user->id);

            return $session;
        });
    }

    public function resolve(PackingSession $session, User $user, string $resolution): PackingSession
    {
        $resolution = trim($resolution);

        if (! $session->isDisputeOpen()) {
            throw new PackingException('There is no open complaint on this packing.');
        }

        if (mb_strlen($resolution) < 5) {
            throw new PackingException('Write how the complaint was settled (at least 5 characters).');
        }

        return DB::transaction(function () use ($session, $user, $resolution): PackingSession {
            $retention = PackingSetting::current()->retention_days;
            $session->forceFill([
                'dispute_resolved_at' => now(),
                'dispute_resolution' => mb_substr($resolution, 0, 500),
                // Kept the usual time from the day the complaint closed.
                'evidence_expires_at' => now()->addDays($retention),
            ])->save();

            $this->log->append($session, 'dispute_resolved', ['resolution' => $resolution], $user->id);

            return $session;
        });
    }
}
