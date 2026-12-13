@props(['active' => 'home'])

@php
    $tabs = [
        ['key' => 'home', 'label' => 'Home', 'icon' => 'home', 'route' => 'player.dashboard'],
        ['key' => 'wallet', 'label' => 'Wallet', 'icon' => 'account_balance_wallet', 'route' => 'player.wallet'],
        ['key' => 'history', 'label' => 'History', 'icon' => 'history', 'route' => 'player.history'],
        ['key' => 'verify', 'label' => 'Verify', 'icon' => 'verified', 'route' => 'player.verify'],
        ['key' => 'profile', 'label' => 'Profile', 'icon' => 'person', 'route' => 'player.profile'],
    ];
@endphp

<nav aria-label="Primary navigation" class="fixed bottom-0 left-1/2 -translate-x-1/2 w-full max-w-[390px] z-40 bg-surface-container-lowest border-t border-outline-variant px-2 pt-2 pb-4">
    <div class="grid grid-cols-5 items-center">
        @foreach ($tabs as $tab)
            @php $isActive = $active === $tab['key']; @endphp
            <a href="{{ route($tab['route']) }}"
               @if($isActive) aria-current="page" @endif
               class="flex flex-col items-center gap-0.5 py-1 {{ $isActive ? 'text-secondary' : 'text-on-surface-variant hover:text-on-surface' }}">
                <span class="material-symbols-outlined text-[22px]"
                      @if($isActive) style="font-variation-settings: 'FILL' 1;" @endif
                      aria-hidden="true">{{ $tab['icon'] }}</span>
                <span class="font-label text-xs font-semibold">{{ $tab['label'] }}</span>
            </a>
        @endforeach
    </div>
</nav>
