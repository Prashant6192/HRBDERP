<?php

declare(strict_types=1);

namespace App\Http\Controllers\Packing;

use App\Domain\MasterData\Models\Item;
use App\Domain\Packing\Exceptions\PackingException;
use App\Domain\Packing\Models\PackingAgent;
use App\Domain\Packing\Models\PackingAgentCommand;
use App\Domain\Packing\Models\PackingCamera;
use App\Domain\Packing\Models\PackingSession;
use App\Domain\Packing\Models\PackingUpload;
use App\Domain\Packing\Services\AgentService;
use App\Domain\Packing\Services\EvidenceService;
use App\Domain\Packing\Support\ProductReferences;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

/**
 * The recording service's side of the conversation. Every call carries the
 * service's key; every answer carries the ERP's time, which the service
 * keeps its clock against.
 */
class AgentApiController extends Controller
{
    public function __construct(
        private readonly AgentService $agents,
        private readonly EvidenceService $evidence,
    ) {}

    public function config(Request $request): JsonResponse
    {
        return response()->json($this->agents->config($this->agent($request)));
    }

    public function heartbeat(Request $request): JsonResponse
    {
        $data = $request->validate([
            'version' => ['nullable', 'string', 'max:32'],
            'clock_offset_ms' => ['nullable', 'integer'],
            'status' => ['nullable', 'array'],
            'cameras' => ['nullable', 'array', 'max:50'],
            'cameras.*.id' => ['required', 'integer'],
            'cameras.*.health' => ['required', 'string', 'max:16'],
            'cameras.*.last_frame_at_ms' => ['nullable', 'integer'],
            'cameras.*.error' => ['nullable', 'string', 'max:500'],
            'cameras.*.resolution' => ['nullable', 'string', 'max:32'],
            'cameras.*.fps' => ['nullable', 'numeric'],
            'cameras.*.codec' => ['nullable', 'string', 'max:16'],
        ]);

        return response()->json($this->agents->heartbeat($this->agent($request), $data, $request->ip()));
    }

    public function jobs(Request $request): JsonResponse
    {
        return response()->json(['server_time_ms' => now()->getTimestampMs(), 'jobs' => $this->agents->jobs($this->agent($request))]);
    }

    public function beginUpload(Request $request, PackingSession $session): JsonResponse
    {
        $data = $request->validate([
            'kind' => ['required', Rule::in(['video', 'open_photo', 'sealed_photo', 'label_photo'])],
            'camera_id' => ['nullable', 'integer'],
            'bytes' => ['required', 'integer', 'min:1'],
            'sha256' => ['required', 'string', 'size:64', 'regex:/^[0-9a-fA-F]{64}$/'],
            'started_at_ms' => ['nullable', 'integer'],
            'ended_at_ms' => ['nullable', 'integer'],
            'duration_ms' => ['nullable', 'integer', 'min:0'],
            'gaps' => ['nullable', 'array', 'max:500'],
            'meta' => ['nullable', 'array'],
        ]);

        return $this->guard(function () use ($request, $session, $data): JsonResponse {
            $upload = $this->evidence->begin($this->agent($request), $session, [
                'kind' => $data['kind'],
                'camera_id' => isset($data['camera_id']) ? (int) $data['camera_id'] : null,
                'bytes' => (int) $data['bytes'],
                'sha256' => $data['sha256'],
                'started_at' => $data['started_at_ms'] ?? null,
                'ended_at' => $data['ended_at_ms'] ?? null,
                'duration_ms' => $data['duration_ms'] ?? null,
                'gaps' => $data['gaps'] ?? null,
                'meta' => $data['meta'] ?? null,
            ]);

            return response()->json($this->uploadState($upload));
        });
    }

    public function chunk(Request $request, PackingUpload $upload, int $index): JsonResponse
    {
        abort_unless($upload->agent_id === $this->agent($request)->id, 404);

        return $this->guard(fn () => response()->json($this->uploadState($this->evidence->chunk($upload, $index, $request->getContent()))));
    }

