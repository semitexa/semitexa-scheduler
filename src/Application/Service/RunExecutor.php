<?php

declare(strict_types=1);

namespace Semitexa\Scheduler\Application\Service;

use Semitexa\Scheduler\Domain\Model\RunExecutionResult;

use Semitexa\Core\Container\ContainerFactory;
use Semitexa\Scheduler\Application\Db\MySQL\Repository\SchedulerRunHistoryRepository;
use Semitexa\Scheduler\Domain\Contract\ScheduleDefinitionRepositoryInterface;
use Semitexa\Scheduler\Domain\Contract\ScheduledJobInterface;
use Semitexa\Scheduler\Domain\Contract\ScheduledRunRepositoryInterface;
use Semitexa\Scheduler\Domain\Model\ScheduledRun;
use Semitexa\Scheduler\Domain\Model\ScheduledJobContext;
use Semitexa\Scheduler\Domain\Enum\RunStatus;
use Semitexa\Tenancy\Context\CoroutineContextStore;
use Semitexa\Tenancy\Context\TenantContext;
use Symfony\Component\Console\Output\OutputInterface;

final class RunExecutor
{
    public function __construct(
        private readonly ScheduledRunRepositoryInterface $runRepository,
        private readonly SchedulerRunHistoryRepository $historyRepository,
        // Optional so a caller that builds the executor by hand keeps working;
        // without it a run whose job moved fails as it always did.
        private readonly ?ScheduleDefinitionRepositoryInterface $definitionRepository = null,
        // Before the first sync after a deploy the schedule row still names the
        // moved class; the registry knows which class declares the key now.
        private readonly ?ScheduleDefinitionRegistry $registry = null,
    ) {}

    public function execute(
        ScheduledRun $run,
        string $workerId,
        LeaseHeartbeat $heartbeat,
        ?OutputInterface $output = null,
    ): RunExecutionResult {
        $this->followMovedJob($run, $output);

        // Mark as running and increment attempt count
        $run->setStatus(RunStatus::Running->value);
        $run->setStartedAt(new \DateTimeImmutable());
        $run->setAttemptCount($run->getAttemptCount() + 1);
        $this->runRepository->save($run);

        $this->historyRepository->append(
            $run->getId(), 'running', 'claimed', RunStatus::Running->value,
            $workerId, "Attempt {$run->getAttemptCount()}/{$run->getMaxAttempts()}",
        );

        // Switch tenant context for tenant-bound runs
        $previousContext = null;
        if ($run->getTenantId() !== null) {
            $newContext = TenantContext::fromResolution($run->getTenantId(), 'scheduler');
            $previousContext = CoroutineContextStore::swapFallback($newContext);
        }

        // Optional dev observer: a scheduler run is a process like any request,
        // and the Observatory journal is how background work becomes visible in
        // the live panel and ai:observe. 'job' roots are journal-only — no
        // trace buffer opens. Same shape and cost as every other tracer seam.
        $tracer = $this->resolveTracer();
        $tracer?->begin('job', [
            'kind' => 'scheduler',
            'route' => $run->getJobClass(),
            'path' => $run->getId(),
            'attempt' => $run->getAttemptCount(),
            'tenant' => $run->getTenantId(),
        ]);
        $outcome = 'failed';
        $error = null;

        try {
            $payload = $run->getPayloadJson() !== null
                ? json_decode($run->getPayloadJson(), true, 512, JSON_THROW_ON_ERROR)
                : [];

            $context = new ScheduledJobContext(
                runId: $run->getId(),
                jobClass: $run->getJobClass(),
                pool: $run->getPool(),
                tenantId: $run->getTenantId(),
                scheduleKey: $run->getScheduleKey(),
                sourceType: $run->getSourceType(),
                attemptNumber: $run->getAttemptCount(),
                payload: $payload,
                renewLease: $heartbeat->tick(...),
            );

            // A run planned before a second class took its key would still run
            // the class its row names; the planner no longer plans such a key,
            // and a run already planned is refused here (CodeRabbit,
            // scheduler#43). The schedule row stays as it is.
            $key = $run->getScheduleKey();
            // An empty key is a key too: two classes can both declare ''.
            $sharedBy = $key !== null ? ($this->registry?->duplicateKeys()[$key] ?? null) : null;
            if ($sharedBy !== null) {
                throw new \LogicException(sprintf(
                    "Schedule key '%s' is declared by more than one #[AsScheduledJob] (%s); no run under it until one is renamed.",
                    $key,
                    implode(', ', $sharedBy),
                ));
            }

            // Dynamic dispatch: the job class name lives in a DB row, so
            // attribute injection cannot express it — resolving it IS the
            // container's job. This exact class is blessed in
            // StaticContainerAccessRule (the Queue-consumer tier); jobs must
            // carry #[AsService] alongside #[AsScheduledJob] to be resolvable.
            $container = ContainerFactory::get();
            $job = $container->get($run->getJobClass());
            // The class name comes from a row, and dispatchAt() takes any
            // string: without this any service with a handle() method ran.
            if (!$job instanceof ScheduledJobInterface) {
                throw new \LogicException(sprintf('%s is not a scheduled job: it does not implement %s.', $run->getJobClass(), ScheduledJobInterface::class));
            }
            $job->handle($context);

            $output?->writeln("<info>Run '{$run->getId()}' executed successfully (attempt {$run->getAttemptCount()}).</info>");

            $outcome = 'success';

            return RunExecutionResult::success();
        } catch (\Throwable $e) {
            $message = self::validUtf8($e->getMessage());
            $output?->writeln("<error>Run '{$run->getId()}' failed: {$message}</error>");
            $error = self::truncate($message);
            return RunExecutionResult::failure($message);
        } finally {
            // The reason rides the end line so the live panel can say WHY a
            // run failed when the cursor lands on it; the schedule key lets
            // it pin the run to its cron row.
            $tracer?->end('job', array_filter([
                'status' => $outcome,
                'error' => $error,
                'schedule' => $run->getScheduleKey(),
                'attempt' => $run->getAttemptCount(),
            ], static fn ($v) => $v !== null && $v !== ''));
            if ($run->getTenantId() !== null) {
                CoroutineContextStore::swapFallback($previousContext);
            }
        }
    }

