<?php

declare(strict_types=1);

namespace App\Services\Audio;

enum SpeechEmotion: string
{
    case Neutral = 'neutral';
    case Calm = 'calm';
    case Warm = 'warm';
    case Happy = 'happy';
    case Excited = 'excited';
    case Curious = 'curious';
    case Apologetic = 'apologetic';
    case Sad = 'sad';

    public const int MAX_PREFIX_LENGTH = 21; // strlen('[emotion=apologetic] ')

    public static function supports(string $model, string $voice): bool
    {
        return in_array($model, ['voxtral-mini-tts-3-0', 'voxtral-mini-tts-3'], true)
            && in_array($voice, ['voice_592', 'voice_3137', 'voice_589', 'voice_3141'], true);
    }

    public function prefix(): string
    {
        return $this === self::Neutral ? '' : '[emotion=' . $this->value . '] ';
    }
}
