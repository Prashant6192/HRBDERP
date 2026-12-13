<?php

declare(strict_types=1);

namespace App\Http\Controllers\Packing;

use App\Domain\Marketplace\Models\Marketplace;
use App\Domain\Marketplace\Models\Shipment;
use App\Domain\Marketplace\Services\OnlineOrderAccess;
use App\Domain\Packing\Enums\SessionState;
use App\Domain\Packing\Enums\Verification;
use App\Domain\Packing\Exceptions\PackingException;
use App\Domain\Packing\Models\PackingEvidence;
use App\Domain\Packing\Models\PackingSession;
use App\Domain\Packing\Models\PackingSessionEvent;
use App\Domain\Packing\Services\EvidencePackage;
use App\Domain\Packing\Services\EvidenceStore;
use App\Domain\Packing\Services\PackingEventLog;
use App\Domain\Packing\Services\PackingGate;
use App\Domain\Packing\Services\PackingSupervision;
use App\Domain\Warehousing\Enums\WarehouseType;
use App\Domain\Warehousing\Models\Warehouse;
use App\Http\Controllers\Controller;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;
use Throwable;

/**
 * Online orders → Packing evidence: find a parcel's packing by order, AWB,
 * packer, day, store or marketplace; watch its video; download the whole
 * proof for a dispute; and the supervisor's review, override and complaint.
 * Nothing here changes or removes a file.
 */
class PackingEvidenceController extends Controller
{
    public function __construct(
        private readonly OnlineOrderAccess $access,
        private readonly EvidenceStore $store,
        private readonly PackingSupervision $supervision,
        private readonly PackingEventLog $log,
        private readonly PackingGate $gate,
    ) {}

    public function index(Request $request): Response
    {
        Gate::authorize('packing.view');
        $user = $request->user();
        $stores = $this->storeIds($user);
        $tz = (string) config('erp.company.timezone');
        $q = trim($request->string('q')->toString());

        try {
            $from = $request->filled('from') ? CarbonImmutable::parse($request->string('from')->toString(), $tz)->startOfDay() : CarbonImmutable::now($tz)->subDays(6)->startOfDay();
            $to = $request->filled('to') ? CarbonImmutable::parse($request->string('to')->toString(), $tz)->endOfDay() : CarbonImmutable::now($tz)->endOfDay();
        } catch (Throwable) {
            $from = CarbonImmutable::now($tz)->subDays(6)->startOfDay();
            $to = CarbonImmutable::now($tz)->endOfDay();
        }

        $sessions = PackingSession::query()
            ->whereIn('warehouse_id', $stores)
            ->when($q !== '', fn ($query) => $query->where(fn ($w) => $w
                ->whereRaw('upper(order_number) = ?', [strtoupper($q)])
                ->orWhereRaw('upper(awb) = ?', [strtoupper($q)])
                ->orWhereRaw('upper(opened_with) = ?', [strtoupper($q)])
                ->orWhereRaw('upper(label_code) = ?', [strtoupper($q)])))
            // A search by order or AWB looks across all dates.
            ->when($q === '', fn ($query) => $query->whereBetween('started_at', [$from->utc(), $to->utc()]))
            ->when($request->filled('packer'), fn ($query) => $query->where('packer_id', $request->integer('packer')))
            ->when($request->filled('store'), fn ($query) => $query->where('warehouse_id', $request->integer('store')))
            ->when($request->filled('marketplace'), fn ($query) => $query->where('marketplace_id', $request->integer('marketplace')))
            ->when($request->filled('verification'), fn ($query) => $query->where('verification', $request->string('verification')->toString())->where('state', SessionState::Sealed->value))
            ->when($request->boolean('disputed'), fn ($query) => $query->whereNotNull('disputed_at'))
            ->when(! $request->boolean('all'), fn ($query) => $query->where('state', '!=', SessionState::Abandoned->value))
            ->with(['packer:id,name,employee_code', 'station:id,code,name', 'marketplace:id,name', 'warehouse:id,name'])
            ->withCount('evidence')
            ->latest('started_at')
            ->paginate(50)
            ->withQueryString();

        return Inertia::render('packing/evidence', [
            'sessions' => $sessions->through(fn (PackingSession $s) => $this->row($s)),
            'filters' => [
                'q' => $q, 'from' => $from->toDateString(), 'to' => $to->toDateString(),
                'packer' => $request->string('packer')->toString(), 'store' => $request->string('store')->toString(),
                'marketplace' => $request->string('marketplace')->toString(), 'verification' => $request->string('verification')->toString(),
                'disputed' => $request->boolean('disputed'), 'all' => $request->boolean('all'),
            ],
            'options' => [
                'packers' => User::query()->whereIn('id', PackingSession::query()->whereIn('warehouse_id', $stores)->select('packer_id')->distinct())->orderBy('name')->get(['id', 'name'])->map(fn ($u) => ['value' => (string) $u->id, 'label' => $u->name])->all(),
                'stores' => Warehouse::query()->whereKey($stores)->orderBy('name')->get(['id', 'name'])->map(fn ($w) => ['value' => (string) $w->id, 'label' => $w->name])->all(),
                'marketplaces' => Marketplace::query()->orderBy('name')->get(['id', 'name'])->map(fn ($m) => ['value' => (string) $m->id, 'label' => $m->name])->all(),
                'verifications' => Verification::options(),
            ],
        ]);
    }

