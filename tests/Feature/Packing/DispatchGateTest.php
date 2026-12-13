<?php

declare(strict_types=1);

namespace Tests\Feature\Packing;

use App\Domain\Marketplace\Enums\ShipmentStatus;
use App\Domain\Marketplace\Exceptions\OnlineOrderException;
use App\Domain\Marketplace\Models\Shipment;
use App\Domain\Marketplace\Services\OnlineOrderService;
use App\Domain\Packing\Enums\Verification;
use App\Domain\Packing\Models\PackingOverride;
use App\Domain\Packing\Services\PackingGate;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;

/**
 * In a store whose packing tables require camera evidence, the courier
 * takes a parcel only when its packing is verified or a supervisor let it
 * go with a reason. Other stores hand over as before.
 */
class DispatchGateTest extends PackingTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->station->update(['require_evidence' => true]);
    }

    private function orders(): OnlineOrderService
    {
        return app(OnlineOrderService::class);
    }

    /** Packed the old way, with no packing at a table. */
    private function packWithoutTable(string $awb): void
    {
        $this->actingAs($this->shanu)->postJson(route('floor.pack.scan'), ['code' => $awb])->assertOk()->assertJson(['result' => 'scanned']);
    }

    #[Test]
    public function an_unverified_parcel_is_not_handed_over(): void
    {
        $session = $this->packAtTable('VL0000000000001');
        $this->assertSame(Verification::Pending, $session->verification);

        try {
            $this->orders()->handOver($this->depotFg, 'Valmo', [$this->parcel('VL0000000000001')->id], $this->shanu);
            $this->fail('An unverified parcel was handed over.');
        } catch (OnlineOrderException $e) {
            $this->assertStringContainsString('Not verified, so not handed over', $e->getMessage());
            $this->assertStringContainsString('VL0000000000001', $e->getMessage());
        }

        $this->assertSame(ShipmentStatus::Packed, $this->parcel('VL0000000000001')->status);
        $this->assertSame(0, DB::table('handover_sheets')->count());
    }

    #[Test]
    public function a_parcel_packed_away_from_a_camera_table_is_held_too(): void
    {
        $this->packWithoutTable('VL0000000000002');

        $this->assertStringContainsString('no packing evidence', (string) app(PackingGate::class)->reasonFor($this->parcel('VL0000000000002')));

        $this->expectException(OnlineOrderException::class);
        $this->orders()->handOver($this->depotFg, 'Valmo', [$this->parcel('VL0000000000002')->id], $this->shanu);
    }

    #[Test]
    public function the_bulk_dispatch_leaves_held_parcels_behind(): void
    {
        $this->packAtTable('VL0000000000001');
        $this->packWithoutTable('VL0000000000002');

        // Let one go; the other stays held.
        $this->actingAs($this->shanu)->post(route('packing.override', $this->parcel('VL0000000000002')), ['reason' => 'Camera PC was restarting, checked by hand'])->assertRedirect();

        $ids = [$this->parcel('VL0000000000001')->id, $this->parcel('VL0000000000002')->id];
        $this->assertSame(1, $this->orders()->dispatch(Shipment::query(), $ids, $this->shanu));
        $this->assertSame(ShipmentStatus::Packed, $this->parcel('VL0000000000001')->status);
        $this->assertSame(ShipmentStatus::HandedOver, $this->parcel('VL0000000000002')->status);
    }

    #[Test]
    public function a_supervisor_lets_a_parcel_go_with_a_reason_kept_for_good(): void
    {
        $session = $this->packAtTable('VL0000000000001');
        $parcel = $this->parcel('VL0000000000001');

        // A packer cannot let a parcel go.
        $this->actingAs($this->packer)->post(route('packing.override', $parcel), ['reason' => 'Courier is waiting at the gate'])->assertForbidden();

        // A reason is required, and a real one.
        $this->actingAs($this->shanu)->from(route('floor.handover'))->post(route('packing.override', $parcel), ['reason' => 'ok'])->assertSessionHasErrors('reason');
        $this->assertSame(0, PackingOverride::query()->count());

        $this->actingAs($this->shanu)->from(route('floor.handover'))
            ->post(route('packing.override', $parcel), ['reason' => 'Camera PC down; contents checked by me'])
            ->assertRedirect(route('floor.handover'))
            ->assertSessionHasNoErrors();

        $override = PackingOverride::query()->sole();
        $this->assertSame($parcel->id, $override->shipment_id);
        $this->assertSame($session->id, $override->session_id);
        $this->assertSame($this->shanu->id, $override->user_id);
        $this->assertSame('Camera PC down; contents checked by me', $override->reason);

        $this->assertSame(Verification::Overridden, $session->refresh()->verification);
        $this->assertTrue($session->events()->where('type', 'override')->where('user_id', $this->shanu->id)->exists());
        $this->assertTrue(DB::table('audit_logs')->where('action', 'packing.override')->where('user_id', $this->shanu->id)->exists());

        // Now it goes.
        $sheet = $this->orders()->handOver($this->depotFg, 'Valmo', [$parcel->id], $this->shanu);
        $this->assertSame(1, $sheet->shipment_count);
        $this->assertSame(ShipmentStatus::HandedOver, $this->parcel('VL0000000000001')->status);
    }

    #[Test]
    public function a_parcel_that_is_not_held_needs_no_override(): void
    {
        $this->station->update(['require_evidence' => false]);
        $this->packAtTable('VL0000000000001');

        $this->actingAs($this->shanu)->from(route('floor.handover'))
            ->post(route('packing.override', $this->parcel('VL0000000000001')), ['reason' => 'Just in case, letting it go'])
            ->assertSessionHasErrors('reason');
        $this->assertSame(0, PackingOverride::query()->count());
    }

    #[Test]
    public function the_override_is_written_once_and_never_changed(): void
    {
        $this->packAtTable('VL0000000000001');
        $this->actingAs($this->shanu)->post(route('packing.override', $this->parcel('VL0000000000001')), ['reason' => 'Camera PC down; contents checked by me'])->assertRedirect();
        $override = PackingOverride::query()->sole();

        $refused = 0;

        foreach ([
            fn () => DB::table('packing_overrides')->where('id', $override->id)->update(['reason' => 'changed']),
            fn () => DB::table('packing_overrides')->where('id', $override->id)->delete(),
        ] as $change) {
            try {
                DB::transaction($change);
            } catch (QueryException) {
                $refused++;
            }
        }

        $this->assertSame(2, $refused);
        $this->assertSame('Camera PC down; contents checked by me', PackingOverride::query()->sole()->reason);
    }

    #[Test]
    public function a_store_without_a_guarded_table_hands_over_as_before(): void
    {
        $this->station->update(['require_evidence' => false]);
        $this->packWithoutTable('VL0000000000001');
        $this->packAtTable('VL0000000000002');

        $this->assertSame([], app(PackingGate::class)->blocked(Shipment::query()->whereIn('awb', ['VL0000000000001', 'VL0000000000002'])->get()));

        $sheet = $this->orders()->handOver($this->depotFg, 'Valmo', [$this->parcel('VL0000000000001')->id, $this->parcel('VL0000000000002')->id], $this->shanu);
        $this->assertSame(2, $sheet->shipment_count);
    }

    #[Test]
    public function a_switched_off_table_guards_nothing(): void
    {
        $this->packWithoutTable('VL0000000000001');
        $this->station->update(['is_active' => false]);

        $this->assertNull(app(PackingGate::class)->reasonFor($this->parcel('VL0000000000001')));
    }
}
