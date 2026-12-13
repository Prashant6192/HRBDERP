<?php

declare(strict_types=1);

namespace Tests\Feature\Packing;

use App\Domain\Marketplace\Services\OnlineOrderService;
use App\Domain\Packing\Enums\AiStatus;
use App\Domain\Packing\Enums\CameraHealth;
use App\Domain\Packing\Enums\EvidenceStatus;
use App\Domain\Packing\Enums\Verification;
use App\Domain\Packing\Models\PackingAgent;
use App\Domain\Packing\Models\PackingAgentCommand;
use App\Domain\Packing\Models\PackingEvidence;
use App\Domain\Packing\Models\PackingUpload;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;

/**
 * The recording service on the warehouse PC: it signs in with its key,
 * reports its cameras, is told what to cut, and sends the files in pieces,
 * each checked against its SHA-256 and kept once.
 */
class AgentApiTest extends PackingTestCase
{
    #[Test]
    public function a_call_without_a_good_key_is_turned_away(): void
    {
        $this->getJson(route('packing-agent.config'))->assertUnauthorized();
        $this->getJson(route('packing-agent.config'), $this->agentHeaders('pka_not-a-real-key'))->assertUnauthorized();
        $this->postJson(route('packing-agent.heartbeat'), [], $this->agentHeaders('pka_not-a-real-key'))->assertUnauthorized();

        $this->getJson(route('packing-agent.config'), $this->agentHeaders())->assertOk();

        // Switched off, the same key stops working.
        $this->agent->forceFill(['is_active' => false])->save();
        $this->getJson(route('packing-agent.config'), $this->agentHeaders())->assertUnauthorized();
    }

    #[Test]
    public function the_service_is_given_its_cameras_with_their_passwords(): void
    {
        $config = $this->getJson(route('packing-agent.config'), $this->agentHeaders())->assertOk()->json();

        $this->assertSame($this->agent->id, $config['agent']['id']);
        $this->assertCount(1, $config['stations']);
        $this->assertSame('PM-T1', $config['stations'][0]['code']);
        $this->assertSame(5, $config['stations'][0]['pre_roll_seconds']);
        $camera = $config['stations'][0]['cameras'][0];
        $this->assertSame($this->camera->id, $camera['id']);
        $this->assertSame('ABCDEF', $camera['password']);
        $this->assertSame('rtsp://admin:ABCDEF@192.168.1.20:554/ch1/main', $camera['rtsp_url']);
        $this->assertFalse($camera['record_audio']);

        // Kept encrypted, never in the clear.
        $stored = DB::table('packing_cameras')->where('id', $this->camera->id)->value('password');
        $this->assertNotSame('ABCDEF', $stored);
        $this->assertStringNotContainsString('ABCDEF', (string) $stored);

        // Another service's key sees none of it.
        [$key, $hash, $hint] = PackingAgent::newKey();
        PackingAgent::create(['name' => 'Other PC', 'token_hash' => $hash, 'token_hint' => $hint, 'is_active' => true]);
        $this->assertSame([], $this->getJson(route('packing-agent.config'), $this->agentHeaders($key))->assertOk()->json('stations'));
    }

    #[Test]
    public function the_heartbeat_records_camera_health_and_tells_the_time(): void
    {
        $label = $this->cameraAt($this->station, 'Table 1 label', 'label', online: false);
        $this->assertSame(CameraHealth::Unknown, $label->currentHealth());

        $beat = $this->postJson(route('packing-agent.heartbeat'), [
            'version' => '1.0.0',
            'clock_offset_ms' => -240,
            'cameras' => [
                ['id' => $label->id, 'health' => 'online', 'last_frame_at_ms' => now()->getTimestampMs(), 'resolution' => '1920x1080', 'fps' => 15, 'codec' => 'h264'],
                ['id' => $this->camera->id, 'health' => 'offline', 'error' => 'Connection refused'],
            ],
        ], $this->agentHeaders())->assertOk()->json();

        $this->assertSame(now()->getTimestampMs(), $beat['server_time_ms']);
        $this->assertArrayHasKey('config_version', $beat);
        $this->assertSame([], $beat['commands']);

        $this->agent->refresh();
        $this->assertTrue($this->agent->isOnline());
        $this->assertSame('1.0.0', $this->agent->version);
        $this->assertSame(-240, $this->agent->clock_offset_ms);

        $label->refresh();
        $this->assertSame(CameraHealth::Online, $label->currentHealth());
        $this->assertSame('1920x1080', $label->resolution);
        $this->assertSame('h264', $label->codec);

        $this->camera->refresh();
        $this->assertSame(CameraHealth::Offline, $this->camera->currentHealth());
        $this->assertSame('Connection refused', $this->camera->last_error);
        $this->assertSame(['Table 1 overview'], $this->station->refresh()->downCameras());

        // Health is not setup: the service's setup does not change for it.
        $this->assertSame($beat['config_version'], $this->postJson(route('packing-agent.heartbeat'), ['cameras' => [['id' => $label->id, 'health' => 'stalled']]], $this->agentHeaders())->json('config_version'));

        // Not heard from in a while, a camera counts as offline whatever it last said.
        $this->travel(1)->minutes();
        $this->assertSame(CameraHealth::Offline, $label->refresh()->currentHealth());
    }

