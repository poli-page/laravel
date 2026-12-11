<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Serves the vendored demo kit (`public/poli-demo/`). The kit reads
 * `/demo-manifest.json` and its assets sit under `/poli-demo/`, both served
 * straight from `public/`.
 */
final class DemoController
{
    public function __invoke(): BinaryFileResponse
    {
        return new BinaryFileResponse(\dirname(__DIR__, 3).'/public/poli-demo/index.html', Response::HTTP_OK, ['Content-Type' => 'text/html; charset=utf-8']);
    }
}
