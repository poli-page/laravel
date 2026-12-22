<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use PoliPage\Laravel\Http\PoliPageResponseFactory;
use PoliPage\PoliPage;
use PoliPage\RenderInput;
use Symfony\Component\HttpFoundation\StreamedResponse;

use function PoliPage\renderToFile;

final class RenderController
{
    public function __construct(
        private readonly PoliPage $poliPage,
        private readonly PoliPageResponseFactory $factory,
    ) {}

    /** Demo step 1: render->pdf() — fetch PDF bytes into memory. */
    public function pdf(Request $request): Response
    {
        $pdf = $this->poliPage->render->pdf(self::input($request));

        return $this->factory->bytes($pdf, 'welcome.pdf');
    }

    /** Demo step 2: render->pdfStream() — PSR-7 stream of PDF bytes. */
    public function stream(Request $request): StreamedResponse
    {
        $stream = $this->poliPage->render->pdfStream(self::input($request));

        return $this->factory->stream($stream, 'welcome-streamed.pdf');
    }

    /** Demo step 2b: render->preview() — paginated HTML, no PDF and no stored document. */
    public function preview(Request $request): Response
    {
        $preview = $this->poliPage->render->preview(self::input($request));

        return $this->factory->preview($preview);
    }

    /** Demo step 3: renderToFile() — stream the PDF straight to disk, memory-bounded. */
    public function renderFile(Request $request): JsonResponse
    {
        $output = storage_path('poli-page/welcome.pdf');
        if (! is_dir(\dirname($output))) {
            mkdir(\dirname($output), 0o775, true);
        }

        renderToFile($this->poliPage, self::input($request), $output);

        return new JsonResponse([
            'path' => $output,
            'sizeBytes' => filesize($output) ?: 0,
        ]);
    }

    /** Demo step 4: render->document() — store the document, return descriptor JSON. */
    public function createDocument(Request $request): JsonResponse
    {
        $descriptor = $this->poliPage->render->document(self::input($request));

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

    /**
     * Reads `project`, `template` and `name` from the query; a blank, missing or
     * non-string one keeps its default (`getting-started`, `welcome`, `SDK Demo`).
     */
    private static function input(Request $request): RenderInput
    {
        return new RenderInput(
            project: self::param($request, 'project', 'getting-started'),
            template: self::param($request, 'template', 'welcome'),
            data: ['name' => self::param($request, 'name', 'SDK Demo')],
        );
    }

    private static function param(Request $request, string $key, string $default): string
    {
        $value = $request->query($key);

        return \is_string($value) && $value !== '' ? $value : $default;
    }
}