    /**
     * A recurring run follows its schedule to a job class that moved.
     *
     * The run carries the class its schedule named when it was planned. A job
     * moved since then (to Application/Job/, say) has its schedule row
     * rewritten by key on the next sync, but the run still names a class that
     * no longer exists, and that run failed once. Such a run takes the class
     * the schedule now names, and is saved with it, so its row and history name
     * what actually ran. A delayed run has no schedule to follow and keeps its
     * class. So does a run whose class still exists: nothing moved.
     */
    private function followMovedJob(ScheduledRun $run, ?OutputInterface $output): void
    {
        $class = $run->getJobClass();
        $key = $run->getScheduleKey();
        if (($this->definitionRepository === null && $this->registry === null) || $key === null || $key === '' || class_exists($class)) {
            return;
        }
        // Runs before the attempt is counted and outside execute()'s try: a
        // lookup that throws here bypassed the failure path, kept the lease,
        // and counted no attempt (review, scheduler#41). The run keeps its
        // class instead, so the container fails it inside the try below.
        try {
            $current = $this->definitionRepository?->findByKey($key)?->getJobClass();
            if ($current === null || !class_exists($current)) {
                $current = $this->registry?->declaringClass($key);
            }
        } catch (\Throwable $e) {
            $output?->writeln("<comment>Run '{$run->getId()}': the schedule '{$key}' could not be read, so it runs {$class} as planned: " . self::validUtf8($e->getMessage()) . '</comment>');

            return;
        }
        if ($current === null || $current === $class || !class_exists($current)) {
            return;
        }
        $run->setJobClass($current);
        $output?->writeln("<comment>Run '{$run->getId()}' named {$class}, which no longer exists; its schedule '{$key}' now runs {$current}.</comment>");
    }

    /**
     * The optional dev tracer, wrapped so it can never throw into a run.
     * This class already lives on the rule's dynamic-dispatch allowlist, so
     * resolving from the container here is the blessed path.
     */
    private function resolveTracer(): ?\Semitexa\Core\Pipeline\RequestTracerInterface
    {
        // Wrapped whole: get() can throw even after has() said true (a broken
        // binding), and an optional observer failing to RESOLVE must degrade
        // to "no observer", never abort the work it wanted to watch.
        try {
            $container = ContainerFactory::get();
            $resolved = $container->has(\Semitexa\Core\Pipeline\RequestTracerInterface::class)
                ? $container->get(\Semitexa\Core\Pipeline\RequestTracerInterface::class)
                : null;

            return \Semitexa\Core\Pipeline\SafeRequestTracer::wrap(
                $resolved instanceof \Semitexa\Core\Pipeline\RequestTracerInterface ? $resolved : null,
            );
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * The message as valid UTF-8, each broken byte sequence replaced by U+FFFD.
     * A job's error carries whatever it caught (a raw upstream body, a Latin-1
     * driver message), and strict MySQL refuses invalid UTF-8 in last_error:
     * the write threw, the worker stopped, and the real error was never kept.
     * htmlspecialchars() does the scrubbing without mbstring or iconv, which
     * this package does not require.
     */
    private static function validUtf8(string $text): string
    {
        return htmlspecialchars_decode(htmlspecialchars($text, ENT_SUBSTITUTE | ENT_NOQUOTES, 'UTF-8'), ENT_NOQUOTES);
    }

    /**
     * Truncate for the journal without reaching for mbstring.
     *
     * ext-mbstring is not in this package's requirements, and this runs while
     * a job failure is already being handled: a fatal here would escape
     * execute() instead of returning RunExecutionResult::failure(), so the
     * worker would never schedule the retry. PCRE's /u ships with PHP and does
     * the same job; an invalid-UTF-8 subject makes preg_match fail rather than
     * throw, and the byte-wise fallback covers it.
     */
    private static function truncate(string $text, int $limit = 200): string
    {
        return preg_match('/^.{0,' . $limit . '}/us', $text, $m) === 1 ? $m[0] : substr($text, 0, $limit);
    }
}
