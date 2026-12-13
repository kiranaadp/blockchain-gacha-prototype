@props(['pullId', 'label' => 'UNIQUE PULL ID (66 CHARS)'])

<div class="p-3.5 rounded bg-primary-container border border-on-primary-container/25 flex flex-col gap-gutter-sm">
    <div class="flex items-center justify-between gap-2">
        <span class="font-label text-xs font-semibold text-on-primary-container">{{ $label }}</span>
        <button type="button"
                data-toggle-pull-id
                data-full-id="{{ $pullId }}"
                class="font-label text-[11px] font-semibold text-on-primary-container underline underline-offset-4 hover:text-on-primary">
            Hide Full ID
        </button>
    </div>
    <p id="pull-id-value"
       class="font-mono text-xs font-medium text-on-primary break-all leading-relaxed select-all">{{ $pullId }}</p>
    <button type="button"
            data-copy-text="{{ $pullId }}"
            data-copy-label="Copy Pull ID"
            class="w-full inline-flex items-center justify-center gap-1.5 min-h-[40px] px-3 py-1.5 rounded bg-secondary text-on-secondary font-label text-xs font-semibold hover:opacity-95 active:scale-[0.98]">
        <span class="material-symbols-outlined text-[16px]" aria-hidden="true">content_copy</span>
        <span>Copy Pull ID</span>
    </button>
</div>
