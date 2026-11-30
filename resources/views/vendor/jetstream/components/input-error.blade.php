@props(['for'])

@error($for)
    <p {{ $attributes->merge(['class' => 'text-sm text-[var(--danger)]']) }}>{{ $message }}</p>
@enderror
