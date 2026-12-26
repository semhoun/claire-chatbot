<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/** Null means inherit. Doctrine only writes changed columns, never a stale selection snapshot. */
trait PreferenceFields
{
    private const array FIELDS = [
        'brain_avatar' => 'brainAvatar', 'comfyui_workflow' => 'workflow', 'layout_mode' => 'layoutMode',
        'long_term_memory_enabled' => 'longTermMemory', 'semantic_memory_enabled' => 'semanticMemory',
        'audio_enabled' => 'audioEnabled', 'audio_auto_generate' => 'audioAutoGenerate',
        'audio_dictation_mode' => 'dictationMode', 'audio_voice' => 'voice',
    ];
    #[ORM\Column(name: 'brain_avatar', type: 'string', nullable: true)]
    private ?string $brainAvatar = null;

    #[ORM\Column(name: 'comfyui_workflow', type: 'string', nullable: true)]
    private ?string $workflow = null;

    #[ORM\Column(name: 'layout_mode', type: 'string', nullable: true)]
    private ?string $layoutMode = null;

    #[ORM\Column(name: 'long_term_memory_enabled', type: 'boolean', nullable: true)]
    private ?bool $longTermMemory = null;

    #[ORM\Column(name: 'semantic_memory_enabled', type: 'boolean', nullable: true)]
    private ?bool $semanticMemory = null;

    #[ORM\Column(name: 'audio_enabled', type: 'boolean', nullable: true)]
    private ?bool $audioEnabled = null;

    #[ORM\Column(name: 'audio_auto_generate', type: 'boolean', nullable: true)]
    private ?bool $audioAutoGenerate = null;

    #[ORM\Column(name: 'audio_dictation_mode', type: 'string', nullable: true)]
    private ?string $dictationMode = null;

    #[ORM\Column(name: 'audio_voice', type: 'string', nullable: true)]
    private ?string $voice = null;

    /** @var array<string, mixed>|null */
    #[ORM\Column(name: 'extra_data', type: 'json', nullable: true)]
    private ?array $extraData = null;

    /** @return array<string, mixed> */
    private function values(): array
    {
        $values = [];
        foreach (self::FIELDS as $key => $field) {
            if ($this->$field !== null) {
                $values[$key] = $this->$field;
            }
        }
        return $values + ($this->extraData ?? []);
    }

    /** @param array<string, mixed> $values */
    private function replace(array $values): void
    {
        foreach (self::FIELDS as $key => $field) {
            $this->$field = $values[$key] ?? null;
            unset($values[$key]);
        }
        $this->extraData = $values === [] ? null : $values;
    }
}
