<?php

declare(strict_types=1);

namespace Semitexa\ProjectGraph\Tests\Integration;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\ProjectGraph\Application\Service\Findings\TestCode;
use Semitexa\ProjectGraph\Application\Service\Findings\UiFlowGapReport;
use Semitexa\ProjectGraph\Tests\Support\ExtractorCampaign;
use Semitexa\ProjectGraph\Tests\Support\UiFlowProject;

/**
 * The UI flow warnings (tk-ui-flow-pr1-projection): each rule fires once on
 * the gap planted for it, and says nothing where nobody expects a form.
 */
final class UiFlowGapReportTest extends TestCase
{
    use ExtractorCampaign;

    // verify:accept-test-change a_ui_entry_point_without_a_reason_accepts_nothing moved, unchanged, to InvalidUiEntryPointTest: a negative fixture lives in an Invalid* file, so the reference never shows it as the example (docs#166)

    /**
     * @template T of array<string, mixed>
     * @param list<T> $findings
     * @return list<T>
     */
    private static function ofRule(array $findings, string $rule): array
    {
        return array_values(array_filter($findings, static fn (array $finding): bool => $finding['rule'] === $rule));
    }

    #[Test]
    public function a_literal_link_to_no_route_is_one_finding_per_template_and_target(): void
    {
        $fixture = self::graphOf(UiFlowProject::withPosts());
        $report = (new UiFlowGapReport())->collect($fixture->storage);

        // The layout writes /nowhere twice and two pages render it: one place, one finding.
        $missing = self::ofRule($report['findings'], UiFlowGapReport::FORM_TO_MISSING_ROUTE);
        self::assertCount(1, $missing);
        self::assertSame(
            ['ui_flow', UiFlowProject::TEMPLATES . 'layout.html.twig:5', 'Shop', 'GET /nowhere', [5, 6]],
            [$missing[0]['kind'], $missing[0]['at'], $missing[0]['module'], $missing[0]['subject'], $missing[0]['lines'] ?? null],
        );
        self::assertStringContainsString('no route answers GET /nowhere', $missing[0]['detail']);
        self::assertSame(1, $report['summary']['by_rule'][UiFlowGapReport::FORM_TO_MISSING_ROUTE]);
    }

    #[Test]
    public function a_file_a_computed_target_and_a_matched_path_are_not_missing_routes(): void
    {
        $fixture = self::graphOf(UiFlowProject::withPosts());
        $report = (new UiFlowGapReport())->collect($fixture->storage);

        $subjects = array_column(self::ofRule($report['findings'], UiFlowGapReport::FORM_TO_MISSING_ROUTE), 'subject');
        self::assertSame(['GET /nowhere'], $subjects, 'the .pdf, {{ row.href }}, /users/7 and /uk/orders are not reported');
        // …while each of them was read: 10 ways, 5 of them to a route.
        self::assertSame(10, $report['summary']['ways']);
        self::assertSame(['exact' => 3, 'pattern' => 2, 'unresolved' => 5], $report['summary']['by_confidence']);
    }

    #[Test]
    public function a_page_post_no_form_reaches_is_one_finding(): void
    {
        $fixture = self::graphOf(UiFlowProject::withPosts());
        $report = (new UiFlowGapReport())->collect($fixture->storage);

        $orphans = self::ofRule($report['findings'], UiFlowGapReport::ORPHAN_POST);
        self::assertCount(1, $orphans);
        self::assertSame(
            ['ui_flow', 'src/modules/Shop/Application/Posts.php:9', 'Shop', 'POST /orders/archive'],
            [$orphans[0]['kind'], $orphans[0]['at'], $orphans[0]['module'], $orphans[0]['subject']],
        );
        self::assertStringContainsString('ArchiveOrdersPayload', $orphans[0]['detail']);
        self::assertSame(1, $report['summary']['by_rule'][UiFlowGapReport::ORPHAN_POST]);
    }

