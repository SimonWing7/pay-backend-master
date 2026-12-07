<details class="mt-6 border-t border-gray-100 pt-4" @if($errors->has('help') || session('help_sent')) open @endif>
    <summary class="cursor-pointer text-sm font-semibold" style="color:#3d01bd;">Can't get your code? Contact Edfundo Pay</summary>
    <p class="text-xs text-gray-500 mt-2 mb-3">Lost your phone, changed phone, or the app isn't working? Send us a request. We'll contact you to confirm it's you, then reset your two-factor sign-in.</p>
    <form method="POST" action="{{ route('merchant.two-factor.help') }}">
        @csrf
        <p class="text-xs text-gray-500 mb-2">Sending as <strong>{{ $person->email }}</strong></p>
        <input type="text" name="phone" maxlength="50" placeholder="Phone number to reach you (optional)"
            class="w-full border border-gray-200 rounded-lg px-3 py-2 text-sm mb-2">
        <textarea name="message" rows="2" maxlength="1000" placeholder="What happened? (optional)"
            class="w-full border border-gray-200 rounded-lg px-3 py-2 text-sm mb-2"></textarea>
        <button type="submit" class="w-full border border-gray-300 rounded-lg py-2 text-sm font-bold text-gray-700 hover:bg-gray-50">Send reset request</button>
    </form>
    @if(config('two_factor.support_email'))
        <p class="text-xs text-gray-400 mt-2">Or email <a class="underline" href="mailto:{{ config('two_factor.support_email') }}">{{ config('two_factor.support_email') }}</a>.</p>
    @endif
</details>
