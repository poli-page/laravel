<?php

declare(strict_types=1);

namespace PoliPage\Laravel\Http;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;
use PoliPage\DocumentDescriptor;
use PoliPage\DocumentPreviewResult;
use Psr\Http\Message\StreamInterface;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class PoliPageResponseFactory
{
    public function bytes(string $pdf, string $filename = 'document.pdf', bool $inline = false): Response {}

    public function stream(StreamInterface $stream, string $filename = 'document.pdf', bool $inline = false): StreamedResponse {}

    public function preview(DocumentPreviewResult $preview): Response {}

    public function documentRedirect(DocumentDescriptor $doc): RedirectResponse {}
}
