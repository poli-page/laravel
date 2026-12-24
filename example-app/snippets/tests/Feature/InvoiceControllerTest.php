<?php

declare(strict_types=1);

namespace Tests\Feature;

use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\Response;
use LogicException;
use PoliPage\Laravel\Http\PoliPageResponseFactory;
use PoliPage\PoliPage;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Tests\TestCase;

final class FakeHttpClient implements ClientInterface
{
    /** @var list<ResponseInterface> */
    private array $queue = [];

    public function queue(ResponseInterface $response): void
    {
        $this->queue[] = $response;
    }

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        return array_shift($this->queue) ?? throw new LogicException('No response queued.');
    }
}

class InvoiceControllerTest extends TestCase
{
    public function test_a_missing_template_answers_404_json(): void
    {
        $http = new FakeHttpClient;
        $http->queue(new Response(404, ['Content-Type' => 'application/json', 'x-request-id' => 'req_123'], json_encode([
            'code' => 'TEMPLATE_NOT_FOUND',
            'message' => "Template 'invoice' not found in project 'billing'.",
        ], JSON_THROW_ON_ERROR)));

        $factory = new HttpFactory;
        $this->app->instance(PoliPage::class, new PoliPage(
            apiKey: 'pp_sandbox_'.str_repeat('0', 32),
            maxRetries: 0,
            httpClient: $http,
            requestFactory: $factory,
            streamFactory: $factory,
        ));

        // GET /invoices/{id} is the route of the quick start.
        $this->getJson('/invoices/INV-001')
            ->assertStatus(404)
            ->assertExactJson([
                'code' => 'TEMPLATE_NOT_FOUND',
                'message' => "Template 'invoice' not found in project 'billing'.",
                'status' => 404,
                'requestId' => 'req_123',
            ]);
    }

    public function test_the_factory_sets_the_pdf_headers(): void
    {
        $response = (new PoliPageResponseFactory)->bytes('%PDF-1.7', 'invoice-INV-001.pdf');

        $this->assertSame('application/pdf', $response->headers->get('Content-Type'));
        $this->assertStringContainsString('invoice-INV-001.pdf', (string) $response->headers->get('Content-Disposition'));
    }
}
