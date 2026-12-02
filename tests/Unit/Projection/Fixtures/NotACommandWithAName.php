<?php

declare(strict_types=1);

namespace Semitexa\ProjectGraph\Tests\Unit\Projection\Fixtures;

/** Named like a command by the graph, but no Symfony command and no configure(). */
final class NotACommandWithAName
{
    public function __construct(private readonly \stdClass $dependency)
    {
    }
}
