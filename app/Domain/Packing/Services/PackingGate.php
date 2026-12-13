<?php

declare(strict_types=1);

namespace App\Domain\Packing\Services;

use App\Domain\Marketplace\Models\Shipment;
use App\Domain\Packing\Enums\SessionState;
use App\Domain\Packing\Models\PackingOverride;
use App\Domain\Packing\Models\PackingSession;
use App\Domain\Packing\Models\PackingStation;
use Illuminate\Support\Collection;

/**
 * The courier's gate. In a store whose packing tables require camera
 * evidence, a parcel goes out only when its packing is verified, or a
 * supervisor has let it go with a reason. Stores without such a table
 * work as before.
 */
final class PackingGate
{
    /**
     * Why each parcel may not go yet; parcels that may go are left out.
     *
     * @param  iterable<Shipment>  $shipments
     * @return array<int, string> shipment id => reason
     */
    public function blocked(iterable $shipments): array
    {
        $shipments = Collection::make($shipments);

        if ($shipments->isEmpty()) {
            return [];
        }

        $guarded = PackingStation::query()
            ->where('is_active', true)
            ->where('require_evidence', true)
            ->whereIn('warehouse_id', $shipments->pluck('warehouse_id')->unique()->all())
            ->pluck('warehouse_id')
            ->unique()
            ->all();

        $watched = $shipments->filter(fn (Shipment $s) => in_array($s->warehouse_id, $guarded, true));

        if ($watched->isEmpty()) {
            return [];
        }

        $ids = $watched->pluck('id')->all();
        $overridden = PackingOverride::query()->whereIn('shipment_id', $ids)->pluck('shipment_id')->unique()->flip();
        $sessions = PackingSession::query()
            ->whereIn('shipment_id', $ids)
            ->where('state', SessionState::Sealed->value)
            ->orderByDesc('sealed_at')
            ->get(['id', 'shipment_id', 'verification', 'evidence_status', 'discrepancies'])
            ->unique('shipment_id')
            ->keyBy('shipment_id');

        $blocked = [];

        foreach ($watched as $shipment) {
            if ($overridden->has($shipment->id)) {
                continue;
            }

            $session = $sessions->get($shipment->id);

            if ($session === null) {
                $blocked[$shipment->id] = 'Not packed at a camera table: no packing evidence.';

                continue;
            }

            if (! $session->verification->letsDispatch()) {
                $why = $session->discrepancies ? ' ('.implode('; ', array_slice($session->discrepancies, 0, 2)).')' : '';
                $blocked[$shipment->id] = 'Packing '.mb_strtolower($session->verification->label()).$why.'.';
            }
        }

        return $blocked;
    }

    public function reasonFor(Shipment $shipment): ?string
    {
        return $this->blocked([$shipment])[$shipment->id] ?? null;
    }
}
