@extends('merchant.two-factor._shell')

@section('title', 'Save your recovery codes')
@section('subtitle', 'You will only see these once')

@section('body')
    <p class="text-sm text-gray-600 mb-4">If you lose your phone, each of these codes signs you in <strong>once</strong>. Keep them somewhere safe, not on the same phone.</p>
    <div class="grid grid-cols-2 gap-2 bg-gray-50 rounded-lg p-4 mb-5 font-mono text-sm text-gray-800 text-center">
        @foreach($codes as $code)<span>{{ $code }}</span>@endforeach
    </div>
    <a href="{{ route('merchant.two-factor.done') }}" class="block text-center text-white font-bold rounded-lg py-3" style="background:linear-gradient(135deg,#3d01bd,#00bdff);">I've saved them, continue</a>
@endsection
