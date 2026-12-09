<?php

// No strict_types on purpose: the attribute coerces `key: 123` to '123', as a project file without the declaration does.

namespace Semitexa\Scheduler\Tests\Unit\Service;

use Semitexa\Core\Attribute\AsService;
use Semitexa\Scheduler\Attribute\AsScheduledJob;
use Semitexa\Scheduler\Domain\Contract\ScheduledJobInterface;
use Semitexa\Scheduler\Domain\Model\ScheduledJobContext;

#[AsService]
// @phpstan-ignore-next-line argument.type — the case under test: an int key in a file without strict types
#[AsScheduledJob(key: 123, cronExpression: '*/5 * * * *')]
final class SyncFixtureIntKeyJob implements ScheduledJobInterface
{
    public function handle(ScheduledJobContext $context): void
    {
    }
}
