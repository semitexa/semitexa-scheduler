<?php

declare(strict_types=1);

namespace Semitexa\Scheduler\Application\Service;

use Semitexa\Core\Attribute\AsService;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Discovery\ClassDiscovery;
use Semitexa\Orm\Exception\ConstraintViolationException;
use Semitexa\Scheduler\Attribute\AsScheduledJob;
use Semitexa\Scheduler\Domain\Contract\ScheduleDefinitionRepositoryInterface;
use Semitexa\Scheduler\Domain\Model\ScheduleDefinition;

#[AsService]
final class ScheduleDefinitionRegistry
{
    #[InjectAsReadonly]
    protected ScheduleDefinitionRepositoryInterface $repository;

    #[InjectAsReadonly]
    protected ClassDiscovery $classDiscovery;

    /**
     * Discover all classes tagged with #[AsScheduledJob] and upsert them into the DB.
     *
     * Every field is rewritten from the attribute, so the attribute — including
     * whatever its `env::VAR::default` cron resolves to on this install — is the
     * only source of truth. Editing a row by hand does not survive this.
     *
     * @return list<string> schedules that could NOT be synced, one message each.
     *                      A job whose cron does not parse is left alone rather
     *                      than taken as read: the rest of the schedules still
     *                      sync, and the planner still runs this tick.
     */
    public function sync(): array
    {
        $problems = [];

        // Two classes on one key were both upserted onto one row, the last
        // one won, and the other job never ran, with nothing said. Neither is
        // written now: which of them the row should name is the author's call.
        $duplicates = $this->duplicateKeys();
        foreach ($duplicates as $key => $declaring) {
            // A key like '123' is an int as an array index.
            $problems[] = self::duplicateMessage((string) $key, $declaring);
        }

        /** @var list<class-string> $classes */
        $classes = $this->classDiscovery()->findClassesWithAttribute(AsScheduledJob::class);

        foreach ($classes as $class) {
            $reflection = new \ReflectionClass($class);
            $attrs = $reflection->getAttributes(AsScheduledJob::class);
            if ($attrs === []) {
                continue;
            }
            // A malformed attribute (a misspelled or mistyped argument) is
            // reported and passed over: it threw out of the sync, and no
            // schedule was planned on any pass.
            try {
                /** @var AsScheduledJob $attr */
                $attr = $attrs[0]->newInstance();
            } catch (\Error $e) {
                $problems[] = "Scheduled job '{$class}' has a malformed #[AsScheduledJob]: {$e->getMessage()}";
                continue;
            }
            if (isset($duplicates[$attr->key])) {
                continue;
            }

            // RunExecutor builds the job through the container, which builds
            // services only: a job that is not one would fail every run.
            if ($reflection->getAttributes(AsService::class) === []) {
                $problems[] = "Scheduled job '{$class}' ({$attr->key}) is not a service, so the scheduler cannot build it: mark it #[AsService].";
                continue;
            }

            try {
                $cron = $attr->cron();
            } catch (\InvalidArgumentException $e) {
                $problems[] = $e->getMessage();
                continue;
            }
            $declared = $attr->problems();
            if ($declared !== []) {
                array_push($problems, ...$declared);
                continue;
            }

            try {
                $this->upsert($class, $attr, $cron);
            } catch (ConstraintViolationException) {
                // Another worker container inserted this schedule after the
                // lookup: write onto its row instead.
                $this->upsert($class, $attr, $cron);
            }
        }

        // A schedule whose job class was deleted kept being planned, and every
        // run failed. The planner now passes it over; the sync says so. It is
        // not disabled: a class missing for a moment (a deploy caught mid-sync)
        // would have switched the schedule off for good.
        //
        // A row whose key no class declares any more (the key was renamed,
        // the attribute removed, the module switched off) is passed over the
        // same way: it kept planning beside the renamed one, and the job ran
        // twice per occurrence. Not disabled either: after a rollback, or
        // while two images sync during a deploy, each would switch the
        // other's key off and the job would stop for good.
        // Discovery that found no job at all is more likely broken than right;
        // the planner then plans every row, and this says nothing either.
        $declaredKeys = $this->declaredKeys();
        foreach ($this->repository()->findAllEnabled() as $definition) {
            // A job that is not a service was reported above, by its class.
            $reason = self::reasonNotPlanned($definition, $declaredKeys, null);
            if ($reason !== null) {
                $problems[] = "Schedule '{$definition->getScheduleKey()}' is not planned: {$reason}.";
            }
        }

        return $problems;
    }

