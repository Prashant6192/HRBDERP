<?php

declare(strict_types=1);

namespace Tests\Feature\Packing;

use App\Domain\Marketplace\Enums\ShipmentStatus;
use App\Domain\Packing\Enums\EvidenceStatus;
use App\Domain\Packing\Enums\SessionState;
use App\Domain\Packing\Enums\Verification;
use App\Domain\Packing\Exceptions\PackingException;
use App\Domain\Packing\Models\PackingSession;
use App\Domain\Warehousing\Enums\WarehouseType;
use App\Domain\Warehousing\Models\Facility;
use PHPUnit\Framework\Attributes\Test;

/**
 * A packing at a camera table: opened by the label, proved product by
 * product on the server too, sealed by the label with the stock leaving in
 * the same breath.
 */
class PackingSessionTest extends PackingTestCase
{
    #[Test]
    public function the_label_opens_a_packing_with_what_goes_in(): void
    {
        $started = $this->startAt($this->station, 'DL0000000000004')->assertOk()->json();

        $this->assertTrue($started['ok']);
        $this->assertTrue($started['recording']);
        $this->assertSame([], $started['cameras_down']);

        $session = PackingSession::query()->where('uuid', $started['session'])->sole();
        $this->assertSame(SessionState::Open, $session->state);
        $this->assertSame(EvidenceStatus::Awaiting, $session->evidence_status);
        $this->assertSame($this->parcel('DL0000000000004')->id, $session->shipment_id);
        $this->assertSame($this->shanu->id, $session->packer_id);
        $this->assertSame($this->station->id, $session->station_id);
        $this->assertSame('DL0000000000004', $session->awb);
        $this->assertCount(1, $session->expected);
        $this->assertSame($this->oil->id, $session->expected[0]['item_id']);
        $this->assertSame(2, $session->expected[0]['pieces']);
        $this->assertSame(1, $session->expected[0]['codes'][self::OIL_BARCODE]);
        $this->assertSame(2, $session->expected[0]['codes']['FG-MO-300-P2']);

        $opened = $session->events()->sole();
        $this->assertSame('opened', $opened->type);
        $this->assertSame(1, $opened->seq);
        $this->assertSame('DL0000000000004', $opened->code);
        $this->assertSame([$this->camera->id], $opened->data['cameras']);

        // Opening is not packing: the parcel still waits and its stock is on the shelf.
        $this->assertTrue($this->parcel('DL0000000000004')->status->awaitsPacking());
    }

    #[Test]
    public function a_parcel_is_packed_once_but_the_same_packer_carries_on(): void
    {
        $first = $this->open('VL0000000000001');

        // The same person at the same table scanning the label again carries on.
        $this->assertSame($first->uuid, $this->startAt($this->station, 'VL0000000000001')->assertOk()->json('session'));

        // Someone else, at another table, is refused.
        $table2 = $this->table('PM-T2', 'Table 2', recorded: false);
        $refused = $this->startAt($table2, 'VL0000000000001', $this->otherPacker)->assertStatus(422)->json();
        $this->assertFalse($refused['ok']);
        $this->assertStringContainsString('already being packed by Shanu Kumar', $refused['message']);
        $this->assertSame(1, PackingSession::query()->count());
    }

    #[Test]
    public function a_new_label_at_a_table_puts_aside_the_parcel_it_had_open(): void
    {
        $first = $this->open('VL0000000000001');
        $second = $this->open('VL0000000000002');

        $this->assertSame(SessionState::Abandoned, $first->refresh()->state);
        $this->assertSame(SessionState::Open, $second->state);
        $this->assertTrue($first->events()->where('type', 'abandoned')->exists());
    }

    #[Test]
    public function a_table_in_another_store_cannot_pack_the_parcel(): void
    {
        $other = Facility::factory()->withStores([WarehouseType::FinishedGoods])->create(['name' => 'Other Depot', 'can_manufacture' => false, 'can_dispatch' => true]);
        $otherStore = $other->stores()->where('type', WarehouseType::FinishedGoods->value)->sole();
        $elsewhere = $this->table('OD-T1', 'Other table', ['warehouse_id' => $otherStore->id], recorded: false);

        try {
            $this->sessions()->start($this->parcel('VL0000000000001'), $elsewhere, $this->shanu, 'VL0000000000001');
            $this->fail('A table in another store opened the parcel.');
        } catch (PackingException $e) {
            $this->assertStringContainsString('ships from another store', $e->getMessage());
        }

        // Through the screen too.
        $this->assertStringContainsString('ships from another store', $this->startAt($elsewhere, 'VL0000000000001')->assertStatus(422)->json('message'));
        $this->assertSame(0, PackingSession::query()->count());
    }

