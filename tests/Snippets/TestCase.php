<?php

declare(strict_types=1);

namespace Tests;

use Illuminate\Routing\Router;
use PoliPage\Laravel\Tests\TestCase as PackageTestCase;

/**
 * Stands for the app's `tests/TestCase.php`, which the test of the Testing page
 * extends: the package, with the routes of the quick start.
 */
abstract class TestCase extends PackageTestCase
{
    /**
     * @param  Router  $router
     */
    protected function defineRoutes($router): void
    {
        require __DIR__.'/../../example-app/snippets/routes/web.php';
    }
}
