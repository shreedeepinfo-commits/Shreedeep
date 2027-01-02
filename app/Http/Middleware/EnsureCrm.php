<?php

namespace App\Http\Middleware;

use App\Support\CurrentWorkspace;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** The sales pipeline and follow-ups are part of the Pro plan. */
class EnsureCrm
{
    public function __construct(private CurrentWorkspace $current) {}

    public function handle(Request $request, Closure $next): Response
    {
        if ($this->current->get()?->hasCrm() ?? true) {
            return $next($request);
        }

        return redirect()->route($this->current->isManager() ? 'subscription.index' : 'contacts.index')
            ->withErrors(['plan' => 'CRM (pipeline and follow-ups) is part of the '.config('billing.plans.pro.name').' plan.']);
    }
}
