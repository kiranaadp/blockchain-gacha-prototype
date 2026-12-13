@extends('layouts.player')

@section('title', 'Profile & Settings')

@section('content')
@php
    $initials = collect(explode(' ', trim($user->name)))
        ->filter()
        ->take(2)
        ->map(fn (string $part) => strtoupper(mb_substr($part, 0, 1)))
        ->implode('') ?: 'KC';
@endphp

<div class="min-h-screen w-full max-w-[390px] mx-auto flex flex-col relative pb-28"
     data-page="profile"
     data-chain-id="{{ $chainId }}">
    <header class="px-page-margin pt-12 pb-gutter-md">
        <p class="font-label text-xs font-semibold text-on-surface-variant uppercase">Akun Pemain</p>
        <h1 class="font-headline text-[24px] leading-8 font-bold text-on-surface">Profile &amp; Settings</h1>
    </header>

    <main class="px-page-margin flex flex-col gap-gutter-md">
        {{-- Player Identity Card --}}
        <section class="rounded-md border border-outline-variant bg-surface-container-lowest p-4 flex items-center gap-3.5">
            <div class="w-14 h-14 rounded-full bg-primary text-on-primary flex items-center justify-center font-headline text-xl font-bold shrink-0">
                {{ $initials }}
            </div>
            <div class="min-w-0 flex-1">
                <h2 class="font-title text-base font-semibold text-on-surface truncate">{{ $user->name }}</h2>
                <p class="font-body text-xs text-on-surface-variant truncate">{{ $user->email }}</p>
                <p class="font-mono text-[11px] text-tertiary font-semibold mt-1">
                    Saldo: Rp{{ number_format($wallet->available_balance, 0, ',', '.') }}
                </p>
            </div>
            <a href="{{ route('player.wallet') }}" class="px-3 py-1.5 rounded border border-outline-variant font-label text-xs font-semibold text-on-surface hover:bg-surface-container-low shrink-0">
                Wallet
            </a>
        </section>

        {{-- Linked EVM Signer Section (Honest EIP-712 Architecture) --}}
        <section aria-label="Signer Blockchain EIP-712" class="rounded-md border border-outline-variant bg-surface-container-lowest p-4 flex flex-col gap-3">
            <div class="flex items-start justify-between gap-2">
                <div>
                    <h2 class="font-title text-sm font-semibold text-on-surface">Linked EVM Signer</h2>
                    <p class="font-body text-[11px] text-on-surface-variant mt-0.5">Jaringan Base Sepolia (Chain ID: {{ $chainId }})</p>
                </div>
                <span id="signer-status-badge">
                    <x-status-badge :status="$primarySigner ? 'ACTIVE' : 'UNKNOWN'" :label="$primarySigner ? 'TERHUBUNG' : 'BELUM ADA'" />
                </span>
            </div>

            @if ($primarySigner)
                <div class="p-3 rounded bg-surface-container-low border border-outline-variant flex flex-col gap-1.5">
                    <div class="flex items-center justify-between">
                        <span class="font-label text-[10px] font-semibold text-on-surface-variant uppercase">Alamat Publik Signer</span>
                        <button type="button"
                                data-copy-text="{{ $primarySigner->signer_address }}"
                                data-copy-label="Salin"
                                class="font-label text-[11px] font-semibold text-secondary underline">
                            Salin
                        </button>
                    </div>
                    <p id="linked-signer-address" class="font-mono text-xs text-on-surface break-all">{{ $primarySigner->signer_address }}</p>
                </div>
            @else
                <div class="p-3 rounded bg-warning-container text-on-warning-container font-body text-xs leading-relaxed">
                    Akun ini belum siap untuk transaksi pull on-chain. Backend saat ini mewajibkan satu kali otorisasi alamat EVM melalui challenge <span class="font-mono">personal_sign</span> (mis. MetaMask).
                </div>
            @endif

            <div id="signer-error" class="hidden p-2.5 rounded bg-error-container text-on-error-container font-body text-xs"></div>
            <div id="signer-success" class="hidden p-2.5 rounded bg-tertiary-container text-on-tertiary-container font-body text-xs"></div>

            <button id="link-signer-btn" type="button"
                    class="w-full inline-flex items-center justify-center gap-2 min-h-[46px] px-4 rounded bg-secondary text-on-secondary font-label text-sm font-semibold hover:opacity-95 active:scale-[0.98] disabled:opacity-50">
                <span class="material-symbols-outlined text-[20px]">account_balance_wallet</span>
                <span>{{ $primarySigner ? 'Hubungkan Ulang / Ganti Signer' : 'Hubungkan Signer via MetaMask' }}</span>
            </button>

            <p class="font-body text-[11px] text-on-surface-variant leading-relaxed">
                Aplikasi tidak pernah meminta atau menyimpan private key maupun seed phrase. Pengalaman pemain sepenuhnya bebas-wallet memerlukan arsitektur managed signer tambahan yang belum tersedia di repositori ini.
            </p>
        </section>

        {{-- Security & Links --}}
        <section class="rounded-md border border-outline-variant bg-surface-container-lowest divide-y divide-outline-variant overflow-hidden">
            <a href="{{ route('player.history') }}" class="p-4 flex items-center justify-between hover:bg-surface-container-low">
                <div class="flex items-center gap-3">
                    <span class="material-symbols-outlined text-[20px] text-on-surface-variant">history</span>
                    <span class="font-label text-sm font-semibold text-on-surface">Riwayat Transaksi</span>
                </div>
                <span class="material-symbols-outlined text-[18px] text-on-surface-variant">chevron_right</span>
            </a>
            <a href="{{ route('player.verify') }}" class="p-4 flex items-center justify-between hover:bg-surface-container-low">
                <div class="flex items-center gap-3">
                    <span class="material-symbols-outlined text-[20px] text-on-surface-variant">verified</span>
                    <span class="font-label text-sm font-semibold text-on-surface">Audit Publik (Verify Your Draw)</span>
                </div>
                <span class="material-symbols-outlined text-[18px] text-on-surface-variant">chevron_right</span>
            </a>
            <div class="p-4 flex items-center gap-3">
                <span class="material-symbols-outlined text-[20px] text-tertiary">shield</span>
                <div>
                    <p class="font-label text-sm font-semibold text-on-surface">Autentikasi Sesi Aman</p>
                    <p class="font-body text-[11px] text-on-surface-variant">Cookie HttpOnly + CSRF protection. Tidak ada token Sanctum di localStorage.</p>
                </div>
            </div>
        </section>

        {{-- Logout --}}
        <button id="open-logout-modal-btn" type="button"
                class="w-full inline-flex items-center justify-center gap-2 min-h-[46px] px-4 rounded border border-error text-error font-label text-sm font-semibold hover:bg-error-container">
            <span class="material-symbols-outlined text-[20px]">logout</span>
            <span>Keluar dari Akun</span>
        </button>
    </main>

    {{-- Logout Confirmation Modal --}}
    <dialog id="logout-modal" class="w-[calc(100%-32px)] max-w-[340px] m-auto rounded-md border border-outline-variant bg-surface-container-lowest p-5 backdrop:bg-primary/60">
        <h2 class="font-title text-base font-semibold text-on-surface">Konfirmasi Keluar</h2>
        <p class="font-body text-xs text-on-surface-variant mt-1">Anda akan keluar dari sesi KapsulChain pada perangkat ini.</p>
        <div class="flex gap-2 mt-4">
            <button type="button" data-close-modal class="flex-1 min-h-[42px] rounded border border-outline-variant font-label text-xs font-semibold text-on-surface">
                Batal
            </button>
            <form action="{{ route('player.logout') }}" method="POST" class="flex-1">
                @csrf
                <button type="submit" class="w-full min-h-[42px] rounded bg-error text-on-error font-label text-xs font-semibold">
                    Keluar
                </button>
            </form>
        </div>
    </dialog>

    <x-bottom-navigation active="profile" />
</div>
@endsection
