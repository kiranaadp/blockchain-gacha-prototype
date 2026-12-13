@extends('layouts.player')

@section('title', 'Draw Result & Dispense')

@section('content')
@php
    $drawStatus = strtoupper((string) ($pull?->drawRecord?->draw_status ?? $pull?->status ?? 'UNKNOWN'));
    $dispenseStatus = strtoupper((string) ($pull?->dispenseJob?->status ?? 'NOT_STARTED'));
    $prizeId = $pull?->drawRecord?->prize_id;
    $isFulfilled = $drawStatus === 'FULFILLED' && $prizeId !== null && $prizeId !== '';
    $isPending = in_array($drawStatus, ['PREPARED', 'RESERVED', 'PENDING', 'VRF_PENDING'], true)
        || in_array($dispenseStatus, ['PREPARED', 'ACTUATING', 'COMMAND_SENT', 'WAITING'], true);
    $prizeArtworks = [
        'PRIZE_SSR' => 'images/kapsulchain/capsule-mascot.png',
        'PRIZE_RARE' => 'images/kapsulchain/prize-mint-neko.png',
        'PRIZE_COMMON' => 'images/kapsulchain/prize-origami-kitsune.png',
    ];
    $prizeImg = $prizeId ? ($prizeArtworks[strtoupper((string) $prizeId)] ?? 'images/kapsulchain/prize-origami-kitsune.png') : 'images/kapsulchain/capsule-mascot.png';
@endphp

