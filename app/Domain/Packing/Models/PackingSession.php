<?php

declare(strict_types=1);

namespace App\Domain\Packing\Models;

use App\Domain\Marketplace\Models\Marketplace;
use App\Domain\Marketplace\Models\Shipment;
use App\Domain\Packing\Enums\AiStatus;
use App\Domain\Packing\Enums\EvidenceStatus;
use App\Domain\Packing\Enums\SessionState;
use App\Domain\Packing\Enums\Verification;
use App\Domain\Warehousing\Models\Warehouse;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * One parcel packed at one table by one person: from the label scan to
 * the seal, what was expected, what was scanned, and the proof.
 *
 * @property int $id
 * @property string $uuid
 * @property int $shipment_id
 * @property int|null $station_id
 * @property int $packer_id
 * @property int $warehouse_id
 * @property int|null $marketplace_id
 * @property string|null $order_number
 * @property string|null $awb
 * @property string $opened_with
 * @property SessionState $state
 * @property EvidenceStatus $evidence_status
 * @property Verification $verification
 * @property AiStatus $ai_status
 * @property string|null $ai_confidence
 * @property array<string, mixed>|null $ai_result
 * @property list<array{item_id: int, name: string, code: string|null, pieces: int, has_barcode: bool}> $expected
 * @property array<string, int> $scanned
 * @property list<int>|null $by_eye
 * @property list<string>|null $discrepancies
 * @property int $wrong_scans
 * @property int $excess_scans
 * @property string|null $label_code
 * @property bool|null $label_matches
 * @property int|null $expected_weight_grams
 * @property int|null $actual_weight_grams
 * @property Carbon $started_at
 * @property Carbon|null $all_in_at
 * @property Carbon|null $sealed_at
 * @property Carbon|null $ended_at
 * @property string|null $end_reason
 * @property Carbon|null $evidence_completed_at
 * @property Carbon|null $disputed_at
 * @property Carbon|null $dispute_resolved_at
 * @property Carbon|null $evidence_expires_at
 * @property Carbon|null $evidence_purged_at
 */
class PackingSession extends Model
{
    /**
     * Times are kept to the millisecond: they cut the video and are hashed
     * into the record of steps, so the stored time must be the true one.
     */
    protected $dateFormat = 'Y-m-d H:i:s.v';

    protected $fillable = [
        'uuid', 'shipment_id', 'station_id', 'packer_id', 'warehouse_id', 'marketplace_id', 'order_number', 'awb', 'opened_with',
        'state', 'evidence_status', 'verification', 'ai_status', 'ai_confidence', 'ai_result',
        'expected', 'scanned', 'by_eye', 'discrepancies', 'wrong_scans', 'excess_scans', 'label_code', 'label_matches',
        'expected_weight_grams', 'actual_weight_grams', 'started_at', 'all_in_at', 'sealed_at', 'ended_at', 'end_reason',
        'evidence_completed_at', 'reviewed_by', 'reviewed_at', 'review_note', 'disputed_at', 'disputed_by', 'dispute_note',
        'dispute_resolved_at', 'dispute_resolution', 'evidence_expires_at', 'evidence_purged_at',
    ];

    protected function casts(): array
    {
        return [
            'state' => SessionState::class,
            'evidence_status' => EvidenceStatus::class,
            'verification' => Verification::class,
            'ai_status' => AiStatus::class,
            'ai_result' => 'array',
            'expected' => 'array',
            'scanned' => 'array',
            'by_eye' => 'array',
            'discrepancies' => 'array',
            'label_matches' => 'boolean',
            'wrong_scans' => 'integer',
            'excess_scans' => 'integer',
            'expected_weight_grams' => 'integer',
            'actual_weight_grams' => 'integer',
            'started_at' => 'datetime',
            'all_in_at' => 'datetime',
            'sealed_at' => 'datetime',
            'ended_at' => 'datetime',
            'evidence_completed_at' => 'datetime',
            'reviewed_at' => 'datetime',
            'disputed_at' => 'datetime',
            'dispute_resolved_at' => 'datetime',
            'evidence_expires_at' => 'datetime',
            'evidence_purged_at' => 'datetime',
        ];
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }

    public function shipment(): BelongsTo
    {
        return $this->belongsTo(Shipment::class);
    }

    public function station(): BelongsTo
    {
        return $this->belongsTo(PackingStation::class, 'station_id');
    }

    public function packer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'packer_id');
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    public function marketplace(): BelongsTo
    {
        return $this->belongsTo(Marketplace::class);
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function disputer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'disputed_by');
    }

    /** @return HasMany<PackingSessionEvent, $this> */
    public function events(): HasMany
    {
        return $this->hasMany(PackingSessionEvent::class, 'session_id')->orderBy('seq');
    }

    /** @return HasMany<PackingEvidence, $this> */
    public function evidence(): HasMany
    {
        return $this->hasMany(PackingEvidence::class, 'session_id');
    }

    /** @return HasMany<PackingOverride, $this> */
    public function overrides(): HasMany
    {
        return $this->hasMany(PackingOverride::class, 'session_id');
    }

    public function isDisputeOpen(): bool
    {
        return $this->disputed_at !== null && $this->dispute_resolved_at === null;
    }

    /** Seconds from the label scan to the seal. */
    public function packingSeconds(): ?int
    {
        return $this->sealed_at === null ? null : max(0, (int) round(($this->sealed_at->getTimestampMs() - $this->started_at->getTimestampMs()) / 1000));
    }

    public function reference(): string
    {
        return $this->order_number ?? $this->awb ?? $this->opened_with;
    }
}
