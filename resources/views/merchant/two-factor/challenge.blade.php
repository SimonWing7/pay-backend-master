@extends('merchant.two-factor._shell')

@section('title', 'Verification required')
@section('subtitle', 'Enter the code from your authenticator app')

@section('body')
    <form method="POST" action="{{ route('merchant.two-factor.challenge.post') }}">
        @csrf
        <label for="code" class="block text-xs font-semibold text-gray-700 mb-1">6-digit code</label>
        <input type="text" name="code" id="code" required autofocus autocomplete="one-time-code" maxlength="12"
            class="w-full border-2 border-gray-200 rounded-lg px-3 py-3 text-xl text-center tracking-widest" placeholder="000000">
        <p class="text-xs text-gray-400 mt-2 mb-4">No access to your app? Enter one of your recovery codes instead.</p>
        <button type="submit" class="w-full text-white font-bold rounded-lg py-3" style="background:linear-gradient(135deg,#3d01bd,#00bdff);">Verify</button>
    </form>

    @include('merchant.two-factor._help')
@endsection
