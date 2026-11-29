<?php

namespace Tests\Feature\JournalPractice;

use App\Domain\Journal\Models\JournalAnalysis;
use App\Domain\JournalPractice\Models\PracticeOperation;
use App\Domain\JournalPractice\Models\PracticeSession;
use App\Domain\JournalPractice\Support\PracticeEvents;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

class PracticePostgresEventsTest extends TestCase
{
    private ?int $userId = null;

    protected function setUp(): void
    {
        parent::setUp();
        if (DB::connection()->getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Requires the PostgreSQL integration job.');
        }
        config(['database.connections.publisher' => DB::connection()->getConfig()]);
    }

    protected function tearDown(): void
    {
        if ($this->userId !== null) {
            DB::table('users')->where('id', $this->userId)->delete();
        }
        DB::purge('publisher');
        parent::tearDown();
    }

    private function pendingSession(): PracticeSession
    {
        $analysis = JournalAnalysis::factory()->create();
        $this->userId = $analysis->entry->user_id;
        $id = (string) Str::uuid();
        $session = PracticeSession::forceCreate(['user_id' => $this->userId, 'entry_id' => $analysis->entry_id,
            'analysis_id' => $analysis->id, 'state' => [], 'source' => [], 'pending_id' => $id, 'version' => 1]);
        PracticeOperation::forceCreate(['id' => $id, 'session_id' => $session->id, 'stage' => 'feedback', 'input' => []]);

        return $session;
    }

    public function test_a_committed_notification_from_an_independent_connection_wakes_the_waiter(): void
    {
        $session = $this->pendingSession();
        DB::listen(static function (QueryExecuted $event) use ($session): void {
            if (str_starts_with($event->sql, 'LISTEN ')) {
                DB::usingConnection('publisher', static fn () => DB::transaction(static fn () => PracticeEvents::changed($session->id)));
            }
        });
        $this->assertSame('changed', PracticeEvents::wait($session, 1));
    }

    public function test_a_rolled_back_change_times_out_without_invalidating_the_browser(): void
    {
        $session = $this->pendingSession();
        DB::listen(static function (QueryExecuted $event) use ($session): void {
            if (str_starts_with($event->sql, 'LISTEN ')) {
                DB::usingConnection('publisher', static function () use ($session): void {
                    DB::beginTransaction();
                    PracticeEvents::changed($session->id);
                    DB::rollBack();
                });
            }
        });
        $this->assertSame('timeout', PracticeEvents::wait($session, 1));
    }

    public function test_excess_connections_receive_backoff(): void
    {
        $session = $this->pendingSession();
        $other = DB::connection('publisher');
        $other->select('SELECT pg_advisory_lock(715023, 1), pg_advisory_lock(715023, 2)');
        $this->assertSame('retry', PracticeEvents::wait($session, 1));
    }

    public function test_a_failed_snapshot_releases_its_listener_and_slot(): void
    {
        $session = $this->pendingSession();
        DB::listen(static function (QueryExecuted $event): void {
            if (str_starts_with($event->sql, 'select "pending_id"')) {
                throw new RuntimeException('Snapshot interrupted');
            }
            if (str_starts_with($event->sql, 'UNLISTEN ')) {
                throw new RuntimeException('Listener cleanup interrupted');
            }
        });
        try {
            PracticeEvents::wait($session, 1);
            $this->fail('Expected a snapshot failure.');
        } catch (RuntimeException $error) {
            $this->assertSame('Snapshot interrupted', $error->getMessage());
        }
        $this->assertSame([], DB::select('SELECT pg_listening_channels()'));
        $this->assertTrue(DB::connection('publisher')->scalar('SELECT pg_try_advisory_lock(715023, 1)'));
    }
}
