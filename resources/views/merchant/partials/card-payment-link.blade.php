{{-- Optional card payment link from the merchant's own gateway. Expects: $value (current URL or null), $what ('product' | 'payment link'). --}}
<div class="mb-6">
    <label for="fallback_payment_url" class="form-label">Card payment link <span class="text-gray-400 font-normal">(optional)</span></label>
    <input type="url" name="fallback_payment_url" id="fallback_payment_url"
        value="{{ old('fallback_payment_url', $value ?? '') }}"
        class="form-input @error('fallback_payment_url') border-red-400 @enderror"
        placeholder="https://buy.stripe.com/your-link" maxlength="2048">
    <p class="text-xs text-gray-400 mt-1">
        Already have a payment gateway? Paste the payment link for this {{ $what }} here. Payers whose bank isn't supported see a "Pay by card" button that opens it.
        It must start with https://. Leave empty to use the gateway link in your Settings, if you have one.
    </p>
    <p class="text-xs text-amber-600 mt-1">
        Payments made through your own gateway aren't tracked by Edfundo Pay: they won't show as Paid here, so reconcile them in your gateway. The link should be for the same amount as this {{ $what }}.
    </p>
    @error('fallback_payment_url')
        <p class="text-red-500 text-xs mt-1">{{ $message }}</p>
    @enderror
</div>
