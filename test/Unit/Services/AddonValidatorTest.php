<?php

declare(strict_types=1);

namespace App\Test\Unit\Services;

use App\Services\AddonValidator;
use App\Services\Settings;
use App\Services\ThemeRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AddonValidatorTest extends TestCase
{
    private const array BRAIN = ['name' => 'Agent', 'instruction' => 'Réponds en français.'];

    private AddonValidator $validator;

    protected function setUp(): void
    {
        $this->validator = new AddonValidator(new ThemeRegistry(new Settings([])));
    }

    public function testBrainSupportsPresetsAndContractOverrides(): void
    {
        self::assertSame([], $this->validator->errors('brain', self::BRAIN));
        self::assertSame([], $this->validator->errors('brain', self::BRAIN + [
            'theme' => 'light',
            'avatar' => 'data:image/svg+xml,%3Csvg xmlns="http://www.w3.org/2000/svg"%3E%3Cpath/%3E%3C/svg%3E',
        ]));
        self::assertSame([], $this->validator->errors('brain', [
            'name' => str_repeat('é', 120),
            'avatar' => 'https://example.org/avatar.png',
            'welcomes' => ["Bonjour !\n" . str_repeat('a', 4000)],
            'theme' => [
                'preset' => 'energy',
                'tokens' => ['--claire-accent' => 'rgb(1 2 3)'],
                'variants' => ['controls' => 'soft', 'effects' => 'glow'],
            ],
        ] + self::BRAIN));
    }

    public function testReturnsFlatErrorsForAllInvalidFields(): void
    {
        $errors = $this->validator->errors('brain', [
            'name' => ' ', 'description' => [], 'avatar' => 'javascript:alert(1)', 'theme' => 'missing',
            'instruction' => null, 'welcomes' => [' '], 'extra' => true,
        ]);
        self::assertEqualsCanonicalizing([
            'name', 'description', 'avatar', 'theme', 'instruction', 'welcomes', 'definition',
        ], array_keys($errors));
        foreach ($errors as $error) {
            self::assertIsString($error);
            self::assertNotSame('', $error);
        }
        self::assertSame(['label', 'workflow'], array_keys($this->validator->errors('workflow', [])));
    }

    #[DataProvider('invalidFields')]
    public function testRejectsInvalidBrainField(string $field, mixed $value): void
    {
        $errors = $this->validator->errors('brain', [$field => $value] + self::BRAIN);
        self::assertSame([$field], array_keys($errors));
    }

    public static function invalidFields(): iterable
    {
        yield ['name', str_repeat('é', 121)];
        yield ['instruction', str_repeat('a', 65537)];
        yield ['description', str_repeat('a', 2001)];
        yield ['welcomes', 'bonjour'];
        yield ['welcomes', ['key' => 'bonjour']];
        yield ['welcomes', array_fill(0, 51, 'bonjour')];
        yield ['welcomes', [str_repeat('a', 8193)]];
        yield ['avatar', 'data:image/png;base64,SGVsbG8='];
        yield ['avatar', 'data:image/svg+xml,<svg onload="alert(1)"></svg>'];
        yield ['avatar', 'https://example.org/' . str_repeat('a', 1048576)];
        yield ['theme', ['preset' => ['energy']]];
        yield ['theme', ['css' => 'body {}']];
        yield ['theme', ['tokens' => false]];
        yield ['theme', ['tokens' => ['--claire-private' => '#000']]];
        yield ['theme', ['tokens' => ['--claire-accent' => 42]]];
        yield ['theme', ['tokens' => ['--claire-accent' => 'red; color: blue']]];
        yield ['theme', ['tokens' => ['--claire-accent' => 'url(https://example.org/)']]];
        yield ['theme', ['variants' => ['controls' => 'glow']]];
        yield ['theme', ['variants' => ['unknown' => 'soft']]];
    }

    public function testRawParametersAndNodeReferences(): void
    {
        $graph = '{"1":{"class_type":"Text","inputs":{"text":"prefix {{PROMPT}}"}},'
            . '"2":{"class_type":"Sampler","inputs":{"source":["1",0],"seed":{{SEED}},"text":"{{PROMPT}}"}}}';
        foreach ([$graph, str_replace('{{SEED}}', '123', $graph)] as $workflow) {
            self::assertSame([], $this->validator->errors('workflow', ['label' => 'Test', 'workflow' => $workflow]));
        }
    }

    #[DataProvider('invalidWorkflows')]
    public function testRejectsIncompatibleGraphs(mixed $graph): void
    {
        $errors = $this->validator->errors('workflow', ['label' => 'Test', 'workflow' => $graph]);
        self::assertSame(['workflow'], array_keys($errors));
    }

    public static function invalidWorkflows(): iterable
    {
        $valid = '{"1":{"class_type":"Text","inputs":{"text":"{{PROMPT}}"}}}';
        yield 'oversized' => [str_repeat(' ', 1048576) . $valid];
        yield 'array' => [json_decode($valid, true, flags: JSON_THROW_ON_ERROR)];
        yield 'not JSON' => ['{'];
        yield 'list' => ['[{"class_type":"Text","inputs":{"text":"{{PROMPT}}"}}]'];
        yield 'missing type' => ['{"1":{"inputs":{"text":"{{PROMPT}}"}}}'];
        yield 'inputs list' => ['{"1":{"class_type":"Text","inputs":["{{PROMPT}}"]}}'];
        yield 'wrong location' => ['{"1":{"class_type":"{{PROMPT}}","inputs":{}}}'];
        yield 'missing prompt' => [str_replace('{{PROMPT}}', 'static', $valid)];
        yield 'raw prompt' => [str_replace('"{{PROMPT}}"', '{{PROMPT}}', $valid)];
        foreach (['"{{SEED}}"', '1{{SEED}}', '"{{SIZE}}"', '"{{PROMPT"', '["missing",0]', '["1",-1]'] as $bad) {
            yield $bad => [str_replace('"text":', '"other":' . $bad . ',"text":', $valid)];
        }
    }
}
