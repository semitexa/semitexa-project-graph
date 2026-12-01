<?php

declare(strict_types=1);

namespace Semitexa\ProjectGraph\Application\Service\Findings;

use Semitexa\ProjectGraph\Application\Service\Graph\GraphStorage;
use Semitexa\ProjectGraph\Application\Service\Graph\NodeType;
use Semitexa\ProjectGraph\Application\Service\UiFlow\RouteMatcher;
use Semitexa\ProjectGraph\Application\Service\UiFlow\UiFlowProjection;

/**
 * Where the UI flow does not close (ep-ui-flow-graph), one finding per place.
 * Warnings: each is something to look at, none proves a defect.
 *
 * `form-to-missing-route`: a template writes a literal link or form target
 * that no declared route answers, exactly or by pattern, with or without a
 * locale prefix. A file to download (`/assets/app.css`, `/favicon.ico`) is
 * no route and is skipped; a target Twig computes is not judged at all.
 *
 * `orphan-post`: a POST payload a visitor's browser is meant to send, which
 * no form in any template targets and no named UI action stands behind.
 * Silent, because nobody expects a form there, for a service payload, a
 * signed URL, a development surface (`/__…`), a payload that consumes JSON
 * and no form encoding, and an API route: an event stream, a render profile
 * without html, a declared `produces` without text/html, a path under /api/.
 * A payload carrying #[UiEntryPoint(reason: …)] is listed as accepted.
 *
 * Blind spot, stated rather than guessed: a POST sent by a script, by a
 * component's own form (`component('platform.form', {submitAction: …})`) or
 * to a computed action is not read, so its payload is reported. That is
 * what #[UiEntryPoint] is for.
 */
final class UiFlowGapReport
{
    public const FORM_TO_MISSING_ROUTE = 'form-to-missing-route';
    public const ORPHAN_POST = 'orphan-post';
    public const REDIRECT_TO_MISSING_ROUTE = 'redirect-to-missing-route';
    public const UNREACHABLE_PAGE = 'unreachable-page';

