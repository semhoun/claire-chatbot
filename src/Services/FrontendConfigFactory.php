<?php

declare(strict_types=1);

namespace App\Services;

use App\Brain\BrainRegistry;
use App\Brain\LongTermMemory;
use App\Services\Audio\AudioServiceInterface;
use App\Services\Session\HttpSession;
use App\Services\Session\SessionInterface;

final readonly class FrontendConfigFactory
{
    public function __construct(
        private BrainRegistry $brainRegistry,
        private ComfyUIWorkflowRegistry $comfyUIWorkflowRegistry,
        private Settings $settings,
        private AudioServiceInterface $audioService,
        private ?SemanticMemoryRegistry $semanticMemoryRegistry = null,
    ) {
    }

    /** @return array<string, mixed> */
    public function create(
        SessionInterface $session,
        string $mode,
        string $threadId,
        string $sessionId,
    ): array {
        $brainSlug = $this->normalizeBrainSlug($session);
        $brains = $this->brainRegistry->list();
        $brainInfo = array_column($brains, null, 'slug')[$brainSlug] ?? null;
        $userInfo = $session->get(Auth::USERINFO);
        $comfyuiEnabled = $this->settings->get('tools.comfyui.enabled') === true;
        $currentWorkflow = $this->currentWorkflow($session, $comfyuiEnabled);
        $workflows = $comfyuiEnabled ? $this->comfyUIWorkflowRegistry->list() : [];
        $semanticAvailable = $this->settings->get('llm.semanticMemory.enabled', false) === true
            && $this->semanticMemoryRegistry instanceof SemanticMemoryRegistry;
        $semanticEnabled = $semanticAvailable
            && ($this->semanticMemoryRegistry->preference((string) $session->get(Auth::USERID))['enabled'] ?? false);
        $storedVoice = $session->get(AudioServiceInterface::VOICE_SESSION_KEY);
        $audioVoice = $this->audioService->resolveVoice(is_string($storedVoice) ? $storedVoice : null);

        $deadline = $mode === 'normal' && $session instanceof HttpSession ? $session->adminExpiresAt() : null;
        return [
            'mode' => $mode,
            ...($mode === 'normal' ? [
                'admin' => $deadline !== null && $deadline > time(),
                'adminExpiresAt' => $deadline,
                'adminSubject' => (string) $session->get(Auth::USERID),
            ] : []),
            'acceptedExt' => $this->settings->get('files.upload.acceptedExt'),
            'threadId' => $threadId,
            'sessionId' => $sessionId,
            'brainInfo' => [
                'type' => $brainInfo['type'] ?? null,
                'name' => $brainInfo['name'] ?? 'Assistant indisponible',
                'description' => $brainInfo['description'] ?? 'Choisissez un autre assistant.',
                'avatar' => $brainInfo['avatar'] ?? '',
                'theme' => self::formatTheme($brainInfo['theme'] ?? ['preset' => '', 'tokens' => [], 'variants' => []]),
            ],
            'brainUnavailable' => $brainInfo === null,
            'currentBrain' => $brainSlug,
            'brains' => array_map(
                static fn (array $brain): array => [
                    'slug' => $brain['slug'],
                    'type' => $brain['type'],
                    'name' => $brain['name'],
                    'description' => $brain['description'],
                    'avatar' => $brain['avatar'],
                    'theme' => self::formatTheme($brain['theme']),
                ],
                $brains
            ),
            'comfyuiEnabled' => $comfyuiEnabled,
            'workflows' => $workflows,
            'workflowUnavailable' => $currentWorkflow !== ''
                && ! in_array($currentWorkflow, array_column($workflows, 'slug'), true),
            'currentWorkflow' => $currentWorkflow,
            'longTermMemoryEnabled' => $session->get(
                LongTermMemory::SESSION_KEY,
                false
            ),
            'stopAvailable' => $this->settings->get('llm.stop.enabled', false) === true,
            'semanticMemoryAvailable' => $semanticAvailable,
            'semanticMemoryEnabled' => $semanticEnabled,
            'layoutMode' => $session->get('layout_mode', 'full'),
            'audioAvailable' => $this->audioService->isAvailable(),
            'audioEnabled' => $session->get(
                AudioServiceInterface::ENABLED_SESSION_KEY,
                false,
            ) === true,
            'audioAutoGenerate' => $session->get(
                AudioServiceInterface::AUTO_GENERATE_SESSION_KEY,
                false,
            ) === true,
            'audioDictationMode' => $session->get(
                AudioServiceInterface::DICTATION_MODE_SESSION_KEY,
                'review',
            ),
            'audioVoice' => $audioVoice,
            'audioVoices' => $this->audioService->voices(),
            'audioTranscriptionModel' => $this->audioService->transcriptionModel(),
            'audioSpeechModel' => $this->audioService->speechModel(),
            'audioMaxRecordingSeconds' => $this->audioService->maxRecordingSeconds(),
            'user' => is_array($userInfo) ? [
                'id' => (string) $session->get(Auth::USERID),
                'displayName' => (string) ($userInfo['displayName'] ?? ''),
            ] : null,
            'refreshBeforeExpire' => $this->settings->get(
                'session.refresh_before_expire'
            ),
            'refreshMinInterval' => $this->settings->get(
                'session.refresh_min_interval'
            ),
        ];
    }

    private function normalizeBrainSlug(SessionInterface $session): string
    {
        $brainSlug = (string) $session->get('brain_avatar');
        if ($brainSlug !== '') {
            return $brainSlug;
        }

        $brainSlug = (string) $this->settings->get('session.defaultParams.brain_avatar');
        $session->set('brain_avatar', $brainSlug);

        return $brainSlug;
    }

    /**
     * @param array{preset:string, tokens:array<string, string>, variants:array<string, string>} $theme
     *
     * @return array{preset:string, tokens:object, variants:object}
     */
    private static function formatTheme(array $theme): array
    {
        // Empty maps must serialize as JSON objects, not arrays.
        return [
            'preset' => $theme['preset'],
            'tokens' => (object) $theme['tokens'],
            'variants' => (object) $theme['variants'],
        ];
    }

    private function currentWorkflow(
        SessionInterface $session,
        bool $comfyuiEnabled,
    ): string {
        if (! $comfyuiEnabled) {
            return '';
        }

        $workflow = (string) $session->get(
            ComfyUIWorkflowRegistry::SESSION_KEY,
            ''
        );
        if ($workflow !== '') {
            return $workflow;
        }

        $workflow = $this->comfyUIWorkflowRegistry->getDefaultSlug() ?? '';
        $session->set(ComfyUIWorkflowRegistry::SESSION_KEY, $workflow);

        return $workflow;
    }
}