<div class="min-h-screen w-full max-w-[390px] mx-auto flex flex-col relative pb-28"
     data-page="draw-result"
     @if ($pull)
         data-pull-id="{{ $pull->pull_id }}"
         data-poll-active="{{ $isPending ? '1' : '0' }}"
     @endif>
    <header class="px-page-margin pt-12 pb-gutter-md flex items-center justify-between gap-2">
        <div class="flex items-center gap-3 min-w-0">
            <a href="{{ $pull ? route('player.pulls.receipt', ['pull_id' => $pull->pull_id]) : route('player.history') }}"
               aria-label="Kembali"
               class="w-10 h-10 rounded border border-outline-variant bg-surface-container-lowest inline-flex items-center justify-center text-on-surface hover:bg-surface-container-low shrink-0">
                <span class="material-symbols-outlined text-[20px]">arrow_back</span>
            </a>
            <div class="min-w-0">
                <p class="font-label text-xs font-semibold text-on-surface-variant uppercase">Status Real-Time</p>
                <h1 class="font-headline text-[22px] leading-7 font-bold text-on-surface truncate">Draw Result</h1>
            </div>
        </div>
        @if ($pull)
            <button id="result-refresh-btn" type="button"
                    aria-label="Muat ulang status"
                    class="w-10 h-10 rounded border border-outline-variant bg-surface-container-lowest inline-flex items-center justify-center text-on-surface hover:bg-surface-container-low shrink-0">
                <span class="material-symbols-outlined text-[20px]">refresh</span>
            </button>
        @endif
    </header>

    <main class="px-page-margin flex flex-col gap-gutter-md">
        @if ($errorState === 'INVALID_FORMAT')
            <div class="rounded-md border border-error bg-error-container text-on-error-container p-5 text-center">
                <h2 class="font-title text-base font-semibold">Format Pull ID Tidak Valid</h2>
                <p class="font-body text-xs mt-1">Gunakan 66 karakter (<span class="font-mono">0x</span> + 64 hex).</p>
            </div>
        @elseif ($errorState === 'NOT_FOUND')
            <div class="rounded-md border border-error bg-error-container text-on-error-container p-5 text-center">
                <h2 class="font-title text-base font-semibold">Pull ID Tidak Ditemukan</h2>
                <p class="font-body text-xs mt-1">Transaksi tidak ditemukan pada backend.</p>
            </div>
        @elseif ($errorState === 'FORBIDDEN')
            <div class="rounded-md border border-error bg-error-container text-on-error-container p-5 text-center flex flex-col gap-2">
                <h2 class="font-title text-base font-semibold">Akses Ditolak</h2>
                <p class="font-body text-xs">Hasil ini milik akun lain. Gunakan Audit Publik untuk verifikasi on-chain.</p>
                <a href="{{ route('player.verify', ['pullId' => $requestedPullId]) }}" class="mt-1 inline-flex justify-center py-2 px-4 rounded bg-primary text-on-primary font-label text-xs font-semibold">Buka Audit Publik</a>
            </div>
        @elseif ($pull)
            {{-- Prize Visual Card (ONLY reveals prize when VRF FULFILLED) --}}
            <section class="rounded-md border border-outline-variant bg-surface-container-lowest overflow-hidden">
                <div class="p-5 flex flex-col items-center text-center gap-3">
                    <div class="w-32 h-32 rounded-md border border-outline-variant bg-surface-container-low overflow-hidden flex items-center justify-center">
                        <img id="result-prize-img" src="{{ asset($prizeImg) }}" alt="KapsulChain Prize" class="w-full h-full object-cover {{ $isFulfilled ? '' : 'opacity-60 grayscale' }}">
                    </div>
                    <div>
                        <p id="result-headline-label" class="font-label text-xs font-semibold uppercase tracking-wide {{ $isFulfilled ? 'text-tertiary' : 'text-warning' }}">
                            {{ $isFulfilled ? 'Undian VRF Selesai' : 'Menunggu Hasil Undian' }}
                        </p>
                        <h2 id="result-prize-title" class="font-headline text-[22px] font-bold text-on-surface mt-0.5">
                            {{ $isFulfilled ? "Hadiah: {$prizeId}" : 'Belum Ada Hasil VRF' }}
                        </h2>
                        <p id="result-prize-note" class="font-body text-xs text-on-surface-variant mt-1">
                            @if ($isFulfilled)
                                Hasil ditentukan oleh Chainlink VRF dan dicatat terpisah dari status pengeluaran kapsul fisik.
                            @else
                                Aplikasi tidak menampilkan hadiah sebelum Chainlink VRF menyelesaikan undian pada backend/blockchain.
                            @endif
                        </p>
                    </div>
                </div>
            </section>

            {{-- Separate Draw Status vs Physical Dispense Status --}}
            <section aria-label="Pemisahan Status Undian dan Dispense" class="rounded-md border border-outline-variant bg-surface-container-lowest p-4 flex flex-col gap-3">
                <h3 class="font-title text-sm font-semibold text-on-surface">Pemisahan Status (VRF vs Fisik)</h3>

                <div class="p-3 rounded bg-surface-container-low border border-outline-variant flex items-center justify-between gap-2">
                    <div>
                        <p class="font-label text-xs font-semibold text-on-surface">Status Undian (Blockchain / VRF)</p>
                        <p class="font-body text-[11px] text-on-surface-variant">Pencatatan acak terverifikasi</p>
                    </div>
                    <span id="result-draw-badge">
                        <x-status-badge :status="$drawStatus" />
                    </span>
                </div>

                <div class="p-3 rounded bg-surface-container-low border border-outline-variant flex items-center justify-between gap-2">
                    <div>
                        <p class="font-label text-xs font-semibold text-on-surface">Status Dispense (Mesin / ESP32)</p>
                        <p class="font-body text-[11px] text-on-surface-variant">Pengeluaran kapsul fisik oleh sensor</p>
                    </div>
                    <span id="result-dispense-badge">
                        <x-status-badge :status="$dispenseStatus" />
                    </span>
                </div>

                <p class="font-body text-[11px] text-on-surface-variant leading-relaxed">
                    Status <span class="font-mono">FULFILLED</span> dari VRF <strong>tidak otomatis</strong> berarti kapsul fisik telah keluar (<span class="font-mono">DISPENSED</span>). Status <span class="font-mono">UNKNOWN</span> harus direkonsiliasi operator.
                </p>
            </section>

            {{-- Refund Card (ONLY rendered when backend refund record exists) --}}
            <section id="result-refund-card" class="{{ $pull->refund ? '' : 'hidden' }} rounded-md border border-error bg-error-container text-on-error-container p-4 flex flex-col gap-1.5">
                <div class="flex items-center justify-between">
                    <h3 class="font-label text-xs font-semibold uppercase">Informasi Refund</h3>
                    <span id="result-refund-status" class="font-mono text-[11px] font-semibold">{{ $pull->refund?->status ?? '' }}</span>
                </div>
                <p id="result-refund-reason" class="font-body text-xs">{{ $pull->refund?->reason_code ?? '' }}</p>
                <p id="result-refund-amount" class="font-mono text-sm font-semibold tabular-nums">
                    @if ($pull->refund)
                        Rp{{ number_format((int) ($pull->refund->amount ?? $pull->price_idr), 0, ',', '.') }}
                    @endif
                </p>
            </section>

            {{-- Full Pull ID Copy --}}
            <x-pull-id-card :pull-id="$pull->pull_id" label="FULL PULL ID" />

            <p id="result-poll-status" class="font-body text-[11px] text-on-surface-variant text-center">
                @if ($isPending)
                    Pembaruan otomatis aktif (interval 4 detik, dibatasi 20 percobaan).
                @else
                    Status terakhir dimuat dari backend Laravel.
                @endif
            </p>

            <div class="flex flex-col gap-2">
                <a href="{{ route('player.verify', ['pullId' => $pull->pull_id]) }}"
                   class="w-full inline-flex items-center justify-center gap-2 min-h-[48px] px-4 rounded bg-secondary text-on-secondary font-label text-sm font-semibold hover:opacity-95">
                    <span class="material-symbols-outlined text-[20px]">verified</span>
                    <span>Verify Your Draw</span>
                </a>
                <a href="{{ route('player.history') }}"
                   class="w-full inline-flex items-center justify-center gap-2 min-h-[44px] px-4 rounded border border-outline-variant bg-surface-container-lowest text-on-surface font-label text-sm font-semibold hover:bg-surface-container-low">
                    <span>Kembali ke Riwayat</span>
                </a>
            </div>
        @endif
    </main>

    <x-bottom-navigation active="history" />
</div>
@endsection
