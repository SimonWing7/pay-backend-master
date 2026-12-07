<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Mail\TwoFactorResetMail;
use App\Models\Merchant;
use App\Services\MerchantTwoFactorService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/** Edfundo resetting a merchant user's 2FA when they've lost their authenticator. */
class MerchantTwoFactorController extends Controller
{
    public function reset(Request $request, int $id, MerchantTwoFactorService $twoFactor): RedirectResponse
    {
        $merchant = Merchant::findOrFail($id);
        $data = $request->validate(['member_id' => 'nullable|integer']);

        $person = !empty($data['member_id'])
            ? $merchant->members()->findOrFail($data['member_id'])
            : $merchant;

        $twoFactor->reset($person);

        Log::info('Admin reset merchant 2FA', [
            'admin_id' => auth('admin')->id(),
            'merchant_id' => $merchant->id,
            'member_id' => $data['member_id'] ?? null,
        ]);

        $message = "Two-factor reset for {$person->email}. They'll set it up again at their next sign-in.";

        try {
            Mail::to($person->email)->send(new TwoFactorResetMail($person->name));
        } catch (\Throwable $e) {
            Log::error('2FA reset email failed', ['email' => $person->email, 'error' => $e->getMessage()]);
            $message .= ' (The notification email could not be sent, so please tell them.)';
        }

        return redirect()->route('admin.merchants.show', $merchant->id)->with('success', $message);
    }
}
