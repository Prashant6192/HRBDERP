<?php

declare(strict_types=1);

namespace Tests\Feature\Packing;

use App\Domain\Access\Enums\RoleName;
use App\Domain\Inventory\Enums\InventoryTransactionType;
use App\Domain\Inventory\Enums\LotQcStatus;
use App\Domain\Inventory\Models\InventoryLot;
use App\Domain\Inventory\Services\InventoryLedgerService;
use App\Domain\Inventory\Services\StockBalanceService;
use App\Domain\Marketplace\Contracts\AiLabelReader;
use App\Domain\Marketplace\Models\Brand;
use App\Domain\Marketplace\Models\Marketplace;
use App\Domain\Marketplace\Models\Shipment;
use App\Domain\Marketplace\Services\OnlineOrderService;
use App\Domain\MasterData\Models\Product;
use App\Domain\Measurement\Models\Uom;
use App\Domain\Packing\Models\PackingAgent;
use App\Domain\Packing\Models\PackingCamera;
use App\Domain\Packing\Models\PackingSession;
use App\Domain\Packing\Models\PackingStation;
use App\Domain\Packing\Services\PackingSessionService;
use App\Domain\Warehousing\Enums\WarehouseType;
use App\Domain\Warehousing\Models\Facility;
use App\Domain\Warehousing\Models\Warehouse;
use App\Domain\Warehousing\Services\EmployeeAssignmentService;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\ReferenceDataSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\UomSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Support\FakeLabelReader;
use Tests\Support\LabelFixtures;
use Tests\TestCase;

/**
 * The Paper Market depot with the day's Meesho labels mapped, a packing
 * table with a camera and a recording service, and the people who pack.
 *
 * Parcels:
 *  - VL0000000000001, VL0000000000002, DL0000000000003: one Medicated Oil each.
 *  - DL0000000000004: a Pack of 2 (two pieces of the oil).
 *  - NB0000000000006: one soap that has no barcode on file.
 */
abstract class PackingTestCase extends TestCase
{
    use RefreshDatabase;

    protected const OIL_BARCODE = '8901234567890';

    protected const SHAMPOO_BARCODE = '8909999999999';

    protected Facility $depot;

    protected Warehouse $depotFg;

    protected Product $oil;

    protected Product $soap;

    protected Product $shampoo;

    /** Warehouse manager: packs, supervises, overrides. */
    protected User $shanu;

    /** Store executive: packs, nothing more. */
    protected User $packer;

    protected User $otherPacker;

    protected PackingAgent $agent;

    protected string $agentKey;

    protected PackingStation $station;

    protected PackingCamera $camera;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(UomSeeder::class);
        $this->seed(RolePermissionSeeder::class);
        Storage::fake('files');
        config(['packing.disk' => 'files']);
        $this->app->instance(AiLabelReader::class, new FakeLabelReader(available: false));
        config(['erp.company.timezone' => 'Asia/Kolkata', 'erp.online_orders.cutoff' => '16:00']);
        $this->travelTo(CarbonImmutable::parse('2026-09-30 11:00', 'Asia/Kolkata'));

        $this->depot = Facility::factory()->withStores([WarehouseType::FinishedGoods])->create(['name' => 'Paper Market Warehouse', 'can_manufacture' => false, 'can_dispatch' => true]);
        $this->depotFg = $this->depot->stores()->where('type', WarehouseType::FinishedGoods->value)->sole();
        $this->seed(ReferenceDataSeeder::class);

        $pcs = Uom::where('code', 'PCS')->sole()->id;
        $this->oil = Product::factory()->create(['code' => 'FG-MO-300', 'name' => 'Rahat Rooh Medicated Oil 300ml', 'stock_uom_id' => $pcs, 'client_id' => null]);
        $this->soap = Product::factory()->create(['code' => 'FG-SOAP-100', 'name' => 'Rahat Rooh Neem Soap 100g', 'stock_uom_id' => $pcs, 'client_id' => null]);
        $this->shampoo = Product::factory()->create(['code' => 'FG-SH-200', 'name' => 'Rahat Rooh Satreetha Shampoo 200ml', 'stock_uom_id' => $pcs, 'client_id' => null]);

        foreach ([$this->oil, $this->soap, $this->shampoo] as $product) {
            $lot = InventoryLot::factory()->forItem($product)->create(['qc_status' => LotQcStatus::Approved, 'expiry_at' => now()->addYear()]);
            app(InventoryLedgerService::class)->receive($product, $this->depotFg, '20', $lot, InventoryTransactionType::StockAdjustmentIn);
        }

