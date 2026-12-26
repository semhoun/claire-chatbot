<?php

declare(strict_types=1);

namespace App\Services;

final readonly class ThemeValidator
{
    private const array FUNCTIONS = [
        'var', 'rgb', 'rgba', 'hsl', 'hsla', 'hwb', 'lab', 'lch', 'oklab', 'oklch', 'color', 'color-mix',
        'light-dark', 'calc', 'min', 'max', 'clamp', 'linear-gradient', 'radial-gradient', 'conic-gradient',
        'repeating-linear-gradient', 'repeating-radial-gradient', 'repeating-conic-gradient',
    ];

    /** @var array<string, true> */
    private array $tokens;

    /** @var array<string, list<string>> */
    private array $variants;

    public function __construct()
    {
        $json = file_get_contents(Settings::getAppRoot() . '/config/themes/contract.json');
        $contract = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        $this->tokens = array_fill_keys($contract['tokens'], true);
        $this->variants = $contract['variants'];
    }

    /** @return array<string, string> */
    public function errors(array $definition): array
    {
        $errors = [];
        if (array_diff(array_keys($definition), ['tokens', 'variants'])) {
            $errors['definition'] = 'Seuls tokens et variants sont autorisés.';
        }
        foreach (['tokens', 'variants'] as $section) {
            if (! is_array($definition[$section] ?? null)) {
                $errors[$section] = 'Objet requis.';
                continue;
            }
            foreach ($definition[$section] as $key => $value) {
                if ($section === 'variants') {
                    if (! in_array($value, $this->variants[$key] ?? [], true)) {
                        $errors["variants.{$key}"] = 'Variante inconnue.';
                    }
                } elseif (! isset($this->tokens[$key])) {
                    $errors["tokens.{$key}"] = 'Variable inconnue.';
                } elseif (! is_string($value) || ! $this->safeValue($value)) {
                    $errors["tokens.{$key}"] = 'Valeur CSS non autorisée ou trop longue (1 024 caractères maximum).';
                }
            }
        }
        return $errors;
    }

    private function safeValue(string $value): bool
    {
        if (trim($value) === '' || mb_strlen($value) > 1024
            || preg_match('~[^\pL0-9 _#%.,()+*/\'"-]|/\*|\*/|\.[a-z_]~iu', $value) !== 0) {
            return false;
        }

        // Check every function, including nested fallbacks. Never resolve host-page variables.
        preg_match_all('~([\pL0-9_-]*)\(|\)~u', $value, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        $depth = 0;
        foreach ($matches as $match) {
            if ($match[0][0] === ')') {
                --$depth;
                if ($depth < 0) {
                    return false;
                }
                continue;
            }
            ++$depth;
            $name = strtolower($match[1][0]);
            if (! in_array($name, self::FUNCTIONS, true)) {
                return false;
            }
            if ($name === 'var') {
                $offset = $match[0][1] + strlen($match[0][0]);
                if (! preg_match('/\G *(--[a-z0-9-]+) *[,)]/', $value, $ref, offset: $offset)
                    || ! isset($this->tokens[$ref[1]])) {
                    return false;
                }
            }
        }
        return $depth === 0;
    }
}