    #[Test]
    public function a_post_a_form_reaches_a_webhook_a_json_payload_a_signed_url_and_an_api_stay_silent(): void
    {
        $fixture = self::graphOf(UiFlowProject::withPosts());
        $report = (new UiFlowGapReport())->collect($fixture->storage);

        // Eight POST payloads: two declaring the form's own route (the shop's
        // and the base fixture's PlaceOrderPayload), the planted orphan, the
        // accepted one, and four nobody expects a form for, each for its own reason.
        self::assertSame(8, $report['summary']['post_payloads']);
        self::assertSame(2, $report['summary']['reached'], 'POST /orders is the target of the orders page form, whoever declares it');
        self::assertSame(['api' => 1, 'json' => 1, 'service' => 1, 'signed-url' => 1], $report['summary']['allowed']);
        self::assertSame(['POST /orders/archive'], array_column(self::ofRule($report['findings'], UiFlowGapReport::ORPHAN_POST), 'subject'));
    }

    #[Test]
    public function a_ui_entry_point_is_accepted_with_its_reason_not_warned_about(): void
    {
        $fixture = self::graphOf(UiFlowProject::withPosts());
        $report = (new UiFlowGapReport())->collect($fixture->storage);

        self::assertSame(
            [['POST /orders/import', UiFlowGapReport::ORPHAN_POST, 'Posted by the import script on the orders page.']],
            array_map(static fn (array $row): array => [$row['subject'], $row['rule'], $row['reason']], $report['accepted']),
        );
        // The fixture's planted orphan is still reported, so the findings list is
        // read and holds something: the accepted payload is absent from it.
        $subjects = array_column($report['findings'], 'subject');
        self::assertContains('POST /orders/archive', $subjects);
        self::assertNotContains('POST /orders/import', $subjects);
    }

    /**
     * A handler's redirect is a way too (ui-flow PR 3): a literal path no GET
     * route answers is one finding per handler and path, every line kept; a
     * path that matches, exactly or by pattern, is not; and a target the code
     * computes or sends off the application is not judged at all.
     */
    #[Test]
    public function a_redirect_to_a_literal_path_no_route_answers_is_one_finding_per_handler_and_path(): void
    {
        $handler = <<<'PHP'
            <?php
            namespace Campaign\Shop;

            use Semitexa\Core\Attribute\AsPayloadHandler;

            #[AsPayloadHandler(payload: CreateOrderPayload::class, resource: OrdersResource::class)]
            final class CreateOrderHandler
            {
                public function handle(object $payload, object $resource, string $returnTo, int $id): object
                {
                    if ($id === 0) {
                        return $resource->setRedirect('/gone?reason=' . rawurlencode('none'));
                    }
                    if ($id === 1) {
                        return $resource->setRedirect('/gone#top');
                    }
                    if ($id === 2) {
                        return $resource->setRedirect('/orders?created=1');
                    }
                    if ($id === 3) {
                        return $resource->setRedirect('/users/7');
                    }
                    if ($id === 4) {
                        return $resource->setRedirect('/users/' . $id);
                    }
                    if ($id === 5) {
                        return $resource->setRedirect('https://example.com/elsewhere');
                    }

                    return $resource->setRedirect($returnTo);
                }
            }
            PHP;
        $fixture = self::graphOf(UiFlowProject::pages() + ['src/modules/Shop/Application/CreateOrderHandler.php' => $handler]);

        $redirects = (new \Semitexa\ProjectGraph\Application\Service\UiFlow\UiFlowProjection($fixture->storage))->redirectEdges();
        self::assertSame(
            [['/gone?reason=', 12, null], ['/gone#top', 15, null], ['/orders?created=1', 18, 'GET /orders'], ['/users/7', 21, 'GET /users/{id}']],
            array_map(static fn (array $edge): array => [$edge['href'], $edge['line'], $edge['route']], $redirects),
            'the computed /users/ . $id, the other host and $returnTo are not drawn',
        );

        $report = (new UiFlowGapReport())->collect($fixture->storage);
        $missing = self::ofRule($report['findings'], UiFlowGapReport::REDIRECT_TO_MISSING_ROUTE);
        self::assertCount(1, $missing);
        self::assertSame(
            ['ui_flow', 'src/modules/Shop/Application/CreateOrderHandler.php:12', 'Shop', 'GET /gone', [12, 15]],
            [$missing[0]['kind'], $missing[0]['at'], $missing[0]['module'], $missing[0]['subject'], $missing[0]['lines'] ?? null],
        );
        self::assertStringContainsString('CreateOrderHandler redirects to /gone, and no route answers GET /gone', $missing[0]['detail']);
        self::assertSame(1, $report['summary']['by_rule'][UiFlowGapReport::REDIRECT_TO_MISSING_ROUTE]);
    }

