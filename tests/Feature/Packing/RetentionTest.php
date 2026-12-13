<?php

declare(strict_types=1);

namespace Tests\Feature\Packing;

use App\Domain\Packing\Enums\AiStatus;
use App\Domain\Packing\Enums\EvidenceStatus;
use App\Domain\Packing\Enums\SessionState;
use App\Domain\Packing\Enums\Verification;
use App\Domain\Packing\Models\PackingEvidence;
use App\Domain\Packing\Models\PackingSetting;
use App\Domain\Packing\Services\PackingSupervision;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;

/**
 * The tidy every fifteen minutes: packings left open are closed, proof that
 * never came is marked missing, and proof past its keeping time is removed —
 * never while a complaint about the parcel is open.
 */
class RetentionTest extends PackingTestCase
{
    #[Test]
    public function a_packing_left_open_is_closed(): void
    {
        $session = $this->open('VL0000000000001');

        $this->travel(10)->minutes();
        $this->artisan('packing:tidy')->assertSuccessful();
        $this->assertSame(SessionState::Open, $session->refresh()->state);

        $this->travel(25)->minutes();
        $this->artisan('packing:tidy')->assertSuccessful();

        $session->refresh();
        $this->assertSame(SessionState::Abandoned, $session->state);
        $this->assertSame('Left open: closed by the system', $session->end_reason);
        $this->assertNull($session->events()->where('type', 'abandoned')->sole()->user_id);
    }

    #[Test]
    public function proof_that_never_came_is_marked_missing(): void
    {
        $this->station->update(['require_evidence' => true, 'ai_enabled' => true]);
        $session = $this->packAtTable('VL0000000000001');

        $this->travel(25)->hours();
        $this->artisan('packing:tidy')->assertSuccessful();

        $session->refresh();
        $this->assertSame(EvidenceStatus::Incomplete, $session->evidence_status);
        $this->assertSame(AiStatus::NeedsReview, $session->ai_status);
        $this->assertSame(Verification::Failed, $session->verification);
        $this->assertTrue($session->events()->where('type', 'evidence_overdue')->exists());
    }

    #[Test]
    public function proof_past_its_keeping_time_is_removed_unless_under_complaint(): void
    {
        PackingSetting::query()->create(['retention_days' => 30]);

        $kept = $this->packAtTable('VL0000000000001');
        $this->sendFile($kept, 'video', 'video of the first parcel')->assertOk();
        $disputed = $this->packAtTable('VL0000000000002');
        $this->sendFile($disputed, 'video', 'video of the second parcel')->assertOk();

        $keptFile = PackingEvidence::query()->where('session_id', $kept->id)->sole();
        $disputedFile = PackingEvidence::query()->where('session_id', $disputed->id)->sole();
        $this->assertEqualsWithDelta(now()->addDays(30)->getTimestamp(), $kept->evidence_expires_at->getTimestamp(), 5);

        app(PackingSupervision::class)->dispute($disputed, $this->shanu, 'Customer says the bottle was missing');

        // Not yet.
        $this->travel(29)->days();
        $this->artisan('packing:tidy')->assertSuccessful();
        Storage::disk('files')->assertExists($keptFile->path);

        $this->travel(2)->days();
        $this->artisan('packing:tidy')->assertSuccessful();

        // Past its time: the file goes, the record of it stays.
        Storage::disk('files')->assertMissing($keptFile->path);
        $this->assertNotNull($keptFile->refresh()->purged_at);
        $this->assertSame(64, strlen($keptFile->sha256));
        $this->assertNotNull($kept->refresh()->evidence_purged_at);
        $this->assertTrue($kept->events()->where('type', 'evidence_purged')->exists());

        // Under complaint: kept.
        Storage::disk('files')->assertExists($disputedFile->path);
        $this->assertNull($disputedFile->refresh()->purged_at);
        $this->assertNull($disputed->refresh()->evidence_purged_at);

        // Settled, it is kept the usual time from then, then removed.
        app(PackingSupervision::class)->resolve($disputed, $this->shanu, 'Refund refused: video shows the bottle packed');
        $this->artisan('packing:tidy')->assertSuccessful();
        Storage::disk('files')->assertExists($disputedFile->path);

        $this->travel(31)->days();
        $this->artisan('packing:tidy')->assertSuccessful();
        Storage::disk('files')->assertMissing($disputedFile->path);
        $this->assertNotNull($disputed->refresh()->evidence_purged_at);
    }
}