    #[Test]
    public function a_table_that_stops_without_its_camera_refuses_new_parcels(): void
    {
        $blocked = $this->table('PM-T3', 'Table 3', ['block_when_camera_offline' => true]);
        $this->cameraAt($blocked, 'Table 3 overview', online: false);

        $message = $this->startAt($blocked, 'VL0000000000001')->assertStatus(422)->json('message');
        $this->assertStringContainsString('camera is not recording', $message);
        $this->assertStringContainsString('Table 3 overview', $message);

        // The camera comes back: packing starts.
        $blocked->cameras()->update(['health' => 'online', 'health_at' => now()]);
        $this->startAt($blocked, 'VL0000000000001')->assertOk();

        // A camera not heard from for a while counts as down again.
        $this->travel(2)->minutes();
        $this->startAt($blocked, 'VL0000000000002')->assertStatus(422);
    }

    #[Test]
    public function each_product_scan_is_checked_again_on_the_server(): void
    {
        $session = $this->open('VL0000000000001');

        // The label is not a product.
        $this->scanProduct($session, 'VL0000000000001')->assertOk()->assertJson(['result' => 'label']);

        // A barcode on no product at all.
        $this->scanProduct($session, '0000000000000')->assertOk()->assertJson(['result' => 'not_product']);

        // A real product, but not in this order.
        $wrong = $this->scanProduct($session, self::SHAMPOO_BARCODE)->assertOk()->json();
        $this->assertSame('wrong', $wrong['result']);
        $this->assertSame($this->shampoo->id, $wrong['item_id']);
        $this->assertStringContainsString('Wrong product', $wrong['message']);

        // The right one.
        $ok = $this->scanProduct($session, self::OIL_BARCODE)->assertOk()->json();
        $this->assertSame('ok', $ok['result']);
        $this->assertTrue($ok['all_in']);
        $this->assertSame(1, $ok['done'][(string) $this->oil->id]);

        // One more than the order takes.
        $this->scanProduct($session, self::OIL_BARCODE)->assertOk()->assertJson(['result' => 'excess']);

        $session->refresh();
        $this->assertSame(1, $session->wrong_scans);
        $this->assertSame(1, $session->excess_scans);
        $this->assertNotNull($session->all_in_at);
        $this->assertSame(
            ['opened', 'not_product', 'wrong_product', 'product_ok', 'all_in', 'excess'],
            $session->events()->orderBy('seq')->pluck('type')->all(),
        );
    }

    #[Test]
    public function only_the_packer_scans_into_their_packing(): void
    {
        $session = $this->open('VL0000000000001', as: $this->packer);

        $this->scanProduct($session, self::OIL_BARCODE, $this->otherPacker)->assertForbidden();
        $this->scanProduct($session, self::OIL_BARCODE, $this->packer)->assertOk()->assertJson(['result' => 'ok']);
    }

    #[Test]
    public function a_pack_of_two_needs_two_pieces_or_the_packs_own_code(): void
    {
        $session = $this->open('DL0000000000004');

        $this->scanProduct($session, self::OIL_BARCODE)->assertOk()->assertJson(['result' => 'ok', 'all_in' => false]);
        $this->scanProduct($session, self::OIL_BARCODE)->assertOk()->assertJson(['result' => 'ok', 'all_in' => true]);
        $this->assertSame([], $this->sessions()->missing($session->refresh()));

        // The pack's own code is both pieces at once.
        $this->sessions()->abandon($session, 'Start again', $this->shanu->id);
        $again = $this->open('DL0000000000004');
        $this->assertNotSame($session->uuid, $again->uuid);
        $this->scanProduct($again, 'FG-MO-300-P2')->assertOk()->assertJson(['result' => 'ok', 'all_in' => true]);
    }

