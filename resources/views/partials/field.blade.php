{{--
    A labelled form input that refills from old() and shows its own validation error.
    Usage: @include('partials.field', ['name' => 'name', 'label' => 'Name', 'value' => $model->name ?? null, 'type' => 'text', 'required' => true])
--}}
<label class="block text-sm font-medium">{{ $label }}
    <input type="{{ $type ?? 'text' }}" name="{{ $name }}" value="{{ old($name, $value ?? null) }}"
           @if (! empty($required)) required @endif
           @foreach (($attrs ?? []) as $attr => $attrValue) {{ $attr }}="{{ $attrValue }}" @endforeach
           class="mt-1 block w-full rounded-lg border border-gray-300 px-3 py-2 font-normal @error($name) border-red-400 @enderror">
    @error($name)<span class="mt-1 block text-xs font-normal text-red-700">{{ $message }}</span>@enderror
</label>
