<?php

declare(strict_types=1);

namespace Semitexa\ProjectGraph\Application\Console\Command;

use Semitexa\Core\Attribute\AsCommand;
use Semitexa\ProjectGraph\Application\Service\Support\RefusesInMachineFormat;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Console\BaseCommand;
use Semitexa\Orm\Application\Service\Connection\ConnectionRegistry;
use Semitexa\ProjectGraph\Application\Service\Graph\GraphStorage;
use Semitexa\ProjectGraph\Application\Service\Projection\CapabilityProjection;
use Semitexa\ProjectGraph\Application\Service\Projection\CommandCapabilityEnricher;
use Semitexa\ProjectGraph\Application\Service\Query\GraphQueryService;
use Semitexa\ProjectGraph\Application\Service\Support\UsesProjectGraphConnection;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'ai:review-graph:capabilities',
    description: 'Show AI-relevant project capabilities derived from the review graph',
)]
final class ReviewGraphCapabilitiesCommand extends BaseCommand
{
    use RefusesInMachineFormat;

    use UsesProjectGraphConnection;

    /**
     * Property injection, not a constructor parameter: #[AsCommand] classes are
     * container-managed, and semitexa.injectionViaConstructor makes that the only DI channel.
     * The rule fires per changed file, so a constructor here is a violation waiting for the
     * next person to edit the file rather than a clean build.
     */
    #[InjectAsReadonly]
    protected ConnectionRegistry $connections;

    protected function configure(): void
    {
        $this->addOption('json', null, InputOption::VALUE_NONE, 'Output as JSON manifest');
        $this->addOption('markdown', null, InputOption::VALUE_NONE, 'Output as Markdown');
        $this->addOption('category', 'c', InputOption::VALUE_REQUIRED, 'Filter by category: generator, introspection, graph, other, all (plural forms accepted)', 'all');
        $this->addOption('module', 'm', InputOption::VALUE_REQUIRED, 'Focus on capabilities relevant to a specific module');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        // The help offered "generators" and "operations"; the kinds are
        // "generator" and "other", so both answered 0 commands with exit 0.
        $category = self::CATEGORY_ALIASES[(string) $input->getOption('category')] ?? (string) $input->getOption('category');
        if (!in_array($category, ['all', 'generator', 'introspection', 'graph', 'other'], true)) {
            return $this->refuse($output, $io, sprintf('Unknown --category "%s". Use generator, introspection, graph, other or all.', $category), (bool) $input->getOption('json'));
        }
        $module = $input->getOption('module');

        $storage = $this->createStorage();
        $query = new GraphQueryService($storage);
        $enricher = new CommandCapabilityEnricher();
        $projection = new CapabilityProjection($query, $storage, $enricher);

        $totalNodes = (int)($storage->getMeta('total_nodes') ?: 0);
        if ($totalNodes === 0) {
            // --json gets the {"error"} its other refusals print, not a warning block (tk-review-graph-json-on-empty-graph).
            if ($input->getOption('json')) {
                return $this->refuse($output, $io, 'Graph is empty. Run ai:review-graph:generate first.', true);
            }
            $io->warning('Graph is empty. Run ai:review-graph:generate first.');
            return self::FAILURE;
        }

        if (is_string($module) && $module !== '' && !in_array($module, $storage->nodes->distinctModules(), true)) {
            return $this->refuse($output, $io, sprintf('No module "%s" in the graph.', $module), (bool) $input->getOption('json'));
        }
        $manifest = $projection->build(category: $category, module: $module);

        if ($input->getOption('json')) {
            $payload = $manifest->toArray();
            $payload['artifact'] = 'semitexa.review-graph-capabilities/v3';
            $payload['next_commands'] = [
                ['cmd' => 'ai:task', 'args' => ['--json'], 'placeholder' => '<what the user asked>', 'why' => 'classify the request before acting'],
                ['cmd' => 'ai:ask', 'args' => ['capabilities', '--json'], 'why' => 'curated (non-graph) capability list — same fields, no project context'],
                ['cmd' => 'ai:ask', 'args' => ['project', '--json'], 'why' => 'module-level structural overview'],
            ];
            $output->writeln(json_encode($payload, JSON_UNESCAPED_SLASHES), OutputInterface::OUTPUT_RAW);
            return self::SUCCESS;
        }

        if ($input->getOption('markdown')) {
            $output->writeln($projection->renderMarkdown($manifest));
            return self::SUCCESS;
        }

        $this->renderTerminal($manifest, $io, is_string($module) && $module !== '' ? $module : null);

        return self::SUCCESS;
    }

    private const CATEGORY_ALIASES = ['generators' => 'generator', 'operations' => 'other', 'graphs' => 'graph'];

    private function renderTerminal(object $manifest, SymfonyStyle $io, ?string $module): void
    {
        // It named the first module of the project ("— Core") even unfiltered.
        $title = 'Review Graph Capabilities' . ($module !== null ? ' — ' . $module : '');
        $io->title($title);

        $grouped = [];
        foreach ($manifest->commands as $cmd) {
            $grouped[$cmd->kind][] = $cmd;
        }

        $kindLabels = [
            'generator'     => 'Generators',
            'introspection' => 'Introspection',
            'operations'    => 'Operations',
            'graph'         => 'Graph',
            'other'         => 'Other',
        ];

        foreach ($grouped as $kind => $cmds) {
            $label = $kindLabels[$kind] ?? ucfirst($kind);
            $io->section($label . ' (' . count($cmds) . ' commands)');
            foreach ($cmds as $cmd) {
                $io->text('<info>' . $cmd->name . '</info> — ' . $cmd->summary);
            }
        }

        $io->section('Project Context');
        $ctx = $manifest->projectContext;
        $io->definitionList(
            ['Modules'   => count($ctx->modules) . ' (top: ' . implode(', ', array_slice(array_keys($ctx->modules), 0, 3)) . ')'],
            ['Routes'    => array_sum($ctx->routeSummary) . ' (' . implode(', ', array_map(fn($m, $c) => $m . ': ' . $c, array_keys($ctx->routeSummary), $ctx->routeSummary)) . ')'],
            ['Services'  => $ctx->serviceCount . ' (' . $ctx->contractCount . ' contracts)'],
            ['Events'    => $ctx->eventCount . ' (' . $ctx->listenerCount . ' listeners)'],
            ['Entities'  => $ctx->entityCount . ' (' . $ctx->relationCount . ' relations)'],
        );
    }

    private function createStorage(): GraphStorage
    {
        return $this->createProjectGraphStorage($this->connections);
    }
}