    /**
     * Review of project-graph#48: a lower-case setredirect() is the same call,
     * a first-class callable `setRedirect(...)` is no redirect and spoils
     * nothing else in the file, each line keeps its own query even when two
     * lines share one, and two handlers of one file redirecting to one path
     * are two findings with two ids.
     */
    #[Test]
    public function redirects_survive_lower_case_callables_repeated_queries_and_two_handlers_in_one_file(): void
    {
        $lower = <<<'PHP'
            <?php
            namespace Campaign\Shop;

            #[\Semitexa\Core\Attribute\AsPayloadHandler(payload: UserPayload::class, resource: UserResource::class)]
            final class LowerCaseHandler
            {
                public function handle(object $resource): object
                {
                    if ($resource === null) {
                        return $resource->setRedirect(statusCode: 301, url: '/moved');
                    }

                    return $resource->setredirect('/lost');
                }
            }
            PHP;
        $two = <<<'PHP'
            <?php
            namespace Campaign\Shop;

            use Semitexa\Core\Attribute\AsPayloadHandler;

            #[AsPayloadHandler(payload: OrdersPayload::class, resource: OrdersResource::class)]
            final class FirstHandler
            {
                public function handle(object $resource, int $n): object
                {
                    $later = $resource->setRedirect(...);
                    if ($n === 1) {
                        return $resource->setRedirect('/gone?a=1');
                    }
                    if ($n === 2) {
                        return $resource->setRedirect('/gone?a=1');
                    }

                    return $resource->setRedirect('/gone?a=2');
                }
            }

            #[AsPayloadHandler(payload: CreateOrderPayload::class, resource: OrdersResource::class)]
            final class SecondHandler
            {
                public function handle(object $resource): object
                {
                    return $resource->setRedirect('/gone');
                }
            }
            PHP;
        $fixture = self::graphOf(UiFlowProject::pages() + [
            'src/modules/Shop/Application/LowerCaseHandler.php' => $lower,
            'src/modules/Shop/Application/TwoHandlers.php' => $two,
        ]);

        $redirects = (new \Semitexa\ProjectGraph\Application\Service\UiFlow\UiFlowProjection($fixture->storage))->redirectEdges();
        self::assertSame(
            ['/moved', '/lost', '/gone?a=1', '/gone?a=1', '/gone?a=2', '/gone'],
            array_map(static fn (array $edge): string => $edge['href'], $redirects),
            'the named url argument and the lower-case call are read, the callable is skipped, and each line keeps its own href',
        );

        $missing = self::ofRule((new UiFlowGapReport())->collect($fixture->storage)['findings'], UiFlowGapReport::REDIRECT_TO_MISSING_ROUTE);
        self::assertSame(
            ['GET /moved', 'GET /lost', 'GET /gone', 'GET /gone'],
            array_column($missing, 'subject'),
        );
        $ids = array_column($missing, 'id');
        self::assertCount(4, array_unique($ids), 'the two handlers of one file have two ids');
    }