    #[Test]
    public function a_product_without_a_barcode_is_passed_by_eye_by_the_packer(): void
    {
        $soap = $this->open('NB0000000000006', as: $this->packer);
        $this->assertFalse($soap->expected[0]['has_barcode']);

        $this->actingAs($this->packer)->postJson(route('floor.pack.sessions.by-eye', $soap), ['item_ids' => [$this->soap->id]])
            ->assertOk()
            ->assertJson(['ok' => true, 'missing' => []]);

        $soap->refresh();
        $this->assertSame([$this->soap->id], $soap->by_eye);
        $event = $soap->events()->where('type', 'by_eye')->where('item_id', $this->soap->id)->sole();
        $this->assertFalse($event->data['has_barcode']);

        // A packing passed by eye is sealed, with the eye check on its record.
        $this->seal($soap, 'NB0000000000006', as: $this->packer)->assertOk()->assertJson(['result' => 'scanned']);
        $soap->refresh();
        $this->assertSame(SessionState::Sealed, $soap->state);
        $this->assertStringContainsString('Checked by eye', implode(' ', $soap->discrepancies ?? []));
    }

    #[Test]
    public function a_barcoded_product_is_passed_by_eye_only_by_someone_who_prints_labels(): void
    {
        // A packer must scan a product that has a barcode.
        $oil = $this->open('VL0000000000001', as: $this->packer);
        $this->actingAs($this->packer)->postJson(route('floor.pack.sessions.by-eye', $oil), ['item_ids' => [$this->oil->id]])
            ->assertStatus(422)
            ->assertJson(['ok' => false]);
        $this->assertNotSame([], $this->sessions()->missing($oil->refresh()));

        // Nor can another packer touch it.
        $this->actingAs($this->otherPacker)->postJson(route('floor.pack.sessions.by-eye', $oil), ['item_ids' => [$this->oil->id]])->assertForbidden();

        // A supervisor who prints labels may, when the barcode will not scan; it is on record.
        $this->actingAs($this->shanu)->postJson(route('floor.pack.sessions.by-eye', $oil), ['item_ids' => [$this->oil->id]])
            ->assertOk()
            ->assertJson(['missing' => []]);
        $this->assertTrue($oil->events()->where('type', 'by_eye')->where('user_id', $this->shanu->id)->sole()->data['has_barcode']);
    }

    #[Test]
    public function the_seal_is_refused_until_everything_is_in_and_no_stock_leaves(): void
    {
        $session = $this->open('VL0000000000001');
        $before = $this->onShelf($this->oil);

        $refused = $this->seal($session, 'VL0000000000001')->assertStatus(422)->json();

        $this->assertFalse($refused['ok']);
        $this->assertStringContainsString('Not everything is in', $refused['message']);
        $this->assertStringContainsString('Rahat Rooh Medicated Oil 300ml', $refused['message']);
        $this->assertTrue($this->parcel('VL0000000000001')->status->awaitsPacking(), 'The parcel was packed although the seal was refused.');
        $this->assertSame($before, $this->onShelf($this->oil), 'Stock left the shelf although the seal was refused.');

        $session->refresh();
        $this->assertSame(SessionState::Open, $session->state);
        $this->assertNull($session->sealed_at);
        // The refusal is on record, once.
        $this->assertSame(1, $session->events()->where('type', 'seal_refused')->count());
    }

    #[Test]
    public function the_seal_packs_the_parcel_and_takes_its_stock_together(): void
    {
        $before = $this->onShelf($this->oil);
        $session = $this->open('VL0000000000001');
        $this->scanProduct($session, self::OIL_BARCODE)->assertOk();

        $this->seal($session, 'VL0000000000001')->assertOk()->assertJson(['ok' => true, 'result' => 'scanned']);

        $parcel = $this->parcel('VL0000000000001');
        $this->assertSame(ShipmentStatus::Packed, $parcel->status);
        $this->assertSame($before - 1, $this->onShelf($this->oil));

        $session->refresh();
        $this->assertSame(SessionState::Sealed, $session->state);
        $this->assertSame('VL0000000000001', $session->label_code);
        $this->assertTrue($session->label_matches);
        $this->assertNotNull($session->sealed_at);
        $this->assertNotNull($session->ended_at);
        // The cameras' files are still to come.
        $this->assertSame(EvidenceStatus::Awaiting, $session->evidence_status);
        $this->assertSame(Verification::Pending, $session->verification);
        $this->assertSame('sealed', $session->events()->reorder('seq', 'desc')->value('type'));

        // Scanned again, nothing more happens.
        $this->seal($session, 'VL0000000000001')->assertOk()->assertJson(['result' => 'already']);
        $this->assertSame($before - 1, $this->onShelf($this->oil));
    }

