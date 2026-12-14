<?php

declare(strict_types=1);

namespace Semitexa\ProjectGraph\Application\Service\Extractor\Attribute;

use Semitexa\Scheduler\Attribute\AsScheduledJob;
use Semitexa\ProjectGraph\Application\Service\Extractor\ExtractionResult;
use Semitexa\ProjectGraph\Application\Service\Extractor\ExtractorInterface;
use Semitexa\ProjectGraph\Domain\Model\Edge;
use Semitexa\ProjectGraph\Application\Service\Graph\EdgeType;
use Semitexa\ProjectGraph\Domain\Model\Node;
use Semitexa\ProjectGraph\Application\Service\Graph\NodeId;
use Semitexa\ProjectGraph\Application\Service\Graph\NodeType;
use Semitexa\ProjectGraph\Application\Service\Parser\ParsedFile;

final class SchedulerExtractor implements ExtractorInterface
{
    public function supports(ParsedFile $file): bool
    {
        return $file->hasAttribute(AsScheduledJob::class);
    }

    public function extract(ParsedFile $file): ExtractionResult
    {
        $result = new ExtractionResult();

        foreach ($file->getClassesWithAttribute(AsScheduledJob::class) as $classInfo) {
            $attr = $classInfo->getAttribute(AsScheduledJob::class);
            // As written, from the arguments: the attribute's property is
            // cronExpression, and reading ->cron off an instance found nothing,
            // so no job was ever linked to its schedule. The arguments need no
            // installed semitexa/scheduler either. Unreadable arguments (a
            // constant only the project's bootstrap defines) throw, so the
            // pipeline records the failure and its gap, as newInstance() did.
            $args = $attr?->getArguments() ?? [];
            $cron = $args['cronExpression'] ?? $args[1] ?? '';
            $cron = is_string($cron) ? $cron : '';

            $result->addNode(new Node(
                id:       NodeId::forClass($classInfo->fqcn),
                type:     NodeType::Job,
                fqcn:     $classInfo->fqcn,
                file:     $file->path,
                line:     $classInfo->startLine,
                endLine:  $classInfo->endLine,
                module:   $file->module,
                metadata: [
                    'cron' => $cron,
                ],
            ));

            if ($cron !== '') {
                $result->addEdge(new Edge(
                    sourceId: NodeId::forClass($classInfo->fqcn),
                    targetId: 'cron:' . $cron,
                    type:     EdgeType::ScheduledAs,
                    metadata: ['cron' => $cron],
                ));
            }
        }

        return $result;
    }
}
