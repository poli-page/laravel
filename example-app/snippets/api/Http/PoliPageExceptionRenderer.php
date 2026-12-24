<?php

declare(strict_types=1);

namespace PoliPage\Laravel\Http;

use Illuminate\Http\JsonResponse;
use PoliPage\PoliPageException;

final class PoliPageExceptionRenderer
{
    public function __invoke(PoliPageException $exception): JsonResponse {}
}
