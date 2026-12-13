@extends('layouts.player')

@section('title', 'Verify Your Draw')

@section('content')
@php
    $draw = $initialAudit['draw_record'] ?? null;
    $refund = $initialAudit['refund'] ?? null;
    $pullStatus = strtoupper((string) ($initialAudit['pull_status'] ?? ''));
    $reqTx = $draw['request_tx_hash'] ?? null;
    $fulfillTx = $draw['fulfillment_tx_hash'] ?? null;
    $isRealHash = fn ($h) => is_string($h) && preg_match('/^0x[0-9a-fA-F]{64}$/', $h) === 1;
@endphp

<div class="min-h-screen w-full max-w-[390px] mx-auto flex flex-col relative pb-28"
     data-page="audit"
     data-initial-state="{{ $initialState }}"
     data-chain-id="{{ $chainId }}">
    <header class="px-page-margin pt-12 pb-gutter-sm">
        <p class="font-label text-xs font-semibold text-secondary uppercase tracking-wide">Audit Publik · Threat T5</p>
        <h1 class="font-headline text-[24px] leading-8 font-bold text-on-surface">Verify Your Draw</h1>
        <p class="font-body text-xs text-on-surface-variant mt-1">Masukkan Pull ID (66 karakter) untuk memeriksa catatan undian asli dari backend dan blockchain.</p>
    </header>

    <main class="px-page-margin flex flex-col gap-gutter-md">
        {{-- Public Audit Lookup Form --}}
        <form id="audit-search-form" action="{{ route('player.verify') }}" method="GET" class="rounded-md border border-outline-variant bg-surface-container-lowest p-4 flex flex-col gap-3" novalidate>
            <label for="audit-pull-id-input" class="font-label text-xs font-semibold text-on-surface">Pull ID (0x + 64 karakter hex)</label>
            <textarea id="audit-pull-id-input"
                      name="pullId"
                      rows="2"
                      placeholder="0x..."
                      class="w-full p-2.5 rounded border border-outline-variant bg-surface font-mono text-[11px] text-on-surface break-all focus:outline-none focus:border-secondary">{{ $requestedPullId }}</textarea>

            <div class="flex gap-2">
                <button id="audit-paste-btn" type="button" class="flex-1 min-h-[38px] rounded border border-outline-variant bg-surface-container-low font-label text-xs font-semibold text-on-surface inline-flex items-center justify-center gap-1">
                    <span class="material-symbols-outlined text-[16px]">content_paste</span>
                    <span>Tempel</span>
                </button>
                <button id="audit-clear-btn" type="button" class="min-h-[38px] px-4 rounded border border-outline-variant bg-surface-container-low font-label text-xs font-semibold text-on-surface-variant">
                    Hapus
                </button>
            </div>

            <button id="audit-submit-btn" type="submit"
                    class="w-full inline-flex items-center justify-center gap-2 min-h-[46px] px-4 rounded bg-secondary text-on-secondary font-label text-sm font-semibold hover:opacity-95 active:scale-[0.98]">
                <span class="material-symbols-outlined text-[20px]">verified</span>
                <span>Periksa Catatan Audit</span>
            </button>
        </form>

        {{-- State: EMPTY --}}
        <section id="audit-state-empty" class="{{ $initialState === 'EMPTY' ? '' : 'hidden' }} rounded-md border border-outline-variant bg-surface-container-lowest p-5 text-center flex flex-col gap-2">
            <span class="material-symbols-outlined text-[36px] text-on-surface-variant mx-auto">policy</span>
            <h2 class="font-title text-sm font-semibold text-on-surface">Siap Memverifikasi Pull ID</h2>
            <p class="font-body text-xs text-on-surface-variant">Halaman ini dapat diakses publik tanpa login untuk memeriksa apakah sebuah Pull ID benar-benar tercatat dan belum disembunyikan.</p>
        </section>

        {{-- State: LOADING --}}
        <section id="audit-state-loading" class="hidden rounded-md border border-outline-variant bg-surface-container-lowest p-5 text-center flex flex-col items-center gap-2">
            <span class="material-symbols-outlined text-[32px] text-secondary animate-spin">progress_activity</span>
            <p class="font-label text-xs font-semibold text-on-surface">Mengambil catatan audit dari backend...</p>
        </section>

        {{-- State: INVALID --}}
        <section id="audit-state-invalid" class="{{ $initialState === 'INVALID' ? '' : 'hidden' }} rounded-md border border-error bg-error-container text-on-error-container p-4 flex items-start gap-2.5">
            <span class="material-symbols-outlined text-[20px] shrink-0 mt-0.5">warning</span>
            <div class="font-body text-xs">
                <p class="font-semibold">Format Pull ID Tidak Valid</p>
                <p class="mt-0.5">Pull ID harus diawali <span class="font-mono">0x</span> diikuti tepat 64 karakter heksadesimal (total 66 karakter).</p>
            </div>
        </section>

        {{-- State: NOT_FOUND --}}
        <section id="audit-state-not-found" class="{{ $initialState === 'NOT_FOUND' ? '' : 'hidden' }} rounded-md border border-error bg-error-container text-on-error-container p-4 flex items-start gap-2.5">
            <span class="material-symbols-outlined text-[20px] shrink-0 mt-0.5">search_off</span>
            <div class="font-body text-xs">
                <p class="font-semibold">Pull ID Tidak Ditemukan</p>
                <p class="mt-0.5">Backend tidak menemukan transaksi dengan Pull ID tersebut. Pastikan seluruh 66 karakter disalin dengan benar.</p>
            </div>
        </section>

        {{-- State: ERROR (Backend unavailable) --}}
        <section id="audit-state-error" class="hidden rounded-md border border-error bg-error-container text-on-error-container p-4 flex flex-col gap-2">
            <p class="font-label text-xs font-semibold">Gagal Menghubungi Backend</p>
            <p id="audit-error-message" class="font-body text-xs">Terjadi gangguan jaringan atau server audit belum merespons.</p>
            <button id="audit-retry-btn" type="button" class="self-start px-3 py-1.5 rounded bg-primary text-on-primary font-label text-xs font-semibold">Coba Lagi</button>
        </section>

        {{-- State: FOUND (Real Backend Audit Response) --}}
        <section id="audit-state-found" class="{{ $initialState === 'FOUND' ? '' : 'hidden' }} flex flex-col gap-gutter-md">
            {{-- 1. Player Summary (Simple Indonesian) --}}
            <article class="rounded-md bg-primary text-on-primary p-4 flex flex-col gap-3">
                <div class="flex items-start justify-between gap-2">
                    <div>
                        <p class="font-label text-[10px] font-semibold text-on-primary-container uppercase tracking-wide">Ringkasan Pemain</p>
                        <h2 id="audit-summary-title" class="font-headline text-[18px] font-bold text-on-primary mt-0.5">
                            @if ($draw && strtoupper((string) ($draw['draw_status'] ?? '')) === 'FULFILLED')
                                Catatan Undian Ditemukan
                            @else
                                Pull Tercatat · Menunggu On-Chain
                            @endif
                        </h2>
                    </div>
                    <span id="audit-summary-badge">
                        <x-status-badge :status="$draw['draw_status'] ?? $pullStatus ?: 'PENDING'" />
                    </span>
                </div>

                <p id="audit-summary-text" class="font-body text-xs text-on-primary-container leading-relaxed">
                    @if ($draw && strtoupper((string) ($draw['draw_status'] ?? '')) === 'FULFILLED')
                        Pull ID ini terdaftar pada backend dan memiliki catatan hasil undian VRF (Prize ID: {{ $draw['prize_id'] ?? '-' }}).
                    @else
                        Pull ID ini valid dan tercatat di backend, tetapi hasil undian on-chain belum selesai (bukan transaksi hilang).
                    @endif
                </p>

                <div class="p-3 rounded bg-primary-container border border-on-primary-container/25">
                    <p class="font-label text-[10px] font-semibold text-on-primary-container uppercase mb-1">Pull ID Terverifikasi</p>
                    <p id="audit-pull-id-display" class="font-mono text-[11px] break-all text-on-primary">{{ $initialAudit['pull_id'] ?? '' }}</p>
                </div>
            </article>

            {{-- Refund Block (only if exists) --}}
            <div id="audit-refund-block" class="{{ $refund ? '' : 'hidden' }} rounded-md border border-error bg-error-container text-on-error-container p-4 flex flex-col gap-1">
                <p class="font-label text-xs font-semibold uppercase">Catatan Refund</p>
                <p id="audit-refund-status" class="font-mono text-xs font-semibold">{{ $refund['status'] ?? '' }}</p>
                <p id="audit-refund-reason" class="font-body text-xs">{{ $refund['reason_code'] ?? $refund['reason'] ?? '' }}</p>
            </div>

            {{-- 2. Technical Audit Details --}}
            <details open class="rounded-md border border-outline-variant bg-surface-container-lowest overflow-hidden">
                <summary class="p-4 cursor-pointer font-title text-sm font-semibold text-on-surface flex items-center justify-between">
                    <span>Detail Audit Teknis</span>
                    <span class="material-symbols-outlined text-[18px] text-on-surface-variant">expand_more</span>
                </summary>
                <div class="px-4 pb-4 pt-1 border-t border-outline-variant flex flex-col gap-2.5 text-xs">
                    @php
                        $techRows = [
                            ['id' => 'audit-machine-code', 'label' => 'Machine Code', 'value' => $initialAudit['machine_code'] ?? 'Belum tersedia'],
                            ['id' => 'audit-config-version', 'label' => 'Config Version', 'value' => isset($initialAudit['config_version']) ? 'v'.$initialAudit['config_version'] : 'Belum tersedia'],
                            ['id' => 'audit-config-hash', 'label' => 'Config Hash', 'value' => $initialAudit['config_hash'] ?? 'Belum tersedia', 'copy' => true],
                            ['id' => 'audit-manifest-hash', 'label' => 'Manifest Hash', 'value' => $initialAudit['manifest_hash'] ?? 'Belum tersedia', 'copy' => true],
                            ['id' => 'audit-vrf-request-id', 'label' => 'VRF Request ID', 'value' => $draw['vrf_request_id'] ?? 'Belum tersedia', 'copy' => true],
                            ['id' => 'audit-random-word', 'label' => 'Random Word (Hex)', 'value' => $draw['random_word_hex'] ?? 'Belum tersedia', 'copy' => true],
                            ['id' => 'audit-prize-id', 'label' => 'Prize ID', 'value' => $draw['prize_id'] ?? 'Belum tersedia'],
                            ['id' => 'audit-req-block', 'label' => 'Request Block', 'value' => $draw['request_block_number'] ?? 'Belum tersedia'],
                            ['id' => 'audit-fulfill-block', 'label' => 'Fulfillment Block', 'value' => $draw['fulfillment_block_number'] ?? 'Belum tersedia'],
                            ['id' => 'audit-req-tx', 'label' => 'Request TX Hash', 'value' => $reqTx ?? 'Belum tersedia', 'copy' => true],
                            ['id' => 'audit-fulfill-tx', 'label' => 'Fulfillment TX Hash', 'value' => $fulfillTx ?? 'Belum tersedia', 'copy' => true],
                        ];
                    @endphp
                    @foreach ($techRows as $row)
                        <div class="p-2.5 rounded bg-surface-container-low border border-outline-variant">
                            <div class="flex items-center justify-between gap-2">
                                <span class="font-label text-[10px] font-semibold text-on-surface-variant uppercase">{{ $row['label'] }}</span>
                                @if (! empty($row['copy']))
                                    <button type="button"
                                            data-copy-target="{{ $row['id'] }}"
                                            data-copy-label="Salin"
                                            class="font-label text-[10px] font-semibold text-secondary underline">
                                        Salin
                                    </button>
                                @endif
                            </div>
                            <p id="{{ $row['id'] }}" class="font-mono text-[11px] text-on-surface break-all mt-0.5">{{ $row['value'] }}</p>
                        </div>
                    @endforeach

                    {{-- BaseScan links ONLY for real 66-char tx hashes --}}
                    <div class="flex flex-col gap-2 pt-1">
                        <a id="audit-req-basescan"
                           href="{{ $isRealHash($reqTx) ? 'https://sepolia.basescan.org/tx/'.$reqTx : '#' }}"
                           target="_blank"
                           rel="noopener noreferrer"
                           class="{{ $isRealHash($reqTx) ? '' : 'hidden' }} w-full text-center py-2.5 rounded border border-primary text-primary font-label text-xs font-semibold hover:bg-surface-container-low">
                            Lihat Request TX di BaseScan ↗
                        </a>
                        <a id="audit-fulfill-basescan"
                           href="{{ $isRealHash($fulfillTx) ? 'https://sepolia.basescan.org/tx/'.$fulfillTx : '#' }}"
                           target="_blank"
                           rel="noopener noreferrer"
                           class="{{ $isRealHash($fulfillTx) ? '' : 'hidden' }} w-full text-center py-2.5 rounded bg-primary text-on-primary font-label text-xs font-semibold hover:opacity-95">
                            Lihat Fulfillment TX di BaseScan ↗
                        </a>
                    </div>
                </div>
            </details>

            <p class="font-body text-[11px] text-on-surface-variant text-center leading-relaxed">
                Catatan: Blockchain memverifikasi integritas pengacakan dan konfigurasi hadiah, namun <strong>tidak membuktikan</strong> settlement pembayaran fiat ataupun keberhasilan pengeluaran kapsul fisik.
            </p>
        </section>
    </main>

    <x-bottom-navigation active="verify" />
</div>
@endsection