        $this->shanu = $this->worker('Shanu Kumar', RoleName::WarehouseManager);
        $this->packer = $this->worker('Ravi Packer', RoleName::StoreExecutive);
        $this->otherPacker = $this->worker('Amit Packer', RoleName::StoreExecutive);

        $agency = User::factory()->create();
        $agency->assignRole(RoleName::EcommerceAgency->value);
        $brand = Brand::query()->where('code', 'RR')->sole();
        $meesho = Marketplace::query()->where('code', 'MEESHO')->sole();
        $label = fn (string $awb, string $courier, string $sku, int $n) => [
            'awb' => $awb, 'courier' => $courier, 'payment' => 'cod', 'sku' => $sku, 'qty' => 1,
            'order' => sprintf('20000000000%04d', $n), 'invoice' => sprintf('abcde%04d', $n), 'total' => '199.00', 'name' => "C {$n}", 'state' => 'Delhi',
        ];

        $orders = app(OnlineOrderService::class);
        $orders->upload($brand, $meesho, $this->depotFg, [LabelFixtures::meesho([
            $label('VL0000000000001', 'Valmo', 'Medicated oil 300 ml', 1),
            $label('VL0000000000002', 'Valmo', 'Medicated oil 300 ml', 2),
            $label('DL0000000000003', 'Delhivery', 'Medicated oil 300 ml', 3),
            $label('DL0000000000004', 'Delhivery', 'Medicated oil 300 ml 2pack', 4),
            $label('NB0000000000006', 'Delhivery', 'Neem soap 100 g', 6),
        ])], $agency);

        $this->oil->forceFill(['barcode' => self::OIL_BARCODE])->save();
        $this->shampoo->forceFill(['barcode' => self::SHAMPOO_BARCODE])->save();
        $this->soap->forceFill(['barcode' => null])->save();
        $pack = Product::factory()->create(['code' => 'FG-MO-300-P2', 'name' => 'Rahat Rooh Medicated Oil 300ml (Pack of 2)', 'stock_uom_id' => $pcs, 'client_id' => null, 'pack_of_item_id' => $this->oil->id, 'pack_quantity' => 2]);
        $packLot = InventoryLot::factory()->forItem($pack)->create(['qc_status' => LotQcStatus::Approved, 'expiry_at' => now()->addYear()]);
        app(InventoryLedgerService::class)->receive($pack, $this->depotFg, '5', $packLot, InventoryTransactionType::StockAdjustmentIn);

        $orders->mapSku($meesho, $brand, 'Medicated oil 300 ml', $this->oil, 1, $agency);
        $orders->mapSku($meesho, $brand, 'Medicated oil 300 ml 2pack', $pack, 1, $agency);
        $orders->mapSku($meesho, $brand, 'Neem soap 100 g', $this->soap, 1, $agency);

        [$this->agentKey, $hash, $hint] = PackingAgent::newKey();
        $this->agent = PackingAgent::create(['name' => 'Paper Market PC', 'facility_id' => $this->depot->id, 'token_hash' => $hash, 'token_hint' => $hint, 'is_active' => true]);

