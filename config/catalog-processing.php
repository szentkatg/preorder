<?php

return [
    // Deliberately separate from the application's default (possibly sync) queue.
    'python' => env('CATALOG_PYTHON', PHP_OS_FAMILY === 'Windows' ? 'python' : storage_path('app/private/catalog-runtime/venv/bin/python')),
    'timeout' => 900,
    'max_pages' => 400,
    'max_images' => 2000,
    'max_upload_kb' => 262144,
    'max_total_bytes' => 1073741824,
    'max_pixels' => 40000000,
    'max_output_bytes' => 536870912,
    'remote_image_hosts' => array_filter(explode(',', env('CATALOG_IMAGE_HOSTS', ''))),
];