    /** Review of project-graph#48: lines 9 and 10 of one handler, the finding points at 9. */
    #[Test]
    public function a_redirect_finding_points_at_its_first_line_by_number(): void
    {
        $handler = <<<'PHP'
            <?php
            namespace Campaign\Shop;

            #[\Semitexa\Core\Attribute\AsPayloadHandler(payload: UserPayload::class, resource: UserResource::class)]
            final class NineAndTenHandler
            {
                public function handle(object $resource, bool $a): object
                {
                    if ($a) { return $resource->setRedirect('/gone'); }
                    return $resource->setRedirect('/gone');
                }
            }
            PHP;
        $fixture = self::graphOf(UiFlowProject::pages() + ['src/modules/Shop/Application/NineAndTenHandler.php' => $handler]);

        $missing = self::ofRule((new UiFlowGapReport())->collect($fixture->storage)['findings'], UiFlowGapReport::REDIRECT_TO_MISSING_ROUTE);
        self::assertCount(1, $missing);
        self::assertSame(['src/modules/Shop/Application/NineAndTenHandler.php:9', [9, 10]], [$missing[0]['at'], $missing[0]['lines'] ?? null]);
    }

    /**
     * ui-flow PR 3: a component's form posts to the form action its props
     * name. A name with no #[AsFormSubmitAction] in the graph is a way the
     * graph cannot place, not a finding: a project's registry may register it
     * in code (UiPlayground does). A name the template computes is not guessed.
     */
    #[Test]
    public function a_component_form_posts_to_the_form_action_its_props_name(): void
    {
        $action = <<<'PHP'
            <?php
            namespace Campaign\Shop;

            use Semitexa\Core\Attribute\AsPayloadHandler;
            use Semitexa\PlatformUi\Attribute\AsFormSubmitAction;

            #[AsFormSubmitAction(name: 'shop.order.archive')]
            #[AsPayloadHandler(payload: ArchiveOrdersPayload::class, resource: OrdersResource::class)]
            final class ArchiveAction {}
            PHP;
        $template = "{{ component('platform.form', {title: 'Archive', submitAction: 'shop.order.archive'}, {content: fields}) }}\n"
            . "{{ component('platform.form', {submitAction: 'shop.order.ghost', showSubmit: true}) }}\n"
            . "{{ component('platform.form', {submitAction: action}) }}\n"
            . "{{ component('platform.form', {'submitAction': 'shop.order.ghost'}) }}\n"
            . "{{ component('platform.card', {title: 'submitAction'}) }}\n"
            . "{{ component('platform.card', {title: enabled ? submitAction : 'shop.order.ghost'}) }}\n"
            . "{{ component('platform.form', {submitAction: 'shop.order.archive'}|merge({submitAction: action})) }}\n"
            . "{{ component('platform.form', {submitAction: 'shop.order.archive', ...{submitAction: action}}) }}\n";
        $fixture = self::graphOf(UiFlowProject::withPosts() + [
            'src/modules/Shop/Application/ArchiveAction.php' => $action,
            UiFlowProject::TEMPLATES . 'pages/archive.html.twig' => $template,
        ]);

        $edges = (new \Semitexa\ProjectGraph\Application\Service\UiFlow\UiFlowProjection($fixture->storage))->actionEdges();
        self::assertSame(
            [['shop.order.archive', 1, 'exact', 'class:Campaign\\Shop\\ArchiveAction'], ['shop.order.ghost', 2, 'unresolved', null], ['shop.order.ghost', 4, 'unresolved', null]],
            array_map(static fn (array $edge): array => [$edge['href'], $edge['line'], $edge['confidence'], $edge['to']], $edges),
            'the computed name, the card title, a ternary in a value, and a hash a filter or a spread may rewrite, are not read as actions',
        );

        // Not a finding: the graph does not see an action registered in code.
        $report = (new UiFlowGapReport())->collect($fixture->storage);
        $subjects = array_column($report['findings'], 'subject');
        self::assertContains('GET /nowhere', $subjects, 'the report was read: the fixture plants that finding');
        self::assertNotContains('submitAction shop.order.ghost', $subjects);
    }

