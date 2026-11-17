@php
    $tones = [
        'gray' => 'bg-gray-100 text-gray-700',
        'green' => 'bg-green-100 text-green-800',
        'amber' => 'bg-amber-100 text-amber-800',
        'orange' => 'bg-orange-100 text-orange-800',
        'red' => 'bg-red-100 text-red-800',
        'blue' => 'bg-blue-100 text-blue-800',
    ];
@endphp
<span class="inline-flex items-center whitespace-nowrap rounded-full px-2 py-0.5 text-xs font-medium {{ $tones[$tone ?? 'gray'] ?? $tones['gray'] }}">{{ $label }}</span>
