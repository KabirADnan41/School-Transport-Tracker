{{-- Placed after the main submit button so that pressing Enter never records a school drop-off. --}}
@if ($isAttendant && $event->trip->shift === \App\Models\Trip::SHIFT_MORNING && $event->trip->status === \App\Models\Trip::STATUS_IN_PROGRESS && $event->trip->canClose())
    <button type="submit" name="school_drop" value="1" class="mt-2 w-full rounded-lg border border-gray-300 px-4 py-2 text-sm font-semibold hover:bg-gray-100">
        School drop-off (note required)
    </button>
@endif
