<?php

namespace App\Http\Controllers\Ops\Concerns;

use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\RedirectResponse;

trait CallsProvider
{
    /**
     * Runs a provider call and returns to a page with its result or its error.
     *
     * @param  Closure(): string  $action  returns the message to show
     */
    private function callProvider(Closure $action, string $route = 'ops.sandbox.show'): RedirectResponse
    {
        try {
            return to_route($route)->with('status', $action());
        } catch (RequestException|ConnectionException $exception) {
            report($exception);

            return to_route($route)->withErrors(['provider' => 'The provider call failed: '.$exception->getMessage()]);
        }
    }
}
