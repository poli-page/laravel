<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;
use PoliPage\Laravel\Http\PoliPageResponseFactory;
use PoliPage\PoliPage;
use PoliPage\RenderInput;
use Symfony\Component\HttpFoundation\StreamedResponse;

class InvoiceDocumentController
{
    public function __construct(
        private readonly PoliPage $poliPage,
        private readonly PoliPageResponseFactory $responses,
    ) {}

    public function pdf(string $id): StreamedResponse
    {
        $stream = $this->poliPage->render->pdfStream(new RenderInput(
            project: 'billing',
            template: 'invoice',
            data: ['invoiceNumber' => $id],
        ));

        return $this->responses->stream($stream, "invoice-{$id}.pdf", inline: true);
    }

    public function preview(string $id): Response
    {
        return $this->responses->preview($this->poliPage->documents->preview($id));
    }

    public function download(string $id): RedirectResponse
    {
        return $this->responses->documentRedirect($this->poliPage->documents->get($id));
    }
}