    public function show(Request $request, PackingSession $session): Response
    {
        Gate::authorize('packing.view');
        $this->assertVisible($request->user(), $session);
        $session->load(['shipment.marketplace:id,name', 'shipment.brand:id,name', 'packer:id,name,employee_code', 'station:id,code,name,require_evidence', 'warehouse:id,name', 'evidence.camera:id,name', 'events.user:id,name', 'overrides.user:id,name', 'reviewer:id,name', 'disputer:id,name']);
        $user = $request->user();
        $held = $session->shipment ? $this->gate->reasonFor($session->shipment) : null;
        $others = PackingSession::query()->where('shipment_id', $session->shipment_id)->whereKeyNot($session->id)->latest('started_at')->get(['uuid', 'state', 'started_at', 'verification']);

        return Inertia::render('packing/session', [
            'session' => [
                ...$this->row($session),
                'courier' => $session->shipment?->courier,
                'brand' => $session->shipment?->brand?->name,
                'shipment_status' => $session->shipment?->status->label(),
                'expected' => collect($session->expected)->map(fn (array $r) => [
                    'item_id' => $r['item_id'], 'name' => $r['name'], 'pieces' => $r['pieces'],
                    'scanned' => (int) (((array) $session->scanned)[(string) $r['item_id']] ?? 0),
                    'by_eye' => in_array($r['item_id'], $session->by_eye ?? [], true),
                ])->values()->all(),
                'label_code' => $session->label_code,
                'label_matches' => $session->label_matches,
                'weight' => ['expected' => $session->expected_weight_grams, 'actual' => $session->actual_weight_grams],
                'ai' => ['status' => $session->ai_status->value, 'label' => $session->ai_status->label(), 'confidence' => $session->ai_confidence, 'findings' => $session->ai_result['findings'] ?? [], 'details' => $session->ai_result['details'] ?? null],
                'all_in_at' => $session->all_in_at?->toIso8601String(),
                'ended_at' => $session->ended_at?->toIso8601String(),
                'end_reason' => $session->end_reason,
                'review' => $session->reviewed_at ? ['by' => $session->reviewer?->name, 'at' => $session->reviewed_at->toIso8601String(), 'note' => $session->review_note] : null,
                'dispute' => $session->disputed_at ? ['by' => $session->disputer?->name, 'at' => $session->disputed_at->toIso8601String(), 'note' => $session->dispute_note, 'resolved_at' => $session->dispute_resolved_at?->toIso8601String(), 'resolution' => $session->dispute_resolution] : null,
                'overrides' => $session->overrides->map(fn ($o) => ['by' => $o->user?->name, 'at' => $o->created_at->toIso8601String(), 'reason' => $o->reason])->all(),
                'evidence_expires_at' => $session->evidence_expires_at?->toIso8601String(),
                'evidence_purged_at' => $session->evidence_purged_at?->toIso8601String(),
                'chain_break' => $this->log->firstBreak($session),
                'held' => $held,
            ],
            'files' => $session->evidence->sortBy(fn (PackingEvidence $e) => [$e->kind->value === 'video' ? 0 : 1, $e->id])->map(fn (PackingEvidence $e) => [
                'id' => $e->id, 'kind' => $e->kind->value, 'label' => $e->kind->label(), 'camera' => $e->camera?->name,
                'mime' => $e->mime, 'bytes' => $e->bytes, 'sha256' => $e->sha256, 'duration_ms' => $e->duration_ms,
                'started_at' => $e->started_at?->toIso8601String(), 'ended_at' => $e->ended_at?->toIso8601String(),
                'gaps' => $e->gaps, 'purged' => $e->isPurged(),
                'url' => $e->isPurged() ? null : route('packing.evidence.file', [$session, $e]),
            ])->values()->all(),
            'events' => $session->events->map(fn (PackingSessionEvent $e) => [
                'seq' => $e->seq, 'type' => $e->type, 'at' => $e->occurred_at->toIso8601String(), 'by' => $e->user?->name,
                'item_id' => $e->item_id, 'code' => $e->code, 'data' => $e->data, 'hash' => $e->hash,
            ])->all(),
            'others' => $others->map(fn ($o) => ['uuid' => $o->uuid, 'state' => $o->state->label(), 'started_at' => $o->started_at->toIso8601String(), 'verification' => $o->verification->label()])->all(),
            'can' => [
                'download' => $user->can('packing.export'),
                'override' => $user->can('packing.override') && $held !== null,
                'review' => $user->can('packing.review') && $session->state === SessionState::Sealed && in_array($session->verification, [Verification::NeedsReview, Verification::Pending, Verification::Failed], true),
                'dispute' => $user->can('packing.dispute'),
            ],
        ]);
    }

