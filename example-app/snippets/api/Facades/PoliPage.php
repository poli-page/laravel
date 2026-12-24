<?php

declare(strict_types=1);

namespace PoliPage\Laravel\Facades;

use Illuminate\Support\Facades\Facade;
use PoliPage\Documents;
use PoliPage\Render;

final class PoliPage extends Facade
{
    public static function render(): Render {}

    public static function documents(): Documents {}
}
