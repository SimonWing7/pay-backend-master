<div class="card p-6 mb-6">
    <h3 class="text-sm font-semibold text-gray-700 mb-1">Two-factor sign-in</h3>
    <p class="text-xs text-gray-500 mb-4">Reset only after confirming it really is them, for example by calling a number you already hold. They set it up again at their next sign-in and are emailed that it was reset.</p>

    @php
        $logins = collect([['member_id' => null, 'who' => 'Main account login', 'person' => $merchant]])
            ->concat($merchant->members()->orderBy('name')->get()->map(
                fn ($m) => ['member_id' => $m->id, 'who' => $m->name . ' (' . $m->roleLabel() . ')', 'person' => $m]
            ));
    @endphp

    <div class="divide-y divide-gray-100">
        @foreach($logins as $login)
            <div class="flex flex-wrap items-center justify-between gap-2 py-2">
                <div>
                    <p class="text-sm font-semibold text-gray-700">{{ $login['who'] }}</p>
                    <p class="text-xs text-gray-400">{{ $login['person']->email }}</p>
                </div>
                @if($login['person']->hasTwoFactorEnabled())
                    <div class="flex items-center gap-3">
                        <span class="text-xs text-green-700">Set up {{ $login['person']->two_factor_confirmed_at->dubai()->format('j M Y') }}</span>
                        <form method="POST" action="{{ route('admin.merchants.two-factor.reset', $merchant->id) }}"
                              onsubmit="return confirm('Reset two-factor sign-in for this person? Only do this once you have confirmed their identity.')">
                            @csrf
                            @if($login['member_id'])<input type="hidden" name="member_id" value="{{ $login['member_id'] }}">@endif
                            <button type="submit" class="btn-secondary">Reset 2FA</button>
                        </form>
                    </div>
                @else
                    <span class="text-xs text-gray-400">Not set up yet</span>
                @endif
            </div>
        @endforeach
    </div>
</div>
