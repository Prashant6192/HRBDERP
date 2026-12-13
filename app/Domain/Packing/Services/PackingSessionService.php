<?php

declare(strict_types=1);

namespace App\Domain\Packing\Services;

use App\Domain\Marketplace\Models\Shipment;
use App\Domain\Marketplace\Support\PackCheck;
use App\Domain\MasterData\Models\Item;
use App\Domain\Packing\Enums\AiStatus;
use App\Domain\Packing\Enums\EvidenceStatus;
use App\Domain\Packing\Enums\SessionState;
use App\Domain\Packing\Enums\Verification;
use App\Domain\Packing\Exceptions\PackingException;
use App\Domain\Packing\Models\PackingSession;
use App\Domain\Packing\Models\PackingSetting;
use App\Domain\Packing\Models\PackingStation;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * One parcel at one packing table: opened by its label, proved product by
 * product, sealed by its label again.
 *
 * The packing screen answers each scan at once from what it holds; every
 * scan also comes here, in order, and is checked again against the order.
 * What is written here — not what the screen showed — decides whether the
 * parcel is verified.
 */
final class PackingSessionService
{
    public function __construct(
        private readonly PackingEventLog $log,
        private readonly PackingVerifier $verifier,
    ) {}

    /**
     * The label is scanned: the packing begins, and with it the recording
     * (the recording service cuts the video from a few seconds before).
     */
    public function start(Shipment $shipment, ?PackingStation $station, User $packer, string $code): PackingSession
    {
        if (! $shipment->status->awaitsPacking()) {
            throw new PackingException('This parcel is not waiting to be packed.');
        }

        if ($station !== null) {
            if (! $station->is_active) {
                throw new PackingException("Packing table {$station->name} is switched off. Choose another table.");
            }

            if ($station->warehouse_id !== $shipment->warehouse_id) {
                throw new PackingException("This parcel ships from another store. Table {$station->name} packs for {$station->warehouse?->name}.");
            }

            $station->loadMissing('activeCameras');
            $down = $station->downCameras();

            if ($station->block_when_camera_offline && $down !== []) {
                throw new PackingException('The camera is not recording ('.implode(', ', $down).'). Packing at this table is stopped until it is back. Tell your supervisor.');
            }
        }

        return DB::transaction(function () use ($shipment, $station, $packer, $code): PackingSession {
            Shipment::query()->whereKey($shipment->id)->lockForUpdate()->first(['id']);

            $open = PackingSession::query()->where('shipment_id', $shipment->id)->where('state', SessionState::Open->value)->with('packer:id,name', 'station:id,name')->first();

            if ($open !== null) {
                // The same person at the same table scanning the label again
                // carries on with what they had.
                if ($open->packer_id === $packer->id && $open->station_id === $station?->id) {
                    return $open;
                }

                $since = $open->started_at->timezone(config('erp.company.timezone'))->format('g:i A');

                throw new PackingException("This parcel is already being packed by {$open->packer?->name}".($open->station ? " at {$open->station->name}" : '')." since {$since}. One parcel is packed once: put this label aside and tell your supervisor.");
            }

            // A table packs one parcel at a time: a new label at a table
            // puts aside whatever it had open.
            if ($station !== null) {
                PackingSession::query()->where('station_id', $station->id)->where('state', SessionState::Open->value)->get()
                    ->each(fn (PackingSession $s) => $this->close($s, SessionState::Abandoned, 'Another label was scanned at the table', $packer->id));
            }

            $rows = PackCheck::for($shipment);
            $weights = Item::query()->whereKey(array_column($rows, 'item_id'))->pluck('unit_weight_grams', 'id');
            $expectedWeight = null;

            foreach ($rows as $row) {
                $each = $weights->get($row['item_id']);
                $expectedWeight = $each === null || $expectedWeight === false ? false : ($expectedWeight ?? 0) + $each * $row['pieces'];
            }

            $records = $station?->records() ?? false;
            $retention = PackingSetting::current()->retention_days;

            $session = PackingSession::create([
                'uuid' => (string) Str::uuid7(),
                'shipment_id' => $shipment->id,
                'station_id' => $station?->id,
                'packer_id' => $packer->id,
                'warehouse_id' => $shipment->warehouse_id,
                'marketplace_id' => $shipment->marketplace_id,
                'order_number' => $shipment->order_number,
                'awb' => $shipment->awb,
                'opened_with' => mb_substr(trim($code), 0, 255),
                'state' => SessionState::Open,
                'evidence_status' => $records ? EvidenceStatus::Awaiting : EvidenceStatus::NotRequired,
                'verification' => Verification::Pending,
                'ai_status' => $records && $station?->ai_enabled ? AiStatus::Pending : AiStatus::Off,
                'expected' => array_map(fn (array $r) => [
                    'item_id' => $r['item_id'],
                    'name' => $r['full_name'],
                    'pieces' => $r['pieces'],
                    'codes' => $r['codes'],
                    'has_barcode' => $r['has_barcode'],
                ], $rows),
                'scanned' => (object) [],
                'expected_weight_grams' => is_int($expectedWeight) ? $expectedWeight : null,
                'started_at' => CarbonImmutable::now(),
                'evidence_expires_at' => now()->addDays($retention),
            ]);

            $this->log->append($session, 'opened', [
                'station' => $station?->code,
                'cameras' => $station?->activeCameras->pluck('id')->all() ?? [],
                'cameras_down' => $station?->downCameras() ?? [],
                'expected' => array_map(fn (array $r) => ['item_id' => $r['item_id'], 'pieces' => $r['pieces']], $rows),
            ], $packer->id, code: $code);

            return $session;
        });
    }

