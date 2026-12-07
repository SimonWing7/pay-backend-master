<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>@yield('title') - Edfundo Pay</title>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <script src="https://cdn.tailwindcss.com"></script>
    <style>* { font-family: 'Plus Jakarta Sans', sans-serif; }</style>
</head>
<body class="min-h-screen flex items-center justify-center py-8" style="background-color:#000026;">
    <div class="w-full max-w-md px-4">
        <div class="text-center mb-6">
            <img src="/images/edfundo-logo-white.png" alt="Edfundo Pay" class="h-10 w-auto mx-auto mb-4">
            <h1 class="text-xl font-extrabold text-white">@yield('title')</h1>
            <p class="text-sm mt-1 text-white/60">@yield('subtitle')</p>
        </div>

        <div class="bg-white rounded-2xl p-6 sm:p-8 shadow-2xl">
            @if(session('help_sent'))
                <div class="bg-green-50 border border-green-200 text-green-800 text-sm rounded-lg px-4 py-3 mb-5">{{ session('help_sent') }}</div>
            @endif
            @if($errors->any())
                <div class="bg-red-50 border border-red-200 text-red-800 text-sm rounded-lg px-4 py-3 mb-5">
                    @foreach($errors->all() as $error)<p>{{ $error }}</p>@endforeach
                </div>
            @endif

            @yield('body')
        </div>

        <form method="POST" action="{{ route('merchant.logout') }}" class="text-center mt-5">
            @csrf
            <button type="submit" class="text-sm text-white/60 hover:text-white underline">Sign out</button>
        </form>
    </div>
</body>
</html>