        $this->station = $this->table('PM-T1', 'Table 1');
        $this->camera = $this->cameraAt($this->station, 'Table 1 overview');
    }

    protected function worker(string $name, RoleName $role): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->assignRole($role->value);
        app(EmployeeAssignmentService::class)->assign($user, $this->depot, null, ['is_primary' => true], null);

        return $user;
    }

    /** @param  array<string, mixed>  $attributes */
    protected function table(string $code, string $name, array $attributes = [], bool $recorded = true): PackingStation
    {
        return PackingStation::create([
            'code' => $code,
            'name' => $name,
            'warehouse_id' => $this->depotFg->id,
            'agent_id' => $recorded ? $this->agent->id : null,
            'is_active' => true,
            'require_evidence' => false,
            'block_when_camera_offline' => false,
            'ai_enabled' => false,
            'weight_check' => false,
            ...$attributes,
        ]);
    }

    protected function cameraAt(PackingStation $station, string $name, string $role = 'overview', bool $online = true): PackingCamera
    {
        return PackingCamera::create([
            'station_id' => $station->id,
            'name' => $name,
            'role' => $role,
            'protocol' => 'rtsp',
            'ip_address' => '192.168.1.20',
            'rtsp_port' => 554,
            'stream_path' => '/ch1/main',
            'username' => 'admin',
            'password' => 'ABCDEF',
            'is_active' => true,
            'health' => $online ? 'online' : 'unknown',
            'health_at' => $online ? now() : null,
        ]);
    }

    protected function parcel(string $awb): Shipment
    {
        return Shipment::query()->where('awb', $awb)->sole();
    }

    protected function onShelf(Product $product): int
    {
        return app(StockBalanceService::class)->onHand($product, $this->depotFg)->toInt();
    }

    protected function startAt(?PackingStation $station, string $code, ?User $as = null): TestResponse
    {
        return $this->actingAs($as ?? $this->shanu)->postJson(route('floor.pack.sessions.start'), ['code' => $code, 'station_id' => $station?->id]);
    }

    protected function open(string $code, ?PackingStation $station = null, ?User $as = null): PackingSession
    {
        $uuid = $this->startAt($station ?? $this->station, $code, $as)->assertOk()->json('session');

        return PackingSession::query()->where('uuid', $uuid)->sole();
    }

    protected function scanProduct(PackingSession $session, string $code, ?User $as = null): TestResponse
    {
        return $this->actingAs($as ?? $this->shanu)->postJson(route('floor.pack.sessions.scan', $session), ['code' => $code]);
    }

    /** @param  array<string, mixed>  $extra */
    protected function seal(PackingSession $session, string $code, array $extra = [], ?User $as = null): TestResponse
    {
        return $this->actingAs($as ?? $this->shanu)->postJson(route('floor.pack.scan'), ['code' => $code, 'session' => $session->uuid, ...$extra]);
    }

    /** One oil parcel packed and sealed at the table. */
    protected function packAtTable(string $awb = 'VL0000000000001', ?PackingStation $station = null): PackingSession
    {
        $session = $this->open($awb, $station);
        $this->scanProduct($session, self::OIL_BARCODE)->assertOk()->assertJson(['result' => 'ok']);
        $this->seal($session, $awb)->assertOk()->assertJson(['result' => 'scanned']);

        return $session->refresh();
    }

    protected function sessions(): PackingSessionService
    {
        return app(PackingSessionService::class);
    }

    /** @return array<string, string> */
    protected function agentHeaders(?string $key = null): array
    {
        return ['Authorization' => 'Bearer '.($key ?? $this->agentKey), 'Accept' => 'application/json'];
    }

    /**
     * Sends one file the way the recording service does: begin, the pieces, finish.
     */
    protected function sendFile(PackingSession $session, string $kind, string $body, ?int $cameraId = null, ?string $sha256 = null): TestResponse
    {
        $begin = $this->postJson(route('packing-agent.uploads.begin', $session), [
            'kind' => $kind,
            'camera_id' => $cameraId ?? $this->camera->id,
            'bytes' => strlen($body),
            'sha256' => $sha256 ?? hash('sha256', $body),
            'started_at_ms' => $session->started_at->getTimestampMs() - 5000,
            'ended_at_ms' => ($session->ended_at ?? $session->started_at)->getTimestampMs() + 3000,
        ], $this->agentHeaders());

        if ($begin->status() !== 200) {
            return $begin;
        }

        $uploadId = $begin->json('upload_id');
        $chunk = (int) $begin->json('chunk_bytes');

        foreach (str_split($body, $chunk) as $index => $piece) {
            $this->putChunk($uploadId, $index, $piece)->assertOk();
        }

        return $this->postJson(route('packing-agent.uploads.finish', $uploadId), [], $this->agentHeaders());
    }

    protected function putChunk(string $uploadId, int $index, string $piece): TestResponse
    {
        return $this->call('PUT', route('packing-agent.uploads.chunk', ['upload' => $uploadId, 'index' => $index]), [], [], [], [
            'HTTP_AUTHORIZATION' => 'Bearer '.$this->agentKey,
            'HTTP_ACCEPT' => 'application/json',
            'CONTENT_TYPE' => 'application/octet-stream',
        ], $piece);
    }

    /** Every file a sealed packing at a one-camera table needs. */
    protected function sendFullProof(PackingSession $session): void
    {
        $this->sendFile($session, 'video', 'fake-mp4-'.str_repeat('v', 64))->assertOk();
        $this->sendFile($session, 'open_photo', "\xFF\xD8open-photo")->assertOk();
        $this->sendFile($session, 'sealed_photo', "\xFF\xD8sealed-photo")->assertOk();
        $this->sendFile($session, 'label_photo', "\xFF\xD8label-photo")->assertOk();
    }
}
