@extends('layouts.player')

@section('title', 'Pull ID Receipt')

@section('content')
<div class="min-h-screen w-full max-w-[390px] mx-auto flex flex-col relative pb-28">
    <header class="px-page-margin pt-12 pb-gutter-md flex items-center gap-3">
        <a href="{{ route('player.history') }}"
           aria-label="Kembali ke riwayat"
           class="w-10 h-10 rounded border border-outline-variant bg-surface-container-lowest inline-flex items-center justify-center text-on-surface hover:bg-surface-container-low shrink-0">
            <span class="material-symbols-outlined text-[20px]">arrow_back</span>
        </a>
        <div>
            <p class="font-label text-xs font-semibold text-on-surface-variant uppercase">Bukti Transaksi</p>
            <h1 class="font-headline text-[22px] leading-7 font-bold text-on-surface">Pull ID Receipt</h1>
        </div>
    </header>

    <main class="px-page-margin flex flex-col gap-gutter-md">
        @if ($errorState === 'INVALID_FORMAT')
            <div class="rounded-md border border-error bg-error-container text-on-error-container p-5 text-center flex flex-col gap-2">
                <span class="material-symbols-outlined text-[36px] mx-auto">error</span>
                <h2 class="font-title text-base font-semibold">Format Pull ID Tidak Valid</h2>
                <p class="font-body text-xs">Pull ID harus diawali <span class="font-mono">0x</span> diikuti tepat 64 karakter heksadesimal (total 66 karakter).</p>
                <p class="font-mono text-[11px] break-all mt-1">{{ $requestedPullId }}</p>
            </div>
        @elseif ($errorState === 'NOT_FOUND')
            <div class="rounded-md border border-error bg-error-container text-on-error-container p-5 text-center flex flex-col gap-2">
                <span class="material-symbols-outlined text-[36px] mx-auto">search_off</span>
                <h2 class="font-title text-base font-semibold">Pull ID Tidak Ditemukan</h2>
                <p class="font-body text-xs">Tidak ada transaksi dengan Pull ID ini pada database backend.</p>
                <p class="font-mono text-[11px] break-all mt-1">{{ $requestedPullId }}</p>
            </div>
        @elseif ($errorState === 'FORBIDDEN')
            <div class="rounded-md border border-error bg-error-container text-on-error-container p-5 text-center flex flex-col gap-2">
                <span class="material-symbols-outlined text-[36px] mx-auto">lock</span>
                <h2 class="font-title text-base font-semibold">Akses Ditolak</h2>
                <p class="font-body text-xs">Struk ini milik akun pemain lain. Untuk pemeriksaan publik, gunakan halaman Verify Your Draw.</p>
                <a href="{{ route('player.verify', ['pullId' => $requestedPullId]) }}" class="mt-2 inline-flex justify-center py-2 px-4 rounded bg-primary text-on-primary font-label text-xs font-semibold">Buka Audit Publik</a>
            </div>
        @elseif ($pull)
            {{-- Authentic Ticket Receipt --}}
            <article class="rounded-md bg-primary text-on-primary overflow-hidden border border-outline-variant">
                <div class="p-5 flex flex-col gap-3">
                    <div class="flex items-start justify-between gap-2">
                        <div>
                            <p class="font-label text-[11px] font-semibold text-on-primary-container uppercase tracking-wide">KapsulChain Ticket</p>
                            <h2 class="font-headline text-[20px] font-bold text-on-primary mt-0.5">Struk Pull Resmi</h2>
                        </div>
                        <x-status-badge :status="$pull->status" />
                    </div>

                    <x-pull-id-card :pull-id="$pull->pull_id" label="FULL PULL ID (BACKEND LARAVEL)" />
                </div>

                {{-- Perforated divider --}}
                <div class="border-t border-dashed border-on-primary-container/35"></div>

                <div class="p-5 bg-surface-container-lowest text-on-surface flex flex-col gap-2.5 text-xs">
                    <div class="flex justify-between gap-2">
                        <span class="text-on-surface-variant font-body">Mesin</span>
                        <span class="font-mono font-semibold text-right">{{ $pull->machine?->machine_code ?? '-' }} ({{ $pull->machine?->name ?? '-' }})</span>
                    </div>
                    <div class="flex justify-between gap-2">
                        <span class="text-on-surface-variant font-body">Config Version</span>
                        <span class="font-mono font-semibold">v{{ $pull->config_version }}</span>
                    </div>
                    <div class="flex justify-between gap-2">
                        <span class="text-on-surface-variant font-body">Biaya Pull</span>
                        <span class="font-mono font-semibold tabular-nums">Rp{{ number_format((int) $pull->price_idr, 0, ',', '.') }}</span>
                    </div>
                    <div class="flex justify-between gap-2">
                        <span class="text-on-surface-variant font-body">Dibuat Pada</span>
                        <span class="font-mono font-medium">{{ $pull->created_at?->format('d M Y, H:i:s') }}</span>
                    </div>
                    <div class="flex justify-between gap-2 items-center pt-2 border-t border-outline-variant">
                        <span class="text-on-surface-variant font-body">Status Undian (VRF)</span>
                        <x-status-badge :status="$pull->drawRecord?->draw_status ?? $pull->status" />
                    </div>
                    <div class="flex justify-between gap-2 items-center">
                        <span class="text-on-surface-variant font-body">Status Dispense Fisik</span>
                        <x-status-badge :status="$pull->dispenseJob?->status ?? 'NOT_STARTED'" />
                    </div>
                    @if ($pull->refund)
                        <div class="flex justify-between gap-2 items-center pt-2 border-t border-outline-variant">
                            <span class="text-error font-body font-semibold">Status Refund</span>
                            <x-status-badge :status="$pull->refund->status ?? 'REFUNDED'" />
                        </div>
                    @endif
                </div>
            </article>

            <div class="flex flex-col gap-2">
                <a href="{{ route('player.pulls.result', ['pull_id' => $pull->pull_id]) }}"
                   class="w-full inline-flex items-center justify-center gap-2 min-h-[48px] px-4 rounded bg-secondary text-on-secondary font-label text-sm font-semibold hover:opacity-95">
                    <span class="material-symbols-outlined text-[20px]">casino</span>
                    <span>Lihat Hasil Undian &amp; Dispense</span>
                </a>
                <a href="{{ route('player.verify', ['pullId' => $pull->pull_id]) }}"
                   class="w-full inline-flex items-center justify-center gap-2 min-h-[44px] px-4 rounded border border-primary bg-surface-container-lowest text-primary font-label text-sm font-semibold hover:bg-surface-container-low">
                    <span class="material-symbols-outlined text-[18px]">verified</span>
                    <span>Verify Your Draw (Audit Publik)</span>
                </a>
            </div>
        @endif
    </main>

    <x-bottom-navigation active="history" />
</div>
@endsection
