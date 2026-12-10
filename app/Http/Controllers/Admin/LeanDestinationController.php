<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Merchant;
use App\Services\LeanService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\View\View;

class LeanDestinationController extends Controller
{
    public function create(Request $request): View
    {
        $merchantId = $request->integer('merchant');

        return view('admin.lean-destinations.create', [
            'prefill'  => $this->prefillFromOnboarding($merchantId),
            // When opened from a merchant's Onboarding card, the new ID is saved on them.
            'merchant' => $merchantId ? Merchant::find($merchantId) : null,
        ]);
    }

    /**
     * Fill the form from what a merchant entered in onboarding, so Edfundo
     * doesn't re-key bank details. Nothing is sent to Lean until they submit.
     */
    private function prefillFromOnboarding(int $merchantId): array
    {
        $merchant = $merchantId ? Merchant::find($merchantId) : null;
        $onboarding = $merchant?->onboarding;

        if (!$onboarding) {
            return [];
        }

        $bank = $onboarding->step('bank');
        $registration = $onboarding->step('registration');
        $business = $onboarding->step('business');

        return array_filter([
            'display_name' => $business['trading_name'] ?? null,
            // Lean only accepts letters, numbers and spaces in the legal name.
            'name' => isset($bank['account_holder_name']) ? trim(preg_replace('/[^A-Za-z0-9 ]/', '', $bank['account_holder_name'])) : null,
            // Never pre-fill an email address as the bank account's address.
            'address' => preg_match(\App\Services\OnboardingService::EMAIL_LIKE, (string) ($registration['address'] ?? '')) ? null : ($registration['address'] ?? null),
            'city' => $registration['city'] ?? null,
            'account_number' => $bank['account_number'] ?? null,
            'swift_code' => $bank['swift_code'] ?? null,
            'iban' => $bank['iban'] ?? null,
            'trade_license_number' => $registration['trade_license_number'] ?? null,
        ], fn ($v) => $v !== null && $v !== '');
    }

    public function store(Request $request, LeanService $lean): RedirectResponse
    {
        $validator = Validator::make($request->all(), [
            'display_name'          => 'required|string|max:255',
            'name'                  => 'required|string|max:255',
            'address'               => 'required|string|max:255',
            'city'                  => 'required|string|max:255',
            'account_number'        => 'required|string|max:100',
            'swift_code'            => 'required|string|max:20',
            'iban'                  => 'required|string|max:34',
            'bank_type'             => 'nullable|string|max:20',
            'trade_license_number'  => 'required|string|max:100',
            'merchant_id'           => 'nullable|integer|exists:merchants,id',
        ]);

        if ($validator->fails()) {
            return redirect()->route('admin.lean-destinations.create', array_filter(['merchant' => $request->input('merchant_id')]))
                ->withErrors($validator)
                ->withInput();
        }

        $data = $validator->validated();
        $merchantId = $data['merchant_id'] ?? null;
        unset($data['merchant_id']);

        $result = $lean->createDestination($data);

        if (!$result['success']) {
            return redirect()->route('admin.lean-destinations.create', array_filter(['merchant' => $merchantId]))
                ->withInput()
                ->with('error', 'Lean rejected the request: ' . ($result['error'] ?? 'unknown error'));
        }

        $message = 'Destination created. Copy the ID below into the merchant or entity record.';
        $merchant = $merchantId ? Merchant::find($merchantId) : null;

        // Opened from a merchant's Onboarding card: save the ID on them so it
        // never has to be copied by hand. A merchant who already has a
        // destination keeps it; the new ID is only shown.
        if ($merchant) {
            if (empty($merchant->lean_destination_id)) {
                $merchant->update(['lean_destination_id' => $result['destination_id']]);
                $message = "Destination created and saved on {$merchant->name}. Nothing more to paste.";
            } else {
                $message = "Destination created, but {$merchant->name} already has a destination ID, so it was not replaced. The new ID is below if you want to use it.";
            }
        }

        return redirect()->route('admin.lean-destinations.create')
            ->with('success', $message)
            ->with('destination_id', $result['destination_id'])
            ->with('back_merchant', $merchant ? ['id' => $merchant->id, 'name' => $merchant->name] : null);
    }
}
