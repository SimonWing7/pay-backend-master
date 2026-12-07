<?php

namespace App\Services;

use App\Models\Merchant;
use App\Models\MerchantUser;
use Illuminate\Http\Request;

/**
 * 2FA for merchant dashboard sign-ins. The "person" is whoever is really at the
 * keyboard: the invited team member if there is one, otherwise the account's
 * own login. Each has their own authenticator and recovery codes.
 */
class MerchantTwoFactorService extends Service
{
    /** Session key proving this session has passed 2FA. */
    public const SESSION_KEY = 'merchant_2fa';

    public function __construct(protected TwoFactorService $engine)
    {
    }

    /** Needs `merchant.member` to have run, which resolves the team member. */
    public function person(Request $request): Merchant|MerchantUser
    {
        return $request->attributes->get('merchant_member') ?? auth('merchants')->user();
    }

    public function identity(Merchant|MerchantUser $person): string
    {
        return ($person instanceof MerchantUser ? 'member:' : 'merchant:') . $person->id;
    }

    /**
     * What the session must hold to count as verified. It includes when 2FA was
     * set up, so a reset or re-enrolment ends other sessions' verification.
     */
    private function stamp(Merchant|MerchantUser $person): string
    {
        return $this->identity($person) . ':' . $person->two_factor_confirmed_at?->timestamp;
    }

    public function markVerified(Request $request, Merchant|MerchantUser $person): void
    {
        $request->session()->put(self::SESSION_KEY, $this->stamp($person));
    }

    public function isVerified(Request $request, Merchant|MerchantUser $person): bool
    {
        return $person->hasTwoFactorEnabled()
            && $request->session()->get(self::SESSION_KEY) === $this->stamp($person);
    }

    public function newSecret(): string
    {
        return $this->engine->generateSecretKey();
    }

    public function qrCode(Merchant|MerchantUser $person, string $secret): string
    {
        // Name non-production entries apart, so a staging code isn't typed into live.
        $issuer = app()->environment('production') ? 'Edfundo Pay' : 'Edfundo Pay (' . app()->environment() . ')';
        $qr = $this->engine->getQrCodeInline($issuer, $person->email, $secret);

        return str_starts_with($qr, 'data:') ? $qr : 'data:image/svg+xml;base64,' . $qr;
    }

    /** @return array<int, string>|null Recovery codes to show once, or null if the code was wrong. */
    public function enable(Merchant|MerchantUser $person, string $secret, string $code): ?array
    {
        if (!$this->engine->verifyKey($secret, $this->digits($code))) {
            return null;
        }

        $codes = $this->engine->generateRecoveryCodes();

        $person->forceFill([
            'two_factor_secret' => $secret,
            'two_factor_recovery_codes' => $codes,
            'two_factor_confirmed_at' => now(),
        ])->save();

        return $codes;
    }

    /** Accepts an authenticator code, or a recovery code (which is then used up). */
    public function verify(Merchant|MerchantUser $person, string $code): bool
    {
        $digits = $this->digits($code);

        if (preg_match('/^\d{6}$/', $digits)) {
            return (bool) $this->engine->verifyKey($person->two_factor_secret, $digits);
        }

        $codes = $person->two_factor_recovery_codes ?? [];
        $index = array_search(strtoupper(trim($code)), $codes, true);

        if ($index === false) {
            return false;
        }

        unset($codes[$index]);
        $person->forceFill(['two_factor_recovery_codes' => array_values($codes)])->save();

        return true;
    }

    /** @return array<int, string> */
    public function newRecoveryCodes(Merchant|MerchantUser $person): array
    {
        $codes = $this->engine->generateRecoveryCodes();
        $person->forceFill(['two_factor_recovery_codes' => $codes])->save();

        return $codes;
    }

    /** Forget their authenticator: they must set up again at next sign-in. */
    public function reset(Merchant|MerchantUser $person): void
    {
        $person->forceFill([
            'two_factor_secret' => null,
            'two_factor_recovery_codes' => null,
            'two_factor_confirmed_at' => null,
        ])->save();
    }

    private function digits(string $code): string
    {
        return str_replace([' ', '-'], '', trim($code));
    }
}
