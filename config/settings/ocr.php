<?php

declare(strict_types=1);

use App\Services\Env;

$positiveInteger = static function (string $name, int $default): int {
    $value = Env::get($name, $default);
    if ((! is_int($value) && ! is_string($value))
        || filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false) {
        throw new InvalidArgumentException($name . ' must be a positive integer');
    }

    return (int) $value;
};

$enabled = Env::get('MISTRAL_OCR_ENABLED', false) === true;
$baseUri = rtrim((string) Env::get('MISTRAL_OCR_API_URL', 'https://api.mistral.ai/v1'), '/');
$key = trim((string) Env::get('MISTRAL_OCR_API_KEY'));
$model = trim((string) Env::get('MISTRAL_OCR_MODEL', 'mistral-ocr-4-1'));
if ($enabled) {
    if ($key === '' || $model === '') {
        throw new InvalidArgumentException('MISTRAL_OCR_API_KEY and MISTRAL_OCR_MODEL are required');
    }
    if (! str_starts_with($baseUri, 'https://') || ! filter_var($baseUri, FILTER_VALIDATE_URL)
        || strpbrk($baseUri, '@?#') !== false) {
        throw new InvalidArgumentException('MISTRAL_OCR_API_URL must be an HTTPS base URL');
    }
}

return [
    'enabled' => $enabled,
    'baseUri' => $baseUri,
    'key' => $key,
    'model' => $model,
    'timeout' => filter_var(Env::get('MISTRAL_OCR_TIMEOUT', 120), FILTER_VALIDATE_INT, [
        'options' => ['min_range' => 1, 'default' => 120],
    ]),
    'maxPages' => $positiveInteger('PDF_MAX_PAGES', 200),
    'maxSizeMb' => $positiveInteger('PDF_MAX_SIZE_MB', 20),
];