    public function file(Request $request, PackingSession $session, PackingEvidence $evidence): SymfonyResponse
    {
        Gate::authorize('packing.view');
        $this->assertVisible($request->user(), $session);
        abort_unless($evidence->session_id === $session->id && ! $evidence->isPurged(), 404);

        return $this->store->respond($evidence, (string) $request->header('Range', ''));
    }

    public function package(Request $request, PackingSession $session, EvidencePackage $package): BinaryFileResponse|RedirectResponse
    {
        Gate::authorize('packing.export');
        $this->assertVisible($request->user(), $session);

        try {
            $zip = $package->build($session);
        } catch (PackingException $e) {
            return back()->withToast('error', $e->getMessage());
        }

        $this->log->append($session, 'package_downloaded', null, $request->user()->id);

        return response()->download($zip, $package->filename($session))->deleteFileAfterSend();
    }

    public function verifyFiles(Request $request, PackingSession $session): RedirectResponse
    {
        Gate::authorize('packing.view');
        $this->assertVisible($request->user(), $session);
        $bad = $session->evidence()->get()->reject(fn (PackingEvidence $e) => $e->isPurged() || $this->store->intact($e));
        $chain = $this->log->firstBreak($session);

        if ($bad->isEmpty() && $chain === null) {
            return back()->withToast('success', 'Every file matches its checksum, and the record of steps is unbroken.');
        }

        return back()->withToast('error', trim(($bad->isNotEmpty() ? 'Changed or missing: '.$bad->map(fn ($e) => $e->kind->label())->implode(', ').'. ' : '').($chain !== null ? "The record of steps breaks at step {$chain}." : '')));
    }

