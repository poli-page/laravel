<?php

declare(strict_types=1);

namespace PoliPage\Laravel\Tests;

use Illuminate\Contracts\Config\Repository;
use PoliPage\Laravel\Tests\Contract\MockServer;
use PoliPage\PoliPage;

/** Points the app's SDK client at a local mock API. */
trait PointsSdkAtMockApi
{
    /** The mock step that answers a render with a stored document's descriptor. */
    private const RENDERED = '{"status": 200, "json": {"documentId": "doc_1", "presignedPdfUrl": "{{mock}}/storage/doc_1.pdf",'
        .' "environment": "sandbox", "pageCount": 1, "sizeBytes": 10, "expiresAt": "2026-09-29T10:00:22.000Z",'
        .' "createdAt": "2026-09-29T09:45:22.000Z", "format": "A4", "orientation": "portrait", "locale": "en-US",'
        .' "organizationId": "org_1", "projectId": "p", "projectSlug": "getting-started", "templateId": "t",'
        .' "templateSlug": "welcome", "apiKeyId": "k", "metadata": {}, "diagnostics": []}}';

    /** The mock step that answers the download of that document. */
    private const DOWNLOADED = '{"status": 200, "headers": {"content-type": "application/pdf"}, "text": "%PDF-1.4 bytes"}';

    /**
     * @param  string  $steps  the mock's `responses`, as a JSON list
     */
    private function pointSdkAt(string $steps): MockServer
    {
        $decoded = json_decode($steps, false, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        $mock = new MockServer(array_values($decoded));
        $app = $this->app;
        \assert($app !== null);
        $config = $app->make(Repository::class);
        $config->set('poli-page.base_url', $mock->origin);
        // One attempt per call: the retry policy is the SDK's, tested there.
        $config->set('poli-page.retries.max_retries', 0);
        $app->forgetInstance(PoliPage::class);

        return $mock;
    }
}
