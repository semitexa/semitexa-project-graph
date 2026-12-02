<?php

declare(strict_types=1);

namespace Semitexa\ProjectGraph\Application\Service\Projection;

use Semitexa\Core\Attribute\AsCommand;
use Semitexa\ProjectGraph\Attribute\CapabilityHint;
use Semitexa\ProjectGraph\Domain\Model\Node;

/**
 * Enriches a command node with metadata that makes it agent-actionable.
 *
 * Resolution order (first populated field wins — no silent mixing):
 *   1. Curated {@see CapabilityRegistry} entry (ai:ask capabilities is the
 *      canonical source — rich use_when/avoid_when/outputs/follow_up).
 *   2. {@see CapabilityHint} attribute on the command class.
 *   3. Symfony {@see AsCommand} attribute + discovered input definition.
 *   4. Empty strings / empty arrays.
 *
 * Before this resolver existed, `ai:review-graph:capabilities` returned
 * ~75 commands with almost every descriptive field empty. See var/docs/ai-usage-report.md §2 Finding 3.
 */
final class CommandCapabilityEnricher
{
    private const CURATED_REGISTRY_CLASS = 'Semitexa\\Dev\\Application\\Service\\Capability\\CapabilityRegistry';

    /** @var array<string, object>|null */
    private static ?array $curatedByName = null;

    public function enrich(Node $commandNode): CommandCapability
    {
        $fqcn = $commandNode->getFqcn();
        if (!class_exists($fqcn)) {
            return new CommandCapability(
                name:            $commandNode->getMetadata()['commandName'] ?? $commandNode->getFqcn(),
                kind:            'other',
                summary:         '',
                useWhen:         '',
                avoidWhen:       '',
                requiredInputs:  [],
                optionalInputs:  [],
                outputs:         [],
                supports:        [],
                followUp:        [],
                module:          $commandNode->getModule(),
            );
        }

        $ref = new \ReflectionClass($fqcn);
        $asCommandAttr = $ref->getAttributes(AsCommand::class)[0] ?? null;
        $asCommand = $asCommandAttr?->newInstance();

        $hintAttr = $ref->getAttributes(CapabilityHint::class)[0] ?? null;
        $hintInstance = $hintAttr?->newInstance();

        $inputs = $this->discoverInputs($ref);
        $flags = $this->discoverFlags($ref);

        $commandName = $asCommand?->name ?? $commandNode->getMetadata()['commandName'] ?? $commandNode->getFqcn();
        $curated = $this->findCurated($commandName);

        return new CommandCapability(
            name:            $commandName,
            kind:            $curated?->kind !== null && $curated->kind !== ''
                                 ? $curated->kind
                                 : $this->inferKind($commandName),
            summary:         $curated?->summary !== null && $curated->summary !== ''
                                 ? $curated->summary
                                 : ($asCommand?->description ?? ''),
            useWhen:         $curated?->use_when !== null && $curated->use_when !== ''
                                 ? $curated->use_when
                                 : ($hintInstance?->useWhen ?? ''),
            avoidWhen:       $curated?->avoid_when !== null && $curated->avoid_when !== ''
                                 ? $curated->avoid_when
                                 : ($hintInstance?->avoidWhen ?? ''),
            requiredInputs:  $curated?->required_inputs !== null && $curated->required_inputs !== []
                                 ? $curated->required_inputs
                                 : $inputs['required'],
            optionalInputs:  $curated?->optional_inputs !== null && $curated->optional_inputs !== []
                                 ? $curated->optional_inputs
                                 : $inputs['optional'],
            outputs:         $curated?->outputs !== null && $curated->outputs !== []
                                 ? $curated->outputs
                                 : ($hintInstance?->outputs ?? []),
            supports:        $curated?->supports !== null && $curated->supports !== []
                                 ? $curated->supports
                                 : $flags,
            followUp:        $curated?->follow_up !== null && $curated->follow_up !== []
                                 ? $curated->follow_up
                                 : ($hintInstance?->followUp ?? []),
            module:          $commandNode->getModule(),
        );
    }

    private function findCurated(string $commandName): ?object
    {
        $registryClass = self::CURATED_REGISTRY_CLASS;
        if (!class_exists($registryClass) || !method_exists($registryClass, 'all')) {
            return null;
        }

        if (self::$curatedByName === null) {
            self::$curatedByName = [];
            foreach ($registryClass::all() as $entry) {
                if (!isset($entry->name) || !is_string($entry->name) || $entry->name === '') {
                    continue;
                }
                self::$curatedByName[$entry->name] = $entry;
            }
        }

        return self::$curatedByName[$commandName] ?? null;
    }

    private function inferKind(string $commandName): string
    {
        return match (true) {
            str_starts_with($commandName, 'make:')        => 'generator',
            str_starts_with($commandName, 'describe:')    => 'introspection',
            str_starts_with($commandName, 'deploy:')      => 'operations',
            str_starts_with($commandName, 'ai:review-graph:') => 'graph',
            str_starts_with($commandName, 'logs:')        => 'introspection',
            default                                        => 'other',
        };
    }

    private function discoverInputs(\ReflectionClass $ref): array
    {
        $required = [];
        $optional = [];
        $definition = $this->definitionOf($ref);
        if ($definition === null) {
            return ['required' => $required, 'optional' => $optional];
        }

        foreach ($definition->getArguments() as $arg) {
            $entry = ['type' => 'string', 'description' => $arg->getDescription()];
            if ($arg->isRequired()) {
                $required[$arg->getName()] = $entry;
            } else {
                $optional[$arg->getName()] = $entry;
            }
        }
        foreach ($definition->getOptions() as $opt) {
            $entry = ['type' => 'boolean', 'description' => $opt->getDescription()];
            if ($opt->acceptValue()) {
                $entry['type'] = 'string';
            }
            $optional[$opt->getName()] = $entry;
        }

        return ['required' => $required, 'optional' => $optional];
    }

    private function discoverFlags(\ReflectionClass $ref): array
    {
        $flags = [];
        foreach ($this->definitionOf($ref)?->getOptions() ?? [] as $opt) {
            if (!$opt->acceptValue() || $opt->getDefault() === false) {
                $flags[] = '--' . $opt->getName();
            }
        }

        return $flags;
    }

    /**
     * The command's arguments and options, as its configure() declares them,
     * without running its constructor (a command may need injected services).
     *
     * configure() is protected on a Symfony command, so it is invoked through
     * reflection: calling it directly threw, the error was swallowed, and every
     * command read as taking no input. A class that is not a Symfony command
     * (an #[AsCommand] test fixture, say) has no definition; null, not a crash.
     *
     * @param \ReflectionClass<object> $ref
     */
    private function definitionOf(\ReflectionClass $ref): ?\Symfony\Component\Console\Input\InputDefinition
    {
        if (!$ref->isSubclassOf(\Symfony\Component\Console\Command\Command::class) || $ref->isAbstract()) {
            return null;
        }
        try {
            /** @var \Symfony\Component\Console\Command\Command $command */
            $command = $ref->newInstanceWithoutConstructor();
            $command->setDefinition(new \Symfony\Component\Console\Input\InputDefinition());
            $ref->getMethod('configure')->invoke($command);

            return $command->getDefinition();
        } catch (\Throwable) {
            return null; // a configure() that needs its constructor's state
        }
    }
}
