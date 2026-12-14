<?php

declare(strict_types=1);

namespace Semitexa\Scheduler\Tests\Unit\Service;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Attribute\AsService;
use Semitexa\Core\Discovery\ClassDiscovery;
use Semitexa\Scheduler\Application\Service\ScheduleDefinitionRegistry;
use Semitexa\Scheduler\Attribute\AsScheduledJob;
use Semitexa\Scheduler\Domain\Contract\ScheduledJobInterface;
use Semitexa\Scheduler\Domain\Contract\ScheduleDefinitionRepositoryInterface;
use Semitexa\Scheduler\Domain\Model\ScheduleDefinition;
use Semitexa\Scheduler\Domain\Model\ScheduledJobContext;

/**
 * REGRESSION (tk-worker-runs-mail-work). The scheduler builds a job from its
 * class name through the container, which builds services only. A job that
 * was not one was still scheduled, and every run of it failed for good with
 * "not found". Six of the demo's jobs were like that, found the first time a
 * worker ran scheduler:work. sync() now names such a job as a problem and
 * does not schedule it.
 */
final class ScheduleDefinitionRegistrySyncTest extends TestCase
{
    #[Test]
    public function a_job_the_container_cannot_build_is_reported_and_not_scheduled(): void
    {
        $repository = new SyncFixtureRepository();
        $registry = $this->registry([SyncFixtureServiceJob::class, SyncFixturePlainJob::class], $repository);

        $problems = $registry->sync();

        self::assertSame(['fixture.service'], array_keys($repository->saved));
        self::assertSame([
            "Scheduled job '" . SyncFixturePlainJob::class . "' (fixture.plain) is not a service, so the scheduler cannot build it: mark it #[AsService].",
        ], $problems);
    }

    /** Two worker containers sync at once: the one that loses the insert writes onto the other's row. */
    #[Test]
    public function a_schedule_another_worker_inserted_meanwhile_is_updated_not_a_failure(): void
    {
        $repository = new SyncFixtureRepository();
        $repository->raceOnFirstInsert = true;

        $problems = $this->registry([SyncFixtureServiceJob::class], $repository)->sync();

        self::assertSame([], $problems);
        self::assertSame('their-row', $repository->saved['fixture.service']->getId(), 'the other worker\'s row, updated, not a second one');
        self::assertSame('*/5 * * * *', $repository->saved['fixture.service']->getCronExpression());
        self::assertSame(SyncFixtureServiceJob::class, $repository->saved['fixture.service']->getJobClass());
    }

    #[Test]
    public function a_schedule_whose_job_class_is_gone_is_said_and_left_enabled(): void
    {
        // It kept being planned, and every run failed; the planner now passes
        // it over. Disabling it here switched it off for good when the class
        // was missing only for a moment.
        $repository = new SyncFixtureRepository();
        $gone = new ScheduleDefinition();
        $gone->setId('gone-row');
        $gone->setScheduleKey('fixture.gone');
        $gone->setJobClass('App\\Jobs\\DeletedLongAgo');
        $gone->setEnabled(true);
        $repository->saved['fixture.gone'] = $gone;

        $problems = $this->registry([SyncFixtureServiceJob::class], $repository)->sync();

        self::assertTrue($repository->saved['fixture.gone']->isEnabled());
        self::assertStringContainsString('fixture.gone', implode(' ', $problems));
        self::assertTrue($repository->saved['fixture.service']->isEnabled(), 'a schedule whose class exists is untouched');
    }

    #[Test]
    public function a_renamed_key_is_said_and_left_as_it_was(): void
    {
        // The old row kept planning beside the renamed one: the job ran twice
        // per occurrence. The planner passes it over; it is not disabled, so a
        // rollback to the old name plans it again.
        $repository = new SyncFixtureRepository();
        $old = new ScheduleDefinition();
        $old->setId('old-row');
        $old->setScheduleKey('fixture.old-name');
        $old->setJobClass(SyncFixtureServiceJob::class);
        $old->setEnabled(true);
        $repository->saved['fixture.old-name'] = $old;

        $registry = $this->registry([SyncFixtureServiceJob::class], $repository);
        $problems = $registry->sync();

        self::assertStringContainsString('fixture.old-name', implode(' ', $problems));
        self::assertTrue($repository->saved['fixture.old-name']->isEnabled());
        self::assertSame(['fixture.service'], $registry->declaredKeys());
    }

    #[Test]
    public function a_key_on_a_job_the_sync_refuses_is_still_declared(): void
    {
        // Its row is kept as it was, not reported as orphaned.
        $registry = $this->registry([SyncFixtureServiceJob::class, SyncFixturePlainJob::class], new SyncFixtureRepository());

        self::assertSame(['fixture.service', 'fixture.plain'], $registry->declaredKeys());
    }

