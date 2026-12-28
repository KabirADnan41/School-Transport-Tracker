<?php

// SRS F12: planned absence requests. The SRS requires a cut-off time but does not give one.

return [

    // A guardian may add or cancel an absence until this time (HH:MM, app timezone) on its first day.
    'cutoff_time' => env('TRANSPORT_ABSENCE_CUTOFF', '06:00'),

    // Longest single request, in calendar days.
    'max_days' => (int) env('TRANSPORT_ABSENCE_MAX_DAYS', 30),

];
