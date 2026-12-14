<?php

declare(strict_types=1);

namespace Semitexa\ProjectGraph\Tests\Unit\Extractor;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\ProjectGraph\Application\Service\Extractor\Attribute\SchedulerExtractor;
use Semitexa\ProjectGraph\Application\Service\Graph\EdgeType;
use Semitexa\ProjectGraph\Application\Service\Parser\PhpParserAdapter;

/**
 * SchedulerExtractor read `->cron` off the #[AsScheduledJob] instance; the
 * property is `cronExpression`, so every job had an empty cron and no
 * ScheduledAs edge existed in any project graph.
 */
final class SchedulerExtractorCronTest extends TestCase
{
    #[Test]
    public function a_scheduled_job_is_linked_to_its_cron_named_or_positional(): void
    {
        $edges = [];
        foreach ([
            'Named' => "#[AsScheduledJob(key: 'reports.daily', cronExpression: '0 3 * * *')]",
            'Positional' => "#[AsScheduledJob('reports.hourly', '0 * * * *')]",
        ] as $class => $attribute) {
            $root = sys_get_temp_dir() . '/pg-scheduler-' . bin2hex(random_bytes(4));
            mkdir($root, 0777, true);
            $path = $root . "/{$class}Job.php";
            file_put_contents($path, "<?php\nnamespace PgSchedulerFixture;\nuse Semitexa\\Scheduler\\Attribute\\AsScheduledJob;\n{$attribute}\nfinal class {$class}Job {}\n");
            try {
                $result = (new SchedulerExtractor())->extract((new PhpParserAdapter())->parse($path, 'Fixture'));
            } finally {
                unlink($path);
                rmdir($root);
            }
            foreach ($result->edges as $edge) {
                if ($edge->getType() === EdgeType::ScheduledAs) {
                    $edges[$class] = $edge->getTargetId();
                }
            }
            self::assertSame(
                $class === 'Named' ? '0 3 * * *' : '0 * * * *',
                $result->nodes[0]->getMetadata()['cron'] ?? null,
                'the node carries its cron',
            );
        }

        self::assertSame(['Named' => 'cron:0 3 * * *', 'Positional' => 'cron:0 * * * *'], $edges);
    }

    /** CodeRabbit on #53: a cron the scanner cannot read is a recorded failure, not a job with no schedule. */
    #[Test]
    public function an_unreadable_cron_is_a_recorded_failure_not_an_empty_one(): void
    {
        $root = sys_get_temp_dir() . '/pg-scheduler-' . bin2hex(random_bytes(4));
        mkdir($root, 0777, true);
        $path = $root . '/BootJob.php';
        file_put_contents($path, "<?php\nnamespace PgSchedulerFixture;\nuse Semitexa\\Scheduler\\Attribute\\AsScheduledJob;\n#[AsScheduledJob(key: 'r', cronExpression: PG_ONLY_BOOTSTRAP_DEFINES_THIS)]\nfinal class BootJob {}\n");
        try {
            $result = (new \Semitexa\ProjectGraph\Application\Service\Extractor\ExtractorPipeline([new SchedulerExtractor()]))
                ->process((new PhpParserAdapter())->parse($path, 'Fixture'));
        } finally {
            unlink($path);
            rmdir($root);
        }

        self::assertCount(1, $result->failures);
        self::assertStringStartsWith('SchedulerExtractor: ', $result->failures[0]);
        self::assertCount(1, $result->gaps);
    }
}