    /**
     * @return array{
     *     findings: list<array{id: string, kind: string, rule: string, at: string, module: string, detail: string, subject: string, lines?: list<int>}>,
     *     accepted: list<array{id: string, kind: string, rule: string, at: string, module: string, detail: string, subject: string, reason: string}>,
     *     summary: array{pages: int, ways: int, by_confidence: array<string, int>, post_payloads: int, reached: int, allowed: array<string, int>, pages_allowed: array<string, int>, by_rule: array<string, int>, test_code_skipped: int}
     * }
     */
    public function collect(GraphStorage $storage, ?string $module = null, ?TestCode $tests = null): array
    {
        $flow = new UiFlowProjection($storage);
        $findings = [];
        $accepted = [];
        $skipped = 0;

        $byConfidence = [RouteMatcher::EXACT => 0, RouteMatcher::PATTERN => 0, RouteMatcher::UNRESOLVED => 0];
        $missing = [];
        $ways = 0;
        foreach ($flow->templateEdges() as $edge) {
            if ($module !== null && $edge['module'] !== $module) {
                continue;
            }
            if ($tests !== null && $tests->contains(substr($edge['template'], strlen('file:')))) {
                $skipped++;
                continue;
            }
            $ways++;
            $byConfidence[$edge['confidence']]++;
            // Only a link can be a file to download: nothing static answers a POST.
            if ($edge['why'] !== 'no route of that path' || ($edge['kind'] === 'link' && self::isAsset($edge['href']))) {
                continue;
            }
            $path = (string) preg_replace('/[?#].*\z/s', '', $edge['href']);
            $key = $edge['template'] . "\0" . $edge['method'] . "\0" . $path;
            $missing[$key] ??= ['edge' => $edge, 'path' => $path, 'lines' => []];
            $missing[$key]['lines'][] = $edge['line'];
        }
        foreach ($missing as $group) {
            $edge = $group['edge'];
            sort($group['lines']);
            $findings[] = [
                // The project-relative path: an absolute one gave the same finding one id in the container and another on the host.
                'id' => FindingsReport::findingId('ui-' . self::FORM_TO_MISSING_ROUTE, [$flow->relative(substr($edge['template'], strlen('file:'))), $edge['method'] . ' ' . $group['path']]),
                'kind' => 'ui_flow',
                'rule' => self::FORM_TO_MISSING_ROUTE,
                'at' => $flow->relative(substr($edge['template'], strlen('file:'))) . ':' . $group['lines'][0],
                'module' => $edge['module'],
                'detail' => sprintf('%s %s, and no route answers %s %s.', $edge['kind'] === 'submit' ? 'A form posts to' : 'A link or form goes to', $group['path'], $edge['method'], $group['path']),
                'subject' => $edge['method'] . ' ' . $group['path'],
                'lines' => $group['lines'],
            ];
        }

        // A handler's redirect to a literal path no GET route answers: one finding per handler and path.
        $redirects = [];
        foreach ($flow->redirectEdges() as $edge) {
            if (($module !== null && $edge['module'] !== $module) || $edge['why'] === null) {
                continue;
            }
            $file = (string) preg_replace('/:\d+\z/', '', $edge['at']);
            if ($tests !== null && $tests->contains($file)) {
                $skipped++;
                continue;
            }
            $path = (string) preg_replace('/[?#].*\z/s', '', $edge['href']);
            $redirects[$edge['handler'] . "\0" . $path] ??= ['edge' => $edge, 'path' => $path, 'file' => $file, 'lines' => []];
            $redirects[$edge['handler'] . "\0" . $path]['lines'][] = $edge['line'];
        }
        foreach ($redirects as $group) {
            // Lines as numbers: by `at`, file:10 came before file:9 (review, project-graph#48).
            sort($group['lines']);
            $edge = $group['edge'];
            $findings[] = [
                // Two handlers in one file may redirect to one path: the handler tells them apart (review, project-graph#48).
                'id' => FindingsReport::findingId('ui-' . self::REDIRECT_TO_MISSING_ROUTE, [$group['file'], $edge['handler'], 'GET ' . $group['path']]),
                'kind' => 'ui_flow',
                'rule' => self::REDIRECT_TO_MISSING_ROUTE,
                'at' => $group['file'] . ':' . $group['lines'][0],
                'module' => $edge['module'],
                'detail' => sprintf('%s redirects to %s, and no route answers GET %s.', self::shortName(substr($edge['handler'], strlen('class:'))), $group['path'], $group['path']),
                'subject' => 'GET ' . $group['path'],
                'lines' => $group['lines'],
            ];
        }

        $reached = $flow->submitted($tests);
        // A UI action declared in test code is left out of the reach above: counted, like the test templates and payloads.
        if ($tests !== null) {
            foreach ($storage->nodes->findByType(NodeType::UiAction->value) as $action) {
                $skipped += !$action->getIsPlaceholder() && $tests->contains($action->getFile()) && ($module === null || $action->getModule() === $module) ? 1 : 0;
            }
        }
        $allowed = [];
        $posts = 0;
        $reachedCount = 0;
        foreach ($flow->payloads() as $payload) {
            if ($payload['path'] === '' || !in_array('POST', $payload['methods'], true) || ($module !== null && $payload['module'] !== $module)) {
                continue;
            }
            if ($tests !== null && $tests->contains($payload['file'])) {
                $skipped++;
                continue;
            }
            $posts++;
            if (isset($reached[$payload['id']])) {
                $reachedCount++;
                continue;
            }
            $row = [
                'id' => FindingsReport::findingId('ui-' . self::ORPHAN_POST, [$payload['id']]),
                'kind' => 'ui_flow',
                'rule' => self::ORPHAN_POST,
                'at' => $flow->relative($payload['file']) . ':' . $payload['line'],
                'module' => $payload['module'],
                'detail' => sprintf('POST %s (%s) is not declared an API, and no form in any template and no UI action reaches it.', $payload['path'], self::shortName($payload['fqcn'])),
                'subject' => 'POST ' . $payload['path'],
            ];
            $entry = $payload['metadata']['uiEntryPoint'] ?? null;
            if (is_string($entry)) {
                $accepted[] = $row + ['reason' => $entry];
                continue;
            }
            $why = $this->allowedBecause($payload);
            if ($why !== null) {
                $allowed[$why] = ($allowed[$why] ?? 0) + 1;
                continue;
            }
            $findings[] = $row;
        }

        // Apart from the POST counts: a page that needs no way in is no POST route (review, project-graph#50).
        $pagesAllowed = [];
        $this->unreachablePages($flow, $module, $tests, $findings, $accepted, $pagesAllowed, $skipped);

        usort($findings, static fn (array $a, array $b): int => [$a['rule'], $a['at'], $a['subject']] <=> [$b['rule'], $b['at'], $b['subject']]);
        usort($accepted, static fn (array $a, array $b): int => [$a['at'], $a['subject']] <=> [$b['at'], $b['subject']]);
        ksort($allowed);
        ksort($pagesAllowed);
        $byRule = [self::FORM_TO_MISSING_ROUTE => 0, self::ORPHAN_POST => 0, self::REDIRECT_TO_MISSING_ROUTE => 0, self::UNREACHABLE_PAGE => 0];
        foreach ($findings as $finding) {
            $byRule[$finding['rule']]++;
        }
        $pages = 0;
        foreach ($flow->pages() as $page) {
            $pages += $module === null || $page['module'] === $module ? 1 : 0;
        }

        return [
            'findings' => $findings,
            'accepted' => $accepted,
            'summary' => [
                'pages' => $pages,
                'ways' => $ways,
                'by_confidence' => $byConfidence,
                'post_payloads' => $posts,
                'reached' => $reachedCount,
                'allowed' => $allowed,
                'pages_allowed' => $pagesAllowed,
                'by_rule' => $byRule,
                'test_code_skipped' => $skipped,
            ],
        ];
    }

