<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Remembers the last panel page opened in the browser tab, so an error can bring the person back to it. */
class RememberPage
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        if ($request->isMethod('get') && $request->header('Sec-Fetch-Dest') === 'document' && $response->getStatusCode() === 200
            && str_starts_with((string) $response->headers->get('Content-Type'), 'text/html')) {
            $request->session()->put('last_page', $request->fullUrl());
        }

        return $response;
    }
}
