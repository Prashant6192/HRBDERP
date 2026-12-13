<?php

declare(strict_types=1);

namespace App\Http\Controllers\Packing;

use App\Domain\Audit\Enums\AuditAction;
use App\Domain\Audit\Services\AuditLogger;
use App\Domain\MasterData\Models\Product;
use App\Domain\Packing\Enums\CameraProtocol;
use App\Domain\Packing\Enums\CameraRole;
use App\Domain\Packing\Models\PackingAgent;
use App\Domain\Packing\Models\PackingAgentCommand;
use App\Domain\Packing\Models\PackingCamera;
use App\Domain\Packing\Models\PackingSetting;
use App\Domain\Packing\Models\PackingStation;
use App\Domain\Packing\Services\AgentService;
use App\Domain\Warehousing\Enums\WarehouseType;
use App\Domain\Warehousing\Models\Facility;
use App\Domain\Warehousing\Models\Warehouse;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Settings → Packing cameras: the recording services, the packing tables,
 * the cameras over them, and how long the evidence is kept.
 */
class PackingSetupController extends Controller
{
    public function __construct(
        private readonly AgentService $agents,
        private readonly AuditLogger $audit,
    ) {}

    public function index(Request $request): Response
    {
        Gate::authorize('packing.configure');

        $agents = PackingAgent::query()->with('facility:id,name')->orderBy('name')->get();
        $stations = PackingStation::query()->with(['warehouse:id,name,facility_id', 'warehouse.facility:id,name', 'cameras', 'agent:id,name'])->orderBy('name')->get();

        return Inertia::render('packing/setup', [
            'agents' => $agents->map(fn (PackingAgent $a) => [
                'id' => $a->id, 'name' => $a->name, 'facility_id' => $a->facility_id, 'facility' => $a->facility?->name,
                'is_active' => $a->is_active, 'online' => $a->isOnline(), 'last_seen_at' => $a->last_seen_at?->toIso8601String(),
                'version' => $a->version, 'clock_offset_ms' => $a->clock_offset_ms, 'key_hint' => $a->token_hint, 'status' => $a->status,
                'last_ip' => $a->last_ip,
            ])->all(),
            'stations' => $stations->map(fn (PackingStation $s) => [
                'id' => $s->id, 'code' => $s->code, 'name' => $s->name, 'warehouse_id' => $s->warehouse_id,
                'store' => trim(($s->warehouse?->facility?->name ? $s->warehouse->facility->name.' · ' : '').($s->warehouse?->name ?? '')),
                'agent_id' => $s->agent_id, 'agent' => $s->agent?->name, 'is_active' => $s->is_active,
                'require_evidence' => $s->require_evidence, 'block_when_camera_offline' => $s->block_when_camera_offline,
                'ai_enabled' => $s->ai_enabled, 'weight_check' => $s->weight_check, 'weight_tolerance_grams' => $s->weight_tolerance_grams,
                'pre_roll_seconds' => $s->pre_roll_seconds, 'post_roll_seconds' => $s->post_roll_seconds,
                'cameras' => $s->cameras->sortBy('name')->map(fn (PackingCamera $c) => $this->cameraRow($c))->values()->all(),
            ])->all(),
            'stores' => Warehouse::query()->where('type', WarehouseType::FinishedGoods->value)->where('is_active', true)->where('is_system', false)
                ->whereHas('facility', fn ($q) => $q->where('can_dispatch', true))->with('facility:id,name')->orderBy('name')->get()
                ->map(fn (Warehouse $w) => ['value' => (string) $w->id, 'label' => "{$w->facility?->name} · {$w->name}"])->values()->all(),
            'facilities' => Facility::query()->where('is_active', true)->orderBy('name')->get(['id', 'name'])->map(fn ($f) => ['value' => (string) $f->id, 'label' => $f->name])->all(),
            'roles' => CameraRole::options(),
            'protocols' => CameraProtocol::options(),
            'retention_days' => PackingSetting::current()->retention_days,
            'retention_choices' => PackingSetting::RETENTION_CHOICES,
            'weights' => Product::query()->where('is_active', true)->whereNull('pack_of_item_id')->orderBy('name')->get(['id', 'code', 'name', 'unit_weight_grams'])
                ->map(fn ($p) => ['id' => $p->id, 'code' => $p->code, 'name' => $p->name, 'grams' => $p->unit_weight_grams])->all(),
            'erp_url' => rtrim((string) config('app.url'), '/'),
            'new_key' => $request->session()->get('packing_agent_key'),
        ]);
    }

