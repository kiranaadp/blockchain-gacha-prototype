@extends('layouts.player')

@section('title', 'Wallet & Top-Up')

@section('content')
@php
    $presets = [10000, 20000, 50000, 100000];
    $banks = ['bca' => 'BCA', 'bni' => 'BNI', 'bri' => 'BRI', 'permata' => 'Permata', 'cimb' => 'CIMB'];
@endphp

<div class="min-h-screen w-full max-w-[390px] mx-auto flex flex-col relative pb-28" data-page="wallet">
    <header class="px-page-margin pt-12 pb-gutter-md flex items-center justify-between gap-2">
        <div>
            <p class="font-label text-xs font-semibold text-on-surface-variant tracking-wide uppercase">Dompet IDR</p>
            <h1 class="font-headline text-[24px] leading-8 font-bold text-on-surface">Wallet &amp; Top-Up</h1>
        </div>
        <a href="{{ route('player.history') }}"
           class="w-10 h-10 rounded border border-outline-variant bg-surface-container-lowest inline-flex items-center justify-center text-on-surface hover:bg-surface-container-low"
           aria-label="Riwayat transaksi">
            <span class="material-symbols-outlined text-[20px]">receipt_long</span>
        </a>
    </header>

    <main class="px-page-margin flex flex-col gap-gutter-lg">
        {{-- Authoritative Wallet Summary (server-rendered from WalletLedger) --}}
        <section aria-label="Saldo Wallet" class="rounded-md bg-primary text-on-primary p-5 flex flex-col gap-gutter-md">
            <div class="flex items-start justify-between gap-2">
                <div>
                    <p class="font-label text-xs font-semibold text-on-primary-container tracking-wide uppercase">Saldo Tersedia (IDR)</p>
                    <p id="wallet-available-balance" class="font-mono text-[28px] leading-9 font-semibold tabular-nums mt-1">
                        Rp{{ number_format($wallet->available_balance, 0, ',', '.') }}
                    </p>
                </div>
                <span class="px-2.5 py-0.5 rounded-full bg-primary-container border border-on-primary-container/25 font-mono text-[11px] font-semibold text-on-primary-container">
                    IDR
                </span>
            </div>
            <div class="grid grid-cols-2 gap-gutter-sm pt-gutter-sm border-t border-on-primary-container/20">
                <div>
                    <p class="font-label text-[11px] font-semibold text-on-primary-container uppercase">Saldo Ditahan</p>
                    <p id="wallet-reserved-balance" class="font-mono text-sm font-semibold tabular-nums mt-0.5">
                        Rp{{ number_format($wallet->reserved_balance, 0, ',', '.') }}
                    </p>
                </div>
                <div class="text-right">
                    <p class="font-label text-[11px] font-semibold text-on-primary-container uppercase">Total Pull</p>
                    <p class="font-mono text-sm font-semibold tabular-nums mt-0.5">{{ $totalPulls }} pull</p>
                </div>
            </div>
            <p class="font-body text-[11px] text-on-primary-container/90 leading-relaxed">
                Saldo berasal dari ledger backend Laravel dan hanya bertambah setelah settlement Midtrans terverifikasi.
            </p>
        </section>

        {{-- Top-Up Form (Midtrans Sandbox Core API) --}}
        <section aria-label="Formulir Top-Up" class="rounded-md border border-outline-variant bg-surface-container-lowest p-4 flex flex-col gap-gutter-md">
            <div class="flex items-center justify-between">
                <h2 class="font-title text-base font-semibold text-on-surface">Isi Saldo (Midtrans Sandbox)</h2>
                <span class="px-2 py-0.5 rounded-full bg-warning-container text-on-warning-container font-label text-[10px] font-semibold uppercase">Sandbox</span>
            </div>

            <form id="topup-form" class="flex flex-col gap-gutter-md" novalidate>
                <div>
                    <label class="block font-label text-xs font-semibold text-on-surface mb-2">Pilih Nominal (IDR)</label>
                    <div class="grid grid-cols-2 gap-2">
                        @foreach ($presets as $preset)
                            <button type="button"
                                    data-preset-amount="{{ $preset }}"
                                    class="preset-amount-btn min-h-[40px] px-3 rounded border border-outline-variant bg-surface-container-low font-mono text-sm font-semibold text-on-surface hover:border-secondary transition-colors">
                                Rp{{ number_format($preset, 0, ',', '.') }}
                            </button>
                        @endforeach
                    </div>
                </div>

                <div>
                    <label for="topup-amount" class="block font-label text-xs font-semibold text-on-surface mb-1">Atau Nominal Kustom (Min. Rp1.000)</label>
                    <div class="relative">
                        <span class="absolute left-3 top-1/2 -translate-y-1/2 font-mono text-sm font-semibold text-on-surface-variant">Rp</span>
                        <input id="topup-amount"
                               name="amount"
                               type="number"
                               min="1000"
                               max="10000000"
                               step="1000"
                               value="20000"
                               inputmode="numeric"
                               class="w-full min-h-[44px] pl-10 pr-3 rounded border border-outline-variant bg-surface font-mono text-sm font-semibold text-on-surface focus:outline-none focus:border-secondary">
                    </div>
                </div>

                <div>
                    <span class="block font-label text-xs font-semibold text-on-surface mb-2">Metode Pembayaran</span>
                    <div class="grid grid-cols-2 gap-2">
                        <label class="cursor-pointer">
                            <input type="radio" name="payment_method" value="qris" class="peer sr-only" checked>
                            <div class="min-h-[48px] px-3 py-2 rounded border border-outline-variant bg-surface-container-low peer-checked:border-secondary peer-checked:bg-secondary-container/40 flex items-center justify-center gap-2">
                                <span class="material-symbols-outlined text-[18px] text-on-surface">qr_code_2</span>
                                <span class="font-label text-xs font-semibold text-on-surface">QRIS</span>
                            </div>
                        </label>
                        <label class="cursor-pointer">
                            <input type="radio" name="payment_method" value="va" class="peer sr-only">
                            <div class="min-h-[48px] px-3 py-2 rounded border border-outline-variant bg-surface-container-low peer-checked:border-secondary peer-checked:bg-secondary-container/40 flex items-center justify-center gap-2">
                                <span class="material-symbols-outlined text-[18px] text-on-surface">account_balance</span>
                                <span class="font-label text-xs font-semibold text-on-surface">Virtual Account</span>
                            </div>
                        </label>
                    </div>
                </div>

                <div id="va-bank-wrapper" class="hidden">
                    <label for="topup-bank" class="block font-label text-xs font-semibold text-on-surface mb-1">Pilih Bank Virtual Account</label>
                    <select id="topup-bank" name="bank_code" class="w-full min-h-[44px] px-3 rounded border border-outline-variant bg-surface font-body text-sm text-on-surface focus:outline-none focus:border-secondary">
                        @foreach ($banks as $code => $label)
                            <option value="{{ $code }}">{{ $label }} Virtual Account</option>
                        @endforeach
                    </select>
                </div>

                <div id="topup-error" class="hidden p-3 rounded bg-error-container text-on-error-container font-body text-xs"></div>

                <button id="topup-submit-btn" type="submit"
                        class="w-full inline-flex items-center justify-center gap-2 min-h-[48px] px-4 rounded bg-secondary text-on-secondary font-label text-sm font-semibold hover:opacity-95 active:scale-[0.98] disabled:opacity-50">
                    <span class="material-symbols-outlined text-[20px]" aria-hidden="true">add_card</span>
                    <span>Buat Instruksi Pembayaran</span>
                </button>
            </form>
        </section>

        {{-- Active Payment Instruction Panel (Populated strictly from Midtrans API response) --}}
        <section id="payment-instruction-panel" class="hidden rounded-md border border-secondary bg-surface-container-lowest p-4 flex flex-col gap-3">
            <div class="flex items-start justify-between gap-2">
                <div>
                    <p class="font-label text-[11px] font-semibold text-on-surface-variant uppercase">Instruksi Pembayaran</p>
                    <p id="pi-order-id" class="font-mono text-xs font-semibold text-on-surface mt-0.5 break-all">-</p>
                </div>
                <span id="pi-status-badge" class="inline-flex items-center gap-1.5 px-2.5 py-0.5 rounded-full bg-warning-container text-on-warning-container font-label text-[11px] font-semibold">PENDING</span>
            </div>

            <div class="flex items-baseline justify-between py-2 border-y border-outline-variant">
                <span class="font-body text-xs text-on-surface-variant">Total Tagihan</span>
                <span id="pi-amount" class="font-mono text-base font-semibold text-on-surface tabular-nums">Rp0</span>
            </div>

            <div id="pi-qris-box" class="hidden flex flex-col items-center gap-2 py-2">
                <img id="pi-qris-img" src="" alt="QRIS Payment Code" class="w-48 h-48 rounded border border-outline-variant bg-white object-contain p-2">
                <button id="pi-copy-qris-url-btn" type="button" data-copy-text="" data-copy-label="Salin URL QRIS"
                        class="min-h-[34px] px-3 rounded border border-outline-variant bg-surface-container-low font-label text-xs font-semibold text-on-surface hover:border-secondary">
                    Salin URL QRIS
                </button>
                <p class="font-body text-[11px] text-on-surface-variant text-center">Pindai QRIS melalui simulator/aplikasi Midtrans Sandbox. Saldo tidak berubah sebelum status settlement.</p>
            </div>

            <div id="pi-qris-string-box" class="hidden p-3 rounded bg-surface-container-low border border-outline-variant flex flex-col gap-2">
                <div class="flex items-center justify-between gap-2">
                    <p class="font-label text-[11px] font-semibold text-on-surface-variant uppercase">QRIS Payment String</p>
                    <button id="pi-copy-qris-btn" type="button" data-copy-text="" data-copy-label="Salin QRIS"
                            class="min-h-[32px] px-3 rounded bg-primary text-on-primary font-label text-xs font-semibold shrink-0">
                        Salin QRIS
                    </button>
                </div>
                <p id="pi-qris-string" class="font-mono text-[11px] text-on-surface break-all leading-relaxed select-all">-</p>
            </div>

            <div id="pi-va-box" class="hidden p-3 rounded bg-surface-container-low border border-outline-variant flex items-center justify-between gap-2">
                <div class="min-w-0">
                    <p id="pi-va-bank" class="font-label text-[11px] font-semibold text-on-surface-variant uppercase">VIRTUAL ACCOUNT</p>
                    <p id="pi-va-number" class="font-mono text-base font-semibold text-on-surface break-all">-</p>
                </div>
                <button id="pi-copy-va-btn" type="button" data-copy-text="" data-copy-label="Salin"
                        class="min-h-[36px] px-3 rounded bg-primary text-on-primary font-label text-xs font-semibold shrink-0">
                    Salin
                </button>
            </div>

            <div id="pi-missing-instruction" class="hidden p-3 rounded bg-error-container text-on-error-container font-body text-xs"></div>

            <div class="flex items-center justify-between text-xs text-on-surface-variant font-body">
                <span>Batas waktu:</span>
                <span id="pi-expires" class="font-mono font-medium">-</span>
            </div>

            <p id="pi-status-note" class="font-body text-xs text-on-surface-variant leading-relaxed">
                Menunggu konfirmasi settlement dari Midtrans melalui webhook/verifikasi backend.
            </p>

            <button id="pi-check-status-btn" type="button"
                    class="w-full inline-flex items-center justify-center gap-1.5 min-h-[42px] px-3 rounded border border-primary bg-surface-container-lowest text-primary font-label text-xs font-semibold hover:bg-surface-container-low">
                <span class="material-symbols-outlined text-[18px]" aria-hidden="true">refresh</span>
                <span>Cek Status Pembayaran</span>
            </button>
        </section>

        {{-- Recent Top-Up Orders --}}
        <section aria-label="Order Top-Up Terbaru" class="flex flex-col gap-gutter-sm">
            <h2 class="font-headline text-[20px] leading-7 font-semibold text-on-surface">Order Top-Up Terbaru</h2>
            <div class="rounded-md border border-outline-variant bg-surface-container-lowest divide-y divide-outline-variant overflow-hidden">
                @forelse ($orders as $order)
                    <div class="p-3.5 flex items-center justify-between gap-2">
                        <div class="min-w-0">
                            <p class="font-mono text-xs font-semibold text-on-surface truncate">{{ $order->order_id }}</p>
                            <p class="font-body text-[11px] text-on-surface-variant mt-0.5">
                                {{ strtoupper((string) $order->payment_method) }}{{ $order->bank_code ? ' · '.strtoupper($order->bank_code) : '' }}
                                · {{ $order->created_at?->format('d M H:i') }}
                            </p>
                        </div>
                        <div class="text-right shrink-0">
                            <p class="font-mono text-xs font-semibold text-on-surface tabular-nums">Rp{{ number_format((int) $order->amount, 0, ',', '.') }}</p>
                            <div class="mt-1 flex items-center justify-end gap-1.5">
                                <x-status-badge :status="$order->local_status ?? $order->status ?? 'PENDING'" />
                                @if (in_array(strtoupper((string) ($order->local_status ?? $order->status ?? '')), ['PENDING', 'CREATING', 'UNKNOWN_PROVIDER_STATE'], true))
                                    <button type="button"
                                            data-inspect-order="{{ $order->order_id }}"
                                            class="font-label text-[11px] font-semibold text-secondary underline">
                                        Cek
                                    </button>
                                @endif
                            </div>
                        </div>
                    </div>
                @empty
                    <div class="p-5 text-center">
                        <p class="font-body text-xs text-on-surface-variant">Belum ada order top-up. Gunakan formulir di atas untuk membuat pembayaran QRIS atau VA.</p>
                    </div>
                @endforelse
            </div>
        </section>

        {{-- Recent Wallet Ledger Entries --}}
        <section aria-label="Riwayat Ledger Wallet" class="flex flex-col gap-gutter-sm">
            <h2 class="font-headline text-[20px] leading-7 font-semibold text-on-surface">Mutasi Ledger</h2>
            <div class="rounded-md border border-outline-variant bg-surface-container-lowest divide-y divide-outline-variant overflow-hidden">
                @forelse ($ledgerEntries as $entry)
                    @php
                        $isCredit = in_array(strtoupper((string) $entry->entry_type), ['TOPUP_CREDIT', 'PULL_RELEASE', 'PULL_REFUND', 'REFUND_CREDIT'], true);
                    @endphp
                    <div class="p-3.5 flex items-center justify-between gap-2">
                        <div class="min-w-0">
                            <p class="font-label text-xs font-semibold text-on-surface truncate">{{ $entry->entry_type }}</p>
                            <p class="font-mono text-[11px] text-on-surface-variant truncate">{{ $entry->reference_id }}</p>
                        </div>
                        <div class="text-right shrink-0">
                            <p class="font-mono text-xs font-semibold tabular-nums {{ $isCredit ? 'text-tertiary' : 'text-error' }}">
                                {{ $isCredit ? '+' : '-' }}Rp{{ number_format(abs((int) $entry->amount), 0, ',', '.') }}
                            </p>
                            <p class="font-body text-[10px] text-on-surface-variant">{{ $entry->created_at?->format('d M H:i') }}</p>
                        </div>
                    </div>
                @empty
                    <div class="p-5 text-center">
                        <p class="font-body text-xs text-on-surface-variant">Belum ada mutasi ledger tercatat pada wallet Anda.</p>
                    </div>
                @endforelse
            </div>
        </section>
    </main>

    <x-bottom-navigation active="wallet" />
</div>
@endsection
