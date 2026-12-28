<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use Illuminate\Http\Response;
use PoliPage\Exception\AuthenticationException;
use PoliPage\Exception\BadRequestException;
use PoliPage\Exception\ConnectionException;
use PoliPage\Exception\InvalidResponseException;
use PoliPage\Exception\RateLimitException;
use PoliPage\Laravel\Http\PoliPageResponseFactory;
use PoliPage\PoliPage;
use PoliPage\PoliPageException;
use PoliPage\RenderInput;

class GuardedInvoiceController
{
    public function __construct(
        private readonly PoliPage $poliPage,
        private readonly PoliPageResponseFactory $responses,
    ) {}

    public function show(string $id): Response
    {
        try {
            $pdf = $this->poliPage->render->pdf(new RenderInput(
                project: 'billing',
                template: 'invoice',
                data: ['invoiceNumber' => $id],
            ));
        } catch (AuthenticationException $e) {
            report($e);
            abort(500, 'Poli Page credentials rejected.');
        } catch (RateLimitException $e) {
            return response('Try again shortly.', 503);
        } catch (BadRequestException $e) {
            return response($e->getMessage(), 422, ['Content-Type' => 'text/plain; charset=UTF-8']);
        } catch (ConnectionException|InvalidResponseException $e) {
            report($e);
            abort(502);
        } catch (PoliPageException $e) {
            // The SDK has no class for this 422: the message names what to change in the document.
            if ($e->errorCode === PoliPageException::UNSUPPORTED_FEATURE) {
                return response($e->getMessage(), 422, ['Content-Type' => 'text/plain; charset=UTF-8']);
            }
            report($e);
            abort(500);
        }

        return $this->responses->bytes($pdf, "invoice-{$id}.pdf");
    }
}