    /**
     * `unreachable-page` (design 2026-11-18, PR 3): a page no link, form, UI
     * action or redirect of the graph leads to. Allowed without a word: `/`,
     * the error pages (`error.*`), a sitemap, a development surface (`/__…`).
     * Silent for a module whose templates hold a computed link: the graph
     * cannot tell where that one goes, so it may be the way in. A page with
     * #[UiEntryPoint(reason: …)] (a bookmark, a link in an email) is accepted.
     *
     * @param list<array<string, mixed>> $findings
     * @param list<array<string, mixed>> $accepted
     * @param array<string, int> $allowed
     */
    private function unreachablePages(UiFlowProjection $flow, ?string $module, ?TestCode $tests, array &$findings, array &$accepted, array &$allowed, int &$skipped): void
    {
        // An action edge leads to the handler class; submitted() also names the payload that class handles.
        $reached = $flow->submitted($tests);
        $computed = [];
        foreach ([...$flow->templateEdges(), ...$flow->actionEdges(), ...$flow->redirectEdges()] as $edge) {
            // A way written in test code is no way a visitor has: it reaches no page and hides none.
            $origin = isset($edge['template']) ? substr($edge['template'], strlen('file:')) : (string) preg_replace('/:\d+\z/', '', $edge['at']);
            if ($tests !== null && $tests->contains($origin)) {
                continue;
            }
            if ($edge['to'] !== null) {
                $reached[$edge['to']] = true;
            }
            if ($edge['why'] === 'computed') {
                $computed[$edge['module']] = true;
            }
        }
        $payloads = $flow->payloads();
        foreach ($flow->pages() as $page) {
            $payload = $payloads[$page['id']] ?? null;
            if ($payload === null || isset($reached[$page['id']]) || ($module !== null && $page['module'] !== $module)) {
                continue;
            }
            if ($tests !== null && $tests->contains($payload['file'])) {
                $skipped++;
                continue;
            }
            $why = match (true) {
                $page['path'] === '/' => 'home',
                str_starts_with($page['name'], 'error.') => 'error-page',
                str_starts_with($page['path'], '/__') => 'internal',
                str_contains($page['path'], 'sitemap') => 'sitemap',
                isset($computed[$page['module']]) => 'computed-links',
                default => null,
            };
            $row = [
                'id' => FindingsReport::findingId('ui-' . self::UNREACHABLE_PAGE, [$page['id']]),
                'kind' => 'ui_flow',
                'rule' => self::UNREACHABLE_PAGE,
                'at' => $flow->relative($payload['file']) . ':' . $payload['line'],
                'module' => $page['module'],
                'detail' => sprintf('GET %s (%s) is a page no link, form, UI action or redirect in the graph leads to.', $page['path'], self::shortName($payload['fqcn'])),
                'subject' => 'GET ' . $page['path'],
            ];
            $entry = $payload['metadata']['uiEntryPoint'] ?? null;
            if (is_string($entry)) {
                $accepted[] = $row + ['reason' => $entry];
            } elseif ($why !== null) {
                $allowed[$why] = ($allowed[$why] ?? 0) + 1;
            } else {
                $findings[] = $row;
            }
        }
    }

