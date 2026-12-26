<?php

declare(strict_types=1);

use App\Services\Env;

return [
    'enabled' => Env::get('MISTRAL_OCR_ENABLED', false) === true,
    'baseUri' => Env::get('MISTRAL_OCR_API_URL', 'https://api.mistral.ai/v1'),
    'key' => Env::get('MISTRAL_OCR_API_KEY'),
    'model' => Env::get('MISTRAL_OCR_MODEL', 'mistral-ocr-4-1'),
    'timeout' => (int) Env::get('MISTRAL_OCR_TIMEOUT', 120),
    'maxPages' => (int) Env::get('PDF_MAX_PAGES', 200),
    'maxSizeMb' => (int) Env::get('PDF_MAX_SIZE_MB', 20),
];
