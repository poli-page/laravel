<?php

declare(strict_types=1);

namespace PoliPage\Laravel\Tests\Unit;

use Composer\InstalledVersions;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PoliPage\Internal\Version;

/**
 * The package follows poli-page/sdk `main`: `sdk.pin` names the commit, the
 * package and the example app install it, and `api-contract.pin` is that
 * commit's own contract pin. A release requires an SDK release instead, which
 * no commit pins: its caret range installs the latest patch.
 */
final class SdkPinTest extends TestCase
{
    private const ROOT = __DIR__.'/../..';

    private const SDK_REPOSITORY = 'https://github.com/poli-page/sdk-php';

    /**
     * @return iterable<string, array{string}>
     */
    public static function manifests(): iterable
    {
        yield 'the package' => ['composer.json'];
        yield 'the example app' => ['example-app/composer.json'];
    }

    #[DataProvider('manifests')]
    public function test_the_manifest_requires_the_pinned_commit_or_a_release(string $manifest): void
    {
        $composer = self::manifest($manifest);
        $minor = self::releaseMinor($composer);
        if ($minor !== null) {
            self::assertStringStartsWith($minor.'.', Version::VERSION);

            return;
        }

        // An alias and a repository are read from the root manifest only, so each app repeats both.
        self::assertSame(
            sprintf('dev-main#%s as %s', self::pin(), Version::VERSION),
            $composer['require']['poli-page/sdk'] ?? null,
        );
        self::assertContains(['type' => 'vcs', 'url' => self::SDK_REPOSITORY], $composer['repositories'] ?? []);
    }

    public function test_the_installed_sdk_is_the_pinned_commit(): void
    {
        self::skipOnARelease();

        self::assertSame(self::pin(), InstalledVersions::getReference('poli-page/sdk'));
    }

    public function test_the_contract_pin_is_the_sdk_commits(): void
    {
        self::skipOnARelease();

        $sdkPin = InstalledVersions::getInstallPath('poli-page/sdk').'/api-contract.pin';

        self::assertStringEqualsFile($sdkPin, self::read('api-contract.pin'));
    }

    /**
     * The major.minor of a release constraint, in the form scripts/check-release-versions.sh reads.
     *
     * @param  array<mixed>  $composer
     */
    private static function releaseMinor(array $composer): ?string
    {
        preg_match('/^\^(\d+\.\d+)(\.\d+)?$/', $composer['require']['poli-page/sdk'] ?? '', $match);

        return $match[1] ?? null;
    }

    private static function skipOnARelease(): void
    {
        if (self::releaseMinor(self::manifest('composer.json')) !== null) {
            self::markTestSkipped('composer.json requires an SDK release: no commit is pinned.');
        }
    }

    /**
     * @return array<mixed>
     */
    private static function manifest(string $file): array
    {
        $composer = json_decode(self::read($file), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($composer);

        return $composer;
    }

    private static function pin(): string
    {
        return trim(self::read('sdk.pin'));
    }

    private static function read(string $file): string
    {
        $text = file_get_contents(self::ROOT.'/'.$file);
        self::assertIsString($text, $file.' cannot be read');

        return $text;
    }
}
