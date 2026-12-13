@extends('layouts.player')

@section('title', 'Riwayat Transaksi')

@section('content')
@php
    $filters = [
        'ALL' => 'Semua',
        'PULL' => 'Pull',
        'TOPUP' => 'Top-Up',
        'REFUND' => 'Refund',
        'PENDING' => 'Pending',
        'COMPLETED' => 'Selesai',
        'FAILED' => 'Gagal',
    ];
@endphp

<div class="min-h-screen w-full max-w-[390px] mx-auto flex flex-col relative pb-28" data-page="history">
    <header class="px-page-margin pt-12 pb-gutter-sm">
        <p class="font-label text-xs font-semibold text-on-surface-variant uppercase">Arsip Akun</p>
        <h1 class="font-headline text-[24px] leading-8 font-bold text-on-surface">Riwayat Transaksi</h1>
    </header>

    <main class="px-page-margin flex flex-col gap-gutter-md">
        {{-- Search & Filter Chips --}}
        <div class="flex flex-col gap-2.5">
            <div class="relative">
                <span class="material-symbols-outlined text-[18px] text-on-surface-variant absolute left-3 top-1/2 -translate-y-1/2">search</span>
                <input id="history-search"
                       type="search"
                       placeholder="Cari Pull ID, Order ID, atau mesin..."
                       class="w-full min-h-[42px] pl-10 pr-3 rounded border border-outline-variant bg-surface-container-lowest font-body text-xs text-on-surface focus:outline-none focus:border-secondary">
            </div>

            <div class="flex gap-1.5 overflow-x-auto pb-1 no-scrollbar" role="tablist" aria-label="Filter transaksi">
                @foreach ($filters as $key => $label)
                    <button type="button"
                            data-history-filter="{{ $key }}"
                            class="history-filter-chip shrink-0 px-3 py-1.5 rounded-full font-label text-xs font-semibold border transition-colors {{ $key === 'ALL' ? 'bg-primary text-on-primary border-primary' : 'bg-surface-container-lowest text-on-surface-variant border-outline-variant hover:border-secondary' }}">
                        {{ $label }}
                    </button>
                @endforeach
            </div>
        </div>

        {{-- Transaction List (Real DB Records Only) --}}
        <section id="history-list" class="rounded-md border border-outline-variant bg-surface-container-lowest divide-y divide-outline-variant overflow-hidden">
            @forelse ($pulls as $pull)
                @php
                    $status = strtoupper((string) $pull->status);
                    $group = match (true) {
                        in_array($status, ['FULFILLED', 'COMPLETED'], true) => 'COMPLETED',
                        in_array($status, ['FAILED', 'CANCELLED', 'EXPIRED'], true) => 'FAILED',
                        default => 'PENDING',
                    };
                    $hasRefund = (bool) $pull->refund;
                    $searchBlob = strtolower($pull->pull_id.' '.($pull->machine?->machine_code ?? '').' '.$status);
                @endphp
                <button type="button"
                        class="history-row w-full text-left px-3.5 py-3 flex items-center justify-between gap-2 hover:bg-surface-container-low"
                        data-type="{{ $hasRefund ? 'REFUND' : 'PULL' }}"
                        data-status-group="{{ $group }}"
                        data-search="{{ $searchBlob }}"
                        data-open-pull-modal
                        data-pull-id="{{ $pull->pull_id }}"
                        data-pull-status="{{ $status }}"
                        data-machine="{{ $pull->machine?->machine_code ?? '-' }}"
                        data-amount="Rp{{ number_format((int) $pull->price_idr, 0, ',', '.') }}"
                        data-date="{{ $pull->created_at?->format('d M Y, H:i') }}"
                        data-receipt-url="{{ route('player.pulls.receipt', ['pull_id' => $pull->pull_id]) }}"
                        data-result-url="{{ route('player.pulls.result', ['pull_id' => $pull->pull_id]) }}"
                        data-verify-url="{{ route('player.verify', ['pullId' => $pull->pull_id]) }}">
                    <div class="flex items-center gap-2.5 min-w-0">
                        <span class="w-9 h-9 rounded {{ $hasRefund ? 'bg-error-container text-on-error-container' : 'bg-secondary-container text-on-secondary-container' }} inline-flex items-center justify-center shrink-0">
                            <span class="material-symbols-outlined text-[18px]">{{ $hasRefund ? 'assignment_return' : 'casino' }}</span>
                        </span>
                        <div class="min-w-0">
                            <p class="font-label text-sm font-semibold text-on-surface truncate">
                                {{ $hasRefund ? 'Gacha Pull (Refund)' : 'Gacha Pull' }} · {{ $pull->machine?->machine_code ?? '-' }}
                            </p>
                            <p class="font-mono text-[11px] text-on-surface-variant truncate">{{ substr($pull->pull_id, 0, 14) }}…{{ substr($pull->pull_id, -6) }}</p>
                            <p class="font-body text-[10px] text-on-surface-variant">{{ $pull->created_at?->format('d M Y, H:i') }}</p>
                        </div>
                    </div>
                    <div class="text-right shrink-0">
                        <p class="font-mono text-xs font-semibold text-on-surface tabular-nums">-Rp{{ number_format((int) $pull->price_idr, 0, ',', '.') }}</p>
                        <x-status-badge :status="$status" class="mt-1" />
                    </div>
                </button>
            @empty
            @endforelse

            @foreach ($topups as $order)
                @php
                    $status = strtoupper((string) ($order->local_status ?? $order->status ?? 'PENDING'));
                    $group = match (true) {
                        in_array($status, ['SETTLED', 'CONFIRMED', 'COMPLETED'], true) => 'COMPLETED',
                        in_array($status, ['FAILED', 'EXPIRED', 'CANCELLED'], true) => 'FAILED',
                        default => 'PENDING',
                    };
                    $searchBlob = strtolower($order->order_id.' '.$order->payment_method.' '.$status);
                @endphp
                <a href="{{ route('player.wallet') }}"
                   class="history-row w-full text-left px-3.5 py-3 flex items-center justify-between gap-2 hover:bg-surface-container-low"
                   data-type="TOPUP"
                   data-status-group="{{ $group }}"
                   data-search="{{ $searchBlob }}">
                    <div class="flex items-center gap-2.5 min-w-0">
                        <span class="w-9 h-9 rounded bg-tertiary-container text-on-tertiary-container inline-flex items-center justify-center shrink-0">
                            <span class="material-symbols-outlined text-[18px]">qr_code_2</span>
                        </span>
                        <div class="min-w-0">
                            <p class="font-label text-sm font-semibold text-on-surface truncate">Top-Up {{ strtoupper((string) $order->payment_method) }}</p>
                            <p class="font-mono text-[11px] text-on-surface-variant truncate">{{ $order->order_id }}</p>
                            <p class="font-body text-[10px] text-on-surface-variant">{{ $order->created_at?->format('d M Y, H:i') }}</p>
                        </div>
                    </div>
                    <div class="text-right shrink-0">
                        <p class="font-mono text-xs font-semibold text-tertiary tabular-nums">+Rp{{ number_format((int) $order->amount, 0, ',', '.') }}</p>
                        <x-status-badge :status="$status" class="mt-1" />
                    </div>
                </a>
            @endforeach

            @if ($pulls->isEmpty() && $topups->isEmpty())
                <div class="p-8 text-center flex flex-col items-center gap-2">
                    <span class="material-symbols-outlined text-[36px] text-on-surface-variant">receipt_long</span>
                    <p class="font-title text-sm font-semibold text-on-surface">Belum Ada Transaksi</p>
                    <p class="font-body text-xs text-on-surface-variant">Riwayat top-up dan pull gacha asli dari database akan muncul di sini.</p>
                    <a href="{{ route('player.wallet') }}" class="mt-2 px-4 py-2 rounded bg-secondary text-on-secondary font-label text-xs font-semibold">Isi Saldo</a>
                </div>
            @endif

            <div id="history-empty-filter" class="hidden p-6 text-center">
                <p class="font-body text-xs text-on-surface-variant">Tidak ada transaksi yang cocok dengan filter saat ini.</p>
            </div>
        </section>

        @if ($pulls->hasPages())
            <div class="pt-1">
                {{ $pulls->links() }}
            </div>
        @endif
    </main>

    {{-- Pull ID Detail Modal --}}
    <dialog id="pull-detail-modal" class="w-[calc(100%-32px)] max-w-[358px] m-auto rounded-md border border-outline-variant bg-surface-container-lowest p-0 backdrop:bg-primary/60">
        <div class="p-4 flex flex-col gap-3">
            <div class="flex items-start justify-between gap-2">
                <div>
                    <p class="font-label text-[11px] font-semibold text-on-surface-variant uppercase">Detail Pull</p>
                    <h2 id="modal-machine" class="font-title text-base font-semibold text-on-surface">-</h2>
                </div>
                <button type="button" data-close-modal class="w-8 h-8 rounded border border-outline-variant inline-flex items-center justify-center text-on-surface-variant hover:text-on-surface">
                    <span class="material-symbols-outlined text-[18px]">close</span>
                </button>
            </div>

            <div class="p-3 rounded bg-primary text-on-primary flex flex-col gap-2">
                <span class="font-label text-[10px] font-semibold text-on-primary-container uppercase">FULL PULL ID (66 CHARS)</span>
                <p id="modal-pull-id" class="font-mono text-[11px] break-all leading-relaxed select-all">-</p>
                <button id="modal-copy-btn" type="button" data-copy-text="" data-copy-label="Copy Full Pull ID"
                        class="w-full min-h-[38px] rounded bg-secondary text-on-secondary font-label text-xs font-semibold inline-flex items-center justify-center gap-1.5">
                    <span class="material-symbols-outlined text-[16px]">content_copy</span>
                    <span>Copy Full Pull ID</span>
                </button>
            </div>

            <div class="grid grid-cols-2 gap-2 text-xs font-body">
                <div class="p-2.5 rounded bg-surface-container-low">
                    <p class="text-[10px] text-on-surface-variant uppercase font-label">Status</p>
                    <p id="modal-status" class="font-mono font-semibold text-on-surface mt-0.5">-</p>
                </div>
                <div class="p-2.5 rounded bg-surface-container-low">
                    <p class="text-[10px] text-on-surface-variant uppercase font-label">Biaya</p>
                    <p id="modal-amount" class="font-mono font-semibold text-on-surface mt-0.5">-</p>
                </div>
            </div>
            <p id="modal-date" class="font-body text-[11px] text-on-surface-variant text-center">-</p>

            <div class="flex flex-col gap-2 pt-1">
                <a id="modal-receipt-link" href="#" class="w-full text-center py-2.5 rounded bg-primary text-on-primary font-label text-xs font-semibold">Buka Pull ID Receipt</a>
                <a id="modal-result-link" href="#" class="w-full text-center py-2.5 rounded border border-outline-variant text-on-surface font-label text-xs font-semibold">Lihat Status Undian &amp; Dispense</a>
                <a id="modal-verify-link" href="#" class="w-full text-center py-2.5 rounded bg-secondary text-on-secondary font-label text-xs font-semibold">Verify Your Draw (Audit)</a>
            </div>
        </div>
    </dialog>

    <x-bottom-navigation active="history" />
</div>
@endsection
