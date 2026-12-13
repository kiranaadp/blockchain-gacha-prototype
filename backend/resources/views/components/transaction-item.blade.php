@props([
    'type' => 'PULL',
    'title' => '',
    'subtitle' => '',
    'amountText' => '',
    'amountClass' => 'text-on-surface',
    'status' => 'PENDING',
    'href' => '#',
])

@php
    $iconWrap = match ($type) {
        'TOPUP' => 'bg-tertiary-container text-on-tertiary-container',
        'REFUND' => 'bg-error-container text-on-error-container',
        default => 'bg-secondary-container text-on-secondary-container',
    };
    $icon = match ($type) {
        'TOPUP' => 'qr_code_2',
        'REFUND' => 'assignment_return',
        default => 'casino',
    };
@endphp

<a href="{{ $href }}" class="py-3 flex items-center justify-between gap-gutter-sm hover:bg-surface-container-low px-1">
    <div class="flex items-center gap-gutter-sm min-w-0">
        <span class="w-9 h-9 rounded {{ $iconWrap }} inline-flex items-center justify-center shrink-0">
            <span class="material-symbols-outlined text-[18px]" aria-hidden="true">{{ $icon }}</span>
        </span>
        <div class="min-w-0">
            <p class="font-label text-sm font-semibold text-on-surface truncate">{{ $title }}</p>
            <p class="font-mono text-xs text-on-surface-variant truncate">{{ $subtitle }}</p>
        </div>
    </div>
    <div class="text-right shrink-0">
        <p class="font-mono text-sm font-semibold tabular-nums {{ $amountClass }}">{{ $amountText }}</p>
        <x-status-badge :status="$status" class="mt-0.5" />
    </div>
</a>