    public function override(Request $request, Shipment $shipment): RedirectResponse
    {
        Gate::authorize('packing.override');
        abort_unless($this->access->canWorkIn($request->user(), $shipment->warehouse), 403);
        $data = $request->validate(['reason' => ['required', 'string', 'min:10', 'max:500']]);

        try {
            $this->supervision->override($shipment, $request->user(), $data['reason']);
        } catch (PackingException $e) {
            return back()->withErrors(['reason' => $e->getMessage()]);
        }

        return back()->withToast('success', "{$shipment->reference()} may now be handed to the courier. Your reason is kept with its packing record.");
    }

    public function review(Request $request, PackingSession $session): RedirectResponse
    {
        Gate::authorize('packing.review');
        $this->assertVisible($request->user(), $session);
        $data = $request->validate(['note' => ['required', 'string', 'min:5', 'max:500']]);

        try {
            $session = $this->supervision->review($session, $request->user(), $data['note']);
        } catch (PackingException $e) {
            return back()->withErrors(['note' => $e->getMessage()]);
        }

        return back()->withToast('success', 'Reviewed. Packing now: '.mb_strtolower($session->verification->label()).'.');
    }

    public function dispute(Request $request, PackingSession $session): RedirectResponse
    {
        Gate::authorize('packing.dispute');
        $this->assertVisible($request->user(), $session);
        $data = $request->validate(['note' => ['required', 'string', 'min:5', 'max:500']]);

        try {
            $this->supervision->dispute($session, $request->user(), $data['note']);
        } catch (PackingException $e) {
            return back()->withErrors(['note' => $e->getMessage()]);
        }

        return back()->withToast('success', 'Complaint recorded. The evidence is kept until the complaint is settled.');
    }

    public function resolve(Request $request, PackingSession $session): RedirectResponse
    {
        Gate::authorize('packing.dispute');
        $this->assertVisible($request->user(), $session);
        $data = $request->validate(['resolution' => ['required', 'string', 'min:5', 'max:500']]);

        try {
            $this->supervision->resolve($session, $request->user(), $data['resolution']);
        } catch (PackingException $e) {
            return back()->withErrors(['resolution' => $e->getMessage()]);
        }

        return back()->withToast('success', 'Complaint settled.');
    }

    /** @return array<string, mixed> */
    private function row(PackingSession $s): array
    {
        return [
            'uuid' => $s->uuid,
            'shipment_id' => $s->shipment_id,
            'order_number' => $s->order_number,
            'awb' => $s->awb,
            'marketplace' => $s->marketplace?->name ?? $s->shipment?->marketplace?->name,
            'store' => $s->warehouse?->name,
            'station' => $s->station ? "{$s->station->name} ({$s->station->code})" : null,
            'packer' => $s->packer?->name,
            'employee_code' => $s->packer?->employee_code,
            'state' => $s->state->value,
            'state_label' => $s->state->label(),
            'verification' => $s->verification->value,
            'verification_label' => $s->state === SessionState::Sealed ? $s->verification->label() : $s->state->label(),
            'tone' => $s->state === SessionState::Sealed ? $s->verification->tone() : 'neutral',
            'evidence_status' => $s->evidence_status->value,
            'evidence_label' => $s->evidence_status->label(),
            'ai_status' => $s->ai_status->value,
            'wrong_scans' => $s->wrong_scans,
            'excess_scans' => $s->excess_scans,
            'discrepancies' => $s->discrepancies ?? [],
            'started_at' => $s->started_at->toIso8601String(),
            'sealed_at' => $s->sealed_at?->toIso8601String(),
            'seconds' => $s->packingSeconds(),
            'files' => $s->evidence_count ?? null,
            'disputed' => $s->disputed_at !== null,
            'dispute_open' => $s->isDisputeOpen(),
        ];
    }

    /** @return list<int> */
    private function storeIds(User $user): array
    {
        return $this->access->scopeStores($user, Warehouse::query())
            ->where('type', WarehouseType::FinishedGoods->value)
            ->pluck('id')
            ->all();
    }

    private function assertVisible(User $user, PackingSession $session): void
    {
        abort_unless(in_array($session->warehouse_id, $this->storeIds($user), true), 403);
    }
}
