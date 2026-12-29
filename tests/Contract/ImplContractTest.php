<?php

declare(strict_types=1);

namespace PoliPage\Laravel\Tests\Contract;

use Composer\Autoload\ClassLoader;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Sleep;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\SkippedTest;
use PoliPage\Laravel\Tests\RestoresGlobalHandlers;
use RuntimeException;
use stdClass;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * Runs the `impl` cases of the API contract (poli-page/api-contract, file at
 * env POLI_CONTRACT) against the example app in example-app/: its
 * bootstrap/app.php, routes and controllers, with this package registered
 * the way Composer's package discovery registers it. Per case, a local mock
 * API answers the case's `responses`, the app's SDK points at it through the
 * `poli-page.base_url` config, the request goes through Laravel's test
 * client, and the app's answer and the SDK's requests are compared with
 * `expect`. The SDK keeps its default retry settings.
 *
 * Every impl case must pass: `test_every_impl_case_passed` compares the ids
 * that passed with the contract's. Without POLI_CONTRACT the tests fail.
 *
 * The contract mirror's shared `check-consumer.py`, downloaded at the commit
 * api-contract.pin names, checks the example app's demo manifest against the
 * contract's `implDemo` (`manifest`), and that README.md and the docs site name
 * every `implDemo` route, with a CHANGELOG entry when the pin moved since the
 * last release (`docs`): that needs python3, git and network access.
 */
final class ImplContractTest extends TestCase
{
    use RestoresGlobalHandlers;

    private const REPOSITORY = __DIR__.'/../..';

    private const REPOSITORY_URL = 'https://github.com/poli-page/laravel';

    private const EXAMPLE_APP = self::REPOSITORY.'/example-app';

    private const FORMAT_VERSION = 6;

    private const API_KEY = 'pp_sandbox_0123456789abcdef0123456789abcdef';

    private const UUID_V4 = '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/';

    private const REQUEST_FIELDS = ['method', 'path'];

    private const EXPECT_FIELDS = ['status', 'location', 'contentType', 'json', 'text', 'base64', 'requests'];

    /** An `expect` compares at most one of these with the body. */
    private const BODY_FIELDS = ['json', 'text', 'base64'];

    private const EXPECTED_REQUEST_FIELDS = ['method', 'path', 'auth', 'idempotencyKey', 'json'];

    /** @var array<string, array{assoc: array<string, mixed>, responses: list<mixed>}>|null */
    private static ?array $cases = null;

    /** @var list<string> the ids of the impl cases that passed */
    private static array $passed = [];

    private ?string $tempDir = null;

    /**
     * @return iterable<string, array{string}>
     */
    public static function implCases(): iterable
    {
        try {
            $ids = array_keys(self::contract());
        } catch (Throwable) {
            // The test reports why: a missing POLI_CONTRACT, or an invalid contract.
            yield 'contract.json' => [''];

            return;
        }
        foreach ($ids as $id) {
            yield $id => [$id];
        }
    }

    #[DataProvider('implCases')]
    public function test_impl_case(string $id): void
    {
        $case = self::contract()[$id] ?? throw new RuntimeException('No impl case '.$id);

        $this->runCase($case['assoc'], $case['responses']);

        self::$passed[] = $id;
    }

    /**
     * Declared after the case tests, which PHPUnit runs first: a case that
     * failed, was skipped or was never yielded fails here.
     */
    public function test_every_impl_case_passed(): void
    {
        self::assertEveryCasePassed(array_keys(self::contract()), self::$passed);
    }

    public function test_an_incomplete_run_fails_the_passed_id_check(): void
    {
        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('passed case ids');

        self::assertEveryCasePassed(['impl.a', 'impl.b'], ['impl.a']);
    }

