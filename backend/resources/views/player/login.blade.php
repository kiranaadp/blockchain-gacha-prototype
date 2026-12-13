@extends('layouts.player')

@section('title', 'Login')

@section('content')
<main class="min-h-screen w-full max-w-[390px] mx-auto flex flex-col justify-between px-page-margin pt-12 pb-10">
    <header class="flex flex-col gap-gutter-md pt-2 pb-gutter-lg border-b border-outline-variant">
        <div class="flex items-center justify-between">
            <div class="flex items-center gap-gutter-sm">
                <div class="w-9 h-9 rounded-md bg-primary flex items-center justify-center p-0.5 shrink-0">
                    <svg viewBox="0 0 128 128" class="w-full h-full" fill="none" aria-hidden="true">
                        <circle cx="64" cy="64" r="58" stroke="#293043" stroke-width="2" stroke-dasharray="4 4"></circle>
                        <path d="M24 64C24 41.9086 41.9086 24 64 24C86.0914 24 104 41.9086 104 64H24Z" fill="#F04424"></path>
                        <path d="M24 64H104C104 86.0914 86.0914 104 64 104C41.9086 104 24 86.0914 24 64Z" fill="#FDF9F1"></path>
                        <rect x="24" y="61" width="80" height="6" fill="#141B2D"></rect>
                        <circle cx="64" cy="64" r="13" fill="#141B2D" stroke="#FDF9F1" stroke-width="3"></circle>
                        <circle cx="64" cy="64" r="4" fill="#F04424"></circle>
                    </svg>
                </div>
                <span class="font-title text-base font-semibold text-on-surface">KapsulChain</span>
            </div>
            <span class="font-mono text-xs text-on-surface-variant">ID-ACCOUNT</span>
        </div>
        <div>
            <h1 class="font-headline text-[28px] leading-[34px] font-bold text-on-surface">Masuk ke Akun</h1>
            <p class="font-body text-sm text-on-surface-variant mt-1">Kelola saldo IDR dan simpan seluruh Pull ID undian Anda di satu tempat.</p>
        </div>
    </header>

    <section class="py-gutter-lg flex-1 flex flex-col gap-gutter-lg">
        <div class="grid grid-cols-2 p-1 rounded bg-surface-container border border-outline-variant">
            <a href="{{ route('login') }}" class="min-h-[40px] rounded-sm bg-primary text-on-primary font-label text-sm font-semibold inline-flex items-center justify-center">Login</a>
            <a href="{{ route('register') }}" class="min-h-[40px] rounded-sm text-on-surface-variant font-label text-sm font-semibold inline-flex items-center justify-center hover:text-on-surface">Register</a>
        </div>

        @if ($errors->any())
            <div role="alert" class="bg-error-container text-on-error-container px-3 py-2.5 rounded font-body text-xs border border-error/30">
                {{ $errors->first() }}
            </div>
        @endif

        <form method="POST" action="{{ route('player.login.submit') }}" class="flex flex-col gap-gutter-md">
            @csrf

            <label class="flex flex-col gap-gutter-xs">
                <span class="font-label text-xs font-semibold text-on-surface">Email</span>
                <div class="relative flex items-center">
                    <span aria-hidden="true" class="material-symbols-outlined text-[20px] text-on-surface-variant absolute left-3 pointer-events-none">mail</span>
                    <input type="email" name="email" value="{{ old('email') }}" placeholder="you@email.com" autocomplete="email" required
                           class="w-full min-h-[48px] pl-10 pr-gutter-md py-gutter-sm rounded border border-outline-variant bg-surface-container-lowest text-on-surface font-body text-sm placeholder:text-outline focus:border-primary focus:ring-1 focus:ring-primary focus:outline-none">
                </div>
            </label>

            <label class="flex flex-col gap-gutter-xs">
                <span class="font-label text-xs font-semibold text-on-surface">Password</span>
                <div class="relative flex items-center">
                    <span aria-hidden="true" class="material-symbols-outlined text-[20px] text-on-surface-variant absolute left-3 pointer-events-none">lock</span>
                    <input id="login-password" type="password" name="password" placeholder="Masukkan password" autocomplete="current-password" required
                           class="w-full min-h-[48px] pl-10 pr-12 py-gutter-sm rounded border border-outline-variant bg-surface-container-lowest text-on-surface font-body text-sm placeholder:text-outline focus:border-primary focus:ring-1 focus:ring-primary focus:outline-none">
                    <button type="button" data-toggle-pw="login-password" aria-label="Show password" class="absolute right-2 w-9 h-9 inline-flex items-center justify-center rounded text-on-surface-variant hover:bg-surface-container-low">
                        <span class="material-symbols-outlined text-[20px]">visibility</span>
                    </button>
                </div>
            </label>

            <label class="inline-flex items-center gap-gutter-sm cursor-pointer pt-1">
                <input type="checkbox" name="remember" value="1" class="w-4 h-4 rounded-sm border-outline-variant text-primary focus:ring-primary" @checked(old('remember'))>
                <span class="font-body text-sm text-on-surface">Ingat saya</span>
            </label>

            <button type="submit" class="mt-2 w-full inline-flex items-center justify-center gap-gutter-sm min-h-[48px] px-gutter-lg py-gutter-sm rounded bg-secondary text-on-secondary font-label text-sm font-semibold hover:opacity-95 active:scale-[0.98]">
                <span>Masuk ke Dashboard</span>
                <span class="material-symbols-outlined text-[18px]" aria-hidden="true">login</span>
            </button>

            <p class="text-center font-body text-sm text-on-surface-variant pt-2">
                Belum punya akun?
                <a href="{{ route('register') }}" class="font-label text-sm font-semibold text-secondary underline underline-offset-4 ml-1">Daftar Akun</a>
            </p>
        </form>
    </section>

    <footer class="pt-gutter-md border-t border-outline-variant text-center flex flex-col gap-2">
        <a href="{{ route('player.verify') }}" class="font-label text-xs font-semibold text-primary underline underline-offset-4">Verifikasi Pull ID Tanpa Login</a>
        <p class="font-body text-xs text-on-surface-variant">Hybrid Blockchain Gacha Research Prototype</p>
    </footer>
</main>
@endsection