    /**
     * A form post is as often answered with a redirect or an acknowledgement
     * as with a page, so the answer does not make a payload an API; and a
     * payload that takes a form's own encoding is a form target even when it
     * takes JSON too.
     */
    #[Test]
    public function a_form_encoding_wins_over_json_and_an_answer_that_is_no_page_is_still_a_form_target(): void
    {
        $more = <<<'PHP'
            <?php
            namespace Campaign\Shop;

            use Semitexa\Core\Attribute\AsPublicPayload;

            final class AckResource {}

            #[AsPublicPayload(path: '/orders/upload', methods: ['POST'], consumes: ['application/json', 'multipart/form-data'], responseWith: AckResource::class)]
            final class UploadOrdersPayload {}

            #[AsPublicPayload(path: '/orders/subscribe', methods: ['POST'], responseWith: AckResource::class)]
            final class SubscribePayload {}

            #[AsPublicPayload(path: '/api/orders/bulk', methods: ['POST'], responseWith: AckResource::class)]
            final class BulkApiPayload {}
            PHP;
        $fixture = self::graphOf(UiFlowProject::withPosts() + ['src/modules/Shop/Application/More.php' => $more]);
        $report = (new UiFlowGapReport())->collect($fixture->storage);

        $orphans = array_column(self::ofRule($report['findings'], UiFlowGapReport::ORPHAN_POST), 'subject');
        sort($orphans);
        self::assertSame(['POST /orders/archive', 'POST /orders/subscribe', 'POST /orders/upload'], $orphans);
        self::assertSame(['api' => 2, 'json' => 1, 'service' => 1, 'signed-url' => 1], $report['summary']['allowed'], 'a path under /api/ is an API route');
    }

    /** A file extension makes a link a download; nothing static answers a POST. */
    #[Test]
    public function a_form_posting_to_a_path_that_looks_like_a_file_is_still_a_missing_route(): void
    {
        $export = '<form method="post" action="/exports/create.csv"><button>Export</button></form>' . "\n" . '<a href="/exports/last.csv">Last export</a>' . "\n";
        $fixture = self::graphOf(UiFlowProject::withPosts() + [UiFlowProject::TEMPLATES . 'export.html.twig' => $export]);
        $report = (new UiFlowGapReport())->collect($fixture->storage);

        $missing = array_column(self::ofRule($report['findings'], UiFlowGapReport::FORM_TO_MISSING_ROUTE), 'at', 'subject');
        self::assertSame(
            ['POST /exports/create.csv' => UiFlowProject::TEMPLATES . 'export.html.twig:1', 'GET /nowhere' => UiFlowProject::TEMPLATES . 'layout.html.twig:5'],
            $missing,
        );
    }

    /** A form in a test template is no way a visitor has: it reaches nothing, as its links report nothing. */
    #[Test]
    public function a_form_in_a_test_template_does_not_make_a_payload_reached(): void
    {
        $form = '<form method="post" action="/orders/archive"><button>Archive</button></form>' . "\n";
        $fixture = self::graphOf(UiFlowProject::withPosts() + ['tests/templates/archive.html.twig' => $form]);

        $judged = (new UiFlowGapReport())->collect($fixture->storage, null, TestCode::of($fixture->storage));
        self::assertSame(['POST /orders/archive'], array_column(self::ofRule($judged['findings'], UiFlowGapReport::ORPHAN_POST), 'subject'));
        self::assertSame([2, 1], [$judged['summary']['reached'], $judged['summary']['test_code_skipped']]);

        // Not told what test code is, the report takes the form for a real one.
        $naive = (new UiFlowGapReport())->collect($fixture->storage);
        self::assertSame([3, 0], [$naive['summary']['reached'], $naive['summary']['test_code_skipped']]);
    }

