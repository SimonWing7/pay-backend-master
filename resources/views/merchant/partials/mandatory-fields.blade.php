{{-- Read-only reminder of what every payer is always asked for. --}}
<div class="mb-5">
    <p class="text-xs font-semibold text-gray-500 uppercase tracking-wide mb-2">Mandatory Fields</p>
    <p class="text-xs text-gray-400 mb-3">Always collected from the payer. You cannot remove these.</p>
    <div class="flex flex-wrap gap-2">
        @foreach(['Name', 'Email', 'Mobile Number'] as $label)
        <span style="display:inline-flex;align-items:center;gap:6px;padding:6px 12px;border-radius:8px;font-size:12px;font-weight:600;background:#f0f1f5;color:#4b5563;border:1px solid #e2e5ef;">
            <i class="fas fa-lock text-gray-400" style="font-size:10px;"></i> {{ $label }}
        </span>
        @endforeach
    </div>
</div>
