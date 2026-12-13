<?php

declare(strict_types=1);

namespace App\Domain\Packing\Services;

use App\Domain\Packing\Enums\AiStatus;
use App\Domain\Packing\Enums\EvidenceStatus;
use App\Domain\Packing\Enums\SessionState;
use App\Domain\Packing\Enums\Verification;
use App\Domain\Packing\Models\PackingCamera;
use App\Domain\Packing\Models\PackingOverride;
use App\Domain\Packing\Models\PackingSession;
use App\Domain\Packing\Models\PackingStation;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The numbers on the packing dashboard, for a period and a set of stores.
 */
final class PackingDashboard
{
    /**
     * @param  list<int>  $warehouseIds
     * @return array<string, mixed>
     */
    public function summary(CarbonImmutable $from, CarbonImmutable $to, array $warehouseIds): array
    {
        $sealed = fn (): Builder => PackingSession::query()
            ->whereIn('warehouse_id', $warehouseIds)
            ->where('state', SessionState::Sealed->value)
            ->whereBetween('sealed_at', [$from->utc(), $to->utc()]);

        $total = $sealed()->count();
        $verified = $sealed()->where('verification', Verification::Verified->value)->count();
        $clean = $sealed()->where('wrong_scans', 0)->where('excess_scans', 0)->count();
        $avg = $sealed()->selectRaw('AVG(EXTRACT(EPOCH FROM (sealed_at - started_at))) AS s')->value('s');

        $byPacker = $sealed()
            ->select('packer_id')
            ->selectRaw('COUNT(*) AS packed')
            ->selectRaw("SUM(CASE WHEN verification = 'verified' THEN 1 ELSE 0 END) AS verified")
            ->selectRaw('SUM(CASE WHEN wrong_scans = 0 AND excess_scans = 0 THEN 1 ELSE 0 END) AS clean')
            ->selectRaw('SUM(wrong_scans) AS wrong')
            ->selectRaw('SUM(excess_scans) AS excess')
            ->selectRaw("SUM(CASE WHEN verification IN ('needs_review', 'failed') THEN 1 ELSE 0 END) AS held")
            ->selectRaw('AVG(EXTRACT(EPOCH FROM (sealed_at - started_at))) AS seconds')
            ->groupBy('packer_id')
            ->orderByDesc('packed')
            ->get();

        $names = User::query()->whereKey($byPacker->pluck('packer_id'))->get(['id', 'name', 'employee_code'])->keyBy('id');

        $days = $sealed()
            ->selectRaw('DATE(sealed_at AT TIME ZONE ?) AS day', [config('erp.company.timezone')])
            ->selectRaw('COUNT(*) AS packed')
            ->selectRaw("SUM(CASE WHEN verification = 'verified' THEN 1 ELSE 0 END) AS verified")
            ->groupBy(DB::raw('1'))
            ->orderBy(DB::raw('1'))
            ->get();

        return [
            'totals' => [
                'packed' => $total,
                'verified' => $verified,
                'accuracy' => $total > 0 ? round($clean * 100 / $total, 1) : null,
                'verified_rate' => $total > 0 ? round($verified * 100 / $total, 1) : null,
                'avg_seconds' => $avg === null ? null : (int) round((float) $avg),
                'wrong_scans' => (int) $sealed()->sum('wrong_scans'),
                'excess_scans' => (int) $sealed()->sum('excess_scans'),
                'ai_flags' => $sealed()->whereIn('ai_status', [AiStatus::Discrepancy->value, AiStatus::NeedsReview->value])->count(),
                'missing_evidence' => $sealed()->where('evidence_status', EvidenceStatus::Incomplete->value)->count(),
                'awaiting_evidence' => $sealed()->where('evidence_status', EvidenceStatus::Awaiting->value)->count(),
                'needs_review' => $sealed()->where('verification', Verification::NeedsReview->value)->count(),
                'failed' => $sealed()->where('verification', Verification::Failed->value)->count(),
                'complaints' => PackingSession::query()->whereIn('warehouse_id', $warehouseIds)->whereBetween('disputed_at', [$from->utc(), $to->utc()])->count(),
                'open_complaints' => PackingSession::query()->whereIn('warehouse_id', $warehouseIds)->whereNotNull('disputed_at')->whereNull('dispute_resolved_at')->count(),
                'overrides' => PackingOverride::query()->whereBetween('created_at', [$from->utc(), $to->utc()])
                    ->whereIn('shipment_id', fn ($q) => $q->select('id')->from('shipments')->whereIn('warehouse_id', $warehouseIds))->count(),
            ],
            'packers' => $byPacker->map(fn ($r) => [
                'id' => (int) $r->packer_id,
                'name' => $names->get($r->packer_id)?->name,
                'employee_code' => $names->get($r->packer_id)?->employee_code,
                'packed' => (int) $r->packed,
                'verified' => (int) $r->verified,
                'accuracy' => $r->packed > 0 ? round($r->clean * 100 / $r->packed, 1) : null,
                'wrong' => (int) $r->wrong,
                'excess' => (int) $r->excess,
                'held' => (int) $r->held,
                'avg_seconds' => $r->seconds === null ? null : (int) round((float) $r->seconds),
            ])->values()->all(),
            'days' => $days->map(fn ($r) => ['day' => (string) $r->day, 'packed' => (int) $r->packed, 'verified' => (int) $r->verified])->values()->all(),
        ];
    }

    /**
     * Every table now: its cameras, its recording service, what it is packing.
     *
     * @param  list<int>  $warehouseIds
     * @return list<array<string, mixed>>
     */
    public function live(array $warehouseIds): array
    {
        $stations = PackingStation::query()
            ->whereIn('warehouse_id', $warehouseIds)
            ->where('is_active', true)
            ->with(['warehouse:id,name', 'agent', 'activeCameras'])
            ->orderBy('name')
            ->get();

        $open = PackingSession::query()
            ->whereIn('station_id', $stations->modelKeys())
            ->where('state', SessionState::Open->value)
            ->with('packer:id,name')
            ->get()
            ->keyBy('station_id');

        return $stations->map(fn (PackingStation $s) => [
            'id' => $s->id,
            'code' => $s->code,
            'name' => $s->name,
            'store' => $s->warehouse?->name,
            'require_evidence' => $s->require_evidence,
            'agent' => $s->agent ? ['name' => $s->agent->name, 'online' => $s->agent->isOnline(), 'last_seen_at' => $s->agent->last_seen_at?->toIso8601String()] : null,
            'cameras' => $s->activeCameras->map(fn (PackingCamera $c) => [
                'id' => $c->id, 'name' => $c->name, 'health' => $c->currentHealth()->value, 'health_label' => $c->currentHealth()->label(),
                'error' => $c->last_error, 'resolution' => $c->resolution,
            ])->values()->all(),
            'packing' => ($o = $open->get($s->id)) ? ['order' => $o->reference(), 'packer' => $o->packer?->name, 'since' => $o->started_at->toIso8601String()] : null,
        ])->values()->all();
    }
}
