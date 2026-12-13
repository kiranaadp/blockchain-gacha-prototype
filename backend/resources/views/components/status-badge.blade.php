@props(['status' => 'UNKNOWN', 'label' => null])

@php
    $normalized = strtoupper((string) $status);
    $variant = match ($normalized) {
        'FULFILLED', 'DISPENSED', 'COMPLETED', 'SETTLED', 'CONFIRMED', 'ACTIVE', 'ONLINE', 'AVAILABLE', 'RECORDED_ONCHAIN' => 'bg-tertiary-container text-on-tertiary-container',
        'PREPARED', 'RESERVED', 'PENDING', 'VRF_PENDING', 'ACTUATING', 'COMMAND_SENT', 'WAITING', 'CREATING', 'REFUND_PENDING', 'PENDING_AUDIT', 'UNKNOWN' => 'bg-warning-container text-on-warning-container',
        'FAILED', 'CANCELLED', 'EXPIRED', 'NOT_FOUND', 'INVALID', 'ERROR', 'REFUNDED' => 'bg-error-container text-on-error-container',
        default => 'bg-surface-container text-on-surface-variant',
    };
    $dot = match ($normalized) {
        'FULFILLED', 'DISPENSED', 'COMPLETED', 'SETTLED', 'CONFIRMED', 'ACTIVE', 'ONLINE', 'AVAILABLE', 'RECORDED_ONCHAIN' => 'bg-tertiary',
        'PREPARED', 'RESERVED', 'PENDING', 'VRF_PENDING', 'ACTUATING', 'COMMAND_SENT', 'WAITING', 'CREATING', 'REFUND_PENDING', 'PENDING_AUDIT', 'UNKNOWN' => 'bg-warning',
        'FAILED', 'CANCELLED', 'EXPIRED', 'NOT_FOUND', 'INVALID', 'ERROR', 'REFUNDED' => 'bg-error',
        default => 'bg-outline',
    };
@endphp

<span {{ $attributes->merge(['class' => "inline-flex items-center gap-1.5 px-2.5 py-0.5 rounded-full shrink-0 whitespace-nowrap {$variant}"]) }}>
    <span class="w-1.5 h-1.5 rounded-full {{ $dot }}" aria-hidden="true"></span>
    <span class="font-label text-[11px] font-semibold tracking-wide">{{ $label ?? $normalized }}</span>
</span>