    /**
     * A product's barcode, scanned at the table. Refused when it is not in
     * the order, or there are already enough of it.
     *
     * @return array{result: string, message: string, item_id: int|null, done: array<string, int>, all_in: bool}
     */
    public function scanProduct(PackingSession $session, string $code, User $user): array
    {
        return DB::transaction(function () use ($session, $code, $user): array {
            $session = PackingSession::query()->lockForUpdate()->findOrFail($session->id);
            $this->assertOpen($session);

            $scanned = strtoupper(trim($code));
            $done = $this->done($session);
            $rows = collect($session->expected);

            $row = $rows->first(fn (array $r) => isset($r['codes'][$scanned]) && ($done[$r['item_id']] ?? 0) < $r['pieces'])
                ?? $rows->first(fn (array $r) => isset($r['codes'][$scanned]));

            if ($row !== null && ($done[$row['item_id']] ?? 0) < $row['pieces']) {
                $done[$row['item_id']] = min($row['pieces'], ($done[$row['item_id']] ?? 0) + (int) $row['codes'][$scanned]);
                $session->scanned = $this->asMap($done);
                $allIn = $this->allIn($session);
                $session->save();
                $this->log->append($session, 'product_ok', ['pieces' => $done[$row['item_id']], 'of' => $row['pieces']], $user->id, $row['item_id'], $code);

                if ($allIn && $session->all_in_at === null) {
                    $session->forceFill(['all_in_at' => CarbonImmutable::now()])->save();
                    $this->log->append($session, 'all_in', null, $user->id);
                }

                return ['result' => 'ok', 'message' => "{$row['name']}: {$done[$row['item_id']]} of {$row['pieces']}", 'item_id' => $row['item_id'], 'done' => $this->asMap($done), 'all_in' => $allIn];
            }

            if ($row !== null) {
                $session->increment('excess_scans');
                $this->log->append($session, 'excess', ['pieces' => $row['pieces']], $user->id, $row['item_id'], $code);

                return ['result' => 'excess', 'message' => "{$row['name']} is already in: this parcel takes {$row['pieces']}.", 'item_id' => $row['item_id'], 'done' => $this->asMap($done), 'all_in' => $this->allIn($session)];
            }

            if ($this->isLabel($session, $scanned)) {
                return ['result' => 'label', 'message' => 'That is the label. Scan the products.', 'item_id' => null, 'done' => $this->asMap($done), 'all_in' => $this->allIn($session)];
            }

            $other = $this->productFor($scanned);

            if ($other === null) {
                $this->log->append($session, 'not_product', null, $user->id, code: $code);

                return ['result' => 'not_product', 'message' => 'That barcode is not on any product.', 'item_id' => null, 'done' => $this->asMap($done), 'all_in' => $this->allIn($session)];
            }

            $session->increment('wrong_scans');
            $this->log->append($session, 'wrong_product', ['name' => $other->name], $user->id, $other->id, $code);

            return ['result' => 'wrong', 'message' => "Wrong product: {$other->name} is not in this order.", 'item_id' => $other->id, 'done' => $this->asMap($done), 'all_in' => $this->allIn($session)];
        });
    }

    /**
     * Products checked by eye because no barcode on file would prove them.
     * Only a product with no barcode can be passed this way.
     *
     * @param  list<int>  $itemIds
     */
    public function passByEye(PackingSession $session, array $itemIds, User $user, bool $evenWithBarcode = false): PackingSession
    {
        return DB::transaction(function () use ($session, $itemIds, $user, $evenWithBarcode): PackingSession {
            $session = PackingSession::query()->lockForUpdate()->findOrFail($session->id);
            $this->assertOpen($session);
            $done = $this->done($session);
            $eye = $session->by_eye ?? [];

            foreach ($session->expected as $row) {
                if (! in_array($row['item_id'], $itemIds, true) || ($done[$row['item_id']] ?? 0) >= $row['pieces']) {
                    continue;
                }

                // A barcode that will not scan may be passed only by someone
                // allowed to; the packing then waits for a supervisor's review.
                if ($row['has_barcode'] && ! $evenWithBarcode) {
                    throw new PackingException("{$row['name']} has a barcode: scan it.");
                }

                $done[$row['item_id']] = $row['pieces'];
                $eye[] = $row['item_id'];
                $this->log->append($session, 'by_eye', ['pieces' => $row['pieces'], 'has_barcode' => (bool) $row['has_barcode']], $user->id, $row['item_id']);
            }

            $session->scanned = $this->asMap($done);
            $session->by_eye = array_values(array_unique($eye));
            $session->save();

            if ($this->allIn($session) && $session->all_in_at === null) {
                $session->forceFill(['all_in_at' => CarbonImmutable::now()])->save();
                $this->log->append($session, 'all_in', null, $user->id);
            }

            return $session;
        });
    }

