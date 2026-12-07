<?php

namespace App\Http\Controllers\Merchant;

use App\Http\Controllers\Controller;
use App\Mail\TwoFactorHelpRequestMail;
use App\Models\Admin;
use App\Services\MerchantTwoFactorService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\View\View;

class TwoFactorController extends Controller
{
    private const SETUP_KEY = 'merchant_2fa_setup';
    private const CODES_KEY = 'merchant_2fa_new_codes';

    public function __construct(protected MerchantTwoFactorService $twoFactor)
    {
    }

    // -- first-time setup ----------------------------------------------------

    public function showSetup(Request $request): View|RedirectResponse
    {
        $person = $this->twoFactor->person($request);

        if ($person->hasTwoFactorEnabled()) {
            return redirect()->route('merchant.two-factor.challenge');
        }

        // Keep the same QR code across refreshes and wrong codes, so the entry
        // already scanned into the app stays valid.
        $setup = $request->session()->get(self::SETUP_KEY);

        if (!$setup || $setup['for'] !== $this->twoFactor->identity($person)) {
            $setup = ['for' => $this->twoFactor->identity($person), 'secret' => $this->twoFactor->newSecret()];
            $request->session()->put(self::SETUP_KEY, $setup);
        }

        return view('merchant.two-factor.setup', [
            'person' => $person,
            'secret' => $setup['secret'],
            'qr' => $this->twoFactor->qrCode($person, $setup['secret']),
        ]);
    }

    public function confirmSetup(Request $request): RedirectResponse
    {
        $request->validate(['code' => 'required|string|max:20']);
        $person = $this->twoFactor->person($request);
        $setup = $request->session()->get(self::SETUP_KEY);

        if ($person->hasTwoFactorEnabled() || !$setup || $setup['for'] !== $this->twoFactor->identity($person)) {
            return redirect()->route('merchant.two-factor.setup');
        }

        if ($blocked = $this->tooManyAttempts($person)) {
            return $blocked;
        }

        $codes = $this->twoFactor->enable($person, $setup['secret'], $request->input('code'));

        if (!$codes) {
            return back()->withErrors(['code' => 'That code didn\'t match. Check your authenticator app and try the newest code.']);
        }

        $request->session()->forget(self::SETUP_KEY);
        $request->session()->put(self::CODES_KEY, $codes);
        $this->twoFactor->markVerified($request, $person);

        return redirect()->route('merchant.two-factor.recovery-codes');
    }

    // -- recovery codes, shown once ------------------------------------------

    public function recoveryCodes(Request $request): View|RedirectResponse
    {
        $codes = $request->session()->get(self::CODES_KEY);
        $person = $this->twoFactor->person($request);

        if (!$codes || !$this->twoFactor->isVerified($request, $person)) {
            return redirect()->route('merchant.dashboard');
        }

        return view('merchant.two-factor.recovery-codes', ['codes' => $codes]);
    }

    public function done(Request $request): RedirectResponse
    {
        $request->session()->forget(self::CODES_KEY);

        return redirect()->intended(route('merchant.dashboard'));
    }

    // -- code entry at sign-in -----------------------------------------------

    public function showChallenge(Request $request): View|RedirectResponse
    {
        $person = $this->twoFactor->person($request);

        if (!$person->hasTwoFactorEnabled()) {
            return redirect()->route('merchant.two-factor.setup');
        }

        if ($this->twoFactor->isVerified($request, $person)) {
            return redirect()->route('merchant.dashboard');
        }

        return view('merchant.two-factor.challenge', ['person' => $person]);
    }

    public function verifyChallenge(Request $request): RedirectResponse
    {
        $request->validate(['code' => 'required|string|max:20']);
        $person = $this->twoFactor->person($request);

        if (!$person->hasTwoFactorEnabled()) {
            return redirect()->route('merchant.two-factor.setup');
        }

        if ($blocked = $this->tooManyAttempts($person)) {
            return $blocked;
        }

        if (!$this->twoFactor->verify($person, $request->input('code'))) {
            return back()->withErrors(['code' => 'Invalid or expired code.']);
        }

        RateLimiter::clear($this->limiterKey($person));
        $request->session()->regenerate();
        $this->twoFactor->markVerified($request, $person);

        return redirect()->intended(route('merchant.dashboard'));
    }

    // -- "I can't get my code" -----------------------------------------------

    /** Only reachable after the password was accepted, so we know who is asking. */
    public function requestHelp(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'phone' => 'nullable|string|max:50',
            'message' => 'nullable|string|max:1000',
        ]);

        $person = $this->twoFactor->person($request);
        $key = 'merchant-2fa-help:' . $this->twoFactor->identity($person);

        if (RateLimiter::tooManyAttempts($key, 3)) {
            return back()->with('help_sent', 'We already have your request. We\'ll be in touch soon.');
        }

        $support = config('two_factor.support_email');
        $recipients = $support ? [$support] : Admin::pluck('email')->all();

        try {
            if (!$recipients) {
                throw new \RuntimeException('No support address or admin account to send to');
            }

            Mail::to($recipients)->send(new TwoFactorHelpRequestMail(
                auth('merchants')->user(),
                $person,
                $data['phone'] ?? null,
                $data['message'] ?? null,
            ));
        } catch (\Throwable $e) {
            Log::error('2FA help request could not be sent', ['email' => $person->email, 'error' => $e->getMessage()]);

            return back()->withErrors(['help' => 'Sorry, your request could not be sent.'
                . ($support ? " Please email {$support}." : ' Please contact your Edfundo contact directly.')]);
        }

        RateLimiter::hit($key, 3600);

        return back()->with('help_sent', 'Your request has been sent. Edfundo will contact you to confirm it\'s you before resetting.');
    }

    // -- settings (already verified) -----------------------------------------

    public function settings(Request $request): View
    {
        $person = $this->twoFactor->person($request);

        return view('merchant.settings.two-factor', [
            'person' => $person,
            'codesLeft' => count($person->two_factor_recovery_codes ?? []),
        ]);
    }

    public function regenerateCodes(Request $request): RedirectResponse
    {
        $person = $this->twoFactor->person($request);

        if (!$person->hasTwoFactorEnabled() || !$this->passwordMatches($request, $person)) {
            return back()->withErrors(['password' => 'Incorrect password.']);
        }

        $request->session()->put(self::CODES_KEY, $this->twoFactor->newRecoveryCodes($person));

        return redirect()->route('merchant.two-factor.recovery-codes');
    }

    /** Moving to a new phone: forget the old authenticator and set up again. */
    public function changeDevice(Request $request): RedirectResponse
    {
        $person = $this->twoFactor->person($request);

        if (!$this->passwordMatches($request, $person)) {
            return back()->withErrors(['password' => 'Incorrect password.']);
        }

        $this->twoFactor->reset($person);

        return redirect()->route('merchant.two-factor.setup');
    }

    private function passwordMatches(Request $request, $person): bool
    {
        return Hash::check((string) $request->input('password'), $person->password);
    }

    private function limiterKey($person): string
    {
        return 'merchant-2fa:' . $this->twoFactor->identity($person);
    }

    /** Five tries a minute per person (teammates don't share the allowance). */
    private function tooManyAttempts($person): ?RedirectResponse
    {
        $key = $this->limiterKey($person);

        if (RateLimiter::tooManyAttempts($key, 5)) {
            return back()->withErrors(['code' => 'Too many attempts. Please wait ' . RateLimiter::availableIn($key) . ' seconds.']);
        }

        RateLimiter::hit($key, 60);

        return null;
    }
}
