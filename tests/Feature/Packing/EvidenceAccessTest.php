<?php

declare(strict_types=1);

namespace Tests\Feature\Packing;

use App\Domain\Packing\Models\PackingEvidence;
use PHPUnit\Framework\Attributes\Test;
use ZipArchive;

/**
 * The packing evidence pages: who may look, the one-click package for a
 * dispute, and a complaint keeping the proof.
 */
class EvidenceAccessTest extends PackingTestCase
{
    #[Test]
    public function only_people_given_packing_evidence_may_look(): void
    {
        $session = $this->packAtTable('VL0000000000001');

        $this->actingAs($this->packer)->get(route('packing.evidence.index'))->assertForbidden();
        $this->actingAs($this->packer)->get(route('packing.evidence.show', $session))->assertForbidden();
        $this->actingAs($this->packer)->get(route('packing.evidence.download', $session))->assertForbidden();
        $this->actingAs($this->packer)->get(route('packing.dashboard'))->assertForbidden();
        $this->actingAs($this->packer)->get(route('packing.setup'))->assertForbidden();

        $this->actingAs($this->shanu)->get(route('packing.evidence.index'))->assertOk();
        $this->actingAs($this->shanu)->get(route('packing.evidence.index', ['q' => 'VL0000000000001']))->assertOk();
        $this->actingAs($this->shanu)->get(route('packing.evidence.show', $session))->assertOk();
        $this->actingAs($this->shanu)->get(route('packing.dashboard'))->assertOk();
        $this->actingAs($this->shanu)->getJson(route('packing.dashboard.live'))->assertOk();
        $this->actingAs($this->shanu)->get(route('packing.setup'))->assertOk();
    }

    #[Test]
    public function a_file_is_served_to_those_who_may_look(): void
    {
        $session = $this->packAtTable('VL0000000000001');
        $this->sendFile($session, 'video', 'the packing video')->assertOk();
        $evidence = PackingEvidence::query()->sole();

        $this->actingAs($this->packer)->get(route('packing.evidence.file', [$session, $evidence]))->assertForbidden();

        $response = $this->actingAs($this->shanu)->get(route('packing.evidence.file', [$session, $evidence]));
        $this->assertTrue($response->isOk() || $response->isRedirect(), 'The video was not served.');
    }

    #[Test]
    public function the_evidence_package_holds_every_file_with_its_checksum(): void
    {
        $session = $this->packAtTable('VL0000000000001');
        $this->sendFullProof($session);
        $this->postJson(route('packing-agent.sessions.close', $session), [], $this->agentHeaders())->assertOk();

        $response = $this->actingAs($this->shanu)->get(route('packing.evidence.download', $session))->assertOk();
        $path = $response->baseResponse->getFile()->getPathname();

        $zip = new ZipArchive;
        $this->assertTrue($zip->open($path) === true, 'The package is not a ZIP file.');

        $manifest = json_decode((string) $zip->getFromName('manifest.json'), true);
        $sums = (string) $zip->getFromName('SHA256SUMS.txt');
        $this->assertNotFalse($zip->getFromName('summary.html'));

        $this->assertSame('VL0000000000001', $manifest['awb']);
        $this->assertSame('Shanu Kumar', $manifest['packer']['name']);
        $this->assertSame('PM-T1', $manifest['packing_station']['code']);
        $this->assertTrue($manifest['event_chain_intact']);
        $this->assertSame('Verified', $manifest['verification']);
        $this->assertCount(4, $manifest['files']);

        foreach (PackingEvidence::query()->where('session_id', $session->id)->get() as $evidence) {
            $inZip = 'evidence/'.$evidence->filename();
            $this->assertStringContainsString("{$evidence->sha256}  {$inZip}", $sums);
            $this->assertSame($evidence->sha256, hash('sha256', (string) $zip->getFromName($inZip)));
        }

        $zip->close();
        @unlink($path);

        // The download is on the packing's record.
        $this->assertTrue($session->events()->where('type', 'package_downloaded')->where('user_id', $this->shanu->id)->exists());
    }

    #[Test]
    public function a_complaint_is_recorded_and_settled(): void
    {
        $session = $this->packAtTable('VL0000000000001');

        $this->actingAs($this->packer)->post(route('packing.evidence.dispute', $session), ['note' => 'Customer says empty box'])->assertForbidden();

        $this->actingAs($this->shanu)->from(route('packing.evidence.show', $session))
            ->post(route('packing.evidence.dispute', $session), ['note' => 'Customer says empty box'])
            ->assertSessionHasNoErrors();
        $session->refresh();
        $this->assertTrue($session->isDisputeOpen());
        $this->assertSame($this->shanu->id, $session->disputed_by);

        $this->actingAs($this->shanu)->from(route('packing.evidence.show', $session))
            ->post(route('packing.evidence.resolve', $session), ['resolution' => 'Marketplace closed it in our favour'])
            ->assertSessionHasNoErrors();
        $session->refresh();
        $this->assertFalse($session->isDisputeOpen());
        $this->assertSame(['opened', 'product_ok', 'all_in', 'sealed', 'disputed', 'dispute_resolved'], $session->events()->orderBy('seq')->pluck('type')->all());
    }
}