    /**
     * The parcel is sealed and its label scanned again. Refused unless every
     * piece was proved and the label is this parcel's.
     */
    public function seal(PackingSession $session, string $labelCode, User $user, ?int $weightGrams = null): PackingSession
    {
        return DB::transaction(function () use ($session, $labelCode, $user, $weightGrams): PackingSession {
            $session = PackingSession::query()->lockForUpdate()->with('station')->findOrFail($session->id);

            if ($session->state === SessionState::Sealed) {
                return $session;
            }

            $this->assertOpen($session);

            $missing = $this->missing($session);

            if ($missing !== []) {
                $this->log->append($session, 'seal_refused', ['missing' => $missing], $user->id, code: $labelCode);

                throw new PackingException('Not everything is in: '.implode(', ', $missing).'. Scan them before sealing.');
            }

            if (! $this->isLabel($session, strtoupper(trim($labelCode)))) {
                $this->log->append($session, 'label_mismatch', null, $user->id, code: $labelCode);

                throw new PackingException('That label is not this parcel\'s. Scan the label on this parcel.');
            }

            if ($session->station?->weight_check && $weightGrams === null && $session->expected_weight_grams !== null) {
                throw new PackingException('Weigh the parcel and enter its weight before sealing.');
            }

            $now = CarbonImmutable::now();
            $session->forceFill([
                'state' => SessionState::Sealed,
                'label_code' => mb_substr(trim($labelCode), 0, 255),
                'label_matches' => true,
                'actual_weight_grams' => $weightGrams,
                'all_in_at' => $session->all_in_at ?? $now,
                'sealed_at' => $now,
                'ended_at' => $now,
            ])->save();

            $this->log->append($session, 'sealed', ['weight_grams' => $weightGrams], $user->id, code: $labelCode, at: $now);

            return $this->verifier->settle($session);
        });
    }

    /** The packer put the parcel aside, or walked away from it. */
    public function abandon(PackingSession $session, string $reason, ?int $userId): PackingSession
    {
        return DB::transaction(function () use ($session, $reason, $userId): PackingSession {
            $session = PackingSession::query()->lockForUpdate()->findOrFail($session->id);

            return $session->state === SessionState::Open ? $this->close($session, SessionState::Abandoned, $reason, $userId) : $session;
        });
    }

    /**
     * Products still to go in, by name.
     *
     * @return list<string>
     */
    public function missing(PackingSession $session): array
    {
        $done = $this->done($session);

        return collect($session->expected)
            ->filter(fn (array $r) => ($done[$r['item_id']] ?? 0) < $r['pieces'])
            ->map(fn (array $r) => sprintf('%s (%d of %d)', $r['name'], $done[$r['item_id']] ?? 0, $r['pieces']))
            ->values()
            ->all();
    }

    private function close(PackingSession $session, SessionState $state, string $reason, ?int $userId): PackingSession
    {
        $session->forceFill(['state' => $state, 'ended_at' => CarbonImmutable::now(), 'end_reason' => mb_substr($reason, 0, 255)])->save();
        $this->log->append($session, 'abandoned', ['reason' => $reason], $userId);

        return $session;
    }

    private function assertOpen(PackingSession $session): void
    {
        if ($session->state !== SessionState::Open) {
            throw new PackingException($session->state === SessionState::Sealed ? 'This parcel is already sealed.' : 'This packing was put aside. Scan the label to start again.');
        }
    }

    /** @return array<int, int> */
    private function done(PackingSession $session): array
    {
        $done = [];

        foreach ((array) $session->scanned as $itemId => $pieces) {
            $done[(int) $itemId] = (int) $pieces;
        }

        return $done;
    }

    /**
     * @param  array<int, int>  $done
     * @return array<string, int>
     */
    private function asMap(array $done): array
    {
        $map = [];

        foreach ($done as $itemId => $pieces) {
            $map[(string) $itemId] = $pieces;
        }

        return $map;
    }

    private function allIn(PackingSession $session): bool
    {
        return $this->missing($session) === [];
    }

    private function isLabel(PackingSession $session, string $scanned): bool
    {
        $session->loadMissing('shipment');
        $codes = array_filter([$session->opened_with, $session->shipment?->awb, $session->shipment?->alt_code, $session->shipment?->order_number]);

        return in_array($scanned, array_map(fn ($c) => strtoupper(trim((string) $c)), $codes), true);
    }

    private function productFor(string $code): ?Item
    {
        return Item::query()
            ->where(fn ($q) => $q->whereRaw('upper(barcode) = ?', [$code])->orWhereRaw('upper(code) = ?', [$code]))
            ->first(['id', 'name']);
    }
}
