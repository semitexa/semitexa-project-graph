<?php

declare(strict_types=1);

namespace Semitexa\ProjectGraph\Tests\Integration\Console;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Orm\Application\Service\Connection\ConnectionRegistry;
use Semitexa\ProjectGraph\Application\Console\Command\ReviewGraphCapabilitiesCommand;
use Semitexa\ProjectGraph\Application\Console\Command\ReviewGraphImpactCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * tk-review-graph-json-on-empty-graph: `--json` before ai:review-graph:generate
 * printed SymfonyStyle's "[WARNING] Graph is empty" block on stdout. A script
 * that pipes stdout into a JSON parser then failed on the parse, not on the
 * message. Every other refusal of these commands already printed {"error"}.
 */
final class EmptyGraphJsonTest extends TestCase
{
    private string $dir;

    private const ENV = ['DB_PROJECT_GRAPH_DRIVER', 'DB_PROJECT_GRAPH_SQLITE_PATH'];

    /** @var array<string, string|false> what the process had before, restored after (review, project-graph#52) */
    private array $saved = [];

    protected function setUp(): void
    {
        // A graph store of its own, empty as before the first generate, in the
        // workspace root: there the ORM finds the graph's models and the schema
        // sync makes its tables. A root without vendor/ has no models to make.
        $this->dir = sys_get_temp_dir() . '/semitexa-empty-graph-' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0755, true);
        foreach (self::ENV as $key) {
            $this->saved[$key] = getenv($key);
        }
        putenv('DB_PROJECT_GRAPH_DRIVER=sqlite');
        putenv('DB_PROJECT_GRAPH_SQLITE_PATH=' . $this->dir . '/project-graph.sqlite');
    }

    protected function tearDown(): void
    {
        foreach ($this->saved as $key => $value) {
            putenv($value === false ? $key : $key . '=' . $value);
        }
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    /** @return iterable<string, array{class-string<Command>, array<string, mixed>}> */
    public static function commands(): iterable
    {
        yield 'capabilities --json' => [ReviewGraphCapabilitiesCommand::class, ['--json' => true]];
        yield 'impact --json' => [ReviewGraphImpactCommand::class, ['target' => 'App\\Anything', '--json' => true, '--no-refresh' => true]];
        yield 'impact --ndjson' => [ReviewGraphImpactCommand::class, ['target' => 'App\\Anything', '--ndjson' => true, '--no-refresh' => true]];
    }

    /**
     * @param class-string<Command> $class
     * @param array<string, mixed> $input
     */
    #[Test]
    #[DataProvider('commands')]
    public function an_empty_graph_in_a_machine_format_is_a_json_error(string $class, array $input): void
    {
        $output = new BufferedOutput();
        $exit = self::command($class)->run(new ArrayInput($input), $output);
        $text = trim($output->fetch());

        self::assertSame(1, $exit, $text);
        $decoded = json_decode($text, true);
        self::assertIsArray($decoded, 'stdout is one JSON object: ' . $text);
        self::assertSame(['error'], array_keys($decoded));
        self::assertStringContainsString('ai:review-graph:generate', (string) $decoded['error']);
    }

    #[Test]
    public function the_text_format_keeps_the_human_warning(): void
    {
        $output = new BufferedOutput();
        $exit = self::command(ReviewGraphCapabilitiesCommand::class)->run(new ArrayInput([]), $output);

        self::assertSame(1, $exit);
        self::assertStringContainsString('Graph is empty', $output->fetch());
    }

    /** @param class-string<Command> $class */
    private static function command(string $class): Command
    {
        $command = new $class();
        (new \ReflectionProperty($command, 'connections'))->setValue($command, new ConnectionRegistry());

        return $command;
    }
}
