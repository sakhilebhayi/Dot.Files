<button {{ $attributes->merge(['type' => 'submit', 'class' => 'inline-flex items-center px-4 py-2 bg-[var(--oxide)] border border-transparent rounded-md font-semibold text-sm text-[var(--oxide-ink)] hover:bg-[var(--oxide-deep)] active:bg-[var(--oxide-deep)] focus:outline-none focus:ring-2 focus:ring-offset-2 focus:ring-[var(--ink)] disabled:opacity-40 transition ease-in-out duration-150']) }}>
    {{ $slot }}
</button>
