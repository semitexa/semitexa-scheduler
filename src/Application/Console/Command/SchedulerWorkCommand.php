<?php

declare(strict_types=1);

namespace Semitexa\Scheduler\Application\Console\Command;

use Semitexa\Core\Attribute\AsCommand;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Lifecycle\StopSignals;
use Semitexa\Core\Event\EventDispatcherInterface;
use Semitexa\Orm\OrmManager;
use Semitexa\Scheduler\Application\Db\MySQL\Repository\SchedulerRunHistoryRepository;
use Semitexa\Scheduler\Application\Service\OverlapPolicyHandler;
use Semitexa\Scheduler\Application\Service\RetryScheduler;
use Semitexa\Scheduler\Application\Service\ScheduleDefinitionRegistry;
use Semitexa\Scheduler\Application\Service\RunExecutor;
use Semitexa\Scheduler\Application\Service\RunLeaseManager;
use Semitexa\Scheduler\Application\Service\SchedulerLockManager;
use Semitexa\Scheduler\Application\Service\SchedulerWorker;
use Semitexa\Scheduler\Configuration\SchedulerConfig;
use Semitexa\Scheduler\Domain\Contract\ScheduleDefinitionRepositoryInterface;
use Semitexa\Scheduler\Domain\Contract\ScheduledRunRepositoryInterface;
use Semitexa\Scheduler\Domain\Contract\ScheduledRunRetentionInterface;
use Semitexa\Scheduler\Domain\Contract\SchedulerLockRepositoryInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'scheduler:work', description: 'Run the scheduler worker for a given pool')]
final class SchedulerWorkCommand extends Command
{
    #[InjectAsReadonly]
    protected ScheduledRunRepositoryInterface $runRepo;

    #[InjectAsReadonly]
    protected SchedulerLockRepositoryInterface $lockRepo;

    #[InjectAsReadonly]
    protected ScheduleDefinitionRepositoryInterface $definitionRepo;

    #[InjectAsReadonly]
    protected ScheduleDefinitionRegistry $registry;

    #[InjectAsReadonly]
    protected EventDispatcherInterface $events;

    protected function configure(): void
    {
        $this->setName('scheduler:work')
             ->setDescription('Run the scheduler worker for a given pool')
             ->addArgument(
                 name:        'pool',
                 mode:        InputArgument::OPTIONAL,
                 description: 'Worker pool name (default: from SCHEDULER_DEFAULT_POOL env or "default")',
                 default:     null,
             )
             ->addOption(
                 name:        'until-idle',
                 mode:        InputOption::VALUE_NONE,
                 description: 'Run what is due and end, instead of waiting for more',
             );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io   = new SymfonyStyle($input, $output);
        $pool = $input->getArgument('pool');

        $io->title('Scheduler Worker');

        try {
            // CLI parity with the Swoole WorkerStart bootstrap: register the
            // ORM's default dispatcher resolver BEFORE any job runs, so every
            // scheduled job's ORM writes auto-publish their invalidation
            // signals without each job carrying its own CLI bootstrap.
            OrmManager::setDefaultEventDispatcherResolver(
                fn (): EventDispatcherInterface => $this->events,
            );

            $config      = SchedulerConfig::create();
            $historyRepo = new SchedulerRunHistoryRepository();

            $leaseManager   = new RunLeaseManager($this->runRepo, $config->leaseTtlSeconds);
            $lockManager    = new SchedulerLockManager($this->lockRepo, $config->lockTtlSeconds);
            $overlapHandler = new OverlapPolicyHandler($this->runRepo, $lockManager, $this->definitionRepo, $historyRepo);
            $executor       = new RunExecutor($this->runRepo, $historyRepo, $this->definitionRepo, $this->registry);
            $retryScheduler = new RetryScheduler($this->runRepo, $historyRepo);

            $worker = new SchedulerWorker(
                leaseManager:    $leaseManager,
                lockManager:     $lockManager,
                runRepository:   $this->runRepo,
                overlapHandler:  $overlapHandler,
                executor:        $executor,
                retryScheduler:  $retryScheduler,
                historyRepository: $historyRepo,
                config:          $config,
                retention:       $this->runRepo instanceof ScheduledRunRetentionInterface ? $this->runRepo : null,
            );
            $worker->setOutput($output);
            // docker stop: the run in hand finishes and is recorded, then the loop ends.
            StopSignals::install(static fn () => $worker->stop(), static fn (string $m) => $output->writeln($m), 'the run in hand');
            if (!$this->runRepo instanceof ScheduledRunRetentionInterface && $config->runRetentionDays > 0) {
                $io->warning('Finished runs are not pruned: the run repository bound here does not implement ScheduledRunRetentionInterface.');
            }
            $worker->run(is_string($pool) ? $pool : null, $input->getOption('until-idle') === true);
        } catch (\Throwable $e) {
            $io->error('Scheduler worker failed: ' . $e->getMessage());
            return Command::FAILURE;
        }

        return Command::SUCCESS;
    }
}
