<?php

declare(strict_types=1);

namespace Semitexa\ProjectGraph\Tests\Integration\Console;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\ProjectGraph\Application\Console\Command\ReviewGraphFindingsCommand;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * `ai:review-graph:findings --kind=ui` for a reader: "No findings." over a
 * graph that could not read everything is not a clean result, so the text
 * and the markdown say what was left unread, as the other kinds do
 * (project-graph#38 review).
 */
final class UiFlowFindingsOutputTest extends TestCase
{
    /** @return iterable<string, array{string}> */
    public static function formats(): iterable
    {
        yield 'text' => ['text'];
        yield 'markdown' => ['markdown'];
    }

    #[Test]
    #[DataProvider('formats')]
    public function no_findings_still_says_what_the_graph_could_not_read(string $format): void
    {
        $report = [
            'findings' => [],
            'accepted' => [],
            'summary' => ['pages' => 2, 'ways' => 3, 'by_confidence' => ['exact' => 3, 'pattern' => 0, 'unresolved' => 0], 'post_payloads' => 0, 'reached' => 0, 'allowed' => [], 'pages_allowed' => [], 'by_rule' => [], 'test_code_skipped' => 0],
        ];
        $coverage = ['complete' => false, 'gaps' => ['parse_error' => 2], 'unresolved_references' => 0, 'exclusions' => []];

        $output = new BufferedOutput();
        $uiFlow = new \ReflectionMethod(ReviewGraphFindingsCommand::class, 'uiFlow');
        $uiFlow->invoke(new ReviewGraphFindingsCommand(), $output, new SymfonyStyle(new ArrayInput([]), $output), $format, $report, $coverage);
        $text = $output->fetch();

        self::assertStringContainsString('No findings.', $text);
        self::assertStringContainsString('Coverage: 2 parse error.', $text);
    }

    /** Review of project-graph#50: the POST sentence counts POST routes only; pages have their own. */
    #[Test]
    public function the_headline_counts_pages_apart_from_post_routes(): void
    {
        $row = ['id' => 'x', 'kind' => 'ui_flow', 'at' => 'a.php:1', 'module' => 'Blog', 'detail' => 'd', 'subject' => 's', 'reason' => 'r'];
        $report = [
            'findings' => [],
            'accepted' => [['rule' => 'orphan-post'] + $row, ['rule' => 'unreachable-page'] + $row, ['rule' => 'unreachable-page'] + $row],
            'summary' => ['pages' => 5, 'ways' => 0, 'by_confidence' => [], 'post_payloads' => 3, 'reached' => 1, 'allowed' => ['json' => 1], 'pages_allowed' => ['error-page' => 1, 'home' => 1], 'by_rule' => [], 'test_code_skipped' => 0],
        ];
        $coverage = ['complete' => true, 'gaps' => [], 'unresolved_references' => 0, 'exclusions' => []];

        $output = new BufferedOutput();
        $uiFlow = new \ReflectionMethod(ReviewGraphFindingsCommand::class, 'uiFlow');
        $uiFlow->invoke(new ReviewGraphFindingsCommand(), $output, new SymfonyStyle(new ArrayInput([]), $output), 'markdown', $report, $coverage);

        self::assertStringContainsString(
            '3 POST routes: 1 reached by a form or UI action, 1 need none (json 1), 1 accepted. Pages with no way in that need none: 2 (error-page 1, home 1), 2 accepted.',
            $output->fetch(),
        );
    }
}
