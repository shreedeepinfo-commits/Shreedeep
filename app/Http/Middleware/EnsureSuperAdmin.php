<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Platform owner only: is_super_admin flag plus SUPER_ADMIN_EMAIL (User::isSuperAdmin). */
class EnsureSuperAdmin
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        abort_unless($user?->isSuperAdmin(), 404, $request->session()->has('impersonator_id')
            ? 'You are inside a customer\'s panel. Use the “Back” link at the top first.'
            : "You are signed in as {$user?->email}. This account cannot open that page. Log out and sign in with the right account.");

        return $next($request);
    }
}