    /** tk-scheduler-policy-typo-refused-at-sync */
    #[Test]
    public function a_policy_typo_is_reported_with_the_valid_values_and_not_stored(): void
    {
        $repository = new SyncFixtureRepository();

        $problems = $this->registry([SyncFixtureTypoPolicyJob::class, SyncFixtureServiceJob::class], $repository)->sync();

        self::assertSame(['fixture.service'], array_keys($repository->saved), 'the rest still sync');
        self::assertSame([
            'Schedule "fixture.typo": overlapPolicy "without_overlapping" is not one of allow, skip, delay.',
            'Schedule "fixture.typo": misfirePolicy "once" is not one of skip, run_once, catch_up.',
            'Schedule "fixture.typo": tenantMode "tenant" is not one of global, per_tenant, explicit_tenant.',
            'Schedule "fixture.typo": maxAttempts is -1; it cannot be negative.',
        ], $problems);
    }

    #[Test]
    public function an_explicit_tenant_on_a_recurring_job_and_a_negative_backoff_are_reported(): void
    {
        $repository = new SyncFixtureRepository();

        $problems = $this->registry([SyncFixtureExplicitTenantJob::class], $repository)->sync();

        self::assertSame([], $repository->saved);
        self::assertCount(2, $problems);
        self::assertStringContainsString('tenantMode "explicit_tenant" cannot name a tenant', $problems[0]);
        self::assertSame('Schedule "fixture.explicit": retryBackoffSeconds is -5; it cannot be negative.', $problems[1]);
    }

    #[Test]
    public function a_malformed_attribute_is_reported_and_the_rest_still_sync(): void
    {
        // It threw out of the sync, and nothing was planned on any pass.
        $repository = new SyncFixtureRepository();

        $problems = $this->registry([SyncFixtureMalformedJob::class, SyncFixtureServiceJob::class], $repository)->sync();

        self::assertSame(['fixture.service'], array_keys($repository->saved));
        self::assertStringContainsString(SyncFixtureMalformedJob::class, implode(' ', $problems));
    }

    #[Test]
    public function a_job_the_container_cannot_build_is_declared_but_not_planned(): void
    {
        // Its row was kept and planned, and every run failed when the
        // container could not build the job.
        $registry = $this->registry([SyncFixtureServiceJob::class, SyncFixturePlainJob::class], new SyncFixtureRepository());

        self::assertSame(['fixture.service'], $registry->plannableKeys());
    }

    #[Test]
    public function an_argument_that_does_not_evaluate_is_reported_and_the_plan_goes_on(): void
    {
        // sync() caught it; declaredKeys() evaluated the same arguments again
        // and threw, and scheduler:plan planned nothing.
        $repository = new SyncFixtureRepository();
        $registry = $this->registry([SyncFixtureUndefinedConstantJob::class, SyncFixtureServiceJob::class], $repository);

        $problems = $registry->sync();

        self::assertSame(['fixture.service'], array_keys($repository->saved));
        self::assertSame(
            ["Scheduled job '" . SyncFixtureUndefinedConstantJob::class . "' has a malformed #[AsScheduledJob]: Undefined constant self::MISSING"],
            $problems,
        );
        self::assertSame(['fixture.service'], $registry->declaredKeys());
        self::assertSame(['fixture.service'], $registry->plannableKeys());
    }

    #[Test]
    public function jobs_found_without_a_usable_key_declare_none_and_no_jobs_found_declare_nothing_known(): void
    {
        // Both were an empty list, and the planner took a misspelled `key:`
        // for broken discovery: it planned the old row the job no longer names.
        $keyless = $this->registry([SyncFixtureKeylessJob::class], new SyncFixtureRepository());
        $none = $this->registry([], new SyncFixtureRepository());

        self::assertSame([], $keyless->declaredKeys());
        self::assertSame([], $keyless->plannableKeys());
        self::assertNull($none->declaredKeys());
        self::assertNull($none->plannableKeys());
    }

    /** A run planned before its job moved finds the class that declares its key now, if the container can build it. */
    #[Test]
    public function the_class_declaring_a_key_is_found_only_when_it_is_a_service(): void
    {
        $registry = $this->registry([SyncFixturePlainJob::class, SyncFixtureServiceJob::class], new SyncFixtureRepository());

        self::assertSame(SyncFixtureServiceJob::class, $registry->declaringClass('fixture.service'));
        self::assertNull($registry->declaringClass('fixture.nowhere'));
        self::assertNull(
            $registry->declaringClass('fixture.plain'),
            'a job that is not a service cannot be built, so it is not offered',
        );
    }

