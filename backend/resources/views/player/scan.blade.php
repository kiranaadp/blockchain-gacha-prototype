@extends('layouts.player')

@section('title', 'Scan Gacha Machine')

@section('content')
<div class="min-h-screen w-full max-w-[390px] mx-auto flex flex-col relative pb-28" data-page="scan">
    <header class="px-page-margin pt-12 pb-gutter-md flex items-center gap-3">
        <a href="{{ route('player.dashboard') }}"
           aria-label="Kembali ke dashboard"
           class="w-10 h-10 rounded border border-outline-variant bg-surface-container-lowest inline-flex items-center justify-center text-on-surface hover:bg-surface-container-low shrink-0">
            <span class="material-symbols-outlined text-[20px]">arrow_back</span>
        </a>
        <div>
            <p class="font-label text-xs font-semibold text-on-surface-variant uppercase">Sesi Perangkat</p>
            <h1 class="font-headline text-[22px] leading-7 font-bold text-on-surface">Scan Gacha Machine</h1>
        </div>
    </header>

    <main class="px-page-margin flex flex-col gap-gutter-lg">
        {{-- Camera QR Viewfinder --}}
        <section aria-label="Pemindai Kamera QR" class="rounded-md bg-primary text-on-primary p-4 flex flex-col gap-3">
            <div class="relative aspect-square w-full rounded bg-primary-container overflow-hidden border border-on-primary-container/25 flex items-center justify-center">
                <video id="qr-video" playsinline muted class="hidden w-full h-full object-cover"></video>
                <div id="qr-placeholder" class="flex flex-col items-center justify-center text-center p-6 gap-2">
                    <span class="material-symbols-outlined text-[48px] text-secondary" aria-hidden="true">qr_code_scanner</span>
                    <p class="font-label text-sm font-semibold text-on-primary">Arahkan ke QR Layar Mesin</p>
                    <p class="font-body text-xs text-on-primary-container">QR memuat <span class="font-mono">machine_id</span>, <span class="font-mono">nonce</span> sekali pakai, dan masa berlaku sesi dari perangkat.</p>
                </div>
                <div class="pointer-events-none absolute inset-8 border-2 border-secondary/70 rounded-md"></div>
            </div>

            <div class="flex gap-2">
                <button id="start-camera-btn" type="button"
                        class="flex-1 inline-flex items-center justify-center gap-1.5 min-h-[44px] px-3 rounded bg-secondary text-on-secondary font-label text-xs font-semibold hover:opacity-95">
                    <span class="material-symbols-outlined text-[18px]" aria-hidden="true">photo_camera</span>
                    <span>Aktifkan Kamera</span>
                </button>
                <button id="stop-camera-btn" type="button"
                        class="hidden inline-flex items-center justify-center gap-1.5 min-h-[44px] px-3 rounded border border-on-primary-container/40 text-on-primary font-label text-xs font-semibold">
                    <span>Stop</span>
                </button>
            </div>
            <p id="camera-status" class="font-body text-[11px] text-on-primary-container text-center"></p>
        </section>

        {{-- Honest Security Note --}}
        <div class="rounded-md border border-outline-variant bg-surface-container-low p-3 flex items-start gap-2.5">
            <span class="material-symbols-outlined text-[18px] text-primary shrink-0 mt-0.5" aria-hidden="true">verified_user</span>
            <p class="font-body text-xs text-on-surface-variant leading-relaxed">
                Nonce mesin harus berasal dari sesi perangkat valid (<span class="font-mono">/api/v1/device/sessions</span>). Aplikasi pemain tidak pernah membuat nonce palsu ataupun menggunakan secret HMAC perangkat.
            </p>
        </div>

        {{-- Manual Payload Fallback --}}
        <section aria-label="Input Payload QR Manual" class="rounded-md border border-outline-variant bg-surface-container-lowest p-4 flex flex-col gap-gutter-md">
            <div>
                <h2 class="font-title text-base font-semibold text-on-surface">Input Manual QR Payload</h2>
                <p class="font-body text-xs text-on-surface-variant mt-0.5">Tempel JSON payload QR dari mesin atau isi parameter sesi secara manual.</p>
            </div>

            <form id="manual-scan-form" action="{{ route('player.pull.confirmation') }}" method="GET" class="flex flex-col gap-3" novalidate>
                <div>
                    <label for="qr-json-input" class="block font-label text-xs font-semibold text-on-surface mb-1">JSON QR Payload (Opsional)</label>
                    <textarea id="qr-json-input"
                              rows="3"
                              placeholder='{"v":1,"machine_id":"MACHINE_01","nonce":"...","expires_at":"..."}'
                              class="w-full p-2.5 rounded border border-outline-variant bg-surface font-mono text-[11px] text-on-surface focus:outline-none focus:border-secondary"></textarea>
                    <button id="parse-json-btn" type="button" class="mt-1.5 font-label text-xs font-semibold text-secondary underline">
                        Uraikan JSON ke kolom di bawah
                    </button>
                </div>

                <div>
                    <label for="scan-machine-id" class="block font-label text-xs font-semibold text-on-surface mb-1">Machine ID</label>
                    <input id="scan-machine-id"
                           name="machine_id"
                           type="text"
                           required
                           value="{{ $machines->first()?->machine_code ?? '' }}"
                           placeholder="MACHINE_01"
                           class="w-full min-h-[42px] px-3 rounded border border-outline-variant bg-surface font-mono text-sm text-on-surface focus:outline-none focus:border-secondary">
                </div>

                <div>
                    <label for="scan-machine-nonce" class="block font-label text-xs font-semibold text-on-surface mb-1">Machine Nonce (sekali pakai)</label>
                    <input id="scan-machine-nonce"
                           name="machine_nonce"
                           type="text"
                           required
                           placeholder="Tempel nonce dari QR sesi mesin"
                           class="w-full min-h-[42px] px-3 rounded border border-outline-variant bg-surface font-mono text-xs text-on-surface focus:outline-none focus:border-secondary">
                </div>

                <div>
                    <label for="scan-config-version" class="block font-label text-xs font-semibold text-on-surface mb-1">Config Version</label>
                    <input id="scan-config-version"
                           name="config_version"
                           type="number"
                           min="1"
                           required
                           value="{{ $activeConfig?->config_version ?? 1 }}"
                           class="w-full min-h-[42px] px-3 rounded border border-outline-variant bg-surface font-mono text-sm text-on-surface focus:outline-none focus:border-secondary">
                </div>

                <div id="scan-error" class="hidden p-2.5 rounded bg-error-container text-on-error-container font-body text-xs"></div>

                <button type="submit"
                        class="w-full inline-flex items-center justify-center gap-2 min-h-[48px] px-4 rounded bg-secondary text-on-secondary font-label text-sm font-semibold hover:opacity-95 active:scale-[0.98]">
                    <span class="material-symbols-outlined text-[20px]" aria-hidden="true">arrow_forward</span>
                    <span>Lanjut ke Konfirmasi Pull</span>
                </button>
            </form>
        </section>

        {{-- Active Machines Directory --}}
        <section aria-label="Daftar Mesin Aktif" class="flex flex-col gap-gutter-sm">
            <h2 class="font-title text-base font-semibold text-on-surface">Mesin Terdaftar</h2>
            <div class="rounded-md border border-outline-variant bg-surface-container-lowest divide-y divide-outline-variant">
                @forelse ($machines as $machine)
                    <button type="button"
                            data-pick-machine="{{ $machine->machine_code }}"
                            class="w-full p-3.5 text-left flex items-center justify-between gap-2 hover:bg-surface-container-low">
                        <div class="min-w-0">
                            <p class="font-label text-sm font-semibold text-on-surface truncate">{{ $machine->name }}</p>
                            <p class="font-mono text-xs text-on-surface-variant">{{ $machine->machine_code }}</p>
                        </div>
                        <x-status-badge :status="$machine->status" />
                    </button>
                @empty
                    <p class="p-4 font-body text-xs text-on-surface-variant text-center">Belum ada mesin berstatus ACTIVE di database.</p>
                @endforelse
            </div>
        </section>
    </main>

    <x-bottom-navigation active="home" />
</div>
@endsection
