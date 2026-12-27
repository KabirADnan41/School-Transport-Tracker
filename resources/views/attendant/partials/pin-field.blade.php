@php $refused = session('handover_event') === $event->id && $errors->has('pin'); @endphp
<div>
    <label for="pin-{{ $event->id }}" class="block text-xs font-medium text-gray-700">Guardian PIN</label>
    <input id="pin-{{ $event->id }}" name="pin" type="text" inputmode="numeric" autocomplete="off"
           pattern="\d{{ '{'.config('transport.handover.pin_digits').'}' }}" maxlength="{{ config('transport.handover.pin_digits') }}"
           @if ($refused) aria-invalid="true" aria-describedby="pin-error-{{ $event->id }}" @endif
           class="mt-1 block w-full rounded-lg border px-3 py-2 text-sm tabular-nums {{ $refused ? 'border-red-500' : 'border-gray-300' }}">
    @if ($refused)
        <p id="pin-error-{{ $event->id }}" class="mt-1 text-xs text-red-700">{{ $errors->first('pin') }}</p>
    @endif
</div>
