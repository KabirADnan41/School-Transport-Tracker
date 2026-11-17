{{-- Possible causes behind a delay, most likely first. Expects $causes (array). --}}
@php
    $confidenceTone = ['high' => 'red', 'medium' => 'amber', 'low' => 'gray'];
    $confidenceLabel = ['high' => 'Likely', 'medium' => 'Possible', 'low' => 'Unlikely'];
@endphp
@if (! empty($causes))
    <div class="mt-3">
        <p class="text-xs font-semibold uppercase tracking-wide text-gray-500">Possible causes</p>
        <ol class="mt-1.5 space-y-2">
            @foreach ($causes as $cause)
                <li class="flex items-start gap-2 text-sm">
                    @include('partials.badge', [
                        'tone' => $confidenceTone[$cause['confidence']] ?? 'gray',
                        'label' => $confidenceLabel[$cause['confidence']] ?? ucfirst($cause['confidence']),
                    ])
                    <span>
                        <span class="font-medium">{{ $cause['label'] }}</span>
                        <span class="text-gray-600">· {{ $cause['detail'] }}</span>
                    </span>
                </li>
            @endforeach
        </ol>
    </div>
@endif
