<?php

declare(strict_types=1);

namespace App\Http\Controllers\Packing;

use App\Domain\Marketplace\Services\OnlineOrderAccess;
use App\Domain\Marketplace\Services\OnlineOrderService;
use App\Domain\Packing\Exceptions\PackingException;
use App\Domain\Packing\Models\PackingCamera;
use App\Domain\Packing\Models\PackingSession;
use App\Domain\Packing\Models\PackingStation;
use App\Domain\Packing\Services\PackingSessionService;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * The packing screen's calls to the camera table: a packing starts when a
 * label is scanned, each product scan is checked again here, and the
 * packer can put the parcel aside. The seal itself is the label scan that
 * packs the parcel (ParcelController::scan).
 */
class PackingStationController extends Controller
{
    public function __construct(
        private readonly PackingSessionService $sessions,
        private readonly OnlineOrderService $orders,
        private readonly OnlineOrderAccess $access,
    ) {}

    public function start(Request $request): JsonResponse
    {
        $this->authorize('marketplace.pack');
        $user = $request->user();
        $data = $request->validate([
            'code' => ['required', 'string', 'max:255'],
            'station_id' => ['nullable', 'integer', Rule::exists('packing_stations', 'id')],
        ]);

        $shipment = $this->orders->findByCode($data['code']);

        if ($shipment === null) {
            return response()->json(['ok' => false, 'message' => "No parcel has the code {$data['code']}."], 404);
        }

        if (! $this->access->canWorkIn($user, $shipment->warehouse)) {
            return response()->json(['ok' => false, 'message' => 'This parcel ships from a store you do not work in.'], 403);
        }

        $station = isset($data['station_id']) ? PackingStation::query()->with(['activeCameras', 'warehouse:id,name'])->find($data['station_id']) : null;

        if ($station !== null && ! $this->access->canWorkIn($user, $station->warehouse)) {
            return response()->json(['ok' => false, 'message' => 'That packing table is in a store you do not work in.'], 403);
        }

        try {
            $session = $this->sessions->start($shipment, $station, $user, $data['code']);
        } catch (PackingException $e) {
            return response()->json(['ok' => false, 'message' => $e->getMessage()], 422);
        }

        return response()->json([
            'ok' => true,
            'session' => $session->uuid,
            'recording' => $station?->records() ?? false,
            'cameras_down' => $station?->downCameras() ?? [],
            'expected_weight_grams' => $session->expected_weight_grams,
        ]);
    }

    public function scan(Request $request, PackingSession $session): JsonResponse
    {
        $this->authorize('marketplace.pack');
        $this->assertMine($request->user(), $session);
        $data = $request->validate(['code' => ['required', 'string', 'max:255']]);

        try {
            return response()->json(['ok' => true, ...$this->sessions->scanProduct($session, $data['code'], $request->user())]);
        } catch (PackingException $e) {
            return response()->json(['ok' => false, 'message' => $e->getMessage()], 422);
        }
    }

    public function byEye(Request $request, PackingSession $session): JsonResponse
    {
        $this->authorize('marketplace.pack');
        $user = $request->user();
        $this->assertMine($user, $session, allowSupervisor: true);
        $data = $request->validate(['item_ids' => ['required', 'array', 'min:1', 'max:20'], 'item_ids.*' => ['integer']]);

        try {
            $session = $this->sessions->passByEye($session, array_map('intval', $data['item_ids']), $user, $user->can('marketplace.print') || $user->can('marketplace.manage'));
        } catch (PackingException $e) {
            return response()->json(['ok' => false, 'message' => $e->getMessage()], 422);
        }

        return response()->json(['ok' => true, 'missing' => $this->sessions->missing($session)]);
    }

    public function abandon(Request $request, PackingSession $session): JsonResponse
    {
        $this->authorize('marketplace.pack');
        $this->assertMine($request->user(), $session, allowSupervisor: true);
        $data = $request->validate(['reason' => ['nullable', 'string', 'max:255']]);
        $this->sessions->abandon($session, $data['reason'] ?? 'Put aside at the table', $request->user()->id);

        return response()->json(['ok' => true]);
    }

    /** The table's cameras and recording service, for the light on the packing screen. */
    public function status(Request $request, PackingStation $station): JsonResponse
    {
        $this->authorize('marketplace.pack');
        $station->load(['activeCameras', 'agent']);

        return response()->json([
            'agent_online' => $station->agent?->isOnline() ?? false,
            'records' => $station->records(),
            'cameras' => $station->activeCameras->map(fn (PackingCamera $c) => ['id' => $c->id, 'name' => $c->name, 'health' => $c->currentHealth()->value, 'label' => $c->currentHealth()->label()])->values()->all(),
            'down' => $station->downCameras(),
            'blocks' => $station->block_when_camera_offline && $station->downCameras() !== [],
        ]);
    }

    private function assertMine(User $user, PackingSession $session, bool $allowSupervisor = false): void
    {
        $mine = $session->packer_id === $user->id;
        $supervisor = $allowSupervisor && ($user->can('marketplace.manage') || $user->can('packing.override'));

        abort_unless($mine || $supervisor, 403, 'This parcel is being packed by someone else.');
    }
}