    /**
     * A UI action declared in test code is no button a visitor has: the
     * payload its class handles is not reached by it (project-graph#38
     * review). The attribute is read by name, so semitexa/platform-ui is
     * not needed to declare it.
     */
    #[Test]
    public function a_ui_action_in_test_code_does_not_make_a_payload_reached(): void
    {
        $action = <<<'PHP'
            <?php
            namespace Campaign\Shop\Tests;

            use Campaign\Shop\ArchiveOrdersPayload;
            use Campaign\Shop\OrdersResource;
            use Semitexa\Core\Attribute\AsPayloadHandler;
            use Semitexa\PlatformUi\Attribute\AsFormSubmitAction;

            #[AsFormSubmitAction(name: 'archive')]
            #[AsPayloadHandler(payload: ArchiveOrdersPayload::class, resource: OrdersResource::class)]
            final class ArchiveAction {}
            PHP;
        $fixture = self::graphOf(UiFlowProject::withPosts() + ['tests/Support/ArchiveAction.php' => $action]);
        self::assertTrue($fixture->hasEdge(\Semitexa\ProjectGraph\Application\Service\Graph\EdgeType::ImplementedBy, 'uiaction:form-submit:archive', 'class:Campaign\\Shop\\Tests\\ArchiveAction'), 'the action is in the graph');

        $judged = (new UiFlowGapReport())->collect($fixture->storage, null, TestCode::of($fixture->storage));
        self::assertSame(['POST /orders/archive'], array_column(self::ofRule($judged['findings'], UiFlowGapReport::ORPHAN_POST), 'subject'));
        self::assertSame([2, 1], [$judged['summary']['reached'], $judged['summary']['test_code_skipped']]);

        // Not told what test code is, the report takes the action for a real one.
        $naive = (new UiFlowGapReport())->collect($fixture->storage);
        self::assertSame([], self::ofRule($naive['findings'], UiFlowGapReport::ORPHAN_POST));
        self::assertSame([3, 0], [$naive['summary']['reached'], $naive['summary']['test_code_skipped']]);
    }

    #[Test]
    public function a_finding_keeps_its_id_in_another_directory_and_a_module_filter_keeps_only_its_own(): void
    {
        $blog = ['src/modules/Blog/Application/View/templates/post.html.twig' => '<a href="/blog/gone">Gone</a>' . "\n"];
        $elsewhere = self::graphOf(UiFlowProject::withPosts() + $blog);
        $fixture = self::graphOf(UiFlowProject::withPosts() + $blog);
        self::assertNotSame($elsewhere->root, $fixture->root);
        $first = (new UiFlowGapReport())->collect($elsewhere->storage);
        $second = (new UiFlowGapReport())->collect($fixture->storage, null, TestCode::of($fixture->storage));

        // Two copies of the project in two directories, as the container and
        // the host see one checkout: every finding of both rules keeps its id.
        $ids = array_column($second['findings'], 'id', 'subject');
        self::assertSame(array_column($first['findings'], 'id', 'subject'), $ids);
        self::assertSame(['GET /blog/gone', 'GET /nowhere', 'POST /orders/archive'], array_keys($ids));
        self::assertMatchesRegularExpression('/\Aui-orphan-post:[0-9a-f]{12}\z/', $ids['POST /orders/archive'] ?? '');
        self::assertMatchesRegularExpression('/\Aui-form-to-missing-route:[0-9a-f]{12}\z/', $ids['GET /nowhere'] ?? '');
        self::assertCount(3, array_unique($ids));

        $shop = (new UiFlowGapReport())->collect($fixture->storage, 'Shop');
        self::assertSame(['GET /nowhere', 'POST /orders/archive'], array_column($shop['findings'], 'subject'));
        $other = (new UiFlowGapReport())->collect($fixture->storage, 'Blog');
        self::assertSame([['GET /blog/gone'], 1, 0], [array_column($other['findings'], 'subject'), $other['summary']['ways'], $other['summary']['post_payloads']]);
    }

