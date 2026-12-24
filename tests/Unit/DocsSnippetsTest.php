<?php

declare(strict_types=1);

namespace PoliPage\Laravel\Tests\Unit;

use App\Http\Controllers\GuardedInvoiceController;
use App\Http\Controllers\InvoiceDocumentController;
use App\Services\InvoiceRenderer;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Foundation\Application;
use Illuminate\Routing\Router;
use PHPUnit\Framework\Attributes\DataProvider;
use PoliPage\Laravel\Tests\PointsSdkAtMockApi;
use PoliPage\Laravel\Tests\TestCase;
use PoliPage\PoliPage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The code the docs show: `example-app/snippets/`. The docs pages embed these
 * files and README.md links to them, so none of those pages keeps a PHP fence
 * of its own. Each snippet runs here, against a local mock API where it calls
 * Poli Page.
 */
final class DocsSnippetsTest extends TestCase
{
    use PointsSdkAtMockApi;

    private const REPOSITORY = __DIR__.'/../..';

    private const SNIPPETS = self::REPOSITORY.'/example-app/snippets';

    private const INVOICE = ['project' => 'billing', 'template' => 'invoice', 'data' => ['invoiceNumber' => 'INV-001']];

    private const PDF = '%PDF-1.4 bytes';

    /**
     * @param  Application  $app
     */
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        // The `web` group of the errors snippet's route encrypts its session cookie.
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
    }

    /**
     * @param  Router  $router
     */
    protected function defineRoutes($router): void
    {
        require self::SNIPPETS.'/routes/web.php';

        $router->get('/stored/{id}/pdf', [InvoiceDocumentController::class, 'pdf']);
        $router->get('/stored/{id}/preview', [InvoiceDocumentController::class, 'preview']);
        $router->get('/stored/{id}/download', [InvoiceDocumentController::class, 'download']);
        $router->get('/guarded/{id}', [GuardedInvoiceController::class, 'show'])->middleware('web');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function pages(): iterable
    {
        $docs = 'docs/src/content/docs/';
        foreach ([
            'README.md',
            $docs.'concepts/client-access.mdx',
            $docs.'concepts/configuration.mdx',
            $docs.'concepts/responses.mdx',
            $docs.'getting-started/quick-start.mdx',
            $docs.'production/errors.mdx',
        ] as $page) {
            yield $page => [$page];
        }
    }

    #[DataProvider('pages')]
    public function test_a_page_shows_example_app_files_instead_of_php_fences(string $page): void
    {
        $text = (string) file_get_contents(self::REPOSITORY.'/'.$page);

        self::assertDoesNotMatchRegularExpression('/^\s*(?:```|~~~)\s*(?:php|blade)\b/m', $text);
        // A link of the README, or a `?raw` import of a docs page.
        preg_match_all('#(?:github\.com/poli-page/laravel/blob/main/example-app|@example-app)/([\w./-]+\.php)#', $text, $shown);
        self::assertNotSame([], $shown[1], 'no file of the example app is shown');
        foreach ($shown[1] as $file) {
            self::assertFileExists(self::REPOSITORY.'/example-app/'.$file);
        }
    }

    /**
     * @return iterable<string, array{string, string, int, string, string, ?string, list<string|array<string, mixed>>}>
     */
    public static function snippetRoutes(): iterable
    {
        $rendered = '['.self::RENDERED.','.self::DOWNLOADED.']';
        $download = '/storage/doc_1.pdf';

        yield 'quick start' => [
            '/invoices/INV-001', $rendered, 200,
            'Content-Disposition', 'attachment; filename=invoice-INV-001.pdf', self::PDF,
            [self::INVOICE, $download],
        ];
        yield 'streamed PDF' => [
            '/stored/INV-001/pdf', $rendered, 200,
            'Content-Disposition', 'inline; filename=invoice-INV-001.pdf', self::PDF,
            [self::INVOICE, $download],
        ];
        yield 'HTML preview' => [
            '/stored/doc_1/preview',
            '[{"status": 200, "headers": {"content-type": "text/html", "x-document-page-count": "1"}, "text": "<h1>Invoice</h1>"}]',
            200, 'Content-Type', 'text/html; charset=utf-8', '<h1>Invoice</h1>',
            ['/v1/documents/doc_1/preview'],
        ];
        yield 'redirect to the stored document' => [
            '/stored/doc_1/download', '['.self::RENDERED.']', 302,
            'Location', '/storage/doc_1.pdf', null,
            ['/v1/documents/doc_1'],
        ];
    }

    /**
     * @param  non-empty-string  $value  how the header starts
     * @param  ?string  $body  null when the answer's body does not matter
     * @param  list<string|array<string, mixed>>  $sent  per request, its JSON body, or its path when it has none
     */
    #[DataProvider('snippetRoutes')]
    public function test_a_snippet_route_answers(
        string $uri,
        string $steps,
        int $status,
        string $header,
        string $value,
        ?string $body,
        array $sent,
    ): void {
        $mock = $this->pointSdkAt($steps);
        try {
            $response = $this->get($uri);
            $answered = $response->baseResponse instanceof StreamedResponse
                ? $response->streamedContent()
                : (string) $response->getContent();
        } finally {
            $recording = $mock->stop();
        }

        $response->assertStatus($status);
        // The presigned URL of the descriptor is on the mock's own origin.
        self::assertStringStartsWith(
            $header === 'Location' ? $mock->origin.$value : $value,
            (string) $response->headers->get($header),
        );
        if ($body !== null) {
            self::assertSame($body, $answered);
        }
        self::assertSame($sent, array_map(
            static fn (array $request): mixed => $request['json'] ?? $request['target'],
            $recording['requests'],
        ));
    }

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function guardedRenders(): iterable
    {
        $error = static fn (int $status, string $code): string => sprintf(
            '[{"status": %d, "json": {"code": "%s", "message": "Refused."}}]',
            $status,
            $code,
        );

        yield 'a rendered PDF' => ['['.self::RENDERED.','.self::DOWNLOADED.']', 200];
        yield 'authentication' => [$error(401, 'INVALID_API_KEY'), 500];
        yield 'rate limit' => [$error(429, 'RATE_LIMIT_EXCEEDED'), 503];
        yield 'rejected request' => [$error(400, 'VALIDATION_ERROR'), 302];
        yield 'network' => ['[{"fault": "drop"}]', 502];
        yield 'any other SDK error' => [$error(404, 'TEMPLATE_NOT_FOUND'), 500];
    }

    #[DataProvider('guardedRenders')]
    public function test_the_errors_snippet_answers_each_family(string $steps, int $status): void
    {
        $mock = $this->pointSdkAt($steps);
        try {
            $response = $this->get('/guarded/INV-001');
        } finally {
            $mock->stop();
        }

        $response->assertStatus($status);
        if ($status === 302) {
            $response->assertSessionHasErrors(['template' => 'Refused.']);
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function accessPaths(): iterable
    {
        yield 'constructor injection' => ['render'];
        yield 'facade' => ['renderWithFacade'];
    }

    #[DataProvider('accessPaths')]
    public function test_the_client_access_snippet_renders(string $method): void
    {
        $mock = $this->pointSdkAt('['.self::RENDERED.','.self::DOWNLOADED.']');
        try {
            $pdf = $this->app?->make(InvoiceRenderer::class)->{$method}('INV-001');
        } finally {
            $recording = $mock->stop();
        }

        self::assertSame(self::PDF, $pdf);
        self::assertSame(self::INVOICE, $recording['requests'][0]['json']);
    }

    public function test_the_client_access_snippet_gets_a_document_through_the_facade(): void
    {
        $mock = $this->pointSdkAt('['.self::RENDERED.']');
        try {
            $document = $this->app?->make(InvoiceRenderer::class)->find('doc_1');
        } finally {
            $recording = $mock->stop();
        }

        self::assertSame('doc_1', $document?->documentId);
        self::assertSame('/v1/documents/doc_1', $recording['requests'][0]['target']);
    }

    public function test_the_configuration_snippet_builds_the_client(): void
    {
        $snippet = require self::SNIPPETS.'/config/poli-page.php';
        $defaults = require self::REPOSITORY.'/config/poli-page.php';
        self::assertIsArray($snippet);
        self::assertIsArray($defaults);
        self::assertSame([], array_diff_key($snippet, $defaults), 'keys the package does not read');

        $app = $this->app;
        \assert($app !== null);
        $app->make(Repository::class)->set('poli-page', [...$snippet, 'api_key' => self::SANDBOX_API_KEY]);

        // The provider validates the config when it builds the client.
        self::assertInstanceOf(PoliPage::class, $app->make(PoliPage::class));
    }
}
