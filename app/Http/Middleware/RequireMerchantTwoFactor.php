<?php

namespace App\Http\Middleware;

use App\Services\MerchantTwoFactorService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * No merchant dashboard page without an authenticator code. Sends people with
 * no authenticator to set one up, and everyone else to enter a code once per
 * sign-in. Must run after `merchant.member`.
 */
class RequireMerchantTwoFactor
{
    public function __construct(protected MerchantTwoFactorService $twoFactor)
    {
    }

    public function handle(Request $request, Closure $next): Response
    {
        if (!config('two_factor.merchant_required')) {
            return $next($request);
        }

        $person = $this->twoFactor->person($request);

        if ($this->twoFactor->isVerified($request, $person)) {
            return $next($request);
        }

        if ($request->expectsJson()) {
            abort(403, 'Two-factor verification required.');
        }

        if ($request->isMethod('GET')) {
            $request->session()->put('url.intended', $request->fullUrl());
        }

        return redirect()->route($person->hasTwoFactorEnabled()
            ? 'merchant.two-factor.challenge'
            : 'merchant.two-factor.setup');
    }
}
