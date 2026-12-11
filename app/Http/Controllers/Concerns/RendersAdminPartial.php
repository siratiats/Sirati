<?php

namespace App\Http\Controllers\Concerns;

trait RendersAdminPartial
{
    protected function renderAdminPartial(string $view, array $data = []): string
    {
        return trim(view($view, $data)->render());
    }
}
