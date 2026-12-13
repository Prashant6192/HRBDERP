<?php

declare(strict_types=1);

namespace Tests\Feature\Packing;

use App\Domain\Packing\Models\PackingSessionEvent;
use App\Domain\Packing\Services\PackingEventLog;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use LogicException;
use PHPUnit\Framework\Attributes\Test;

/**
 * Every step of a packing is chained to the one before by SHA-256, and the
 * database refuses to change or remove a step.
 */
class EventChainTest extends PackingTestCase
{
    private function log(): PackingEventLog
    {
        return app(PackingEventLog::class);
    }

    #[Test]
    public function the_steps_are_numbered_and_chained(): void
    {
        $session = $this->open('DL0000000000004');
        $this->scanProduct($session, self::SHAMPOO_BARCODE)->assertOk();
        $this->scanProduct($session, self::OIL_BARCODE)->assertOk();
        $this->travel(1500)->milliseconds();
        $this->scanProduct($session, self::OIL_BARCODE)->assertOk();
        $this->seal($session, 'DL0000000000004')->assertOk();

        $events = $session->events()->orderBy('seq')->get();
        $this->assertSame(range(1, $events->count()), $events->pluck('seq')->all());
        $this->assertSame(PackingSessionEvent::GENESIS, $events->first()->prev_hash);

        foreach ($events->slice(1)->values() as $i => $event) {
            $this->assertSame($events[$i]->hash, $event->prev_hash);
        }

        foreach ($events as $event) {
            $this->assertSame(64, strlen($event->hash));
            $this->assertSame($event->hash, $event->recomputedHash(), "Step {$event->seq} ({$event->type}) does not hash as stored.");
        }

        $this->assertNull($this->log()->firstBreak($session));
    }

    #[Test]
    public function the_application_never_changes_or_removes_a_step(): void
    {
        $session = $this->open('VL0000000000001');
        $event = $session->events()->sole();

        try {
            $event->forceFill(['code' => 'CHANGED'])->save();
            $this->fail('A packing step was changed.');
        } catch (LogicException) {
        }

        try {
            $event->delete();
            $this->fail('A packing step was removed.');
        } catch (LogicException) {
        }

        $this->assertSame('VL0000000000001', $session->events()->sole()->code);
    }

    #[Test]
    public function the_database_refuses_to_change_or_remove_a_step(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            $this->markTestSkipped('The append-only triggers are Postgres only.');
        }

        $session = $this->open('VL0000000000001');
        $id = $session->events()->sole()->id;
        $refused = 0;

        foreach ([
            fn () => DB::table('packing_session_events')->where('id', $id)->update(['code' => 'CHANGED']),
            fn () => DB::table('packing_session_events')->where('id', $id)->delete(),
        ] as $change) {
            try {
                DB::transaction($change);
            } catch (QueryException $e) {
                $this->assertStringContainsString('cannot be changed or deleted', $e->getMessage());
                $refused++;
            }
        }

        $this->assertSame(2, $refused);
        $this->assertSame('VL0000000000001', DB::table('packing_session_events')->where('id', $id)->value('code'));
    }

    #[Test]
    public function a_step_changed_behind_the_databases_back_breaks_the_chain(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            $this->markTestSkipped('The append-only triggers are Postgres only.');
        }

        $session = $this->open('VL0000000000001');
        $this->scanProduct($session, self::SHAMPOO_BARCODE)->assertOk();
        $this->scanProduct($session, self::OIL_BARCODE)->assertOk();
        $this->assertNull($this->log()->firstBreak($session));

        // Someone with the database's keys turns the trigger off and hides the wrong scan.
        DB::statement('ALTER TABLE packing_session_events DISABLE TRIGGER packing_session_events_append_only');
        DB::table('packing_session_events')->where('session_id', $session->id)->where('seq', 2)->update(['code' => self::OIL_BARCODE]);
        DB::statement('ALTER TABLE packing_session_events ENABLE TRIGGER packing_session_events_append_only');

        $this->assertSame(2, $this->log()->firstBreak($session));

        // The evidence page says so.
        $this->actingAs($this->shanu)->from(route('packing.evidence.show', $session))
            ->post(route('packing.evidence.verify', $session))
            ->assertRedirect();
    }
}
