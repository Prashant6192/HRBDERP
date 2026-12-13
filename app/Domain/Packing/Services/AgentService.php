<?php

declare(strict_types=1);

namespace App\Domain\Packing\Services;

use App\Domain\MasterData\Models\Item;
use App\Domain\Packing\Enums\CameraHealth;
use App\Domain\Packing\Enums\EvidenceStatus;
use App\Domain\Packing\Enums\SessionState;
use App\Domain\Packing\Models\PackingAgent;
use App\Domain\Packing\Models\PackingAgentCommand;
use App\Domain\Packing\Models\PackingCamera;
use App\Domain\Packing\Models\PackingSession;
use App\Domain\Packing\Models\PackingSessionEvent;
use App\Domain\Packing\Models\PackingStation;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;

/**
 * What the recording service in the warehouse is told, and what it tells.
 *
 * The service records every camera all the time into a rolling buffer on
 * its own disk. The ERP tells it which packings happened, and when; the
 * service cuts each packing's video from the buffer (from a few seconds
 * before the label scan to a few after the seal) and the photographs at the
 * moments that matter, and sends them. Because the moments are absolute
 * times, an internet outage loses nothing: the cuts are made when the
 * connection comes back, from the buffer.
 */
final class AgentService
{
    /** @return array<string, mixed> */
    public function config(PackingAgent $agent): array
    {
        $stations = $agent->stations()->where('is_active', true)->with('activeCameras')->get();

        return [
            'agent' => ['id' => $agent->id, 'name' => $agent->name],
            'server_time_ms' => now()->getTimestampMs(),
            'settings' => config('packing.agent'),
            'stations' => $stations->map(fn (PackingStation $s) => [
                'id' => $s->id,
                'code' => $s->code,
                'name' => $s->name,
                'pre_roll_seconds' => $s->pre_roll_seconds,
                'post_roll_seconds' => $s->post_roll_seconds,
                'ai_enabled' => $s->ai_enabled,
                'cameras' => $s->activeCameras->map(fn (PackingCamera $c) => $this->camera($c))->values()->all(),
            ])->values()->all(),
        ];
    }

    /**
     * Everything a camera's recorder needs, password included. Sent only to
     * the service that records the camera, over HTTPS.
     *
     * @return array<string, mixed>
     */
    public function camera(PackingCamera $camera): array
    {
        return [
            'id' => $camera->id,
            'name' => $camera->name,
            'role' => $camera->role->value,
            'protocol' => $camera->protocol->value,
            'model' => $camera->model,
            'ip_address' => $camera->ip_address,
            'rtsp_port' => $camera->rtsp_port,
            'onvif_port' => $camera->onvif_port,
            'stream_path' => $camera->stream_path,
            'username' => $camera->username,
            'password' => $camera->password,
            'rtsp_url' => $camera->rtspUrl(),
            'serial_number' => $camera->serial_number,
            'channel_no' => $camera->channel_no,
            'cloud_app_key' => $camera->cloud_app_key,
            'cloud_app_secret' => $camera->cloud_app_secret,
            'record_audio' => $camera->record_audio,
            'parcel_area' => $camera->parcel_area,
        ];
    }

    /**
     * The service checks in: how its cameras are, how its clock stands.
     * It is told the time here, which cameras someone is watching live,
     * and what it has been asked to do.
     *
     * @param  array{version?: string|null, clock_offset_ms?: int|null, cameras?: list<array<string, mixed>>, status?: array<string, mixed>|null}  $report
     * @return array<string, mixed>
     */
    public function heartbeat(PackingAgent $agent, array $report, ?string $ip): array
    {
        $agent->forceFill([
            'last_seen_at' => now(),
            'last_ip' => $ip,
            'version' => isset($report['version']) ? mb_substr((string) $report['version'], 0, 32) : $agent->version,
            'clock_offset_ms' => isset($report['clock_offset_ms']) ? (int) $report['clock_offset_ms'] : $agent->clock_offset_ms,
            'status' => $report['status'] ?? $agent->status,
        ])->save();

        $mine = PackingCamera::query()->whereIn('station_id', $agent->stations()->select('id'))->get()->keyBy('id');

        foreach ($report['cameras'] ?? [] as $row) {
            $camera = $mine->get((int) ($row['id'] ?? 0));

            if ($camera === null) {
                continue;
            }

            // Health is not setup: the service is not sent its setup again for it.
            $camera->timestamps = false;
            $camera->forceFill([
                'health' => CameraHealth::tryFrom((string) ($row['health'] ?? '')) ?? CameraHealth::Unknown,
                'health_at' => now(),
                'last_frame_at' => isset($row['last_frame_at_ms']) ? CarbonImmutable::createFromTimestampMsUTC((int) $row['last_frame_at_ms']) : $camera->last_frame_at,
                'last_error' => isset($row['error']) ? mb_substr((string) $row['error'], 0, 255) : null,
                'resolution' => isset($row['resolution']) ? mb_substr((string) $row['resolution'], 0, 32) : $camera->resolution,
                'fps' => isset($row['fps']) && is_numeric($row['fps']) ? round((float) $row['fps'], 2) : $camera->fps,
                'codec' => isset($row['codec']) ? mb_substr((string) $row['codec'], 0, 16) : $camera->codec,
            ])->saveQuietly();
        }

        $commands = PackingAgentCommand::query()->where('agent_id', $agent->id)->where('status', 'pending')->oldest('id')->limit(10)->get();
        PackingAgentCommand::query()->whereKey($commands->modelKeys())->update(['status' => 'sent', 'sent_at' => now()]);

        return [
            'server_time_ms' => now()->getTimestampMs(),
            'preview_camera_ids' => $mine->keys()->filter(fn (int $id) => Cache::has($this->previewWantedKey($id)))->values()->all(),
            'commands' => $commands->map(fn (PackingAgentCommand $c) => ['id' => $c->id, 'type' => $c->type, 'camera_id' => $c->camera_id])->all(),
            'config_version' => $this->configVersion($agent),
        ];
    }

