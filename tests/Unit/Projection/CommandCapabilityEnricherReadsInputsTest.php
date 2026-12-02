<?php

declare(strict_types=1);

namespace Semitexa\ProjectGraph\Tests\Unit\Projection;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\ProjectGraph\Application\Service\Graph\NodeType;
use Semitexa\ProjectGraph\Application\Service\Projection\CommandCapabilityEnricher;
use Semitexa\ProjectGraph\Domain\Model\Node;
use Semitexa\ProjectGraph\Tests\Unit\Projection\Fixtures\ArchiveOrdersCommand;
use Semitexa\ProjectGraph\Tests\Unit\Projection\Fixtures\NotACommandWithAName;

/**
 * tk-graph-capabilities-never-read-command-inputs: the enricher called a
 * command's protected configure() directly, the Error was swallowed, and every
 * command read as taking no input and supporting no flag. A class the graph
 * named a command without a configure() (core's #[AsCommand] PHPStan fixture)
 * threw a ReflectionException outside the catch and killed
 * `ai:review-graph:capabilities` for the whole project.
 */
final class CommandCapabilityEnricherReadsInputsTest extends TestCase
{
    #[Test]
    public function a_command_reads_as_the_arguments_and_options_its_configure_declares(): void
    {
        $capability = (new CommandCapabilityEnricher())->enrich($this->node(ArchiveOrdersCommand::class));

        self::assertSame(['before'], array_keys($capability->requiredInputs));
        self::assertSame('Archive orders placed before this date', $capability->requiredInputs['before']['description']);
        self::assertSame(['reason', 'dry-run', 'limit'], array_keys(array_intersect_key($capability->optionalInputs, array_flip(['reason', 'dry-run', 'limit']))));
        self::assertSame('boolean', $capability->optionalInputs['dry-run']['type']);
        self::assertSame('string', $capability->optionalInputs['limit']['type']);
        self::assertContains('--dry-run', $capability->supports);
    }

    #[Test]
    public function a_named_class_that_is_no_command_reads_as_taking_nothing_instead_of_failing(): void
    {
        $capability = (new CommandCapabilityEnricher())->enrich($this->node(NotACommandWithAName::class));

        self::assertSame('fixture:not-a-command', $capability->name);
        self::assertSame([], $capability->requiredInputs);
        self::assertSame([], $capability->optionalInputs);
        self::assertSame([], $capability->supports);
    }

    /** @param class-string $fqcn */
    private function node(string $fqcn): Node
    {
        $name = $fqcn === ArchiveOrdersCommand::class ? 'fixture:archive-orders' : 'fixture:not-a-command';

        return new Node('command:' . $name, NodeType::Command, $fqcn, '', 0, 0, 'Fixture', ['commandName' => $name]);
    }
}
