<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use PoliPage\Laravel\Facades\PoliPage;
use PoliPage\Laravel\Http\PoliPageResponseFactory;
use PoliPage\RenderInput;
use PoliPage\ThumbnailOptions;

final class DocumentController
{
    public function __construct(private readonly PoliPageResponseFactory $factory) {}

    /** Demo step 5: documents->get(id) — fresh descriptor + 302 to presigned URL. */
    public function get(string $id): RedirectResponse
    {
        $descriptor = PoliPage::documents()->get($id);

        return $this->factory->documentRedirect($descriptor);
    }

    /**
     * Demo step 5 for the demo page: the same `documents->get(id)` call answered as
     * JSON. The page fetch()es its calls, and following the 302 to the presigned S3
     * URL fails on CORS, so `GET /documents/{id}` keeps the redirect and the page
     * reads the descriptor here, `presignedPdfUrl` included.
     */
    public function descriptor(string $id): JsonResponse
    {
        $descriptor = PoliPage::documents()->get($id);

        return new JsonResponse([
            'id' => $descriptor->documentId,
            'documentId' => $descriptor->documentId,
            'pageCount' => $descriptor->pageCount,
            'sizeBytes' => $descriptor->sizeBytes,
            'environment' => $descriptor->environment,
            'expiresAt' => $descriptor->expiresAt,
            'presignedPdfUrl' => $descriptor->presignedPdfUrl,
        ]);
    }

    /** Demo step 6: documents->thumbnails(id, opts). */
    public function thumbnails(Request $request, string $id): JsonResponse
    {
        $width = $request->query('width', '240');
        $format = $request->query('format');
        if (! \is_string($width) || preg_match('/^\d{1,4}$/', $width) !== 1 || (int) $width < 64 || (int) $width > 1200) {
            return self::badRequest('width must be an integer from 64 to 1200');
        }
        if ($format !== null && (! \is_string($format) || ! \in_array($format, ['png', 'jpeg', 'webp'], true))) {
            return self::badRequest('format must be png, jpeg or webp');
        }

        $thumbnails = PoliPage::documents()->thumbnails($id, new ThumbnailOptions(width: (int) $width, format: $format));

        return new JsonResponse([
            'count' => count($thumbnails),
            'thumbnails' => array_map(static fn ($t): array => [
                'page' => $t->page,
                'width' => $t->width,
                'height' => $t->height,
                'contentType' => $t->contentType,
                'data' => $t->data,
            ], $thumbnails),
        ]);
    }

    /** Demo step 7: documents->preview(id). */
    public function preview(string $id): Response
    {
        $result = PoliPage::documents()->preview($id);

        return $this->factory->preview($result);
    }

    /** Demo step 8: documents->delete(id). */
    public function delete(string $id): Response
    {
        PoliPage::documents()->delete($id);

        return new Response('', Response::HTTP_NO_CONTENT);
    }

    /** Demo step 8b: documents->proof(id) — the signed proof of the document's generation. */
    public function proof(string $id): JsonResponse
    {
        $result = PoliPage::documents()->proof($id);

        return new JsonResponse(['proof' => $result->proof, 'jws' => $result->jws]);
    }

    /**
     * Demo step 8c: documents->verify(sha256) — the stored documents whose PDF has the
     * document's hash. A document stored before the API recorded hashes has none.
     */
    public function verify(string $id): JsonResponse
    {
        $sha256 = PoliPage::documents()->get($id)->sha256;
        if ($sha256 === null) {
            return new JsonResponse(['code' => 'DOCUMENT_HASH_UNAVAILABLE', 'message' => 'The document has no recorded hash.', 'status' => 409], 409);
        }

        return new JsonResponse(PoliPage::documents()->verify($sha256));
    }

    /**
     * Demo step 9: error handling. Renders a template that does not exist; the
     * API answers 404 TEMPLATE_NOT_FOUND and the package's error handler turns
     * the uncaught PoliPageException into its toPayload() body with status 404.
     */
    public function notFound(): Response
    {
        $pdf = PoliPage::render()->pdf(new RenderInput(
            project: 'getting-started',
            template: 'does-not-exist',
            data: [],
        ));

        return $this->factory->bytes($pdf, 'does-not-exist.pdf');
    }

    private static function badRequest(string $message): JsonResponse
    {
        return new JsonResponse(['code' => 'VALIDATION_ERROR', 'message' => $message, 'status' => 400], 400);
    }
}
