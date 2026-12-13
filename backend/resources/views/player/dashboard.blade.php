@extends('layouts.player')

@section('title', 'Dashboard')

@section('content')
@php
    $initials = collect(explode(' ', trim($user->name)))
        ->filter()
        ->take(2)
        ->map(fn (string $part) => strtoupper(mb_substr($part, 0, 1)))
        ->implode('') ?: 'KC';

    $prizeArtworks = [
        'PRIZE_SSR' => 'images/kapsulchain/capsule-mascot.png',
        'PRIZE_RARE' => 'images/kapsulchain/prize-mint-neko.png',
        'PRIZE_COMMON' => 'images/kapsulchain/prize-origami-kitsune.png',
    ];
    $prizes = $activeConfig?->manifest_json['prizes'] ?? [];
    $totalWeight = max(1, (int) ($activeConfig?->total_weight ?? 100));
@endphp

<div class="min-h-screen w-full max-w-[390px] mx-auto flex flex-col relative pb-28">
    <header class="px-page-margin pt-12 pb-gutter-md flex items-center justify-between gap-2">
        <div class="flex items-center gap-gutter-sm min-w-0">
            <div class="w-10 h-10 rounded-full bg-primary text-on-primary flex items-center justify-center font-headline text-base font-semibold shrink-0">{{ $initials }}</div>
            <div class="min-w-0">
                <p class="font-body text-xs text-on-surface-variant">Selamat datang,</p>
                <h1 class="font-title text-base font-semibold text-on-surface truncate">{{ $user->name }}</h1>
            </div>
        </div>
        <a href="{{ route('player.history') }}" aria-label="Riwayat transaksi" class="relative w-10 h-10 rounded border border-outline-variant bg-surface-container-lowest inline-flex items-center justify-center text-on-surface hover:bg-surface-container-low shrink-0">
            <span class="material-symbols-outlined text-[20px]">notifications</span>
        </a>
    </header>

    <main class="px-page-margin flex flex-col gap-gutter-lg">
        <x-wallet-card
            :available-balance="$wallet->available_balance"
            :reserved-balance="$wallet->reserved_balance"
            :ready-pulls="$readyPulls"
        />

        @if (! $primarySigner)
            <a href="{{ route('player.profile') }}" class="rounded-md border border-warning bg-warning-container text-on-warning-container p-3 flex items-start gap-2.5">
                <span class="material-symbols-outlined text-[20px] shrink-0 mt-0.5" aria-hidden="true">link_off</span>
                <div class="flex-1">
                    <p class="font-label text-xs font-semibold">Signer EIP-712 Belum Terhubung</p>
                    <p class="font-body text-xs mt-0.5">Backend saat ini memerlukan alamat EVM signer terverifikasi sebelum menyiapkan pull. Ketuk untuk menghubungkan di Profile.</p>
                </div>
            </a>
        @endif

        <section aria-label="Featured Gacha Machine" class="flex flex-col gap-gutter-sm">
            <div class="flex items-baseline justify-between">
                <h2 class="font-headline text-[22px] leading-7 font-semibold text-on-surface">Mesin Aktif</h2>
                <span class="font-mono text-xs text-on-surface-variant">{{ $featuredMachine?->machine_code ?? 'TIDAK ADA' }}</span>
            </div>

            <div class="rounded-md border border-outline-variant bg-surface-container-lowest overflow-hidden">
                <div class="grid grid-cols-12">
                    <div class="col-span-5 bg-surface-container-low relative min-h-[156px]">
                        <img src="{{ asset('images/kapsulchain/machine-daruma.png') }}" alt="{{ $featuredMachine?->name ?? 'Gacha Machine' }}" class="w-full h-full object-cover">
                    </div>
                    <div class="col-span-7 p-gutter-md flex flex-col justify-between gap-gutter-sm">
                        <div>
                            <x-status-badge :status="$featuredMachine?->status ?? 'OFFLINE'" class="mb-1.5" />
                            <h3 class="font-title text-base font-semibold text-on-surface leading-snug">{{ $featuredMachine?->name ?? 'Mesin Belum Tersedia' }}</h3>
                            <p class="font-body text-xs text-on-surface-variant mt-0.5">Config v{{ $activeConfig?->config_version ?? '-' }}</p>
                        </div>
                        <div class="flex items-center justify-between pt-gutter-xs border-t border-outline-variant">
                            <span class="font-mono text-sm font-semibold text-on-surface tabular-nums">Rp{{ number_format($priceIdr, 0, ',', '.') }}</span>
                            <span class="font-body text-xs text-on-surface-variant">/ pull</span>
                        </div>
                    </div>
                </div>
                <div class="p-gutter-sm bg-surface-container-low border-t border-outline-variant">
                    <a href="{{ route('player.scan') }}" class="w-full inline-flex items-center justify-center gap-gutter-sm min-h-[44px] px-gutter-md rounded bg-secondary text-on-secondary font-label text-sm font-semibold hover:opacity-95 active:scale-[0.98]">
                        <span class="material-symbols-outlined text-[20px]" aria-hidden="true">qr_code_scanner</span>
                        <span>Scan Machine QR</span>
                    </a>
                </div>
            </div>
        </section>

        @if (! empty($prizes))
            <section aria-label="Discover Prizes" class="flex flex-col gap-gutter-sm">
                <div class="flex items-baseline justify-between">
                    <h2 class="font-headline text-[22px] leading-7 font-semibold text-on-surface">Peluang Hadiah (v{{ $activeConfig->config_version }})</h2>
                    <a href="{{ route('player.verify') }}" class="font-label text-xs font-semibold text-secondary">Audit</a>
                </div>

                <div class="flex gap-gutter-sm overflow-x-auto no-scrollbar pb-1">
                    @foreach ($prizes as $prize)
                        @php
                            $prizeId = (string) ($prize['id'] ?? 'PRIZE');
                            $weight = (int) ($prize['weight'] ?? 0);
                            $pct = round(($weight / $totalWeight) * 100, 1);
                            $img = $prizeArtworks[$prizeId] ?? 'images/kapsulchain/capsule-mascot.png';
                        @endphp
                        <article class="shrink-0 w-[144px] rounded border border-outline-variant bg-surface-container-lowest overflow-hidden">
                            <img src="{{ asset($img) }}" alt="{{ $prizeId }}" class="w-full h-28 object-cover bg-surface-container-low">
                            <div class="p-2.5">
                                <span class="font-label text-[11px] font-semibold {{ $prizeId === 'PRIZE_SSR' ? 'text-secondary' : ($prizeId === 'PRIZE_RARE' ? 'text-tertiary' : 'text-on-surface-variant') }}">
                                    {{ $pct }}% ({{ $weight }}/{{ $totalWeight }})
                                </span>
                                <h3 class="font-label text-sm font-semibold text-on-surface mt-0.5 truncate">{{ $prizeId }}</h3>
                            </div>
                        </article>
                    @endforeach
                </div>
            </section>
        @endif

        <section aria-label="Recent Activity" class="flex flex-col gap-gutter-sm">
            <div class="flex items-baseline justify-between">
                <h2 class="font-headline text-[22px] leading-7 font-semibold text-on-surface">Aktivitas Terbaru</h2>
                <a href="{{ route('player.history') }}" class="font-label text-xs font-semibold text-on-surface-variant underline underline-offset-4">Lihat Semua</a>
            </div>

            <div class="divide-y divide-outline-variant border-y border-outline-variant">
                @forelse ($recentPulls as $pull)
                    @php
                        $shortId = substr($pull->pull_id, 0, 8).'…'.substr($pull->pull_id, -4);
                        $badgeStatus = $pull->dispenseJob?->status ?? $pull->drawRecord?->draw_status ?? $pull->status;
                    @endphp
                    <x-transaction-item
                        type="PULL"
                        :title="'Gacha Pull • '.($pull->machine?->machine_code ?? 'GACHA')"
                        :subtitle="$shortId.' • '.$pull->created_at?->format('d M H:i')"
                        :amount-text="'-Rp'.number_format($pull->price_idr, 0, ',', '.')"
                        :status="$badgeStatus"
                        :href="route('player.pulls.receipt', ['pull_id' => $pull->pull_id])"
                    />
                @empty
                @endforelse

                @foreach ($recentTopups as $topup)
                    <x-transaction-item
                        type="TOPUP"
                        :title="strtoupper($topup->payment_method).' Top-Up'.($topup->bank_code ? ' ('.strtoupper($topup->bank_code).')' : '')"
                        :subtitle="$topup->order_id.' • '.$topup->created_at?->format('d M H:i')"
                        :amount-text="'+Rp'.number_format($topup->amount, 0, ',', '.')"
                        amount-class="text-tertiary"
                        :status="$topup->local_status"
                        :href="route('player.wallet')"
                    />
                @endforeach

                @if ($recentPulls->isEmpty() && $recentTopups->isEmpty())
                    <div class="py-6 text-center">
                        <p class="font-body text-sm text-on-surface-variant">Belum ada aktivitas transaksi pada akun ini.</p>
                    </div>
                @endif
            </div>
        </section>
    </main>

    <a href="{{ route('player.scan') }}" aria-label="Scan Gacha Machine QR" class="fixed bottom-[84px] right-[max(16px,calc(50%-179px))] z-30 inline-flex items-center gap-2 px-4 h-12 rounded-full bg-secondary text-on-secondary border border-surface shadow-sm hover:opacity-95 active:scale-[0.97] transition-transform">
        <span class="material-symbols-outlined text-[20px]" aria-hidden="true">qr_code_scanner</span>
        <span class="font-label text-sm font-semibold">Scan</span>
    </a>

    <x-bottom-navigation active="home" />
</div>
@endsection