    /**
     * PR 3 of the UI flow graph: a page nothing leads to. Allowed: the home
     * page and the error pages; accepted with its reason: a #[UiEntryPoint]
     * page; silent: a module whose templates hold a computed link.
     *
     * @return array<string, string>
     */
    private static function blog(string $homeLinks): array
    {
        $templates = 'src/modules/Blog/Application/View/templates/pages/';
        $source = <<<'PHP'
            <?php
            namespace Campaign\Blog;

            use Semitexa\Core\Attribute\AsPublicPayload;
            use Semitexa\Core\Attribute\AsResource;
            use Semitexa\ProjectGraph\Attribute\UiEntryPoint;
            use Semitexa\Ssr\Application\Service\Http\Response\HtmlResponse;

            #[AsPublicPayload(path: '/', methods: ['GET'], responseWith: HomeResource::class)]
            final class HomePayload {}
            #[AsResource(template: '@Blog/pages/home.html.twig')]
            final class HomeResource extends HtmlResponse {}

            #[AsPublicPayload(path: '/blog', methods: ['GET'], responseWith: BlogResource::class)]
            final class BlogPayload {}
            #[AsResource(template: '@Blog/pages/blog.html.twig')]
            final class BlogResource extends HtmlResponse {}

            #[AsPublicPayload(path: '/blog/about', methods: ['GET'], responseWith: AboutResource::class)]
            final class AboutPayload {}
            #[AsResource(template: '@Blog/pages/about.html.twig')]
            final class AboutResource extends HtmlResponse {}

            #[UiEntryPoint(reason: 'Linked from the newsletter email.')]
            #[AsPublicPayload(path: '/blog/newsletter', methods: ['GET'], responseWith: NewsletterResource::class)]
            final class NewsletterPayload {}
            #[AsResource(template: '@Blog/pages/newsletter.html.twig')]
            final class NewsletterResource extends HtmlResponse {}

            #[AsPublicPayload(name: 'error.404', path: '/not-found', methods: ['GET'], responseWith: NotFoundResource::class)]
            final class NotFoundPayload {}
            #[AsResource(template: '@Blog/pages/not-found.html.twig')]
            final class NotFoundResource extends HtmlResponse {}
            PHP;

        return [
            $templates . 'home.html.twig' => $homeLinks . "\n",
            $templates . 'blog.html.twig' => "<p>Posts</p>\n",
            $templates . 'about.html.twig' => "<p>About</p>\n",
            $templates . 'newsletter.html.twig' => "<p>Subscribed</p>\n",
            $templates . 'not-found.html.twig' => "<p>Not found</p>\n",
            'src/modules/Blog/Application/Blog.php' => $source,
        ];
    }

    #[Test]
    public function a_page_nothing_leads_to_is_one_finding_and_the_home_error_and_entry_point_pages_are_not(): void
    {
        $fixture = self::graphOf(self::blog('<a href="/blog">Blog</a>'));
        $report = (new UiFlowGapReport())->collect($fixture->storage, 'Blog');

        $unreachable = self::ofRule($report['findings'], UiFlowGapReport::UNREACHABLE_PAGE);
        self::assertSame(['GET /blog/about'], array_column($unreachable, 'subject'), 'only the page no link reaches');
        self::assertStringEndsWith('src/modules/Blog/Application/Blog.php:19', $unreachable[0]['at'], 'the payload declaration');
        $accepted = self::ofRule($report['accepted'], UiFlowGapReport::UNREACHABLE_PAGE);
        self::assertSame(['GET /blog/newsletter'], array_column($accepted, 'subject'));
        self::assertSame('Linked from the newsletter email.', $accepted[0]['reason']);
        self::assertSame(['error-page' => 1, 'home' => 1], array_intersect_key($report['summary']['pages_allowed'], ['error-page' => 0, 'home' => 0]));
        self::assertSame(1, $report['summary']['by_rule'][UiFlowGapReport::UNREACHABLE_PAGE]);
    }

    /** Review of project-graph#50: a link in a test template is no way a visitor has to a page. */
    #[Test]
    public function a_link_in_a_test_template_does_not_make_a_page_reached(): void
    {
        $fixture = self::graphOf(self::blog('<a href="/blog">Blog</a>') + ['tests/templates/about.html.twig' => '<a href="/blog/about">About</a><a href="{{ row.href }}">Row</a>' . "\n"]);

        $judged = (new UiFlowGapReport())->collect($fixture->storage, null, TestCode::of($fixture->storage));
        self::assertSame(['GET /blog/about'], array_column(self::ofRule($judged['findings'], UiFlowGapReport::UNREACHABLE_PAGE), 'subject'));

        // Not told what test code is, the report takes the link for a real one.
        $naive = (new UiFlowGapReport())->collect($fixture->storage);
        self::assertSame([], array_column(self::ofRule($naive['findings'], UiFlowGapReport::UNREACHABLE_PAGE), 'subject'));
    }

