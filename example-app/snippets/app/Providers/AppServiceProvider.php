<?php

declare(strict_types=1);

namespace App\Providers;

use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\ServiceProvider;
use PoliPage\Laravel\Events\PoliPageErrored;
use PoliPage\Laravel\Events\PoliPageRetrying;

class AppServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Event::listen(PoliPageRetrying::class, function (PoliPageRetrying $event): void {
            Log::warning('Poli Page retry', [
                'attempt' => $event->sdkEvent->attempt,
                'delayMs' => $event->sdkEvent->delayMs,
                'code' => $event->sdkEvent->reason->errorCode,
            ]);
        });

        Event::listen(PoliPageErrored::class, function (PoliPageErrored $event): void {
            Log::error('Poli Page error', [
                'code' => $event->exception->errorCode,
                'requestId' => $event->exception->requestId,
                'message' => $event->exception->getMessage(),
            ]);
        });
    }
}
