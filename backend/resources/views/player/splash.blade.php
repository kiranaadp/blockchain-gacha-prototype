@extends('layouts.player')

@section('title', 'Splash')
@section('body_class', 'bg-primary text-on-primary font-body antialiased selection:bg-secondary selection:text-on-secondary')

@section('content')
<main class="min-h-screen w-full max-w-[390px] mx-auto flex flex-col justify-between px-page-margin pt-12 pb-10 relative overflow-hidden">
    <header class="flex items-center justify-between pt-2">
        <span class="font-mono text-xs font-medium text-on-primary-container">KC // V1.0</span>
        <span class="font-label text-xs font-semibold text-on-primary-container">CAPSULE ECOSYSTEM</span>
    </header>

    <section class="flex flex-col items-center text-center gap-gutter-lg my-auto py-gutter-xl">
        <div class="relative w-32 h-32 flex items-center justify-center">
            <svg viewBox="0 0 128 128" class="w-32 h-32" fill="none" aria-hidden="true">
                <circle cx="64" cy="64" r="58" stroke="#293043" stroke-width="1.5" stroke-dasharray="4 4"></circle>
                <g class="animate-capsule">
                    <path d="M24 64C24 41.9086 41.9086 24 64 24C86.0914 24 104 41.9086 104 64H24Z" fill="#F04424"></path>
                    <path d="M24 64H104C104 86.0914 86.0914 104 64 104C41.9086 104 24 86.0914 24 64Z" fill="#FDF9F1"></path>
                    <rect x="24" y="61" width="80" height="6" fill="#141B2D"></rect>
                    <circle cx="64" cy="64" r="13" fill="#141B2D" stroke="#FDF9F1" stroke-width="3"></circle>
                    <circle cx="64" cy="64" r="4" fill="#F04424"></circle>
                </g>
            </svg>
        </div>

        <div class="flex flex-col items-center gap-gutter-sm">
            <h1 class="font-display text-[32px] leading-9 font-bold text-on-primary tracking-tight">KapsulChain</h1>
            <p class="font-body text-base text-on-primary-container max-w-[260px] text-balance">
                Play the Moment. Verify Every Draw.
            </p>
        </div>
    </section>

    <footer class="flex flex-col gap-gutter-md">
        <div class="flex flex-col gap-gutter-xs">
            <div class="flex items-center justify-between">
                <span class="font-label text-xs font-semibold text-on-primary-container" id="splash-status">Siap bermain • Audit Transparan</span>
                <span class="font-mono text-xs font-medium text-on-primary-container tabular-nums">100%</span>
            </div>
            <div class="w-full h-1.5 rounded-full bg-primary-container overflow-hidden">
                <div class="h-full w-full bg-vermilion-bright rounded-full animate-progress"></div>
            </div>
        </div>

        @auth
            <a href="{{ route('player.dashboard') }}" class="inline-flex items-center justify-center gap-gutter-sm min-h-[48px] px-gutter-lg py-gutter-sm rounded bg-secondary text-on-secondary font-label text-sm font-semibold hover:opacity-95 active:scale-[0.98]">
                <span>Open Dashboard</span>
                <span class="material-symbols-outlined text-[18px]" aria-hidden="true">arrow_forward</span>
            </a>
        @else
            <a href="{{ route('player.onboarding') }}" class="inline-flex items-center justify-center gap-gutter-sm min-h-[48px] px-gutter-lg py-gutter-sm rounded bg-secondary text-on-secondary font-label text-sm font-semibold hover:opacity-95 active:scale-[0.98]">
                <span>Get Started</span>
                <span class="material-symbols-outlined text-[18px]" aria-hidden="true">arrow_forward</span>
            </a>
        @endauth

        <a href="{{ route('player.verify') }}" class="inline-flex items-center justify-center gap-1.5 min-h-[40px] rounded border border-primary-container text-on-primary-container font-label text-xs font-semibold hover:bg-primary-container">
            <span class="material-symbols-outlined text-[16px]" aria-hidden="true">verified</span>
            <span>Verify Draw Audit (Publik)</span>
        </a>
    </footer>
</main>
@endsection
