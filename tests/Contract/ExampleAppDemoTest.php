<?php

declare(strict_types=1);

namespace PoliPage\Laravel\Tests\Contract;

use Composer\Autoload\ClassLoader;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PoliPage\Laravel\Tests\TestCase;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use stdClass;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The demo routes of example-app/ take `project`, `template` and `name` (render
 * routes) or `shortSide` and `format` (thumbnails) from the query. A recording
 * stand-in for the Poli Page API sits behind the SDK, so each test reads what
 * input the SDK really sent. The demo kit (`public/poli-demo/`) and its manifest
 * (`public/demo-manifest.json`) are checked against the handlers and the stamp.
 */
final class ExampleAppDemoTest extends TestCase
{
    private const EXAMPLE_APP = __DIR__.'/../../example-app';

    private const DEFAULT_WIRE = ['project' => 'getting-started', 'template' => 'welcome', 'data' => ['name' => 'SDK Demo']];

    /** @var list<array{method: string, path: string, body: array<string, mixed>|null, raw: string}> */
    private array $apiCalls = [];

    private int $templateStatus = 200;

    private ?string $documentSha256 = 'abc123';

    private string $storage = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->apiCalls = [];
        $this->templateStatus = 200;
        $this->documentSha256 = 'abc123';
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        if ($this->storage !== '' && is_dir($this->storage)) {
            foreach (glob($this->storage.'/poli-page/*') ?: [] as $file) {
                unlink($file);
            }
            @rmdir($this->storage.'/poli-page');
            @rmdir($this->storage);
        }
    }

    /**
     * @param  Application  $app
     */
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        foreach (ClassLoader::getRegisteredLoaders() as $loader) {
            $loader->addPsr4('App\\', self::EXAMPLE_APP.'/app/');
            break;
        }
        $this->storage = sys_get_temp_dir().'/poli-demo-storage-'.bin2hex(random_bytes(6));
        mkdir($this->storage, 0o777, true);
        $app->useStoragePath($this->storage);

        $app->instance('demo.api', $this->fakeApi());
        $app['config']->set('poli-page.http_client', 'demo.api');
        $app['config']->set('poli-page.retries.max', 0);
    }

    protected function defineRoutes($router): void
    {
        require self::EXAMPLE_APP.'/routes/web.php';
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function renderRoutes(): iterable
    {
        yield 'GET /render/pdf' => ['GET', '/render/pdf'];
        yield 'GET /render/stream' => ['GET', '/render/stream'];
        yield 'POST /render/file' => ['POST', '/render/file'];
        yield 'POST /documents' => ['POST', '/documents'];
    }

    #[DataProvider('renderRoutes')]
    public function test_render_routes_without_parameters_keep_the_default_input(string $method, string $path): void
    {
        $this->send($method, $path)->assertSuccessful();

        self::assertSame(self::DEFAULT_WIRE, $this->renderBody());
    }

    #[DataProvider('renderRoutes')]
    public function test_render_routes_pass_project_template_and_name_to_the_sdk(string $method, string $path): void
    {
        $this->send($method, $path.'?project=acme&template=invoice&name=Ada')->assertSuccessful();

        self::assertSame(['project' => 'acme', 'template' => 'invoice', 'data' => ['name' => 'Ada']], $this->renderBody());
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>}>
     */
    public static function partialQueries(): iterable
    {
        yield 'name only' => ['name=Ada', ['data' => ['name' => 'Ada']]];
        yield 'template only' => ['template=invoice', ['template' => 'invoice']];
        yield 'project only' => ['project=acme', ['project' => 'acme']];
        yield 'blank values' => ['project=&template=&name=', []];
        yield 'array values' => ['project[]=a&template[]=b&name[]=c', []];
    }

    /**
     * @param  array<string, mixed>  $changed
     */
    #[DataProvider('partialQueries')]
    public function test_a_missing_or_blank_parameter_keeps_its_default(string $query, array $changed): void
    {
        $this->send('GET', '/render/pdf?'.$query)->assertSuccessful();

        self::assertSame(array_replace(self::DEFAULT_WIRE, $changed), $this->renderBody());
    }

    public function test_an_unknown_template_answers_the_template_not_found_payload(): void
    {
        $this->templateStatus = 404;

        $response = $this->send('GET', '/render/pdf?template=does-not-exist');

        $response->assertStatus(404);
        $response->assertJson(['code' => 'TEMPLATE_NOT_FOUND', 'status' => 404]);
        self::assertSame('does-not-exist', $this->renderBody()['template']);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unsetThumbnailQueries(): iterable
    {
        yield 'no parameters' => [''];
        yield 'blank values' => ['?shortSide=&format='];
    }

    #[DataProvider('unsetThumbnailQueries')]
    public function test_thumbnails_without_values_leave_the_options_to_the_api(string $query): void
    {
        $response = $this->send('GET', '/documents/doc_1/thumbnails'.$query);

        $response->assertSuccessful();
        $response->assertJsonCount(1);
        self::assertSame([], $this->thumbnailsBody());
        // Decoding reads `{}` and `[]` alike: the API takes an object.
        self::assertSame('{}', $this->apiCalls[0]['raw']);
    }

    public function test_thumbnails_pass_short_side_and_format_to_the_sdk(): void
    {
        $this->send('GET', '/documents/doc_1/thumbnails?shortSide=300&format=png')->assertSuccessful();

        self::assertSame(['thumbnails' => ['shortSide' => 300, 'format' => 'png']], $this->thumbnailsBody());
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>}>
     */
    public static function thumbnailOptions(): iterable
    {
        yield 'shortSide below the API bounds' => ['shortSide=-5&format=jpeg', ['shortSide' => -5, 'format' => 'jpeg']];
        yield 'shortSide above the API bounds' => ['shortSide=100000&format=webp', ['shortSide' => 100000, 'format' => 'webp']];
        yield 'shortSide only' => ['shortSide=300', ['shortSide' => 300]];
        yield 'format only' => ['format=png', ['format' => 'png']];
    }

    /**
     * @param  array<string, mixed>  $expected
     */
    #[DataProvider('thumbnailOptions')]
    public function test_thumbnails_pass_the_given_options_and_leave_the_bounds_to_the_api(string $query, array $expected): void
    {
        $this->send('GET', '/documents/doc_1/thumbnails?'.$query)->assertSuccessful();

        self::assertSame(['thumbnails' => $expected], $this->thumbnailsBody());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function invalidThumbnailQueries(): iterable
    {
        $integer = 'shortSide must be an integer';
        $format = 'format must be png, jpeg or webp';
        yield 'shortSide not a number' => ['shortSide=wide', $integer];
        yield 'shortSide not an integer' => ['shortSide=100.5', $integer];
        yield 'shortSide beyond a PHP integer' => ['shortSide=99999999999999999999', $integer];
        yield 'shortSide as array' => ['shortSide[]=100', $integer];
        yield 'unknown format' => ['format=gif', $format];
        yield 'format as array' => ['format[]=png', $format];
    }

    #[DataProvider('invalidThumbnailQueries')]
    public function test_thumbnails_reject_invalid_values_with_a_json_400(string $query, string $message): void
    {
        $response = $this->send('GET', '/documents/doc_1/thumbnails?'.$query);

        $response->assertStatus(400);
        $response->assertExactJson(['code' => 'VALIDATION_ERROR', 'message' => $message, 'requestId' => null, 'status' => 400]);
        self::assertSame([], $this->apiCalls, 'the SDK is not called');
    }

    public function test_the_root_answers_the_demo_kit_page(): void
    {
        $response = $this->send('GET', '/');

        $response->assertOk();
        $response->assertHeader('Content-Type', 'text/html; charset=utf-8');
        $file = $response->baseResponse;
        self::assertInstanceOf(BinaryFileResponse::class, $file);
        self::assertSame(realpath(self::EXAMPLE_APP.'/public/poli-demo/index.html'), $file->getFile()->getRealPath());
    }

    /**
     * @return iterable<string, array{?string}>
     */
    public static function redirectedAccepts(): iterable
    {
        yield 'no Accept header' => [null];
        yield 'a browser navigation' => ['text/html,application/xhtml+xml,*/*;q=0.8'];
    }

    #[DataProvider('redirectedAccepts')]
    public function test_getting_a_document_redirects_to_its_presigned_url(?string $accept): void
    {
        $this->call('GET', '/documents/doc_1', server: ['HTTP_ACCEPT' => $accept])
            ->assertRedirect('https://files.test/doc_1.pdf');
    }

    public function test_getting_a_document_answers_json_to_the_kits_fetch(): void
    {
        // What fetch() sends: the kit cannot follow the redirect across origins.
        $response = $this->call('GET', '/documents/doc_1', server: ['HTTP_ACCEPT' => '*/*']);

        $response->assertOk();
        $response->assertJson([
            'id' => 'doc_1',
            'documentId' => 'doc_1',
            'pageCount' => 1,
            'presignedPdfUrl' => 'https://files.test/doc_1.pdf',
            'expiresAt' => '2026-01-02T00:00:00Z',
        ]);
    }

    public function test_storing_a_document_answers_the_id_the_kit_reads(): void
    {
        $response = $this->send('POST', '/documents');

        $response->assertSuccessful();
        $response->assertJson(['id' => 'doc_1', 'documentId' => 'doc_1']);
        // No metadata stays a JSON object, as the API sends it.
        self::assertStringContainsString('"metadata":{}', (string) $response->getContent());
    }

    public function test_thumbnails_answer_the_image_bytes_under_data_for_the_kit(): void
    {
        $response = $this->send('GET', '/documents/doc_1/thumbnails');

        $response->assertSuccessful();
        $response->assertJsonPath('0.data', 'AAAA');
    }

    public function test_the_render_preview_route_answers_the_html_preview(): void
    {
        $response = $this->send('GET', '/render/preview');

        $response->assertOk();
        $response->assertHeader('Content-Type', 'text/html; charset=utf-8');
        self::assertSame('<div class="poli-page">SDK Demo</div>', $response->getContent());
        self::assertSame(self::DEFAULT_WIRE, $this->bodyOf('/v1/preview'));
    }

    public function test_the_render_preview_route_passes_project_template_and_name_to_the_sdk(): void
    {
        $this->send('GET', '/render/preview?project=acme&template=invoice&name=Ada')->assertOk();

        self::assertSame(['project' => 'acme', 'template' => 'invoice', 'data' => ['name' => 'Ada']], $this->bodyOf('/v1/preview'));
    }

    public function test_the_proof_route_answers_the_proof_and_its_jws_as_json(): void
    {
        $response = $this->send('GET', '/documents/doc_1/proof');

        $response->assertOk();
        $response->assertJsonPath('jws', 'aaa.bbb.ccc');
        $response->assertJsonPath('proof.document.id', 'doc_1');
        $response->assertJsonPath('proof.hashes.pdfSha256', 'abc123');
    }

    public function test_the_verify_route_verifies_the_hash_of_the_document(): void
    {
        $response = $this->send('GET', '/documents/doc_1/verify');

        $response->assertOk();
        $response->assertJsonPath('matches.0.documentId', 'doc_1');
        self::assertSame(['sha256' => 'abc123'], $this->bodyOf('/v1/integrity/verify'));
    }

    public function test_the_verify_route_answers_409_when_the_document_has_no_hash(): void
    {
        $this->documentSha256 = null;

        $response = $this->send('GET', '/documents/doc_1/verify');

        $response->assertStatus(409);
        $response->assertJson(['code' => 'DOCUMENT_HASH_UNAVAILABLE', 'status' => 409]);
        self::assertSame(['GET /v1/documents/doc_1'], array_map(static fn (array $c): string => $c['method'].' '.$c['path'], $this->apiCalls));
    }

    public function test_the_me_route_answers_the_identity_of_the_api_key(): void
    {
        $response = $this->send('GET', '/me');

        $response->assertOk();
        $response->assertJsonPath('auth.mode', 'api-key');
        $response->assertJsonPath('key.name', 'Billing service');
        $response->assertJsonPath('org.slug', 'acme');
    }

    public function test_the_manifest_names_the_framework_the_package_and_the_docs(): void
    {
        $manifest = self::manifest();

        self::assertSame('Laravel', $manifest['framework']);
        self::assertSame('poli-page/laravel', $manifest['package']);
        self::assertSame('https://poli-page.github.io/laravel/', $manifest['docs']);
    }

    public function test_the_manifest_lists_whoami_under_identity(): void
    {
        self::assertSame('Identity', array_column(self::manifest()['calls'], 'group', 'id')['whoami']);
    }

    public function test_the_manifest_version_is_the_pinned_package_version(): void
    {
        $composer = json_decode((string) file_get_contents(self::EXAMPLE_APP.'/composer.json'), true, flags: JSON_THROW_ON_ERROR);

        self::assertSame($composer['repositories'][0]['options']['versions']['poli-page/laravel'], self::manifest()['version']);
    }

    public function test_the_manifest_lists_one_call_per_route_of_the_app(): void
    {
        $routes = [];
        foreach (Route::getRoutes()->getRoutes() as $route) {
            // Laravel 12 adds the local disk's `storage/{path}` routes: not the app's own.
            if (str_starts_with($route->uri(), 'storage/')) {
                continue;
            }
            foreach (array_diff($route->methods(), ['HEAD']) as $method) {
                $routes[] = $method.' /'.ltrim($route->uri(), '/');
            }
        }
        $routes = array_values(array_diff($routes, ['GET /']));
        $listed = array_map(static fn (array $call): string => $call['method'].' '.$call['route'], self::manifest()['calls']);

        self::assertEqualsCanonicalizing($routes, $listed);
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function manifestCalls(): iterable
    {
        foreach (self::manifest()['calls'] as $call) {
            yield $call['id'] => [$call];
        }
    }

    /**
     * @param  array<string, mixed>  $call
     */
    #[DataProvider('manifestCalls')]
    public function test_the_code_of_a_call_is_found_verbatim_in_the_handlers(array $call): void
    {
        $sources = '';
        foreach (glob(self::EXAMPLE_APP.'/app/Http/Controllers/*.php') ?: [] as $file) {
            $sources .= ' '.file_get_contents($file);
        }

        self::assertNotSame('', self::squash($call['code']), $call['id'].' has code');
        self::assertStringContainsString(self::squash($call['code']), self::squash($sources));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function stampedFiles(): iterable
    {
        $stamp = json_decode((string) file_get_contents(self::EXAMPLE_APP.'/public/poli-demo/STAMP.json'), true, flags: JSON_THROW_ON_ERROR);
        foreach ($stamp['files'] as $file => $sha256) {
            yield $file => [$file, $sha256];
        }
    }

    #[DataProvider('stampedFiles')]
    public function test_a_vendored_kit_file_matches_its_stamp(string $file, string $sha256): void
    {
        self::assertSame($sha256, hash_file('sha256', self::EXAMPLE_APP.'/public/poli-demo/'.$file));
    }

    /**
     * @return array{framework: string, package: string, version: string, docs: string, calls: list<array<string, mixed>>}
     */
    private static function manifest(): array
    {
        return json_decode((string) file_get_contents(self::EXAMPLE_APP.'/public/demo-manifest.json'), true, flags: JSON_THROW_ON_ERROR);
    }

    private static function squash(string $text): string
    {
        return trim((string) preg_replace('/\s+/', ' ', $text));
    }

    /**
     * @return TestResponse<\Symfony\Component\HttpFoundation\Response>
     */
    private function send(string $method, string $uri): TestResponse
    {
        $response = $this->call($method, $uri);
        if ($response->baseResponse instanceof StreamedResponse) {
            $response->streamedContent();
        }

        return $response;
    }

    /**
     * @return array<string, mixed>
     */
    private function renderBody(): array
    {
        return $this->bodyOf('/v1/render');
    }

    /**
     * @return array<string, mixed>
     */
    private function thumbnailsBody(): array
    {
        return $this->bodyOf('/v1/documents/doc_1/thumbnails');
    }

    /**
     * @return array<string, mixed>
     */
    private function bodyOf(string $path): array
    {
        $calls = array_values(array_filter($this->apiCalls, static fn (array $call): bool => $call['method'] === 'POST' && $call['path'] === $path));
        self::assertCount(1, $calls, 'POST '.$path.' calls');

        return $calls[0]['body'] ?? throw new RuntimeException('no body');
    }

    private function fakeApi(): ClientInterface
    {
        return new class($this) implements ClientInterface
        {
            public function __construct(private readonly ExampleAppDemoTest $test) {}

            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                return $this->test->answer($request);
            }
        };
    }

    /**
     * @internal called by the stand-in API
     */
    public function answer(RequestInterface $request): ResponseInterface
    {
        $path = $request->getUri()->getPath();
        $raw = (string) $request->getBody();
        $decoded = $raw === '' ? null : json_decode($raw, true);
        $this->apiCalls[] = ['method' => $request->getMethod(), 'path' => $path, 'body' => is_array($decoded) ? $decoded : null, 'raw' => $raw];
        $json = ['Content-Type' => 'application/json'];

        if ($path === '/v1/preview') {
            return new Response(200, ['Content-Type' => 'text/html; charset=utf-8', 'X-Document-Page-Count' => '1'], '<div class="poli-page">SDK Demo</div>');
        }
        if ($path === '/v1/documents/doc_1/proof') {
            return new Response(200, $json, (string) json_encode([
                'jws' => 'aaa.bbb.ccc',
                'proof' => [
                    'iss' => 'https://api.poli.page', 'iat' => 1796380000, 'type' => 'poli-page.document-proof', 'version' => 1,
                    'document' => [
                        'id' => 'doc_1', 'organizationId' => 'org_1', 'projectId' => null, 'projectSlug' => 'getting-started',
                        'templateSlug' => 'welcome', 'environment' => 'sandbox', 'createdAt' => '2026-01-01T00:00:00Z',
                        'pageCount' => 1, 'sizeBytes' => 8, 'format' => 'A4', 'state' => 'available',
                    ],
                    'hashes' => ['pdfSha256' => 'abc123', 'dataSha256' => null, 'bundleHash' => null],
                    'engineVersion' => null,
                ],
            ]));
        }
        if ($path === '/v1/integrity/verify') {
            return new Response(200, $json, (string) json_encode(['matches' => [
                ['documentId' => 'doc_1', 'projectSlug' => 'getting-started', 'templateSlug' => 'welcome', 'environment' => 'sandbox', 'createdAt' => '2026-01-01T00:00:00Z', 'state' => 'available'],
            ]]));
        }
        if ($path === '/v1/me') {
            return new Response(200, $json, (string) json_encode([
                'auth' => ['mode' => 'api-key', 'keyType' => 'standard', 'environment' => 'sandbox', 'role' => null, 'expiresAt' => null, 'projects' => null, 'serviceAccount' => null],
                'key' => ['id' => 'key_1', 'name' => 'Billing service', 'prefix' => 'pp_sandbox_', 'preview' => 'pp_sandbox_3f9a...d7e8', 'createdAt' => '2026-01-01T00:00:00Z', 'lastUsedAt' => null],
                'org' => ['id' => 'org_1', 'slug' => 'acme', 'name' => 'Acme', 'tier' => 'pro', 'lifecycleStatus' => 'active'],
            ]));
        }
        if ($path === '/v1/render' || $path === '/v1/documents/doc_1') {
            if ($path === '/v1/render' && $this->templateStatus === 404) {
                return new Response(404, $json, (string) json_encode(['code' => 'TEMPLATE_NOT_FOUND', 'message' => 'Template not found']));
            }

            return new Response(200, $json, (string) json_encode([
                'documentId' => 'doc_1', 'organizationId' => 'org_1', 'projectId' => null, 'projectSlug' => 'getting-started',
                'templateId' => null, 'templateSlug' => 'welcome', 'environment' => 'sandbox', 'apiKeyId' => null,
                'format' => 'A4', 'orientation' => 'portrait', 'locale' => null, 'pageCount' => 1, 'sizeBytes' => 8,
                'createdAt' => '2026-01-01T00:00:00Z', 'metadata' => new stdClass,
                'presignedPdfUrl' => 'https://files.test/doc_1.pdf', 'expiresAt' => '2026-01-02T00:00:00Z',
                'sha256' => $this->documentSha256,
            ]));
        }
        if ($path === '/v1/documents/doc_1/thumbnails') {
            return new Response(200, $json, (string) json_encode(['thumbnails' => [
                ['page' => 1, 'width' => 300, 'height' => 424, 'contentType' => 'image/png', 'data' => 'AAAA'],
            ]]));
        }

        return new Response(200, ['Content-Type' => 'application/pdf'], '%PDF-1.7');
    }
}
