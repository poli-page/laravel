<?php

declare(strict_types=1);

namespace App\Services;

use PoliPage\DocumentDescriptor;
use PoliPage\Laravel\Facades\PoliPage as PoliPageFacade;
use PoliPage\PoliPage;
use PoliPage\RenderInput;

class InvoiceRenderer
{
    public function __construct(private readonly PoliPage $poliPage) {}

    public function render(string $number): string
    {
        return $this->poliPage->render->pdf($this->input($number));
    }

    public function renderWithFacade(string $number): string
    {
        return PoliPageFacade::render()->pdf($this->input($number));
    }

    public function find(string $documentId): DocumentDescriptor
    {
        return PoliPageFacade::documents()->get($documentId);
    }

    private function input(string $number): RenderInput
    {
        return new RenderInput(
            project: 'billing',
            template: 'invoice',
            data: ['invoiceNumber' => $number],
        );
    }
}
