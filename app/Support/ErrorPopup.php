<?php

namespace App\Support;

use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * A signed-in person who runs into an error stays in the panel: they go back to the page they were on
 * and see the reason in a popup. Everyone else gets the plain page in resources/views/errors.
 */
class ErrorPopup
{
    private const MESSAGES = [
        403 => 'You do not have access to this page.',
        404 => 'We could not find this page. It may have been moved or deleted.',
        419 => 'This page was open for too long, so nothing was saved. Please try again.',
        422 => 'This cannot be done right now. Please refresh the page and try again.',
        429 => 'Too many tries in a short time. Please wait a minute and try again.',
        500 => 'Something went wrong on our side. Please try again in a few minutes. If it happens again, contact support.',
    ];

    public static function respond(Response $response, Throwable $e, Request $request): Response
    {
        $status = $response->getStatusCode();
        // Only pages opened in a browser tab. Images, downloads in the page, API calls and webhooks keep their status.
        if (! isset(self::MESSAGES[$status]) || $request->header('Sec-Fetch-Dest') !== 'document' || $request->expectsJson()
            || $request->is('api/*', 'webhooks/*', 'connect/*') || ! $request->hasSession() || ! $request->user()
            || ($status === 500 && config('app.debug'))) {
            return $response;
        }

        $session = $request->session();
        $home = route('dashboard');
        // The page we sent them back to failed too: go to the dashboard. If that fails as well, show the plain page.
        $target = $session->has('error_popup') ? $home : ($request->headers->get('referer') ?? $session->get('last_page', $home));
        if ($target === $request->fullUrl() || parse_url($target, PHP_URL_HOST) !== $request->getHost()) {
            $target = $home;
        }
        if ($request->isMethod('get') && $target === $request->fullUrl()) {
            return $response;
        }
        $redirect = redirect()->to($target)->with('error_popup', $session->get('error_popup') ?? self::message($status, $e));

        return $request->isMethod('get') ? $redirect : $redirect->withInput($request->except(['password', 'password_confirmation', 'current_password']));
    }

    /** Our own abort() texts are written for people; framework texts are not. */
    public static function message(int $status, ?Throwable $e): string
    {
        $own = $e instanceof HttpExceptionInterface && ! $e->getPrevious() && in_array($status, [403, 404, 422], true) ? $e->getMessage() : '';

        return $own !== '' && ! str_starts_with($own, 'The route ') ? $own : (self::MESSAGES[$status] ?? self::MESSAGES[$status < 500 ? 404 : 500]);
    }
}
