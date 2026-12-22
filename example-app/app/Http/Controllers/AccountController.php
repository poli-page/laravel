<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use PoliPage\PoliPage;

final class AccountController
{
    public function __construct(private readonly PoliPage $poliPage) {}

    /** Demo step 10: auth->whoami() — the identity of the API key. */
    public function whoami(): JsonResponse
    {
        return new JsonResponse($this->poliPage->auth->whoami());
    }
}