    /**
     * Two classes on one key were both upserted onto one row: the last one won
     * and the other job never ran (tk-scheduler-duplicate-key-replaces-a-job).
     */
    #[Test]
    public function a_key_two_classes_declare_is_reported_and_its_row_left_as_it_was(): void
    {
        $repository = new SyncFixtureRepository();
        $stored = new ScheduleDefinition();
        $stored->setId('stored-row');
        $stored->setScheduleKey('fixture.shared');
        $stored->setJobClass(SyncFixtureSharedKeyJob::class);
        $stored->setCronExpression('0 3 * * *');
        $stored->setEnabled(true);
        $repository->saved['fixture.shared'] = $stored;

        $registry = $this->registry([SyncFixtureSharedKeyJob::class, SyncFixtureServiceJob::class, SyncFixtureSharedKeyOtherJob::class], $repository);
        $problems = $registry->sync();

        self::assertSame([
            "Schedule key 'fixture.shared' is declared by " . SyncFixtureSharedKeyJob::class . ' and ' . SyncFixtureSharedKeyOtherJob::class
                . ': none of them is synced, and a stored schedule under it is left as it was. Give each scheduled job its own key.',
        ], $problems);
        self::assertSame(SyncFixtureSharedKeyJob::class, $repository->saved['fixture.shared']->getJobClass());
        self::assertSame('0 3 * * *', $repository->saved['fixture.shared']->getCronExpression());
        self::assertSame(['fixture.shared', 'fixture.service'], array_keys($repository->saved), 'the other jobs still sync');
        self::assertSame(
            ['fixture.shared' => [SyncFixtureSharedKeyJob::class, SyncFixtureSharedKeyOtherJob::class]],
            $registry->duplicateKeys(),
        );
        self::assertNull($registry->declaringClass('fixture.shared'), 'no one class to run under a shared key');
        // The stored row names a class that still exists: the planner must pass it over too.
        self::assertSame(['fixture.service'], $registry->plannableKeys());
        self::assertSame(['fixture.shared' => 'more than one #[AsScheduledJob] declares its key'], $registry->notPlanned([$stored]));
    }

    /** `key: 123` without strict types is '123' on the attribute: one key with a '123' elsewhere (CodeRabbit, scheduler#43). */
    #[Test]
    public function an_int_key_and_its_string_are_one_key(): void
    {
        $repository = new SyncFixtureRepository();

        $problems = $this->registry([SyncFixtureIntKeyJob::class, SyncFixtureNumericKeyJob::class], $repository)->sync();

        self::assertCount(1, $problems);
        self::assertStringStartsWith("Schedule key '123' is declared by " . SyncFixtureIntKeyJob::class . ' and ' . SyncFixtureNumericKeyJob::class, $problems[0]);
        self::assertSame([], $repository->saved);
    }

    /** A key like '123' is an int as an array index; formatting it threw a TypeError and scheduler:plan synced nothing. */
    #[Test]
    public function a_numeric_key_two_classes_declare_is_reported_too(): void
    {
        $repository = new SyncFixtureRepository();

        $problems = $this->registry([SyncFixtureNumericKeyJob::class, SyncFixtureNumericKeyOtherJob::class, SyncFixtureServiceJob::class], $repository)->sync();

        self::assertSame([
            "Schedule key '123' is declared by " . SyncFixtureNumericKeyJob::class . ' and ' . SyncFixtureNumericKeyOtherJob::class
                . ': none of them is synced, and a stored schedule under it is left as it was. Give each scheduled job its own key.',
        ], $problems);
        self::assertSame(['fixture.service'], array_keys($repository->saved));
    }

    /** @param list<class-string> $classes */
    private function registry(array $classes, SyncFixtureRepository $repository): ScheduleDefinitionRegistry
    {
        $discovery = (new \ReflectionClass(SyncFixtureDiscovery::class))->newInstanceWithoutConstructor();
        $discovery->classes = $classes;
        $registry = new ScheduleDefinitionRegistry();
        (new \ReflectionProperty($registry, 'repository'))->setValue($registry, $repository);
        (new \ReflectionProperty($registry, 'classDiscovery'))->setValue($registry, $discovery);

        return $registry;
    }
}

final class SyncFixtureDiscovery extends ClassDiscovery
{
    /** @var list<class-string> */
    public array $classes = [];

    public function findClassesWithAttribute(string $attributeClass): array
    {
        return $this->classes;
    }
}

final class SyncFixtureRepository implements ScheduleDefinitionRepositoryInterface
{
    /** @var array<string, ScheduleDefinition> */
    public array $saved = [];