    #[Test]
    public function a_camera_test_goes_to_the_service_and_comes_back(): void
    {
        $commandId = $this->actingAs($this->shanu)->postJson(route('packing.setup.cameras.test', $this->camera))->assertOk()->json('command_id');

        $beat = $this->postJson(route('packing-agent.heartbeat'), [], $this->agentHeaders())->assertOk()->json();
        $this->assertSame([['id' => $commandId, 'type' => 'test', 'camera_id' => $this->camera->id]], $beat['commands']);
        $this->assertSame('sent', PackingAgentCommand::query()->find($commandId)->status);

        // Sent once only.
        $this->assertSame([], $this->postJson(route('packing-agent.heartbeat'), [], $this->agentHeaders())->json('commands'));

        $this->postJson(route('packing-agent.commands.done', $commandId), ['ok' => true, 'resolution' => '2560x1440', 'codec' => 'h265', 'fps' => 20], $this->agentHeaders())->assertOk();

        $this->assertSame('done', PackingAgentCommand::query()->find($commandId)->status);
        $this->assertSame('2560x1440', $this->camera->refresh()->resolution);

        // A packer cannot set cameras up.
        $this->actingAs($this->packer)->postJson(route('packing.setup.cameras.test', $this->camera))->assertForbidden();
    }

    #[Test]
    public function the_service_is_told_which_packings_to_cut(): void
    {
        $session = $this->packAtTable('VL0000000000001');

        $jobs = $this->getJson(route('packing-agent.jobs'), $this->agentHeaders())->assertOk()->json('jobs');

        $this->assertCount(1, $jobs);
        $this->assertSame($session->uuid, $jobs[0]['uuid']);
        $this->assertContains($this->camera->id, $jobs[0]['camera_ids']);

        // Once its proof is in and closed, it is no longer a job.
        $this->sendFullProof($session);
        $this->postJson(route('packing-agent.sessions.close', $session), ['problems' => []], $this->agentHeaders())->assertOk();
        $this->assertSame([], $this->getJson(route('packing-agent.jobs'), $this->agentHeaders())->json('jobs'));
    }

    #[Test]
    public function a_file_sent_in_pieces_is_checked_and_kept(): void
    {
        config(['packing.chunk_bytes' => 4]);
        $session = $this->packAtTable('VL0000000000001');
        $body = 'video-bytes-0123456789';

        $begin = $this->postJson(route('packing-agent.uploads.begin', $session), [
            'kind' => 'video', 'camera_id' => $this->camera->id, 'bytes' => strlen($body), 'sha256' => hash('sha256', $body),
            'started_at_ms' => $session->started_at->getTimestampMs() - 5000, 'ended_at_ms' => $session->ended_at->getTimestampMs() + 3000, 'duration_ms' => 8000,
        ], $this->agentHeaders())->assertOk()->json();

        $this->assertSame(4, $begin['chunk_bytes']);
        $this->assertSame(6, $begin['chunks']);
        $pieces = str_split($body, 4);

        // A piece of the wrong size is refused.
        $this->putChunk($begin['upload_id'], 0, 'toolong')->assertStatus(422);

        // Not all pieces in: not finished.
        $this->putChunk($begin['upload_id'], 0, $pieces[0])->assertOk();
        $this->postJson(route('packing-agent.uploads.finish', $begin['upload_id']), [], $this->agentHeaders())->assertStatus(422);

        // The connection dropped: beginning again carries on with what came.
        $again = $this->postJson(route('packing-agent.uploads.begin', $session), [
            'kind' => 'video', 'camera_id' => $this->camera->id, 'bytes' => strlen($body), 'sha256' => hash('sha256', $body),
        ], $this->agentHeaders())->assertOk()->json();
        $this->assertSame($begin['upload_id'], $again['upload_id']);
        $this->assertSame([0], $again['received']);

        foreach ($pieces as $i => $piece) {
            $this->putChunk($begin['upload_id'], $i, $piece)->assertOk();
        }

        $done = $this->postJson(route('packing-agent.uploads.finish', $begin['upload_id']), [], $this->agentHeaders())->assertOk()->json();
        $this->assertSame(hash('sha256', $body), $done['sha256']);

        $evidence = PackingEvidence::query()->findOrFail($done['evidence_id']);
        $this->assertSame($session->id, $evidence->session_id);
        $this->assertSame(strlen($body), $evidence->bytes);
        $this->assertSame(8000, $evidence->duration_ms);
        Storage::disk('files')->assertExists($evidence->path);
        $this->assertSame($body, Storage::disk('files')->get($evidence->path));
        $this->assertTrue($session->events()->where('type', 'evidence_stored')->where('agent_id', $this->agent->id)->exists());
        $this->assertSame('complete', PackingUpload::query()->find($begin['upload_id'])->status);
    }

