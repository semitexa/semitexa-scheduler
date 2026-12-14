<?php

declare(strict_types=1);

namespace Semitexa\Scheduler\Tests\Integration\Db;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Orm\Application\Service\Uuid7;
use Semitexa\Scheduler\Application\Db\MySQL\Repository\SchedulerRunHistoryRepository;
use Semitexa\Scheduler\Tests\Support\RepositoryHarness;

/**
 * scheduler_run_history is an append-only event log per run, indexed on
 * (run_id, created_at) and (event_type, created_at). Its rows were written
 * with created_at NULL, so neither index could order anything.
 */
final class RunHistoryCreatedAtTest extends TestCase
{
    #[Test]
    public function an_appended_event_carries_the_time_it_happened(): void
    {
        $orm = RepositoryHarness::sqliteOrm();
        $db = $orm->getAdapter();
        $db->execute(
            'CREATE TABLE scheduler_run_history (
                id BLOB PRIMARY KEY, run_id BLOB NOT NULL, event_type TEXT NOT NULL, from_status TEXT, to_status TEXT,
                worker_id TEXT, message TEXT, context_json TEXT, created_at TEXT, updated_at TEXT
            )',
        );
        $history = RepositoryHarness::repository(SchedulerRunHistoryRepository::class, $orm);
        $before = time();

        $history->append(Uuid7::generate(), 'claimed', 'pending', 'running', 'worker-1');

        $rows = $db->execute('SELECT event_type, created_at FROM scheduler_run_history')->rows;
        self::assertCount(1, $rows);
        self::assertSame('claimed', $rows[0]['event_type']);
        self::assertIsString($rows[0]['created_at'], 'the time is written');
        self::assertNotSame('', $rows[0]['created_at'], "'' would parse as now");
        self::assertEqualsWithDelta($before, (new \DateTimeImmutable($rows[0]['created_at'], new \DateTimeZone('UTC')))->getTimestamp(), 5);
        $orm->shutdown();
    }
}