    /**
     * Why the planner passes over each of these enabled rows, by schedule key.
     * scheduler:list printed a "Next Due" time for a row it never planned (a
     * job class deleted, a key renamed), so anything that shows a schedule
     * asks here.
     *
     * @param list<ScheduleDefinition> $definitions
     * @return array<string, string> schedule key => why it is not planned
     */
    public function notPlanned(array $definitions): array
    {
        $declaredKeys = $this->declaredKeys();
        $plannableKeys = $this->plannableKeys();
        $duplicates = $this->duplicateKeys();
        $reasons = [];
        foreach ($definitions as $definition) {
            $reason = isset($duplicates[$definition->getScheduleKey()])
                ? 'more than one #[AsScheduledJob] declares its key'
                : self::reasonNotPlanned($definition, $declaredKeys, $plannableKeys);
            if ($reason !== null) {
                $reasons[$definition->getScheduleKey()] = $reason;
            }
        }

        return $reasons;
    }

    /**
     * The planner's own decision for one enabled row: why it is passed over,
     * or null when it is planned.
     *
     * @param list<string>|null $declaredKeys as declaredKeys(); null plans every row whose class exists
     * @param list<string>|null $plannableKeys as plannableKeys(); null skips that check
     */
    public static function reasonNotPlanned(ScheduleDefinition $definition, ?array $declaredKeys, ?array $plannableKeys): ?string
    {
        if (!class_exists($definition->getJobClass())) {
            return "its job class {$definition->getJobClass()} no longer exists";
        }
        $key = $definition->getScheduleKey();
        if ($declaredKeys !== null && !in_array($key, $declaredKeys, true)) {
            return 'no #[AsScheduledJob] declares it any more';
        }
        if ($plannableKeys !== null && !in_array($key, $plannableKeys, true)) {
            return 'its job is not a service, so the scheduler cannot build it';
        }

        return null;
    }

    /**
     * Every key an #[AsScheduledJob] declares, including jobs the sync
     * refuses (not a service, a cron that does not parse): their rows are
     * kept as they were, not orphaned. Read from the raw arguments, so a
     * malformed attribute still declares its key.
     *
     * @return list<string>|null null when discovery found no #[AsScheduledJob]
     *         class at all; an empty list when it found jobs and none of them
     *         names a key (a misspelled `key:`), which is not the same thing
     */
    public function declaredKeys(): ?array
    {
        return $this->keys(buildableOnly: false);
    }

    /**
     * The declared keys the planner may plan: a job that is not a service is
     * left out. Its row was kept and planned, and every run of it failed when
     * the container could not build the job; the sync already says why.
     *
     * @return list<string>|null null as for declaredKeys()
     */
    public function plannableKeys(): ?array
    {
        return $this->keys(buildableOnly: true);
    }

    /**
     * The class that declares this schedule key now, if the container can build it.
     *
     * A run planned before its job moved names a class that is gone. Until the
     * next scheduler:plan syncs, the schedule row names that class too, so a
     * worker that claims the run first finds the new class only here. A key
     * two classes declare has no answer: picking one would run a job the
     * sync refused to schedule.
     */
    public function declaringClass(string $key): ?string
    {
        if (isset($this->duplicateKeys()[$key])) {
            return null;
        }

        /** @var list<class-string> $classes */
        $classes = $this->classDiscovery()->findClassesWithAttribute(AsScheduledJob::class);
        foreach ($classes as $class) {
            $reflection = new \ReflectionClass($class);
            if ($reflection->getAttributes(AsService::class) === []) {
                continue;
            }
            foreach ($reflection->getAttributes(AsScheduledJob::class) as $attribute) {
                try {
                    $arguments = $attribute->getArguments();
                } catch (\Error) {
                    continue;
                }
                if (self::keyOf($arguments) === $key) {
                    return $class;
                }
            }
        }

        return null;
    }