    public function finishUpload(Request $request, PackingUpload $upload): JsonResponse
    {
        abort_unless($upload->agent_id === $this->agent($request)->id, 404);

        return $this->guard(function () use ($request, $upload): JsonResponse {
            $evidence = $this->evidence->finish($this->agent($request), $upload);

            return response()->json(['ok' => true, 'evidence_id' => $evidence->id, 'sha256' => $evidence->sha256]);
        });
    }

    public function closeOut(Request $request, PackingSession $session): JsonResponse
    {
        $data = $request->validate(['problems' => ['nullable', 'array', 'max:50'], 'problems.*' => ['string', 'max:300']]);

        return $this->guard(function () use ($request, $session, $data): JsonResponse {
            $session = $this->evidence->closeOut($this->agent($request), $session, $data['problems'] ?? []);

            return response()->json(['ok' => true, 'evidence_status' => $session->evidence_status->value, 'verification' => $session->verification->value]);
        });
    }

    public function ai(Request $request, PackingSession $session): JsonResponse
    {
        $data = $request->validate([
            'status' => ['required', Rule::in(['passed', 'discrepancy', 'needs_review'])],
            'confidence' => ['nullable', 'numeric', 'between:0,1'],
            'findings' => ['nullable', 'array', 'max:50'],
            'findings.*' => ['string', 'max:300'],
            'details' => ['nullable', 'array'],
        ]);

        return $this->guard(function () use ($request, $session, $data): JsonResponse {
            $session = $this->evidence->recordAi($this->agent($request), $session, $data);

            return response()->json(['ok' => true, 'ai_status' => $session->ai_status->value, 'verification' => $session->verification->value]);
        });
    }

    public function preview(Request $request, PackingCamera $camera): JsonResponse
    {
        $this->assertCamera($request, $camera);
        $jpeg = $request->getContent();
        abort_unless(strlen($jpeg) > 0 && strlen($jpeg) < 3 * 1024 * 1024 && str_starts_with($jpeg, "\xFF\xD8"), 422, 'A JPEG picture is expected.');
        $this->agents->storePreview($camera, $jpeg);

        return response()->json(['ok' => true]);
    }

    public function commandDone(Request $request, PackingAgentCommand $command): JsonResponse
    {
        $data = $request->validate(['ok' => ['required', 'boolean'], 'message' => ['nullable', 'string', 'max:500'], 'resolution' => ['nullable', 'string', 'max:32'], 'codec' => ['nullable', 'string', 'max:16'], 'fps' => ['nullable', 'numeric'], 'url' => ['nullable', 'string', 'max:255']]);
        $this->agents->commandDone($this->agent($request), $command, $data);

        return response()->json(['ok' => true]);
    }

    /** The products' reference pictures, for the visual check. */
    public function references(Request $request, ProductReferences $references): JsonResponse
    {
        $this->agent($request);

        return response()->json(['products' => $references->all()]);
    }

    public function referenceImage(Request $request, Item $item, ProductReferences $references): Response
    {
        $this->agent($request);
        $image = $references->image($item);
        abort_if($image === null, 404);

        return response($image['bytes'], 200, ['Content-Type' => $image['mime'], 'Cache-Control' => 'private, max-age=3600']);
    }

    private function agent(Request $request): PackingAgent
    {
        $agent = $request->attributes->get('packing_agent');
        abort_unless($agent instanceof PackingAgent, 401);

        return $agent;
    }

    private function assertCamera(Request $request, PackingCamera $camera): void
    {
        abort_unless($camera->station()->where('agent_id', $this->agent($request)->id)->exists(), 404);
    }

    /** @return array<string, mixed> */
    private function uploadState(PackingUpload $upload): array
    {
        return [
            'upload_id' => $upload->id,
            'status' => $upload->status,
            'chunk_bytes' => $upload->chunk_bytes,
            'chunks' => $upload->chunkCount(),
            'received' => $upload->received ?? [],
        ];
    }

    private function guard(callable $fn): JsonResponse
    {
        try {
            return $fn();
        } catch (PackingException $e) {
            return response()->json(['ok' => false, 'message' => $e->getMessage()], 422);
        }
    }
}
