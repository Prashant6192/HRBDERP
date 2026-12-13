<?php

declare(strict_types=1);

namespace App\Http\Controllers\Packing;

use App\Domain\Marketplace\Services\OnlineOrderAccess;
use App\Domain\Packing\Services\PackingDashboard;
use App\Domain\Warehousing\Enums\WarehouseType;
use App\Domain\Warehousing\Models\Warehouse;
use App\Http\Controllers\Controller;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

/**
 * Online orders → Packing dashboard: how many were packed and verified, who
 * packed them and how well, what was stopped or held, and every table's
 * cameras now.
 */
class PackingDashboardController extends Controller
{
    public function __construct(
        private readonly PackingDashboard $dashboard,
        private readonly OnlineOrderAccess $access,
    ) {}

    public function index(Request $request): Response
    {
        Gate::authorize('packing.dashboard');
        $tz = (string) config('erp.company.timezone');
        $stores = $this->stores($request);
        $chosen = $request->filled('store') ? array_values(array_intersect($stores, [$request->integer('store')])) : $stores;

        try {
            $from = $request->filled('from') ? CarbonImmutable::parse($request->string('from')->toString(), $tz)->startOfDay() : CarbonImmutable::now($tz)->startOfDay();
            $to = $request->filled('to') ? CarbonImmutable::parse($request->string('to')->toString(), $tz)->endOfDay() : CarbonImmutable::now($tz)->endOfDay();
        } catch (Throwable) {
            $from = CarbonImmutable::now($tz)->startOfDay();
            $to = CarbonImmutable::now($tz)->endOfDay();
        }

        return Inertia::render('packing/dashboard', [
            ...$this->dashboard->summary($from, $to, $chosen),
            'stations' => $this->dashboard->live($chosen),
            'filters' => ['from' => $from->toDateString(), 'to' => $to->toDateString(), 'store' => $request->string('store')->toString()],
            'stores' => Warehouse::query()->whereKey($stores)->orderBy('name')->get(['id', 'name'])->map(fn ($w) => ['value' => (string) $w->id, 'label' => $w->name])->all(),
        ]);
    }

    /** The live table states, polled by the dashboard. */
    public function live(Request $request): JsonResponse
    {
        Gate::authorize('packing.dashboard');

        return response()->json(['stations' => $this->dashboard->live($this->stores($request))]);
    }

    /** @return list<int> */
    private function stores(Request $request): array
    {
        return $this->access->scopeStores($request->user(), Warehouse::query())->where('type', WarehouseType::FinishedGoods->value)->pluck('id')->all();
    }
}