    /**
     * Why nobody expects a form to target this payload, or null when a form
     * is what one would expect.
     *
     * A form is expected unless the payload says otherwise. Whether it
     * answers with an HtmlResponse does not say: a form post is as often
     * answered with a redirect or a small acknowledgement, and judging by the
     * response silenced exactly those (2026-11-19: /validation-demo/contact,
     * /ui-playground/admin/leads/demo-add). So a payload that takes a browser
     * form's own encoding is a form target whatever else it declares, and
     * one that declares nothing is one too, unless its route is an API route
     * in the Explorer's sense (RouteKindClassifier in semitexa/dev, which
     * this package cannot require): an event stream, a render profile
     * without html, a declared `produces` without text/html, or a path under
     * /api/.
     *
     * @param array{id: string, path: string, metadata: array<string, mixed>} $payload
     */
    private function allowedBecause(array $payload): ?string
    {
        $metadata = $payload['metadata'];
        $list = static fn (string $key): array => array_values(array_filter(is_array($metadata[$key] ?? null) ? $metadata[$key] : [], 'is_string'));

        if (($metadata['accessType'] ?? null) === 'service') {
            return 'service';
        }
        if (($metadata['signedUrl'] ?? false) === true) {
            return 'signed-url';
        }
        if (str_starts_with($payload['path'], '/__')) {
            return 'internal';
        }
        // Before JSON: a payload taking both is still what a plain form posts to.
        $consumes = $list('consumes');
        foreach ($consumes as $type) {
            if ($type === 'application/x-www-form-urlencoded' || $type === 'multipart/form-data') {
                return null;
            }
        }
        foreach ($consumes as $type) {
            if (str_contains($type, 'json')) {
                return 'json';
            }
        }
        $produces = $list('producesDeclared');
        if (($metadata['transport'] ?? null) === 'sse' || in_array('text/event-stream', $produces, true)) {
            return 'api';
        }
        $profiles = $list('renderProfile');
        if ($profiles !== []) {
            return in_array('html', $profiles, true) ? null : 'api';
        }
        if ($produces !== [] && !in_array('text/html', $produces, true)) {
            return 'api';
        }

        return preg_match('#\A/api(/|\z)#', $payload['path']) === 1 ? 'api' : null;
    }

    /**
     * A path with a file extension, or under a directory only files are
     * served from: the web server answers it, no route does.
     */
    private static function isAsset(string $href): bool
    {
        $path = (string) preg_replace('/[?#].*\z/s', '', $href);

        return preg_match('#\A/(?:assets|static|build|media|uploads|storage)/#', $path) === 1
            || preg_match('#\.[A-Za-z0-9]{1,5}\z#', basename($path)) === 1;
    }

    private static function shortName(string $fqcn): string
    {
        return substr($fqcn, (int) strrpos($fqcn, '\\') + (str_contains($fqcn, '\\') ? 1 : 0));
    }
}