    public function storeAgent(Request $request): RedirectResponse
    {
        Gate::authorize('packing.configure');
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'facility_id' => ['nullable', 'integer', Rule::exists('facilities', 'id')],
        ]);

        [$plain, $hash, $hint] = PackingAgent::newKey();
        $agent = PackingAgent::create([...$data, 'token_hash' => $hash, 'token_hint' => $hint, 'created_by' => $request->user()->id]);
        $this->audit->log(AuditAction::PackingKeyIssued, $agent, newValues: ['name' => $agent->name], description: 'Added a packing recording service');

        return back()->with('packing_agent_key', ['agent' => $agent->name, 'key' => $plain])
            ->withToast('success', "Recording service {$agent->name} added. Copy its key now: it is shown only once.");
    }

    public function updateAgent(Request $request, PackingAgent $agent): RedirectResponse
    {
        Gate::authorize('packing.configure');
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'facility_id' => ['nullable', 'integer', Rule::exists('facilities', 'id')],
            'is_active' => ['required', 'boolean'],
        ]);

        $agent->update($data);
        $this->audit->log(AuditAction::Updated, $agent, newValues: $data, description: 'Changed a packing recording service');

        return back()->withToast('success', "{$agent->name} saved.");
    }

    public function rotateKey(Request $request, PackingAgent $agent): RedirectResponse
    {
        Gate::authorize('packing.configure');
        [$plain, $hash, $hint] = PackingAgent::newKey();
        $agent->forceFill(['token_hash' => $hash, 'token_hint' => $hint])->save();
        $this->audit->log(AuditAction::PackingKeyIssued, $agent, description: 'Issued a new key for a packing recording service; the old key stopped working');

        return back()->with('packing_agent_key', ['agent' => $agent->name, 'key' => $plain])
            ->withToast('success', "New key for {$agent->name}. The old key no longer works: put the new one in the service's settings.");
    }

    public function storeStation(Request $request): RedirectResponse
    {
        Gate::authorize('packing.configure');
        $station = PackingStation::create([...$this->stationData($request), 'created_by' => $request->user()->id, 'updated_by' => $request->user()->id]);

        return back()->withToast('success', "Packing table {$station->name} added. Now add its camera.");
    }

    public function updateStation(Request $request, PackingStation $station): RedirectResponse
    {
        Gate::authorize('packing.configure');
        $station->update([...$this->stationData($request, $station), 'updated_by' => $request->user()->id]);

        return back()->withToast('success', "{$station->name} saved.");
    }

    public function storeCamera(Request $request, PackingStation $station): RedirectResponse
    {
        Gate::authorize('packing.configure');
        $data = $this->cameraData($request, null);

        if (blank($data['password'] ?? null)) {
            unset($data['password']);
        }

        $camera = $station->cameras()->create($data);
        $station->touch();

        return back()->withToast('success', "Camera {$camera->name} added to {$station->name}. Press Test to check it.");
    }

    public function updateCamera(Request $request, PackingCamera $camera): RedirectResponse
    {
        Gate::authorize('packing.configure');
        $data = $this->cameraData($request, $camera);

        // A blank password box keeps the password on file.
        foreach (['password', 'cloud_app_secret'] as $secret) {
            if (blank($data[$secret] ?? null)) {
                unset($data[$secret]);
            }
        }

        $camera->update($data);
        $camera->station?->touch();

        return back()->withToast('success', "{$camera->name} saved.");
    }

    public function testCamera(Request $request, PackingCamera $camera): JsonResponse
    {
        Gate::authorize('packing.configure');
        $agentId = $camera->station?->agent_id;

        if ($agentId === null) {
            return response()->json(['ok' => false, 'message' => 'Choose the recording service for this table first.'], 422);
        }

        $command = PackingAgentCommand::create(['agent_id' => $agentId, 'camera_id' => $camera->id, 'type' => 'test', 'requested_by' => $request->user()->id]);

        return response()->json(['ok' => true, 'command_id' => $command->id]);
    }

    public function command(PackingAgentCommand $command): JsonResponse
    {
        Gate::authorize('packing.configure');

        return response()->json(['status' => $command->status, 'result' => $command->result]);
    }

    public function preview(PackingCamera $camera): HttpResponse
    {
        abort_unless(Gate::any(['packing.configure', 'packing.dashboard']), 403);
        $this->agents->wantPreview($camera);
        $picture = $this->agents->preview($camera);

        if ($picture === null) {
            return response('', 204);
        }

        return response($picture['jpeg'], 200, ['Content-Type' => 'image/jpeg', 'Cache-Control' => 'no-store', 'X-Taken-At' => $picture['at']]);
    }

    public function updateRetention(Request $request): RedirectResponse
    {
        Gate::authorize('packing.configure');
        $data = $request->validate(['retention_days' => ['required', 'integer', Rule::in(PackingSetting::RETENTION_CHOICES)]]);
        $setting = PackingSetting::query()->first() ?? new PackingSetting;
        $old = $setting->retention_days;
        $setting->fill([...$data, 'updated_by' => $request->user()->id])->save();
        $this->audit->log(AuditAction::Updated, $setting, ['retention_days' => $old], $data, 'Changed how long packing evidence is kept');

        return back()->withToast('success', "Packing evidence is now kept {$data['retention_days']} days (longer for parcels under complaint). Applies to new packings.");
    }

    public function updateWeights(Request $request): RedirectResponse
    {
        Gate::authorize('packing.configure');
        $data = $request->validate(['weights' => ['required', 'array'], 'weights.*.id' => ['required', 'integer'], 'weights.*.grams' => ['nullable', 'integer', 'min:1', 'max:100000']]);

        foreach ($data['weights'] as $row) {
            Product::query()->whereKey($row['id'])->update(['unit_weight_grams' => $row['grams'] ?? null]);
        }

        return back()->withToast('success', 'Product weights saved.');
    }

    /** @return array<string, mixed> */
    private function cameraRow(PackingCamera $c): array
    {
        return [
            'id' => $c->id, 'name' => $c->name, 'role' => $c->role->value, 'model' => $c->model, 'protocol' => $c->protocol->value,
            'ip_address' => $c->ip_address, 'rtsp_port' => $c->rtsp_port, 'onvif_port' => $c->onvif_port, 'stream_path' => $c->stream_path,
            'username' => $c->username, 'has_password' => filled($c->getRawOriginal('password')), 'serial_number' => $c->serial_number,
            'channel_no' => $c->channel_no, 'cloud_app_key' => $c->cloud_app_key, 'has_cloud_secret' => filled($c->getRawOriginal('cloud_app_secret')),
            'record_audio' => $c->record_audio, 'parcel_area' => $c->parcel_area, 'is_active' => $c->is_active,
            'health' => $c->currentHealth()->value, 'health_label' => $c->currentHealth()->label(), 'last_error' => $c->last_error,
            'last_frame_at' => $c->last_frame_at?->toIso8601String(), 'resolution' => $c->resolution, 'fps' => $c->fps, 'codec' => $c->codec,
            'url' => $c->maskedUrl(),
        ];
    }

    /** @return array<string, mixed> */
    private function stationData(Request $request, ?PackingStation $station = null): array
    {
        return $request->validate([
            'code' => ['required', 'string', 'max:32', 'regex:/^[A-Za-z0-9_-]+$/', Rule::unique('packing_stations', 'code')->ignore($station?->id)],
            'name' => ['required', 'string', 'max:120'],
            'warehouse_id' => ['required', 'integer', Rule::exists('warehouses', 'id')],
            'agent_id' => ['nullable', 'integer', Rule::exists('packing_agents', 'id')],
            'is_active' => ['required', 'boolean'],
            'require_evidence' => ['required', 'boolean'],
            'block_when_camera_offline' => ['required', 'boolean'],
            'ai_enabled' => ['required', 'boolean'],
            'weight_check' => ['required', 'boolean'],
            'weight_tolerance_grams' => ['required', 'integer', 'min:1', 'max:5000'],
            'pre_roll_seconds' => ['required', 'integer', 'min:0', 'max:30'],
            'post_roll_seconds' => ['required', 'integer', 'min:0', 'max:30'],
        ], ['code.regex' => 'Use letters, digits, - and _ only.']);
    }

    /** @return array<string, mixed> */
    private function cameraData(Request $request, ?PackingCamera $camera): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'role' => ['required', Rule::enum(CameraRole::class)],
            'model' => ['nullable', 'string', 'max:64'],
            'protocol' => ['required', Rule::enum(CameraProtocol::class)],
            'ip_address' => ['nullable', 'required_unless:protocol,ezviz_cloud', 'string', 'max:64', 'regex:/^[A-Za-z0-9.\-:]+$/'],
            'rtsp_port' => ['required', 'integer', 'between:1,65535'],
            'onvif_port' => ['nullable', 'integer', 'between:1,65535'],
            'stream_path' => ['required', 'string', 'max:191', 'regex:/^\/?[A-Za-z0-9_\-.\/?=&]*$/'],
            'username' => ['required', 'string', 'max:64'],
            'password' => ['nullable', 'string', 'max:128'],
            'serial_number' => ['nullable', 'required_if:protocol,ezviz_cloud', 'string', 'max:64'],
            'channel_no' => ['required', 'integer', 'between:1,64'],
            'cloud_app_key' => ['nullable', 'required_if:protocol,ezviz_cloud', 'string', 'max:128'],
            'cloud_app_secret' => ['nullable', 'string', 'max:128'],
            'record_audio' => ['required', 'boolean'],
            'parcel_area' => ['nullable', 'array'],
            'parcel_area.x' => ['required_with:parcel_area', 'numeric', 'between:0,1'],
            'parcel_area.y' => ['required_with:parcel_area', 'numeric', 'between:0,1'],
            'parcel_area.w' => ['required_with:parcel_area', 'numeric', 'between:0.05,1'],
            'parcel_area.h' => ['required_with:parcel_area', 'numeric', 'between:0.05,1'],
            'is_active' => ['required', 'boolean'],
        ], ['ip_address.regex' => 'Type the camera\'s address on the local network, like 192.168.1.64.']);

        return $data;
    }
}
