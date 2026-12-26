<?php

declare(strict_types=1);

namespace App\Services;

use JsonException;
use stdClass;

final readonly class AddonValidator
{
    private const int MAX_BYTES = 1_048_576;

    public function __construct(private ThemeRegistry $themes, private AvatarLibrary $avatars)
    {
    }

    /**
     * @param 'brain'|'workflow' $family
     * @param array<string, mixed> $definition
     *
     * @return array<string, string>
     */
    public function errors(string $family, array $definition): array
    {
        $fields = match ($family) {
            'brain' => ['type', 'name', 'description', 'avatarId', 'theme', 'welcomes', 'instruction'],
            'workflow' => ['label', 'workflow'],
        };
        $errors = [];
        if (array_diff(array_keys($definition), $fields)) {
            $errors['definition'] = 'La définition contient des champs inconnus.';
        }
        if ($family === 'workflow') {
            if (! $this->text($definition['label'] ?? null, 120)) {
                $errors['label'] = 'Indiquez un libellé de 120 caractères maximum.';
            }
            $error = $this->graphError($definition['workflow'] ?? null);
            if ($error !== null) {
                $errors['workflow'] = $error;
            }
            return $errors;
        }

        $definition += ['type' => 'agent', 'description' => '', 'welcomes' => []];
        if (! in_array($definition['type'], ['agent', 'rag'], true)) {
            $errors['type'] = 'Choisissez un assistant polyvalent ou documentaire.';
        }
        if (! $this->text($definition['name'] ?? null, 120)) {
            $errors['name'] = 'Indiquez un nom de 120 caractères maximum.';
        }
        if (! $this->text($definition['instruction'] ?? null, 65536)) {
            $errors['instruction'] = 'Indiquez une instruction de 65 536 caractères maximum.';
        }
        if ($definition['description'] !== '' && ! $this->text($definition['description'], 2000)) {
            $errors['description'] = 'La description doit être un texte de 2 000 caractères maximum.';
        }
        $id = $definition['avatarId'] ?? null;
        if ($id !== null && (! is_string($id) || ! preg_match('/^[a-f0-9]{32}$/D', $id) || ! $this->avatars->exists($id))) {
            $errors['avatarId'] = 'Choisissez un portrait disponible dans la bibliothèque.';
        }
        $welcomes = $definition['welcomes'];
        if (! is_array($welcomes) || ! array_is_list($welcomes) || count($welcomes) > 50
            || ! array_all($welcomes, fn (mixed $message): bool => $this->text($message, 8192))) {
            $errors['welcomes'] = 'Indiquez au plus 50 messages non vides de 8 192 caractères maximum chacun.';
        }
        if (array_key_exists('theme', $definition) && ! $this->themes->accepts($definition['theme'])) {
            $errors['theme'] = 'Choisissez un thème actif ou omettez le champ.';
        }
        return $errors;
    }

    private function text(mixed $value, int $max): bool
    {
        return is_string($value) && mb_strlen($value) <= $max && preg_match('/\S/u', $value) === 1
            && ! str_contains($value, "\0");
    }

    private function graphError(mixed $workflow): ?string
    {
        if (! is_string($workflow) || strlen($workflow) > self::MAX_BYTES) {
            return 'Le graphe doit être un texte JSON de 1 Mio maximum.';
        }
        // Quoting the raw numeric slot makes a misplaced or already quoted seed invalid JSON.
        $json = str_replace('{{SEED}}', '"{{SEED}}"', $workflow, $seeds);
        $prompts = substr_count($workflow, '{{PROMPT}}');
        try {
            $graph = json_decode($json, false, 64, JSON_THROW_ON_ERROR);
            $encoded = json_encode($graph, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return 'JSON invalide : vérifiez les guillemets autour de {{PROMPT}} et laissez {{SEED}} sans guillemets.';
        }
        if (! $graph instanceof stdClass || (array) $graph === []) {
            return 'Utilisez un graphe ComfyUI au format API avec au moins un nœud.';
        }
        if ($prompts === 0 || str_contains(str_replace(['{{PROMPT}}', '{{SEED}}'], '', $encoded), '{{')) {
            return 'Utilisez {{PROMPT}} et, si nécessaire, {{SEED}} uniquement.';
        }
        foreach ($graph as $id => $node) {
            if (trim($id) === '' || ! $this->text($node->class_type ?? null, 255)
                || ! (($node->inputs ?? null) instanceof stdClass)) {
                return 'Chaque nœud doit avoir un identifiant, un class_type et un objet inputs.';
            }
            foreach ($node->inputs as $input) {
                if (is_string($input)) {
                    $prompts -= substr_count($input, '{{PROMPT}}');
                    if ($input === '{{SEED}}') {
                        --$seeds;
                    }
                }
                if (is_array($input) && (count($input) !== 2 || ! is_string($input[0])
                    || ! isset($graph->{$input[0]}) || ! is_int($input[1]) || $input[1] < 0)) {
                    return 'Une liaison doit désigner un nœud existant et un indice de sortie positif ou nul.';
                }
            }
        }
        if ($prompts !== 0 || $seeds !== 0) {
            return 'Placez les paramètres dans les valeurs de inputs, {{PROMPT}} dans un texte et {{SEED}} en nombre.';
        }
        return null;
    }
}
