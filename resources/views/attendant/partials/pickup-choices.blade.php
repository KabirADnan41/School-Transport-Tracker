{{-- Photos load only for the assigned attendant of a running trip; the photo route enforces the same rule. --}}
@php $showPhotos = $isAttendant && $event->trip->status === \App\Models\Trip::STATUS_IN_PROGRESS; @endphp
<fieldset>
    <legend class="text-xs font-medium text-gray-700">Or approved pickup person</legend>
    <label class="mt-1 flex items-center gap-2 text-sm">
        <input type="radio" name="authorized_pickup_id" value="" checked>
        {{ $noneLabel ?? 'None (use PIN)' }}
    </label>
    @foreach ($pickups as $pickup)
        <label class="mt-2 flex items-center gap-2 text-sm">
            <input type="radio" name="authorized_pickup_id" value="{{ $pickup->id }}">
            @if ($showPhotos)
                <img src="{{ route('pickups.photo', $pickup) }}" alt="Photo of {{ $pickup->name }}" class="h-20 w-20 shrink-0 rounded-lg object-cover">
            @endif
            <span>{{ $pickup->name }} ({{ $pickup->relation }} · {{ $pickup->phone }})</span>
        </label>
    @endforeach
</fieldset>
