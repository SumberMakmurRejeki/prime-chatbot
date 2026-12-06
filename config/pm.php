<?php

return [
    // V2 hanya aktif jika aplikasi mengaturnya secara eksplisit; default tetap nonaktif.
    'executor_v2_enabled' => (bool) env(
        'PM_EXECUTOR_V2_ENABLED',
        false,
    ),

    // Tiga halaman Review memakai Blade sampai tampilan V2 diaktifkan.
    'review_v2_enabled' => (bool) env('PM_REVIEW_V2_ENABLED', false),
];
