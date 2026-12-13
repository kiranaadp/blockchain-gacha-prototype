@props(['availableBalance' => 0, 'reservedBalance' => 0, 'readyPulls' => 0, 'showTopup' => true])

<section aria-label="Wallet Balance" class="rounded-md bg-primary text-on-primary p-gutter-lg flex flex-col gap-gutter-md">
    <div class="flex items-start justify-between gap-2">
        <div>
            <span class="font-label text-xs font-semibold text-on-primary-container tracking-wide">AVAILABLE BALANCE</span>
            <p class="font-display text-[32px] leading-9 font-bold text-on-primary tabular-nums mt-1">
                Rp{{ number_format((int) $availableBalance, 0, ',', '.') }}
            </p>
        </div>
        <a href="{{ route('player.history') }}" class="inline-flex items-center gap-1 px-2.5 py-1.5 rounded bg-primary-container text-on-primary-container hover:opacity-90 shrink-0">
            <span class="material-symbols-outlined text-[16px]" aria-hidden="true">receipt_long</span>
            <span class="font-label text-xs font-semibold">History</span>
        </a>
    </div>

    <div class="flex items-center justify-between gap-gutter-sm pt-gutter-sm border-t border-primary-container">
        <div class="flex flex-col gap-0.5">
            <div class="flex items-center gap-1.5 text-on-primary-container">
                <span class="material-symbols-outlined text-[16px]" aria-hidden="true">verified_user</span>
                <span class="font-body text-xs">Ready for {{ (int) $readyPulls }} pull(s)</span>
            </div>
            @if ((int) $reservedBalance > 0)
                <span class="font-mono text-[11px] text-on-primary-container/80 tabular-nums">
                    Reserved: Rp{{ number_format((int) $reservedBalance, 0, ',', '.') }}
                </span>
            @endif
        </div>
        @if ($showTopup)
            <a href="{{ route('player.wallet') }}" class="inline-flex items-center justify-center gap-1.5 min-h-[40px] px-gutter-md rounded bg-secondary text-on-secondary font-label text-sm font-semibold hover:opacity-95 active:scale-[0.98] shrink-0">
                <span class="material-symbols-outlined text-[18px]" aria-hidden="true">add</span>
                <span>Top Up</span>
            </a>
        @endif
    </div>
</section>