    #[Test]
    public function a_damaged_file_is_refused(): void
    {
        $session = $this->packAtTable('VL0000000000001');

        $refused = $this->sendFile($session, 'video', 'the real bytes', sha256: hash('sha256', 'other bytes'))->assertStatus(422)->json();
        $this->assertStringContainsString('checksum', $refused['message']);
        $this->assertSame(0, PackingEvidence::query()->count());
        $this->assertSame('failed', PackingUpload::query()->sole()->status);
    }

    #[Test]
    public function evidence_is_written_once(): void
    {
        $session = $this->packAtTable('VL0000000000001');
        $this->sendFile($session, 'video', 'first recording')->assertOk();
        $path = PackingEvidence::query()->sole()->path;

        // A different file for the same camera and kind is refused.
        $this->sendFile($session, 'video', 'a replacement recording')->assertStatus(422)->assertJson(['ok' => false]);

        // The same file sent again is the one already kept.
        $this->sendFile($session, 'video', 'first recording')->assertOk();

        $this->assertSame(1, PackingEvidence::query()->count());
        $this->assertSame('first recording', Storage::disk('files')->get($path));
    }

    #[Test]
    public function a_service_cannot_send_for_a_table_it_does_not_record(): void
    {
        $session = $this->packAtTable('VL0000000000001');
        [$key, $hash, $hint] = PackingAgent::newKey();
        PackingAgent::create(['name' => 'Other PC', 'token_hash' => $hash, 'token_hint' => $hint, 'is_active' => true]);

        $this->postJson(route('packing-agent.uploads.begin', $session), ['kind' => 'video', 'camera_id' => $this->camera->id, 'bytes' => 3, 'sha256' => hash('sha256', 'abc')], $this->agentHeaders($key))
            ->assertStatus(422);
        $this->postJson(route('packing-agent.sessions.close', $session), [], $this->agentHeaders($key))->assertStatus(422);
        $this->assertSame(0, PackingUpload::query()->count());
    }

    #[Test]
    public function the_full_proof_verifies_the_packing(): void
    {
        $this->station->update(['require_evidence' => true]);
        $session = $this->packAtTable('VL0000000000001');
        $this->sendFullProof($session);

        $closed = $this->postJson(route('packing-agent.sessions.close', $session), ['problems' => []], $this->agentHeaders())->assertOk()->json();

        $this->assertSame('complete', $closed['evidence_status']);
        $this->assertSame('verified', $closed['verification']);
        $session->refresh();
        $this->assertSame(EvidenceStatus::Complete, $session->evidence_status);
        $this->assertSame(Verification::Verified, $session->verification);

        // Verified, it goes to the courier with no override.
        $sheet = app(OnlineOrderService::class)->handOver($this->depotFg, 'Valmo', [$this->parcel('VL0000000000001')->id], $this->shanu);
        $this->assertSame(1, $sheet->shipment_count);
    }

