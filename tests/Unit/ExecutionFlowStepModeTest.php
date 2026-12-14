<?php

declare(strict_types=1);

namespace Semitexa\ProjectGraph\Tests\Unit;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\ProjectGraph\Application\Service\Intelligence\ExecutionFlow;

/**
 * tk-graph-flow-trace-listener-mode-always-async: PayFlow showed a queued,
 * a sync and an async listener all as [ASYNC], because every step past the
 * first non-sync one was marked. Each step carries its own mode.
 */
final class ExecutionFlowStepModeTest extends TestCase
{
    #[Test]
    public function each_listener_keeps_the_mode_its_attribute_declares(): void
    {
        $flow = self::payFlow();

        self::assertSame([null, 'sync', 'queued', 'sync', 'async'], array_map($flow->executionOf(...), array_keys($flow->steps)));
        self::assertNull($flow->executionOf(9), 'no such step');
    }

    #[Test]
    public function the_diagram_marks_the_steps_that_do_not_run_in_the_request_and_only_those(): void
    {
        $md = self::payFlow()->toMarkdown();

        self::assertStringContainsString('ChargeCardListener\n(listener)"]:::async', $md);
        self::assertStringContainsString('UpdateDashboardListener\n(listener)"]:::async', $md);
        self::assertStringContainsString('SendReceiptListener\n(listener)"]', $md);
        self::assertStringNotContainsString('SendReceiptListener\n(listener)"]:::async', $md);
    }

    private static function payFlow(): ExecutionFlow
    {
        return new ExecutionFlow(
            id: 'flow:App\\Pay\\PayPayload',
            name: 'PayFlow',
            entryPoint: 'route:POST:/pay',
            steps: [
                ['order' => 1, 'node' => 'App\\Pay\\PayPayload', 'role' => 'payload'],
                ['order' => 2, 'node' => 'App\\Pay\\PayHandler', 'role' => 'handler', 'execution' => 'sync'],
                ['order' => 3, 'node' => 'App\\Pay\\ChargeCardListener', 'role' => 'listener', 'execution' => 'queued'],
                ['order' => 4, 'node' => 'App\\Pay\\SendReceiptListener', 'role' => 'listener', 'execution' => 'sync'],
                ['order' => 5, 'node' => 'App\\Pay\\UpdateDashboardListener', 'role' => 'listener', 'execution' => 'async'],
            ],
            storageTouches: [],
            externalCalls: [],
            syncBoundary: 2,
            eventsEmitted: [],
        );
    }
}
