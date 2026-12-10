<h1 class="text-xl font-extrabold mb-1" style="color:#000026;">Your business registration</h1>
<p class="text-sm mb-6" style="color:#6b7280;">These come from your trade licence. We need them to set up your payouts, and to confirm who you are.</p>

<div class="rounded-xl p-4 mb-6 text-sm" style="background:#fffbeb;border:1px solid #fde68a;color:#92400e;">
    <i class="fas fa-file-lines"></i> Have your <strong>trade licence</strong> open. You can <strong>Save &amp; finish later</strong> and come back if you need to find it.
</div>

@include('merchant.onboarding._field', ['name' => 'trade_license_number', 'label' => 'Trade licence number', 'required' => true, 'placeholder' => 'e.g. 123456', 'hint' => 'Exactly as printed on your trade licence.'])
{{-- A textarea, not an input: browsers' autofill has dropped the email address
     into a one-line "address" box. street-address is the textarea autocomplete. --}}
<div class="mb-5">
    <label for="address" class="form-label">Registered business address <span style="color:#f87171;">*</span></label>
    <textarea name="address" id="address" rows="2" maxlength="255" autocomplete="street-address"
        class="form-input" style="{{ $errors->has('address') ? 'border-color:#f87171;' : '' }}"
        placeholder="e.g. Office 12, Al Quoz Business Centre">{{ old('address', $answers['address'] ?? '') }}</textarea>
    <p class="hint">The address on your trade licence (not an email address).</p>
    @error('address')<p class="field-error">{{ $message }}</p>@enderror
</div>
@include('merchant.onboarding._field', ['name' => 'city', 'label' => 'City', 'required' => true, 'placeholder' => 'e.g. Dubai', 'autocomplete' => 'address-level2'])
