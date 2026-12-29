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

    /**
     * Demo step 5: documents->get(id) — fresh descriptor + presigned URL. A client
     * that sends no Accept header or asks for text/html (a browser navigation) gets
     * a 302 to the presigned URL. Any other client, the demo page's fetch() among
     * them (its Accept is a wildcard), gets the descriptor as JSON: following the
     * redirect to the presigned S3 URL fails on CORS.
     */
    public function get(Request $request, string $id): JsonResponse|RedirectResponse
    {
        $descriptor = PoliPage::documents()->get($id);

        $accept = $request->header('Accept');
        if ($accept === null || str_contains($accept, 'text/html')) {
            return $this->factory->documentRedirect($descriptor);
        }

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
        // An absent or blank value is not sent: the API applies its default.
        $width = $request->query('width');
        $format = $request->query('format');
        if ($width !== null) {
            if (! \is_string($width) || preg_match('/^-?\d+$/', $width) !== 1) {
                return self::badRequest('width must be an integer');
            }
            $width = (int) $width;
            if ($width < 64 || $width > 1200) {
                return self::badRequest('width must be an integer from 64 to 1200');
            }
        }
        if ($format !== null && (! \is_string($format) || ! \in_array($format, ['png', 'jpeg', 'webp'], true))) {
            return self::badRequest('format must be png, jpeg or webp');
        }

        $thumbnails = PoliPage::documents()->thumbnails($id, new ThumbnailOptions(width: $width, format: $format));

        return new JsonResponse($thumbnails);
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
        return new JsonResponse(['code' => 'VALIDATION_ERROR', 'message' => $message, 'requestId' => null, 'status' => 400], 400);
    }
}