    public bool $raceOnFirstInsert = false;

    public function findByKey(string $scheduleKey): ?ScheduleDefinition
    {
        return $this->saved[$scheduleKey] ?? null;
    }

    public function findAllEnabled(): array
    {
        return array_values($this->saved);
    }

    public function save(ScheduleDefinition $entity): void
    {
        $key = $entity->getScheduleKey();
        if ($this->raceOnFirstInsert && !isset($this->saved[$key])) {
            $this->raceOnFirstInsert = false;
            $theirs = new ScheduleDefinition();
            $theirs->setId('their-row');
            $theirs->setScheduleKey($key);
            $this->saved[$key] = $theirs;
            throw self::duplicate();
        }
        // As the unique index on schedule_key: a new row whose key is taken is refused, every time.
        if ($entity->getId() === '' && isset($this->saved[$key])) {
            throw self::duplicate();
        }
        $this->saved[$key] = $entity;
    }

    private static function duplicate(): \Semitexa\Orm\Exception\ConstraintViolationException
    {
        return new \Semitexa\Orm\Exception\ConstraintViolationException("Duplicate entry for key 'uniq_scheduler_schedule_key'", '23000', 1062);
    }

    public function advancePlanningCursor(string $scheduleKey, \DateTimeImmutable $cursor): void
    {
    }
}

#[AsService]
#[AsScheduledJob(key: 'fixture.service', cronExpression: '*/5 * * * *')]
final class SyncFixtureServiceJob implements ScheduledJobInterface
{
    public function handle(ScheduledJobContext $context): void
    {
    }
}

#[AsService]
#[AsScheduledJob(key: 'fixture.typo', cronExpression: '*/5 * * * *', overlapPolicy: 'without_overlapping', misfirePolicy: 'once', tenantMode: 'tenant', maxAttempts: -1)]
final class SyncFixtureTypoPolicyJob implements ScheduledJobInterface
{
    public function handle(ScheduledJobContext $context): void
    {
    }
}

#[AsService]
#[AsScheduledJob(key: 'fixture.explicit', cronExpression: '*/5 * * * *', tenantMode: 'explicit_tenant', retryBackoffSeconds: -5)]
final class SyncFixtureExplicitTenantJob implements ScheduledJobInterface
{
    public function handle(ScheduledJobContext $context): void
    {
    }
}

#[AsService]
#[AsScheduledJob(key: '123', cronExpression: '*/5 * * * *')]
final class SyncFixtureNumericKeyJob implements ScheduledJobInterface
{
    public function handle(ScheduledJobContext $context): void
    {
    }
}

#[AsService]
#[AsScheduledJob(key: '123', cronExpression: '*/10 * * * *')]
final class SyncFixtureNumericKeyOtherJob implements ScheduledJobInterface
{
    public function handle(ScheduledJobContext $context): void
    {
    }
}

#[AsService]
#[AsScheduledJob(key: 'fixture.shared', cronExpression: '*/5 * * * *')]
final class SyncFixtureSharedKeyJob implements ScheduledJobInterface
{
    public function handle(ScheduledJobContext $context): void
    {
    }
}

#[AsService]
#[AsScheduledJob(key: 'fixture.shared', cronExpression: '*/10 * * * *')]
final class SyncFixtureSharedKeyOtherJob implements ScheduledJobInterface
{
    public function handle(ScheduledJobContext $context): void
    {
    }
}

#[AsScheduledJob(key: 'fixture.plain', cronExpression: '*/5 * * * *')]
final class SyncFixturePlainJob implements ScheduledJobInterface
{
    public function handle(ScheduledJobContext $context): void
    {
    }
}

#[AsService]
// @phpstan-ignore-next-line argument.missing, argument.unknown — the defect under test: a misspelled argument
#[AsScheduledJob(key: 'fixture.malformed', cron: '*/5 * * * *')]
final class SyncFixtureMalformedJob implements ScheduledJobInterface
{
    public function handle(ScheduledJobContext $context): void
    {
    }
}

#[AsService]
// @phpstan-ignore-next-line classConstant.notFound — the defect under test: a constant that does not exist
#[AsScheduledJob(key: 'fixture.undefined', cronExpression: self::MISSING)]
final class SyncFixtureUndefinedConstantJob implements ScheduledJobInterface
{
    public function handle(ScheduledJobContext $context): void
    {
    }
}

#[AsService]
// @phpstan-ignore-next-line argument.missing — the defect under test: no key
#[AsScheduledJob(cronExpression: '*/5 * * * *')]
final class SyncFixtureKeylessJob implements ScheduledJobInterface
{
    public function handle(ScheduledJobContext $context): void
    {
    }
}