    public function test_a_missing_contract_fails(): void
    {
        $path = getenv('POLI_CONTRACT');
        putenv('POLI_CONTRACT');
        $thrown = null;
        try {
            self::contract();
        } catch (Throwable $e) {
            $thrown = $e;
        } finally {
            if ($path !== false) {
                putenv('POLI_CONTRACT='.$path);
            }
        }

        self::assertInstanceOf(AssertionFailedError::class, $thrown);
        self::assertNotInstanceOf(SkippedTest::class, $thrown);
        self::assertStringContainsString('POLI_CONTRACT is not set', $thrown->getMessage());
    }

    /**
     * @return iterable<string, array{list<array{call: string, method: string, route: string}>, int, string}>
     */
    public static function demoManifests(): iterable
    {
        yield 'the committed calls' => [[], 0, ''];
        yield 'an extra demo route' => [
            [['call' => 'render->pdf()', 'method' => 'GET', 'route' => '/render/extra']],
            1,
            'not in the contract: render->pdf() GET /render/extra',
        ];
    }

    /**
     * @param  list<array{call: string, method: string, route: string}>  $added
     */
    #[DataProvider('demoManifests')]
    public function test_the_demo_manifest_lists_the_contracts_demo_routes(array $added, int $exitCode, string $problem): void
    {
        $manifest = json_decode((string) file_get_contents(self::EXAMPLE_APP.'/public/demo-manifest.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($manifest);
        $manifest['calls'] = [...self::list($manifest['calls'] ?? null, 'calls'), ...$added];
        $path = $this->tempDir.'/demo-manifest.json';
        file_put_contents($path, json_encode($manifest, JSON_THROW_ON_ERROR));

        self::contract();
        $result = self::checkConsumer(['manifest', $path]);

        $output = $result->output().$result->errorOutput();
        self::assertSame($exitCode, $result->exitCode(), $output);
        self::assertStringContainsString($problem, $output);
    }

    public function test_the_readme_and_the_docs_name_every_demo_route(): void
    {
        self::contract();

        $result = self::checkConsumer(['docs'], ['GIT_DIR' => $this->releaseHistory()]);

        self::assertSame('', $result->output(), $result->errorOutput());
        self::assertSame(0, $result->exitCode(), $result->errorOutput());
    }

    public function test_an_undocumented_demo_route_fails_the_docs_check(): void
    {
        self::contract();
        $contract = self::object(json_decode((string) file_get_contents((string) getenv('POLI_CONTRACT')), true, 512, JSON_THROW_ON_ERROR), 'contract');
        $contract['implDemo'] = [
            ...self::object($contract['implDemo'] ?? null, 'implDemo'),
            'left.behind' => ['method' => 'GET', 'path' => '/left/behind'],
        ];
        $path = $this->tempDir.'/contract.json';
        file_put_contents($path, json_encode($contract, JSON_THROW_ON_ERROR));
        $commit = strtok((string) file_get_contents(self::REPOSITORY.'/api-contract.pin'), ' ');

        $result = self::checkConsumer(['docs'], ['POLI_CONTRACT' => $path, 'GIT_DIR' => $this->releaseHistory()]);

        // The extended copy is itself refused: `docs` wants the pinned contract.
        self::assertSame(
            "README.md: GET /left/behind is not documented\n"
            ."docs/src/content/docs: GET /left/behind is not documented\n"
            ."{$path} is not the contract.json of poli-page/api-contract at {$commit}\n",
            $result->output(),
            $result->errorOutput(),
        );
        self::assertSame(1, $result->exitCode(), $result->errorOutput());
    }

    public function test_the_sdk_pin_and_the_contract_pin_name_the_same_contract(): void
    {
        $result = self::checkConsumer(['pins', '--sdk', 'poli-page/sdk-php']);

        self::assertSame('', $result->output(), $result->errorOutput());
        self::assertSame(0, $result->exitCode(), $result->errorOutput());
    }

    public function test_the_check_script_download_outlasts_a_short_outage(): void
    {
        Sleep::fake();
        Http::fakeSequence('raw.githubusercontent.com/*')
            ->pushStatus(503)
            ->pushStatus(503)
            ->pushStatus(503)
            ->pushStatus(503)
            ->push('print("downloaded")');

        $result = self::checkConsumer([]);

        self::assertSame("downloaded\n", $result->output(), $result->errorOutput());
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string, string}>
     */
    public static function wrongBodies(): iterable
    {
        yield 'another text' => [['text' => '<p>a</p>'], '<p>b</p>', 'text'];
        yield 'other bytes' => [['base64' => base64_encode('%PDF-a')], '%PDF-b', 'base64'];
        yield 'two expected bodies' => [['text' => '{}', 'json' => []], '{}', 'more than one body'];
    }

    /**
     * @param  array<string, mixed>  $expect
     */
    #[DataProvider('wrongBodies')]
    public function test_a_wrong_body_fails(array $expect, string $body, string $message): void
    {
        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage($message);

        self::assertBody($expect, $body, '');
    }

    /**
     * @param  array<string, mixed>  $case
     * @param  list<mixed>  $responses
     */
    private function runCase(array $case, array $responses): void
    {
        $mock = new MockServer($responses);
        try {
            $config = $this->app->make(Repository::class);
            // The contract's error cases go through the package's error handler.
            self::assertTrue((bool) $config->get('poli-page.error_handler', true), 'The example app turns off the error handler (poli-page.error_handler); the contract needs it on');
            $config->set('poli-page.api_key', self::API_KEY);
            $config->set('poli-page.base_url', $mock->origin);

            $request = self::object(self::substitute($case['request'] ?? null, $mock->origin), 'request');
            self::onlyFields($request, self::REQUEST_FIELDS, 'request');
            $response = $this->call(self::string($request['method'] ?? null, 'request.method'), self::string($request['path'] ?? null, 'request.path'));
        } finally {
            $recording = $mock->stop();
        }

        self::assertSame([], $recording['problems'], 'The mock server could not answer as the case says');
        $expect = self::object(self::substitute($case['expect'] ?? null, $mock->origin), 'expect');
        self::onlyFields($expect, self::EXPECT_FIELDS, 'expect');
        $body = self::body($response);
        $context = sprintf("\nAnswer: %d %s\n%s", $response->getStatusCode(), (string) $response->headers->get('Content-Type'), substr($body, 0, 2000));

        self::assertSame($expect['status'] ?? null, $response->getStatusCode(), 'status'.$context);
        if (array_key_exists('location', $expect)) {
            self::assertSame($expect['location'], $response->headers->get('Location'), 'location'.$context);
        }
        if (array_key_exists('contentType', $expect)) {
            $mediaType = strtolower(trim(explode(';', (string) $response->headers->get('Content-Type'))[0]));
            self::assertSame($expect['contentType'], $mediaType, 'contentType'.$context);
        }
        self::assertBody($expect, $body, $context);
        if (array_key_exists('requests', $expect)) {
            $this->assertRequests(self::list($expect['requests'], 'expect.requests'), $recording['requests']);
        }
    }

    /**
     * Runs the script from the repository's root; it reads the contract from the
     * POLI_CONTRACT it inherits, unless `$env` names another.
     *
     * @param  list<string>  $arguments
     * @param  array<string, string>  $env
     */
    private static function checkConsumer(array $arguments, array $env = []): ProcessResult
    {
        $commit = strtok((string) file_get_contents(self::REPOSITORY.'/api-contract.pin'), ' ');
        // Backs off for a minute: raw.githubusercontent.com answers 503 now and then.
        $script = Http::retry([1000, 2000, 4000, 8000, 16000, 32000])
            ->get(sprintf('https://raw.githubusercontent.com/poli-page/api-contract/%s/check-consumer.py', $commit))
            ->throw()
            ->body();

        return Process::path(self::REPOSITORY)->env($env)->input($script)->run(['python3', '-I', '-', ...$arguments]);
    }

    /**
     * The git directory `check-consumer.py docs` reads the release tags from: the
     * repository's own, unless it is shallow, as CI's checkout is; then that of a
     * full clone.
     */
    private function releaseHistory(): string
    {
        $answer = Process::path(self::REPOSITORY)->run(['git', 'rev-parse', '--is-shallow-repository', '--absolute-git-dir'])->throw()->output();
        [$shallow, $gitDir] = explode("\n", trim($answer));
        if ($shallow === 'false') {
            return $gitDir;
        }
        $clone = $this->tempDir.'/history';
        Process::timeout(120)->run(['git', 'clone', '--quiet', '--no-checkout', self::REPOSITORY_URL, $clone])->throw();

        return $clone.'/.git';
    }

    /**
     * @param  list<string>  $ids
     * @param  list<string>  $passed
     */
    private static function assertEveryCasePassed(array $ids, array $passed): void
    {
        sort($ids);
        sort($passed);
        self::assertSame($ids, $passed, 'passed case ids');
    }

    /**
     * @param  array<string, mixed>  $expect
     */
    private static function assertBody(array $expect, string $body, string $context): void
    {
        self::assertLessThanOrEqual(1, count(array_intersect(array_keys($expect), self::BODY_FIELDS)), 'expect has more than one body'.$context);
        if (array_key_exists('json', $expect)) {
            $json = json_decode($body, true);
            self::assertSame(json_last_error(), JSON_ERROR_NONE, 'json: the body is not JSON'.$context);
            self::assertSame(self::sortKeys($expect['json']), self::sortKeys($json), 'json'.$context);
        }
        if (array_key_exists('text', $expect)) {
            self::assertSame($expect['text'], $body, 'text'.$context);
        }
        if (array_key_exists('base64', $expect)) {
            self::assertSame($expect['base64'], base64_encode($body), 'base64'.$context);
        }
    }

    /**
     * @param  list<mixed>  $expected
     * @param  list<array{method: string, target: string, authorization: ?string, idempotencyKey: ?string, json: mixed}>  $actual
     */
    private function assertRequests(array $expected, array $actual): void
    {
        $seen = array_map(static fn (array $r): string => $r['method'].' '.$r['target'], $actual);
        self::assertCount(count($expected), $actual, 'requests the SDK sent: '.implode(', ', $seen));

        /** @var array<string, string> $stableKeys method and path => the key of the call's first attempt */
        $stableKeys = [];
        foreach ($expected as $index => $item) {
            $want = self::object($item, 'expect.requests['.$index.']');
            self::onlyFields($want, self::EXPECTED_REQUEST_FIELDS, 'expect.requests['.$index.']');
            $got = $actual[$index];
            $label = sprintf('request %d (%s %s)', $index + 1, $got['method'], $got['target']);

            self::assertSame($want['method'] ?? null, $got['method'], $label.': method');
            self::assertSame($want['path'] ?? null, $got['target'], $label.': path');

            match ($want['auth'] ?? null) {
                'bearer' => self::assertSame('Bearer '.self::API_KEY, $got['authorization'], $label.': Authorization'),
                'none' => self::assertNull($got['authorization'], $label.': no Authorization header'),
                default => self::fail($label.': unknown auth '.json_encode($want['auth'] ?? null)),
            };

            if (array_key_exists('json', $want)) {
                self::assertSame(self::sortKeys($want['json']), self::sortKeys($got['json']), $label.': JSON body');
            }

            $key = $got['idempotencyKey'];
            switch ($want['idempotencyKey'] ?? null) {
                case 'stable':
                    self::assertIsString($key, $label.': Idempotency-Key is missing');
                    self::assertMatchesRegularExpression(self::UUID_V4, $key, $label.': Idempotency-Key is not a lowercase UUID v4');
                    $call = $got['method'].' '.$got['target'];
                    $stableKeys[$call] ??= $key;
                    self::assertSame($stableKeys[$call], $key, $label.': Idempotency-Key changed between attempts');
                    break;
                case 'absent':
                    self::assertNull($key, $label.': Idempotency-Key must be absent');
                    break;
                default:
                    self::fail($label.': unknown idempotencyKey '.json_encode($want['idempotencyKey'] ?? null));
            }
        }
    }

    public function createApplication(): Application
    {
        $this->tempDir = self::makeTempDir();
        // Package discovery, as Composer records it from this package's composer.json.
        file_put_contents(
            $this->tempDir.'/bootstrap/cache/packages.php',
            '<?php return '.var_export(self::discoveredPackages(), true).';',
        );
        self::autoloadExampleApp();

        $app = require self::EXAMPLE_APP.'/bootstrap/app.php';
        if (! $app instanceof Application) {
            throw new RuntimeException('example-app/bootstrap/app.php did not return an Application');
        }
        // The caches, logs and .env of the run stay out of example-app/.
        $app->useBootstrapPath($this->tempDir.'/bootstrap');
        $app->useStoragePath($this->tempDir.'/storage');
        $app->useEnvironmentPath($this->tempDir);
        $app->make(Kernel::class)->bootstrap();

        return $app;
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        if ($this->tempDir !== null) {
            self::removeDir($this->tempDir);
            $this->tempDir = null;
        }
    }

    /**
     * @return array<string, array{assoc: array<string, mixed>, responses: list<mixed>}>
     */
    private static function contract(): array
    {
        $path = getenv('POLI_CONTRACT');
        if ($path === false || $path === '') {
            self::fail('POLI_CONTRACT is not set: point it at the contract.json of the poli-page/api-contract commit that api-contract.pin names');
        }

        return self::$cases ??= self::readContract($path);
    }

    /**
     * @return array<string, array{assoc: array<string, mixed>, responses: list<mixed>}>
     */
    private static function readContract(string $path): array
    {
        $text = @file_get_contents($path);
        if ($text === false) {
            throw new RuntimeException(sprintf('POLI_CONTRACT=%s cannot be read', $path));
        }
        $assoc = json_decode($text, true, 512, JSON_THROW_ON_ERROR);
        // Decoded again with objects, so the mock answers a JSON `{}` as `{}`.
        $objects = json_decode($text, false, 512, JSON_THROW_ON_ERROR);
        if (! is_array($assoc) || ! $objects instanceof stdClass) {
            throw new RuntimeException('contract.json is not an object');
        }
        if (($assoc['formatVersion'] ?? null) !== self::FORMAT_VERSION) {
            throw new RuntimeException(sprintf(
                'contract.json formatVersion %s is not supported (this test reads format %d)',
                json_encode($assoc['formatVersion'] ?? null),
                self::FORMAT_VERSION,
            ));
        }
        $cases = self::list($assoc['cases'] ?? null, 'cases');
        $caseObjects = self::list($objects->cases ?? null, 'cases');

        $impl = [];
        foreach ($cases as $index => $raw) {
            $case = self::object($raw, sprintf('cases[%d]', $index));
            $kind = $case['kind'] ?? null;
            if ($kind === 'sdk') {
                continue;
            }
            if ($kind !== 'impl') {
                throw new RuntimeException(sprintf('cases[%d] has kind %s: only "sdk" and "impl" are known', $index, json_encode($kind)));
            }
            $id = self::string($case['id'] ?? null, sprintf('cases[%d].id', $index));
            if (isset($impl[$id])) {
                throw new RuntimeException('Duplicate case id '.$id);
            }
            $object = $caseObjects[$index] ?? null;
            $responses = $object instanceof stdClass ? ($object->responses ?? null) : null;
            $impl[$id] = ['assoc' => $case, 'responses' => self::list($responses, $id.'.responses')];
        }
        if ($impl === []) {
            throw new RuntimeException('contract.json has no "impl" case');
        }

        return $impl;
    }

    /**
     * @return array<string, array{providers: list<string>, aliases: array<string, string>}>
     */
    private static function discoveredPackages(): array
    {
        $composer = json_decode((string) file_get_contents(self::REPOSITORY.'/composer.json'), true, 512, JSON_THROW_ON_ERROR);
        $laravel = is_array($composer) ? ($composer['extra']['laravel'] ?? null) : null;
        if (! is_array($laravel) || ! is_array($laravel['providers'] ?? null) || ! is_array($laravel['aliases'] ?? null)) {
            throw new RuntimeException('composer.json has no extra.laravel providers and aliases');
        }
        $providers = array_values(array_filter($laravel['providers'], is_string(...)));
        $aliases = array_filter($laravel['aliases'], is_string(...));

        return ['poli-page/laravel' => ['providers' => $providers, 'aliases' => array_combine(array_map(strval(...), array_keys($aliases)), $aliases)]];
    }

    private static function autoloadExampleApp(): void
    {
        foreach (ClassLoader::getRegisteredLoaders() as $loader) {
            $loader->addPsr4('App\\', self::EXAMPLE_APP.'/app/');

            return;
        }
        throw new RuntimeException('No Composer class loader is registered');
    }

    /**
     * @param  TestResponse<Response>  $response
     */
    private static function body(TestResponse $response): string
    {
        return $response->baseResponse instanceof StreamedResponse
            ? $response->streamedContent()
            : (string) $response->getContent();
    }

    private static function substitute(mixed $value, string $origin): mixed
    {
        if (is_string($value)) {
            return (string) preg_replace_callback('/\{\{([^}]*)\}\}/', static function (array $match) use ($origin): string {
                if ($match[1] === 'mock') {
                    return $origin;
                }
                if (preg_match('/^httpDate\+(\d+)$/', $match[1], $date) === 1) {
                    return gmdate('D, d M Y H:i:s', (int) round(microtime(true) + (int) $date[1])).' GMT';
                }
                throw new RuntimeException(sprintf('Unknown contract placeholder {{%s}}', $match[1]));
            }, $value);
        }
        if (is_array($value)) {
            return array_map(static fn (mixed $item): mixed => self::substitute($item, $origin), $value);
        }

        return $value;
    }

    private static function sortKeys(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        $sorted = array_map(self::sortKeys(...), $value);
        if (! array_is_list($sorted)) {
            ksort($sorted);
        }

        return $sorted;
    }

    /**
     * @param  array<string, mixed>  $value
     * @param  list<string>  $known
     */
    private static function onlyFields(array $value, array $known, string $what): void
    {
        $unknown = array_diff(array_keys($value), $known);
        if ($unknown !== []) {
            throw new RuntimeException(sprintf('%s has fields this test does not check: %s', $what, implode(', ', $unknown)));
        }
    }

    /**
     * @return array<string, mixed>
     */
    private static function object(mixed $value, string $what): array
    {
        if (! is_array($value) || ($value !== [] && array_is_list($value))) {
            throw new RuntimeException($what.' is not an object');
        }
        $out = [];
        foreach ($value as $key => $item) {
            $out[(string) $key] = $item;
        }

        return $out;
    }

    /**
     * @return list<mixed>
     */
    private static function list(mixed $value, string $what): array
    {
        if (! is_array($value) || ! array_is_list($value)) {
            throw new RuntimeException($what.' is not a list');
        }

        return $value;
    }

    private static function string(mixed $value, string $what): string
    {
        return is_string($value) ? $value : throw new RuntimeException($what.' is not a string');
    }

    private static function makeTempDir(): string
    {
        $dir = sys_get_temp_dir().'/poli-contract-app-'.bin2hex(random_bytes(6));
        foreach (['/bootstrap/cache', '/storage/logs', '/storage/framework/views'] as $sub) {
            if (! mkdir($dir.$sub, 0o777, true) && ! is_dir($dir.$sub)) {
                throw new RuntimeException('Cannot create '.$dir.$sub);
            }
        }

        return $dir;
    }

    private static function removeDir(string $dir): void
    {
        $items = scandir($dir);
        foreach ($items === false ? [] : array_diff($items, ['.', '..']) as $item) {
            $path = $dir.'/'.$item;
            is_dir($path) && ! is_link($path) ? self::removeDir($path) : @unlink($path);
        }
        @rmdir($dir);
    }
}
