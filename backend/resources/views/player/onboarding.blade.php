@extends('layouts.player')

@section('title', 'Onboarding')

@section('content')
<main class="min-h-screen w-full max-w-[390px] mx-auto flex flex-col justify-between px-page-margin pt-12 pb-10" data-page="onboarding" data-login-url="{{ route('login') }}">
    <header class="flex items-center justify-between pt-2">
        <div class="flex items-center gap-gutter-sm">
            <span class="w-3 h-3 rounded-full bg-secondary inline-block" aria-hidden="true"></span>
            <span class="font-label text-sm font-semibold text-on-surface">KapsulChain</span>
        </div>
        <a href="{{ route('login') }}" class="px-gutter-sm py-1.5 rounded text-on-surface-variant hover:bg-surface-container font-label text-sm font-semibold">
            Skip
        </a>
    </header>

    <section class="flex-1 flex flex-col justify-center py-gutter-lg gap-gutter-lg">
        <article id="slide-0" class="flex flex-col gap-gutter-lg">
            <div class="w-full aspect-[4/3] rounded-md border border-outline-variant bg-surface-container-low overflow-hidden relative">
                <img src="{{ asset('images/kapsulchain/machine-daruma.png') }}" alt="Physical capsule gacha machine" class="w-full h-full object-cover">
                <div class="absolute bottom-3 left-3 px-2.5 py-1 rounded bg-primary text-on-primary">
                    <span class="font-mono text-xs font-medium">GACHA-001 • ACTIVE</span>
                </div>
            </div>
            <div class="flex flex-col gap-gutter-sm">
                <span class="font-label text-xs font-semibold text-secondary">01 / PHYSICAL MACHINES</span>
                <h1 class="font-headline text-[28px] leading-[34px] font-bold text-on-surface text-balance">
                    Temukan Mesin Gacha Fisik &amp; Koleksi Kapsul
                </h1>
                <p class="font-body text-sm text-on-surface-variant text-pretty">
                    Pindai QR sesi pada mesin gacha fisik tanpa koin dan terima hadiah langsung di mesin.
                </p>
            </div>
        </article>

        <article id="slide-1" class="flex flex-col gap-gutter-lg" hidden>
            <div class="w-full aspect-[4/3] rounded-md border border-outline-variant bg-primary p-gutter-lg flex flex-col justify-between text-on-primary">
                <div class="flex items-center justify-between">
                    <span class="font-label text-xs font-semibold text-on-primary-container">CAPSULE WALLET</span>
                    <span class="px-2 py-0.5 rounded bg-tertiary-container text-on-tertiary-container font-label text-xs font-semibold">IDR</span>
                </div>
                <div>
                    <p class="font-display text-[32px] font-bold tabular-nums">QRIS &amp; VA</p>
                    <p class="font-body text-xs text-on-primary-container mt-1">Midtrans Sandbox Integration</p>
                </div>
                <div class="grid grid-cols-2 gap-gutter-sm pt-gutter-sm border-t border-primary-container">
                    <div class="flex items-center gap-1.5">
                        <span class="material-symbols-outlined text-[18px] text-vermilion-bright" aria-hidden="true">qr_code_2</span>
                        <span class="font-label text-xs font-semibold">QRIS</span>
                    </div>
                    <div class="flex items-center gap-1.5">
                        <span class="material-symbols-outlined text-[18px] text-vermilion-bright" aria-hidden="true">account_balance</span>
                        <span class="font-label text-xs font-semibold">Virtual Account</span>
                    </div>
                </div>
            </div>
            <div class="flex flex-col gap-gutter-sm">
                <span class="font-label text-xs font-semibold text-secondary">02 / EASY TOP-UP</span>
                <h1 class="font-headline text-[28px] leading-[34px] font-bold text-on-surface text-balance">
                    Isi Saldo IDR via QRIS &amp; Virtual Account
                </h1>
                <p class="font-body text-sm text-on-surface-variant text-pretty">
                    Saldo wallet dicatat secara integer IDR dan hanya bertambah setelah verifikasi settlement dari backend.
                </p>
            </div>
        </article>

        <article id="slide-2" class="flex flex-col gap-gutter-lg" hidden>
            <div class="w-full aspect-[4/3] rounded-md border border-outline-variant bg-surface-container-lowest p-gutter-lg flex flex-col justify-between">
                <div class="flex items-center justify-between border-b border-outline-variant pb-gutter-sm">
                    <span class="font-label text-xs font-semibold text-on-surface-variant">OFFICIAL DRAW PROOF</span>
                    <span class="font-label text-xs font-semibold text-tertiary">VERIFIABLE</span>
                </div>
                <div class="my-auto py-gutter-sm">
                    <span class="font-label text-xs font-semibold text-on-surface-variant block mb-1">UNIQUE PULL ID</span>
                    <p class="font-mono text-sm font-semibold text-primary bg-surface-container-low px-3 py-2 rounded border border-outline-variant">0x + 64 hex chars</p>
                </div>
                <p class="font-body text-xs text-on-surface-variant">
                    Setiap pull menghasilkan Pull ID unik dari server untuk audit publik kapan saja.
                </p>
            </div>
            <div class="flex flex-col gap-gutter-sm">
                <span class="font-label text-xs font-semibold text-secondary">03 / TRANSPARENT AUDIT</span>
                <h1 class="font-headline text-[28px] leading-[34px] font-bold text-on-surface text-balance">
                    Verifikasi Setiap Undian dengan Pull ID
                </h1>
                <p class="font-body text-sm text-on-surface-variant text-pretty">
                    Simpan Pull ID dari struk atau riwayat transaksi untuk memeriksa kecocokan data backend dan catatan blockchain.
                </p>
            </div>
        </article>
    </section>

    <footer class="flex flex-col gap-gutter-md">
        <div class="flex items-center justify-center gap-gutter-sm" role="tablist" aria-label="Onboarding slides">
            <button type="button" data-slide-dot="0" aria-label="Slide 1" class="h-2 w-7 rounded-full bg-primary transition-all"></button>
            <button type="button" data-slide-dot="1" aria-label="Slide 2" class="h-2 w-2 rounded-full bg-outline-variant transition-all"></button>
            <button type="button" data-slide-dot="2" aria-label="Slide 3" class="h-2 w-2 rounded-full bg-outline-variant transition-all"></button>
        </div>

        <button type="button" id="btn-next" class="w-full inline-flex items-center justify-center gap-gutter-sm min-h-[48px] px-gutter-lg py-gutter-sm rounded bg-secondary text-on-secondary font-label text-sm font-semibold hover:opacity-95 active:scale-[0.98]">
            <span id="btn-next-label">Next</span>
            <span class="material-symbols-outlined text-[18px]" aria-hidden="true">arrow_forward</span>
        </button>
    </footer>
</main>
@endsection