    #[Test]
    public function a_table_without_cameras_verifies_at_the_seal(): void
    {
        $plain = $this->table('PM-T9', 'Plain table', recorded: false);
        $session = $this->packAtTable('VL0000000000002', $plain);

        $this->assertSame(EvidenceStatus::NotRequired, $session->evidence_status);
        $this->assertSame(Verification::Verified, $session->verification);
        $this->assertNull($session->discrepancies);
    }

    #[Test]
    public function a_label_that_is_not_this_parcels_does_not_seal_it(): void
    {
        $session = $this->open('VL0000000000001');
        $this->scanProduct($session, self::OIL_BARCODE)->assertOk();

        try {
            $this->sessions()->seal($session, 'VL0000000000002', $this->shanu);
            $this->fail('Another parcel\'s label sealed this packing.');
        } catch (PackingException $e) {
            $this->assertStringContainsString('not this parcel', $e->getMessage());
        }

        $this->assertSame(SessionState::Open, $session->refresh()->state);

        // A packing started for one parcel cannot seal another through the screen either.
        $this->seal($session, 'VL0000000000002')->assertStatus(422);
        $this->assertTrue($this->parcel('VL0000000000002')->status->awaitsPacking());
    }

    #[Test]
    public function a_table_that_weighs_wants_the_weight_before_the_seal(): void
    {
        $this->oil->forceFill(['unit_weight_grams' => 320])->save();
        $scale = $this->table('PM-T4', 'Scale table', ['weight_check' => true, 'weight_tolerance_grams' => 50], recorded: false);

        $session = $this->open('VL0000000000001', $scale);
        $this->assertSame(320, $session->expected_weight_grams);
        $this->scanProduct($session, self::OIL_BARCODE)->assertOk();

        $this->seal($session, 'VL0000000000001')->assertStatus(422)->assertJson(['ok' => false]);
        $this->assertTrue($this->parcel('VL0000000000001')->status->awaitsPacking());

        $this->seal($session, 'VL0000000000001', ['weight_grams' => 330])->assertOk()->assertJson(['result' => 'scanned']);
        $session->refresh();
        $this->assertSame(330, $session->actual_weight_grams);
        $this->assertSame(Verification::Verified, $session->verification);

        // Far off the expected weight: held for a person.
        $heavy = $this->open('VL0000000000002', $scale);
        $this->scanProduct($heavy, self::OIL_BARCODE)->assertOk();
        $this->seal($heavy, 'VL0000000000002', ['weight_grams' => 700])->assertOk();
        $heavy->refresh();
        $this->assertSame(Verification::NeedsReview, $heavy->verification);
        $this->assertStringContainsString('Weighed 700 g, expected 320 g', implode(' ', $heavy->discrepancies));
    }

    #[Test]
    public function a_packer_can_put_a_parcel_aside(): void
    {
        $session = $this->open('VL0000000000001', as: $this->packer);

        $this->actingAs($this->otherPacker)->postJson(route('floor.pack.sessions.abandon', $session))->assertForbidden();
        $this->actingAs($this->packer)->postJson(route('floor.pack.sessions.abandon', $session), ['reason' => 'Bottle leaking'])->assertOk();

        $session->refresh();
        $this->assertSame(SessionState::Abandoned, $session->state);
        $this->assertSame('Bottle leaking', $session->end_reason);

        // Put aside, it starts afresh with the next label scan.
        $this->assertNotSame($session->uuid, $this->open('VL0000000000001', as: $this->packer)->uuid);
    }

    #[Test]
    public function the_table_reports_its_cameras(): void
    {
        $this->agent->forceFill(['last_seen_at' => now()])->save();

        $this->actingAs($this->packer)->getJson(route('floor.pack.stations.status', $this->station))
            ->assertOk()
            ->assertJson([
                'agent_online' => true,
                'records' => true,
                'down' => [],
                'blocks' => false,
                'cameras' => [['id' => $this->camera->id, 'name' => 'Table 1 overview', 'health' => 'online']],
            ]);
    }
}
