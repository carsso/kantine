<?php

namespace App\Http\Controllers;

use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Foundation\Bus\DispatchesJobs;
use Illuminate\Foundation\Validation\ValidatesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Routing\Controller as BaseController;

class Controller extends BaseController
{
    use AuthorizesRequests, DispatchesJobs, ValidatesRequests;

    protected function redirectWithError(string $message, RedirectResponse $redirectResponse): RedirectResponse
    {
        return $redirectResponse->with('flash_error', $message)->withInput();
    }

    protected function redirectWithSuccess(string $message, RedirectResponse $redirectResponse): RedirectResponse
    {
        return $redirectResponse->with('flash_success', $message);
    }
}
