@extends('merchant.two-factor._shell')

@section('title', 'Set up two-factor sign-in')
@section('subtitle', 'Required to keep your account and payments safe')

@section('body')
    <ol class="text-sm text-gray-600 list-decimal list-inside space-y-1 mb-4">
        <li>Install an authenticator app on your phone, such as Google Authenticator or Microsoft Authenticator.</li>
        <li>In the app, add an account and scan this QR code.</li>
        <li>Type the 6-digit code the app shows.</li>
    </ol>

    <div class="flex justify-center bg-gray-50 rounded-lg p-4 mb-3">
        <img src="{{ $qr }}" alt="Two-factor setup QR code" style="width:200px;height:200px;">
    </div>
    <p class="text-xs text-gray-400 text-center mb-5">Can't scan it? Enter this key in the app:<br><span class="font-mono text-gray-600 break-all">{{ $secret }}</span></p>

    <form method="POST" action="{{ route('merchant.two-factor.setup.post') }}">
        @csrf
        <label for="code" class="block text-xs font-semibold text-gray-700 mb-1">6-digit code</label>
        <input type="text" name="code" id="code" required autofocus autocomplete="one-time-code" inputmode="numeric" maxlength="7"
            class="w-full border-2 border-gray-200 rounded-lg px-3 py-3 text-xl text-center tracking-widest mb-4" placeholder="000000">
        <button type="submit" class="w-full text-white font-bold rounded-lg py-3" style="background:linear-gradient(135deg,#3d01bd,#00bdff);">Turn on two-factor sign-in</button>
    </form>

    @include('merchant.two-factor._help')
@endsection
