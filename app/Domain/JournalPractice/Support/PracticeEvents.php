<?php

namespace App\Domain\JournalPractice\Support;

use App\Domain\JournalPractice\Models\PracticeOperation;
use App\Domain\JournalPractice\Models\PracticeSession;
use Illuminate\Support\Facades\DB;
use PDO;
use Pdo\Pgsql;
use Throwable;

final class PracticeEvents
{
    private static function channel(string $id): string
    {
        return 'practice_'.md5($id);
    }

    public static function changed(string $id): void
    {
        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::afterCommit(static function () use ($id): void {
                try {
                    DB::select("SELECT pg_notify(?, '')", [self::channel($id)]);
                } catch (Throwable $error) {
                    // A listener will reconcile on timeout even when the notification is lost.
                    report($error);
                }
            });
        }
    }

    public static function wait(PracticeSession $session, int $version): string
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return self::pending($session, $version) ? 'retry' : 'changed';
        }
        // LISTEN and advisory locks require a direct or session-pooled database connection.
        // Leave API workers available for Submit on the two-core deployment.
        // Excess streams use a delayed reconciliation until a listener is free.
        $slot = self::claimSlot();
        if ($slot === null) {
            return 'retry';
        }
        $channel = self::channel($session->id);
        try {
            DB::statement('LISTEN '.$channel);
            // Subscribe before checking state so even a completion during connect is observed.
            if (! self::pending($session, $version) || self::notified()) {
                return 'changed';
            }

            // A commit can be visible even when its notification was lost.
            return self::pending($session, $version) ? 'timeout' : 'changed';
        } finally {
            self::release($channel, $slot);
        }
    }

    private static function release(string $channel, int $slot): void
    {
        try {
            DB::statement('UNLISTEN '.$channel);
            DB::select('SELECT pg_advisory_unlock(715023, ?)', [$slot]);
        } catch (Throwable $error) {
            // Dropping this session releases both resources, including on a failed UNLISTEN.
            DB::disconnect();
            report($error);
        }
    }

    private static function notified(): bool
    {
        $pdo = DB::connection()->getPdo();
        $notice = $pdo instanceof Pgsql
            ? $pdo->getNotify(PDO::FETCH_ASSOC, 12000)
            : $pdo->pgsqlGetNotify(PDO::FETCH_ASSOC, 12000);

        return $notice !== false;
    }

    private static function claimSlot(): ?int
    {
        foreach ([1, 2] as $slot) {
            if (DB::scalar('SELECT pg_try_advisory_lock(715023, ?)', [$slot])) {
                return $slot;
            }
        }

        return null;
    }

    private static function pending(PracticeSession $session, int $version): bool
    {
        $pendingId = PracticeSession::whereKey($session->id)->where('version', $version)->value('pending_id');
        if ($pendingId === null) {
            return false;
        }

        // A stale operation wakes the browser; the session endpoint handles retry state.
        return PracticeOperation::whereKey($pendingId)->whereIn('status', ['queued', 'running'])
            ->where('updated_at', '>=', now()->subMinutes(3))->exists();
    }
}
