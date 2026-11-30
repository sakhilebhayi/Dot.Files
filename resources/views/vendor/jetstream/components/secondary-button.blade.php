<button {{ $attributes->merge(['type' => 'button', 'class' => 'inline-flex items-center px-4 py-2 bg-[var(--panel)] border border-[var(--line-strong)] rounded-md font-semibold text-sm text-[var(--ink)] hover:bg-[var(--panel-soft)] focus:outline-none focus:ring-2 focus:ring-offset-2 focus:ring-[var(--ink)] active:bg-[var(--panel-soft)] transition ease-in-out duration-150']) }}>
    {{ $slot }}
</button>