    /** Review of project-graph#50: nor is a redirect in a test handler. */
    #[Test]
    public function a_redirect_in_a_test_handler_does_not_make_a_page_reached(): void
    {
        $handler = <<<'PHP'
            <?php
            namespace Campaign\Blog\Tests;

            use Campaign\Blog\BlogPayload;
            use Campaign\Blog\BlogResource;
            use Semitexa\Core\Attribute\AsPayloadHandler;

            #[AsPayloadHandler(payload: BlogPayload::class, resource: BlogResource::class)]
            final class AboutRedirectHandler
            {
                public function handle(object $resource): object
                {
                    return $resource->setRedirect('/blog/about');
                }
            }
            PHP;
        $fixture = self::graphOf(self::blog('<a href="/blog">Blog</a>') + ['tests/Support/AboutRedirectHandler.php' => $handler]);

        $judged = (new UiFlowGapReport())->collect($fixture->storage, null, TestCode::of($fixture->storage));
        self::assertSame(['GET /blog/about'], array_column(self::ofRule($judged['findings'], UiFlowGapReport::UNREACHABLE_PAGE), 'subject'));
        $naive = (new UiFlowGapReport())->collect($fixture->storage);
        self::assertSame([], array_column(self::ofRule($naive['findings'], UiFlowGapReport::UNREACHABLE_PAGE), 'subject'));
    }

    /** Review of project-graph#50: a named UI action reaches the payload its class handles, not only the class. */
    #[Test]
    public function a_page_whose_payload_a_named_ui_action_handles_is_reached(): void
    {
        $action = <<<'PHP'
            <?php
            namespace Campaign\Blog;

            use Semitexa\Core\Attribute\AsPayloadHandler;
            use Semitexa\PlatformUi\Attribute\AsFormSubmitAction;

            #[AsFormSubmitAction(name: 'blog.about')]
            #[AsPayloadHandler(payload: AboutPayload::class, resource: AboutResource::class)]
            final class AboutAction {}
            PHP;
        $fixture = self::graphOf(self::blog('<a href="/blog">Blog</a>') + ['src/modules/Blog/Application/AboutAction.php' => $action]);

        $report = (new UiFlowGapReport())->collect($fixture->storage, 'Blog');
        self::assertSame([], array_column(self::ofRule($report['findings'], UiFlowGapReport::UNREACHABLE_PAGE), 'subject'));
        self::assertSame(['GET /blog/newsletter'], array_column(self::ofRule($report['accepted'], UiFlowGapReport::UNREACHABLE_PAGE), 'subject'), 'the pages were judged');
    }

    /** Review of project-graph#50: pages that need no way in are not counted among the POST routes. */
    #[Test]
    public function the_pages_that_need_no_way_in_are_counted_apart_from_the_post_routes(): void
    {
        $fixture = self::graphOf(self::blog('<a href="/blog">Blog</a>'));
        $summary = (new UiFlowGapReport())->collect($fixture->storage, 'Blog')['summary'];

        self::assertSame([0, []], [$summary['post_payloads'], $summary['allowed']]);
        self::assertSame(['error-page' => 1, 'home' => 1], $summary['pages_allowed']);
    }

    #[Test]
    public function a_module_with_a_computed_link_is_silent_about_its_pages(): void
    {
        $fixture = self::graphOf(self::blog('<a href="/blog">Blog</a><a href="{{ post.href }}">A post</a>'));
        $report = (new UiFlowGapReport())->collect($fixture->storage, 'Blog');

        self::assertSame([], array_column(self::ofRule($report['findings'], UiFlowGapReport::UNREACHABLE_PAGE), 'subject'));
        self::assertSame(1, $report['summary']['pages_allowed']['computed-links'] ?? 0, '/blog/about, which the computed link may be');
        self::assertCount(1, self::ofRule($report['accepted'], UiFlowGapReport::UNREACHABLE_PAGE), 'an entry point is still listed with its reason');
    }
}
