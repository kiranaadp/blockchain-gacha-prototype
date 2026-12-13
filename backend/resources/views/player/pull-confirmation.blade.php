@extends('layouts.player')

@section('title', 'Konfirmasi Pull')

@section('content')
@php
    $remaining = $wallet->available_balance - $priceIdr;
    $hasBalance = $wallet->available_balance >= $priceIdr;
    $hasNonce = $machineNonce !== '';
    $hasMachine = $machineCode !== '';
    $hasSigner = (bool) $primarySigner;
    $canSubmit = $hasBalance && $hasNonce && $hasMachine && $hasSigner;
    $prizeArtworks = [
        'PRIZE_SSR' => 'images/kapsulchain/capsule-mascot.png',
        'PRIZE_RARE' => 'images/kapsulchain/prize-mint-neko.png',
        'PRIZE_COMMON' => 'images/kapsulchain/prize-origami-kitsune.png',
    ];
@endphp

<div class="min-h-screen w-full max-w-[390px] mx-auto flex flex-col relative pb-12"
     data-page="pull-confirmation"
     data-machine-id="{{ $machineCode }}"
     data-machine-nonce="{{ $machineNonce }}"
     data-config-version="{{ $configVersion }}"
     data-chain-id="{{ $chainId }}"
     data-signer-address="{{ $primarySigner?->signer_address ?? '' }}"
     data-price-idr="{{ $priceIdr }}">
    <header class="px-page-margin pt-12 pb-gutter-md flex items-center gap-3">
        <a href="{{ route('player.scan') }}"
           aria-label="Kembali ke scan"
           class="w-10 h-10 rounded border border-outline-variant bg-surface-container-lowest inline-flex items-center justify-center text-on-surface hover:bg-surface-container-low shrink-0">
            <span class="material-symbols-outlined text-[20px]">arrow_back</span>
        </a>
        <div>
            <p class="font-label text-xs font-semibold text-on-surface-variant uppercase">Otorisasi EIP-712</p>
            <h1 class="font-headline text-[22px] leading-7 font-bold text-on-surface">Konfirmasi Pull</h1>
        </div>
    </header>

    <main class="px-page-margin flex flex-col gap-gutter-md">
        {{-- Machine & Config Summary --}}
        <section class="rounded-md border border-outline-variant bg-surface-container-lowest overflow-hidden">
            <div class="grid grid-cols-12">
                <div class="col-span-4 bg-surface-container-low">
                    <img src="{{ asset('images/kapsulchain/capsule-mascot.png') }}" alt="KapsulChain Capsule" class="w-full h-full object-cover min-h-[120px]">
                </div>
                <div class="col-span-8 p-3.5 flex flex-col justify-between gap-2">
                    <div>
                        <x-status-badge :status="$machine?->status ?? 'UNKNOWN'" class="mb-1" />
                        <h2 class="font-title text-base font-semibold text-on-surface leading-snug">{{ $machine?->name ?? 'Mesin Belum Dipilih' }}</h2>
                        <p class="font-mono text-xs text-on-surface-variant mt-0.5">{{ $machineCode ?: '-' }} · Config v{{ $configVersion }}</p>
                    </div>
                    <p class="font-mono text-sm font-semibold text-secondary tabular-nums">Rp{{ number_format($priceIdr, 0, ',', '.') }} / pull</p>
                </div>
            </div>
        </section>

        {{-- Pre-flight Requirements Checklist --}}
        @if (! $hasNonce)
            <div class="rounded-md border border-error bg-error-container text-on-error-container p-3 flex items-start gap-2">
                <span class="material-symbols-outlined text-[18px] shrink-0 mt-0.5">warning</span>
                <div class="font-body text-xs">
                    <p class="font-semibold">Machine Nonce Belum Ada</p>
                    <p class="mt-0.5">Kembali ke halaman Scan untuk memindai QR sesi mesin atau memasukkan nonce perangkat yang valid.</p>
                </div>
            </div>
        @endif

        @if (! $hasSigner)
            <div class="rounded-md border border-warning bg-warning-container text-on-warning-container p-3 flex items-start gap-2">
                <span class="material-symbols-outlined text-[18px] shrink-0 mt-0.5">link_off</span>
                <div class="font-body text-xs flex-1">
                    <p class="font-semibold">Signer EIP-712 Belum Terhubung</p>
                    <p class="mt-0.5">Backend membutuhkan tanda tangan EIP-712 asli dari wallet EVM yang terhubung ke akun Anda (Base Sepolia {{ $chainId }}).</p>
                    <a href="{{ route('player.profile') }}" class="inline-block mt-1.5 font-label font-semibold underline">Hubungkan Signer di Profile →</a>
                </div>
            </div>
        @endif

        @if (! $hasBalance)
            <div class="rounded-md border border-error bg-error-container text-on-error-container p-3 flex items-start gap-2">
                <span class="material-symbols-outlined text-[18px] shrink-0 mt-0.5">account_balance_wallet</span>
                <div class="font-body text-xs flex-1">
                    <p class="font-semibold">Saldo Tidak Mencukupi</p>
                    <p class="mt-0.5">Saldo tersedia Rp{{ number_format($wallet->available_balance, 0, ',', '.') }}, sedangkan biaya pull Rp{{ number_format($priceIdr, 0, ',', '.') }}.</p>
                    <a href="{{ route('player.wallet') }}" class="inline-block mt-1.5 font-label font-semibold underline">Top-Up Saldo →</a>
                </div>
            </div>
        @endif

        {{-- Cost & Balance Breakdown --}}
        <section aria-label="Rincian Biaya" class="rounded-md border border-outline-variant bg-surface-container-lowest p-4 flex flex-col gap-2.5">
            <h2 class="font-title text-sm font-semibold text-on-surface">Rincian Saldo &amp; Otorisasi</h2>
            <div class="flex justify-between text-xs font-body">
                <span class="text-on-surface-variant">Saldo Tersedia</span>
                <span class="font-mono font-semibold text-on-surface tabular-nums">Rp{{ number_format($wallet->available_balance, 0, ',', '.') }}</span>
            </div>
            <div class="flex justify-between text-xs font-body">
                <span class="text-on-surface-variant">Biaya 1× Pull</span>
                <span class="font-mono font-semibold text-secondary tabular-nums">-Rp{{ number_format($priceIdr, 0, ',', '.') }}</span>
            </div>
            <div class="flex justify-between text-sm font-body pt-2 border-t border-outline-variant">
                <span class="font-semibold text-on-surface">Estimasi Sisa</span>
                <span class="font-mono font-semibold tabular-nums {{ $remaining >= 0 ? 'text-tertiary' : 'text-error' }}">
                    Rp{{ number_format($remaining, 0, ',', '.') }}
                </span>
            </div>
            <div class="pt-2 border-t border-outline-variant flex flex-col gap-1 text-[11px] font-mono text-on-surface-variant">
                <div class="flex justify-between gap-2">
                    <span>Machine Nonce</span>
                    <span class="truncate max-w-[180px]">{{ $machineNonce ?: '-' }}</span>
                </div>
                <div class="flex justify-between gap-2">
                    <span>Signer</span>
                    <span class="truncate max-w-[180px]">{{ $primarySigner?->signer_address ?? 'Belum terhubung' }}</span>
                </div>
                <div class="flex justify-between gap-2">
                    <span>Chain ID</span>
                    <span>{{ $chainId }}</span>
                </div>
            </div>
        </section>

        {{-- Possible Prizes (from active config manifest) --}}
        @if (! empty($prizes))
            <section aria-label="Daftar Hadiah" class="flex flex-col gap-2">
                <h2 class="font-title text-sm font-semibold text-on-surface">Konfigurasi Hadiah (v{{ $configVersion }})</h2>
                <div class="rounded-md border border-outline-variant bg-surface-container-lowest divide-y divide-outline-variant">
                    @foreach ($prizes as $prize)
                        @php
                            $code = $prize['id'] ?? $prize['prize_code'] ?? $prize['code'] ?? 'PRIZE';
                            $weight = (int) ($prize['weight'] ?? 0);
                            $pct = $totalWeight > 0 ? round(($weight / $totalWeight) * 100, 1) : 0;
                            $img = $prizeArtworks[$code] ?? 'images/kapsulchain/prize-origami-kitsune.png';
                        @endphp
                        <div class="p-3 flex items-center gap-3">
                            <img src="{{ asset($img) }}" alt="{{ $prize['name'] ?? $code }}" class="w-10 h-10 rounded object-cover border border-outline-variant shrink-0">
                            <div class="min-w-0 flex-1">
                                <p class="font-label text-xs font-semibold text-on-surface truncate">{{ $prize['name'] ?? $code }}</p>
                                <p class="font-mono text-[10px] text-on-surface-variant">{{ $code }}</p>
                            </div>
                            <span class="font-mono text-xs font-semibold text-on-surface tabular-nums">{{ $pct }}%</span>
                        </div>
                    @endforeach
                </div>
            </section>
        @endif

        {{-- Progress & Error Feedback --}}
        <div id="pull-progress" class="hidden rounded-md bg-primary text-on-primary p-3.5 flex items-center gap-3">
            <span class="material-symbols-outlined text-[20px] text-secondary animate-spin">progress_activity</span>
            <div>
                <p id="pull-progress-title" class="font-label text-xs font-semibold">Memproses...</p>
                <p id="pull-progress-desc" class="font-body text-[11px] text-on-primary-container mt-0.5"></p>
            </div>
        </div>

        <div id="pull-error" class="hidden rounded-md bg-error-container text-on-error-container p-3 font-body text-xs leading-relaxed"></div>

        <div id="pull-partial-state" class="hidden rounded-md border border-warning bg-warning-container text-on-warning-container p-3.5 flex flex-col gap-2">
            <p class="font-label text-xs font-semibold">Pull Sudah Disiapkan (PREPARED)</p>
            <p class="font-body text-xs">Backend telah membuat Pull ID asli di bawah ini, namun tanda tangan EIP-712 belum dikonfirmasi. Anda dapat mengulang tanda tangan atau membuka struk.</p>
            <p id="partial-pull-id" class="font-mono text-[11px] break-all font-semibold"></p>
            <div class="flex gap-2">
                <a id="partial-receipt-link" href="#" class="flex-1 text-center py-2 rounded bg-primary text-on-primary font-label text-xs font-semibold">Lihat Struk</a>
                <button id="retry-confirm-btn" type="button" class="flex-1 py-2 rounded bg-secondary text-on-secondary font-label text-xs font-semibold">Ulangi Tanda Tangan</button>
            </div>
        </div>

        <button id="initiate-pull-btn"
                type="button"
                @disabled(! $canSubmit)
                class="w-full inline-flex items-center justify-center gap-2 min-h-[50px] px-4 rounded bg-secondary text-on-secondary font-label text-sm font-semibold hover:opacity-95 active:scale-[0.98] disabled:opacity-45 disabled:cursor-not-allowed">
            <span class="material-symbols-outlined text-[20px]" aria-hidden="true">draw</span>
            <span>Siapkan Pull &amp; Tanda Tangani (EIP-712)</span>
        </button>

        <p class="font-body text-[11px] text-on-surface-variant text-center leading-relaxed">
            Pull ID resmi (66 karakter) dibuat oleh backend Laravel melalui <span class="font-mono">POST /api/v1/pulls/prepare</span>. Tidak ada tanda tangan palsu atau pembuatan ID lokal.
        </p>
    </main>
</div>
@endsection
