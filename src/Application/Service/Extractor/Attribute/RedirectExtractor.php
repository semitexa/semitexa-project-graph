<?php

declare(strict_types=1);

namespace Semitexa\ProjectGraph\Application\Service\Extractor\Attribute;

use PhpParser\Node as AstNode;
use PhpParser\NodeFinder;
use Semitexa\Core\Attribute\AsPayloadHandler;
use Semitexa\ProjectGraph\Application\Service\Extractor\ExtractionResult;
use Semitexa\ProjectGraph\Application\Service\Extractor\ExtractorInterface;
use Semitexa\ProjectGraph\Application\Service\Graph\EdgeType;
use Semitexa\ProjectGraph\Application\Service\Graph\NodeId;
use Semitexa\ProjectGraph\Application\Service\Parser\ParsedFile;
use Semitexa\ProjectGraph\Domain\Model\Edge;

/**
 * Where a handler's answer sends the browser (ep-ui-flow-graph, PR 3): each
 * `->setRedirect(…)` in a payload handler is a way from that handler to the
 * GET route of the path it names, an edge `redirects_to` to `route:GET:/path`.
 *
 * Only a path the code states is drawn: a string literal (`'/orders'`), or a
 * concatenation whose first part is a literal that already holds the whole
 * path and goes on into a query or a fragment
 * (`'/auth?error=' . rawurlencode($e)`). A path that is computed or carried
 * in (`$returnTo`, `$this->policy->loginPath()`, `'/orders/' . $id`) is not
 * guessed; another host (`https://…`, `//host`) leaves the application. Which
 * route a literal path matches, if any, is the route table's to answer at
 * query time, as for a template's links.
 *
 * One edge per handler and path; every line that redirects there is kept on it.
 */
final class RedirectExtractor implements ExtractorInterface
{
    public function supports(ParsedFile $file): bool
    {
        // PHP method names are case-insensitive: setredirect() is the same call (review, project-graph#48).
        return $file->hasAttribute(AsPayloadHandler::class) && stripos($file->code(), 'setredirect') !== false;
    }

    public function extract(ParsedFile $file): ExtractionResult
    {
        $result = new ExtractionResult();
        $handlers = $file->getClassesWithAttribute(AsPayloadHandler::class);
        if ($handlers === []) {
            return $result;
        }

        /** @var list<AstNode\Expr\MethodCall|AstNode\Expr\NullsafeMethodCall> $calls */
        $calls = (new NodeFinder())->find($file->ast(), static fn (AstNode $node): bool
            => ($node instanceof AstNode\Expr\MethodCall || $node instanceof AstNode\Expr\NullsafeMethodCall)
            && $node->name instanceof AstNode\Identifier
            && strtolower($node->name->toString()) === 'setredirect');

        /** @var array<string, array{source: string, target: string, lines: list<int>, hrefs: list<string>}> $ways */
        $ways = [];
        foreach ($calls as $call) {
            $line = $call->getStartLine();
            $handler = null;
            foreach ($handlers as $candidate) {
                if ($line >= $candidate->startLine && $line <= $candidate->endLine) {
                    $handler = $candidate;
                }
            }
            // `$resource->setRedirect(...)` only takes the method; getArgs() asserts on it (review, project-graph#48).
            if ($call->isFirstClassCallable()) {
                continue;
            }
            $argument = self::urlArgument($call->getArgs());
            if ($handler === null || !$argument instanceof AstNode\Arg) {
                continue;
            }
            $href = self::statedHref($argument->value);
            $path = $href === null ? null : self::path($href);
            if ($href === null || $path === null) {
                continue;
            }
            $source = NodeId::forClass($handler->fqcn);
            $target = NodeId::forRoute('GET', $path);
            $key = $source . "\0" . $target;
            $ways[$key] ??= ['source' => $source, 'target' => $target, 'lines' => [], 'hrefs' => []];
            $ways[$key]['lines'][] = $line;
            $ways[$key]['hrefs'][] = $href;
        }

        foreach ($ways as $way) {
            $result->addEdge(new Edge(
                sourceId: $way['source'],
                targetId: $way['target'],
                type:     EdgeType::RedirectsTo,
                // One href per line, duplicates kept, so each line keeps its own query (review, project-graph#48).
                metadata: ['source' => 'code', 'lines' => $way['lines'], 'hrefs' => $way['hrefs']],
            ));
        }

        return $result;
    }

    /**
     * The argument that carries the target: the one named `url`, else the
     * first positional one. `setRedirect(statusCode: 302, url: '/x')` puts
     * the status first (review, project-graph#48).
     *
     * @param array<AstNode\Arg|AstNode\VariadicPlaceholder> $arguments
     */
    private static function urlArgument(array $arguments): ?AstNode\Arg
    {
        $positional = null;
        foreach ($arguments as $argument) {
            if (!$argument instanceof AstNode\Arg) {
                continue;
            }
            if ($argument->name !== null) {
                if ($argument->name->toString() === 'url') {
                    return $argument;
                }
                continue;
            }
            $positional ??= $argument;
        }

        return $positional;
    }

    /**
     * What the code states of the target: the whole literal, or the literal
     * that starts a concatenation when it already reaches into the query or
     * the fragment. Null when the path itself is computed.
     */
    private static function statedHref(AstNode\Expr $value): ?string
    {
        if ($value instanceof AstNode\Scalar\String_) {
            return $value->value;
        }
        if (!$value instanceof AstNode\Expr\BinaryOp\Concat) {
            return null;
        }
        $left = $value->left;
        while ($left instanceof AstNode\Expr\BinaryOp\Concat) {
            $left = $left->left;
        }
        if (!$left instanceof AstNode\Scalar\String_) {
            return null;
        }

        // '/orders/' . $id names no route; '/orders?page=' . $n names /orders.
        return strpbrk($left->value, '?#') !== false ? $left->value : null;
    }

    /** The application path a literal names, or null when it leaves the application. */
    private static function path(string $href): ?string
    {
        if (!str_starts_with($href, '/') || str_starts_with($href, '//')) {
            return null;
        }
        $path = (string) preg_replace('/[?#].*\z/s', '', $href);

        return $path === '' ? '/' : $path;
    }
}