    /**
     * The packings this service has to cut, and the open ones it is
     * recording now.
     *
     * @return list<array<string, mixed>>
     */
    public function jobs(PackingAgent $agent): array
    {
        $since = now()->subHours(max(1, (int) config('packing.agent.buffer_hours')));

        $sessions = PackingSession::query()
            ->whereIn('station_id', $agent->stations()->select('id'))
            ->where(fn ($q) => $q
                ->where('state', SessionState::Open->value)
                ->orWhere(fn ($q) => $q->where('evidence_status', EvidenceStatus::Awaiting->value)->where('ended_at', '>=', $since)))
            ->with(['station.activeCameras', 'shipment:id,awb,alt_code,order_number', 'events' => fn ($q) => $q->whereIn('type', ['product_ok', 'excess', 'wrong_product', 'all_in', 'sealed'])])
            ->orderBy('started_at')
            ->limit(200)
            ->get();

        $codes = Item::query()->whereKey($sessions->flatMap(fn (PackingSession $s) => array_column($s->expected, 'item_id'))->unique()->all())->get(['id', 'code', 'barcode'])->keyBy('id');

        return $sessions->map(fn (PackingSession $s) => [
            'uuid' => $s->uuid,
            'station_id' => $s->station_id,
            'state' => $s->state->value,
            'camera_ids' => $s->station?->activeCameras->pluck('id')->all() ?? [],
            'pre_roll_seconds' => $s->station?->pre_roll_seconds ?? 5,
            'post_roll_seconds' => $s->station?->post_roll_seconds ?? 3,
            'started_at_ms' => $s->started_at->getTimestampMs(),
            'all_in_at_ms' => $s->all_in_at?->getTimestampMs(),
            'sealed_at_ms' => $s->sealed_at?->getTimestampMs(),
            'ended_at_ms' => $s->ended_at?->getTimestampMs(),
            'ai_enabled' => (bool) $s->station?->ai_enabled,
            'labels' => array_values(array_filter([$s->shipment?->awb, $s->shipment?->alt_code, $s->shipment?->order_number])),
            'expected' => array_map(fn (array $r) => [
                'item_id' => $r['item_id'],
                'name' => $r['name'],
                'code' => $codes->get($r['item_id'])?->code,
                'barcode' => $codes->get($r['item_id'])?->barcode,
                'pieces' => $r['pieces'],
            ], $s->expected),
            'scans' => $s->events->map(fn (PackingSessionEvent $e) => ['type' => $e->type, 'at_ms' => $e->occurred_at->getTimestampMs(), 'item_id' => $e->item_id, 'code' => $e->code])->values()->all(),
        ])->values()->all();
    }

    /** @param  array<string, mixed>  $result */
    public function commandDone(PackingAgent $agent, PackingAgentCommand $command, array $result): void
    {
        abort_unless($command->agent_id === $agent->id, 404);

        $command->forceFill(['status' => ($result['ok'] ?? false) ? 'done' : 'failed', 'result' => $result, 'done_at' => now()])->save();

        if ($command->type === 'test' && $command->camera !== null && ($result['ok'] ?? false)) {
            $command->camera->timestamps = false;
            $command->camera->forceFill([
                'resolution' => isset($result['resolution']) ? mb_substr((string) $result['resolution'], 0, 32) : $command->camera->resolution,
                'codec' => isset($result['codec']) ? mb_substr((string) $result['codec'], 0, 16) : $command->camera->codec,
                'fps' => isset($result['fps']) && is_numeric($result['fps']) ? round((float) $result['fps'], 2) : $command->camera->fps,
            ])->saveQuietly();
        }
    }

    public function storePreview(PackingCamera $camera, string $jpeg): void
    {
        Cache::put($this->previewKey($camera->id), ['jpeg' => base64_encode($jpeg), 'at' => now()->toIso8601String()], 60);
    }

    /** Someone is watching this camera: the service sends a picture a second for a while. */
    public function wantPreview(PackingCamera $camera): void
    {
        Cache::put($this->previewWantedKey($camera->id), true, 20);
    }

    /** @return array{jpeg: string, at: string}|null */
    public function preview(PackingCamera $camera): ?array
    {
        $cached = Cache::get($this->previewKey($camera->id));

        return is_array($cached) ? ['jpeg' => (string) base64_decode((string) $cached['jpeg']), 'at' => (string) $cached['at']] : null;
    }

    /** Changes when a camera or table is changed: the service then fetches its setup again. */
    public function configVersion(PackingAgent $agent): string
    {
        // In id order: an updated row moves in the table, and the version
        // must not change because a camera's health was written.
        $stations = $agent->stations()->orderBy('id')->get(['packing_stations.id', 'packing_stations.updated_at']);
        $cameras = PackingCamera::query()->whereIn('station_id', $stations->modelKeys())->orderBy('id')->get(['id', 'updated_at']);

        return sha1($stations->map(fn ($s) => $s->id.'@'.$s->updated_at)->implode(',').'|'.$cameras->map(fn ($c) => $c->id.'@'.$c->updated_at)->implode(','));
    }

    private function previewKey(int $cameraId): string
    {
        return "packing:preview:{$cameraId}";
    }

    private function previewWantedKey(int $cameraId): string
    {
        return "packing:preview-wanted:{$cameraId}";
    }
}
