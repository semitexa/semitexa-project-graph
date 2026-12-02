<?php

declare(strict_types=1);

namespace Semitexa\ProjectGraph\Tests\Unit\Projection\Fixtures;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputOption;

/** A command as the framework writes them: protected configure(), a service in the constructor. */
final class ArchiveOrdersCommand extends Command
{
    public function __construct(private readonly \stdClass $orders)
    {
        parent::__construct('fixture:archive-orders');
    }

    protected function configure(): void
    {
        $this->addArgument('before', InputArgument::REQUIRED, 'Archive orders placed before this date')
            ->addArgument('reason', InputArgument::OPTIONAL, 'Why')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Only count')
            ->addOption('limit', null, InputOption::VALUE_REQUIRED, 'At most this many', '100');
    }
}