    /**
     * Schedule keys declared by more than one class, each with the classes
     * that declare it. sync() writes none of them; scheduler:list shows them.
     * A numeric key such as '123' comes back as an int index: cast it.
     *
     * @return array<array-key, list<class-string>>
     */
    public function duplicateKeys(): array
    {
        $declaring = [];
        /** @var list<class-string> $classes */
        $classes = $this->classDiscovery()->findClassesWithAttribute(AsScheduledJob::class);
        foreach ($classes as $class) {
            foreach ((new \ReflectionClass($class))->getAttributes(AsScheduledJob::class) as $attribute) {
                try {
                    $arguments = $attribute->getArguments();
                } catch (\Error) {
                    continue;
                }
                $key = self::keyOf($arguments);
                if ($key !== null) {
                    $declaring[$key][] = $class;
                }
            }
        }

        return array_filter($declaring, static fn (array $classes): bool => count($classes) > 1);
    }

    /** @param list<class-string> $declaring */
    public static function duplicateMessage(string $key, array $declaring): string
    {
        return "Schedule key '{$key}' is declared by " . implode(' and ', $declaring)
            . ': none of them is synced, and a stored schedule under it is left as it was. Give each scheduled job its own key.';
    }

    /**
     * The schedule key an #[AsScheduledJob]'s raw arguments name, as the
     * attribute itself stores it: `key: 123` in a file without strict types
     * becomes '123' on the instance, so it is '123' here too, or a 123 and a
     * '123' would not be seen as one key (CodeRabbit, scheduler#43).
     *
     * @param array<int|string, mixed> $arguments
     */
    private static function keyOf(array $arguments): ?string
    {
        $key = $arguments['key'] ?? $arguments[0] ?? null;

        return is_string($key) || is_int($key) ? (string) $key : null;
    }

    /** @return list<string>|null */
    private function keys(bool $buildableOnly): ?array
    {
        /** @var list<class-string> $classes */
        $classes = $this->classDiscovery()->findClassesWithAttribute(AsScheduledJob::class);
        if ($classes === []) {
            return null;
        }

        $keys = [];
        foreach ($classes as $class) {
            $reflection = new \ReflectionClass($class);
            if ($buildableOnly && $reflection->getAttributes(AsService::class) === []) {
                continue;
            }
            foreach ($reflection->getAttributes(AsScheduledJob::class) as $attribute) {
                // An argument that does not evaluate (an undefined constant)
                // throws here as in sync(), which reports it: thrown out of
                // here, it stopped scheduler:plan before any schedule planned.
                try {
                    $arguments = $attribute->getArguments();
                } catch (\Error) {
                    continue;
                }
                $key = self::keyOf($arguments);
                if ($key !== null) {
                    $keys[] = $key;
                }
            }
        }

        // A key two classes declare is not planned either: its stored row
        // names one of them, and planning it ran that job while the sync
        // refused to say which (CodeRabbit, scheduler#43).
        if ($buildableOnly) {
            $duplicates = $this->duplicateKeys();
            $keys = array_values(array_filter($keys, static fn (string $key): bool => !isset($duplicates[$key])));
        }

        return $keys;
    }

    private function upsert(string $class, AsScheduledJob $attr, string $cron): void
    {
        $existing = $this->repository()->findByKey($attr->key);
        $definition = $existing ?? new ScheduleDefinition();
        $definition->setScheduleKey($attr->key);
        $definition->setJobClass($class);
        $definition->setCronExpression($cron);
        $definition->setPool($attr->pool);
        $definition->setOverlapPolicy($attr->overlapPolicy);
        $definition->setMisfirePolicy($attr->misfirePolicy);
        $definition->setTenantMode($attr->tenantMode);
        $definition->setMaxAttempts($attr->maxAttempts);
        $definition->setRetryBackoffSeconds($attr->retryBackoffSeconds);
        $definition->setMaxCatchUpRuns($attr->maxCatchUpRuns);
        $this->repository()->save($definition);
    }

    /** @return list<ScheduleDefinition> */
    public function all(): array
    {
        return $this->repository()->findAllEnabled();
    }

    private function repository(): ScheduleDefinitionRepositoryInterface
    {
        return $this->repository ?? throw new \RuntimeException('ScheduleDefinitionRepositoryInterface not injected into ' . self::class . '.');
    }

    private function classDiscovery(): ClassDiscovery
    {
        return $this->classDiscovery ??= new ClassDiscovery();
    }
}