    #[Test]
    public function missing_or_broken_proof_fails_the_packing_where_proof_is_required(): void
    {
        $this->station->update(['require_evidence' => true]);
        $session = $this->packAtTable('VL0000000000001');

        // Only the video came, and the service lost the camera for a moment.
        $this->sendFile($session, 'video', 'only the video')->assertOk();
        $closed = $this->postJson(route('packing-agent.sessions.close', $session), ['problems' => ['Camera dropped for 4 s at 11:00:02']], $this->agentHeaders())->assertOk()->json();

        $this->assertSame('incomplete', $closed['evidence_status']);
        $this->assertSame('failed', $closed['verification']);

        $session->refresh();
        $this->assertSame(Verification::Failed, $session->verification);
        $missing = $session->events()->where('type', 'evidence_closed')->sole()->data['missing'];
        $this->assertContains('Camera dropped for 4 s at 11:00:02', $missing);
        $this->assertCount(4, $missing, 'Three photos and the camera break.');
        $this->assertStringContainsString('Camera evidence missing', implode(' ', $session->discrepancies));
    }

    #[Test]
    public function an_open_packing_cannot_be_closed_out(): void
    {
        $session = $this->open('VL0000000000001');

        $this->postJson(route('packing-agent.sessions.close', $session), [], $this->agentHeaders())->assertStatus(422);
        $this->assertSame(EvidenceStatus::Awaiting, $session->refresh()->evidence_status);
    }

    #[Test]
    public function the_visual_check_never_passes_a_parcel_it_is_unsure_of(): void
    {
        $this->station->update(['ai_enabled' => true]);
        $session = $this->packAtTable('VL0000000000001');
        $this->assertSame(AiStatus::Pending, $session->ai_status);
        $this->sendFullProof($session);
        $this->postJson(route('packing-agent.sessions.close', $session), [], $this->agentHeaders())->assertOk();

        // The proof is in but the visual check has not answered: waiting.
        $this->assertSame(Verification::Pending, $session->refresh()->verification);

        // "Passed", but not sure enough: a person has to look.
        $answer = $this->postJson(route('packing-agent.sessions.ai', $session), ['status' => 'passed', 'confidence' => 0.42, 'findings' => []], $this->agentHeaders())->assertOk()->json();
        $this->assertSame('needs_review', $answer['ai_status']);
        $this->assertSame('needs_review', $answer['verification']);

        // A person looks and passes it.
        $this->actingAs($this->shanu)->from(route('packing.evidence.show', $session))
            ->post(route('packing.evidence.review', $session), ['note' => 'Watched the video: one oil, sealed'])
            ->assertSessionHasNoErrors();
        $session->refresh();
        $this->assertSame(AiStatus::Reviewed, $session->ai_status);
        $this->assertSame(Verification::Verified, $session->verification);
        $this->assertSame($this->shanu->id, $session->reviewed_by);
    }

    #[Test]
    public function the_visual_check_holds_a_parcel_it_finds_wrong_and_passes_one_it_is_sure_of(): void
    {
        $this->station->update(['ai_enabled' => true]);

        $wrong = $this->packAtTable('VL0000000000001');
        $this->sendFullProof($wrong);
        $this->postJson(route('packing-agent.sessions.close', $wrong), [], $this->agentHeaders())->assertOk();
        $this->postJson(route('packing-agent.sessions.ai', $wrong), ['status' => 'discrepancy', 'confidence' => 0.91, 'findings' => ['Two bottles seen, one expected']], $this->agentHeaders())
            ->assertOk()
            ->assertJson(['ai_status' => 'discrepancy', 'verification' => 'needs_review']);
        $this->assertContains('Visual check: Two bottles seen, one expected', $wrong->refresh()->discrepancies);

        $right = $this->packAtTable('VL0000000000002');
        $this->sendFullProof($right);
        $this->postJson(route('packing-agent.sessions.close', $right), [], $this->agentHeaders())->assertOk();
        $this->postJson(route('packing-agent.sessions.ai', $right), ['status' => 'passed', 'confidence' => 0.97], $this->agentHeaders())
            ->assertOk()
            ->assertJson(['ai_status' => 'passed', 'verification' => 'verified']);
    }

    #[Test]
    public function a_live_picture_is_taken_only_as_a_jpeg_from_the_cameras_own_service(): void
    {
        $jpeg = "\xFF\xD8\xFF\xE0fake-jpeg";
        $server = ['HTTP_AUTHORIZATION' => 'Bearer '.$this->agentKey, 'HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'image/jpeg'];

        $this->call('POST', route('packing-agent.cameras.preview', $this->camera), [], [], [], $server, 'not a jpeg')->assertStatus(422);
        $this->call('POST', route('packing-agent.cameras.preview', $this->camera), [], [], [], $server, $jpeg)->assertOk();

        $this->actingAs($this->shanu)->get(route('packing.setup.cameras.preview', $this->camera))->assertOk();
    }
}
