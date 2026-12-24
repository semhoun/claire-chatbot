<?php

declare(strict_types=1);

namespace App\Test\Unit\Services;

use App\Brain\Agent;
use App\Test\Support\FixtureBrainRegistry;
use App\Brain\ChatHistory\UserChatHistory;
use App\Entity\TelegramSession as SessionEntity;
use App\Repository\TelegramSessionRepository;
use App\Services\Audio\AudioServiceInterface;
use App\Services\Audio\MistralAudioService;
use App\Services\Audio\SpeechEmotion;
use App\Services\Audio\SpeechEmotionResolver;
use App\Services\Audio\SpeechResult;
use App\Services\Audio\SpeechTextSplitter;
use App\Services\Auth;
use App\Services\ComfyUIWorkflowRegistry;
use App\Services\Session\SessionInterface;
use App\Services\Session\TelegramSession;
use App\Services\Settings;
use App\Services\TelegramAudioService;
use App\Services\TelegramJournal;
use App\Services\TelegramService;
use NeuronAI\Chat\Messages\AssistantMessage;
use NeuronAI\Testing\FakeAIProvider;
use Phptg\BotApi\TelegramBotApi;
use Phptg\BotApi\Transport\ApiResponse;
use Phptg\BotApi\Transport\TransportInterface;
use Phptg\BotApi\Type\Update\Update;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\NullLogger;
use ReflectionClass;
use ReflectionProperty;

final class TelegramSessionLifecycleTest extends TestCase
{
    public function testBrainCommandSavesThenFinalizesWithoutUnloadedSessionError(): void
    {
        [$service, $entity] = $this->service();
        $service->processUpdate($this->update('/brain second'));
        self::assertSame('second', $entity->getSessionData()['brain_avatar']);
        self::assertCount(1, $service->sent);
    }

    public function testStartCommandSavesThenFinalizesWithoutUnloadedSessionError(): void
    {
        [$service, $entity] = $this->service();
        $service->processUpdate($this->update('/start'));
        self::assertStringStartsWith(UserChatHistory::CHAT_TELEGRAM, $entity->getSessionData()['threadId']);
        self::assertSame(['Welcome'], $service->sent);
    }

    public function testTelegramRejectsRecreatedWorkflowOnceAndNextOpeningUsesPinnedAgent(): void
    {
        [$service, $entity] = $this->service();
        $selection = $service->captureUpdate($this->update('/start'));
        self::assertSame('brain-1', $selection['brainId']);
        self::assertSame('test', $selection['workflow']);
        $payload = ['telegramUserId' => '42', 'generationId' => 'failed',
            'addons' => ['workflowId' => 'previous-instance'] + $selection];
        $job = new \App\Job\Telegram\StartThreadJob(new NullLogger(), $service);
        try {
            $job->handle($payload);
            self::fail('Replacement workflow accepted');
        } catch (\App\Services\Queue\NonRetryableJobException $error) {
            self::assertInstanceOf(\App\Services\AddonUnavailable::class, $error->getPrevious());
        }
        $service->failed($payload);
        self::assertCount(1, $service->sent);
        self::assertStringContainsString('/comfyui', $service->sent[0]);
        self::assertArrayNotHasKey('threadId', $entity->getSessionData());
        $entity->setSessionData(['brain_avatar' => 'gone'] + $entity->getSessionData());
        $job->handle(['telegramUserId' => '42', 'generationId' => 'next', 'addons' => $selection]);
        self::assertSame('Welcome', $service->sent[1]);
        self::assertSame('gone', $entity->getSessionData()['brain_avatar']);
    }

    public function testWebhookUnavailableAgentDoesNotEnterInferenceOrRepeatNotice(): void
    {
        $provider = new FakeAIProvider(new AssistantMessage('Must not run'));
        [$service] = $this->service(provider: $provider);
        $selection = $service->captureUpdate($this->update('hello'));
        $payload = [
            'update_json' => '{"update_id":1,"message":{"message_id":1,"date":1,"chat":{"id":42,"type":"private"},'
                . '"from":{"id":42,"is_bot":false,"first_name":"Test"},"text":"hello"}}',
            'addons' => ['brain' => 'disabled', 'brainId' => 'missing'] + $selection,
        ];
        try {
            $service->handle($payload);
            self::fail('Disabled agent invoked');
        } catch (\App\Services\Queue\NonRetryableJobException $error) {
            self::assertInstanceOf(\App\Services\AddonUnavailable::class, $error->getPrevious());
        }
        $service->failed($payload);
        self::assertCount(1, $service->sent);
        self::assertStringContainsString('/brain', $service->sent[0]);
        self::assertSame(0, $provider->getCallCount());
    }

    public function testWorkflowCommandSavesThenFinalizes(): void
    {
        [$service, $entity] = $this->service();
        $service->processUpdate($this->update('/comfyui test'));
        self::assertSame('test', $entity->getSessionData()['comfyui_workflow']);
        self::assertCount(1, $service->sent);
    }

    public function testProcessingFailureIsNotSwallowed(): void
    {
        [$service] = $this->service();
        $this->expectException(\App\Services\Queue\NonRetryableJobException::class);
        $service->manageSession('42');
        $session = new ReflectionProperty(TelegramService::class, 'telegramSession')->getValue($service);
        $session->set('brain_avatar', 'unknown');
        $session->save();
        $service->processUpdate($this->update('/start'));
    }

    public function testDirectCallsPersistAndAllowMultipleSettingsUpdates(): void
    {
        [$service, $entity] = $this->service();
        self::assertTrue($service->manageSession('42'));
        self::assertTrue($service->updateUserSetting('brain_avatar', 'second'));
        self::assertTrue($service->updateUserSetting('brain_avatar', 'first'));
        $service->startNewChat(42, 'direct-test');
        self::assertSame('first', $entity->getSessionData()['brain_avatar']);
        self::assertStringStartsWith(UserChatHistory::CHAT_TELEGRAM, $entity->getSessionData()['threadId']);
    }

    public function testMiniAppResolvesStoredVoiceWithoutRewritingIt(): void
    {
        [$service, $entity] = $this->service();
        $audio = new MistralAudioService(new Settings(['audio' => [
            'defaultVoice' => 'voice_592',
            'voices' => [
                ['id' => 'voice_592', 'label' => 'Marie'],
                ['id' => 'voice_3137', 'label' => 'Manon'],
                ['id' => 'voice_589', 'label' => 'Lea'],
                ['id' => 'voice_3141', 'label' => 'Camille'],
            ],
        ]]), $this->createStub(\NeuronAI\HttpClient\HttpClientInterface::class));
        new ReflectionProperty(TelegramService::class, 'audioService')->setValue($service, $audio);
        $key = AudioServiceInterface::VOICE_SESSION_KEY;
        self::assertTrue($service->manageSession('42'));
        self::assertSame('voice_592', $service->getUserSettings('42')[$key]);

        $session = new ReflectionProperty(TelegramService::class, 'telegramSession')->getValue($service);
        foreach (['neutral', 'happy', 'excited', 'curious', 'sad', 'angry', 'removed'] as $variant) {
            $stored = 'fr_marie_' . $variant;
            $session->set($key, $stored);
            $session->save();
            self::assertSame('voice_592', $service->getUserSettings('42')[$key]);
            self::assertSame($stored, $entity->getSessionData()[$key]);
        }

        self::assertFalse($service->updateUserSetting($key, 'fr_marie_neutral'));
        self::assertTrue($service->updateUserSetting($key, 'voice_3137'));
        self::assertTrue($service->manageSession('42'));
        self::assertSame('voice_3137', $service->getUserSettings('42')[$key]);
        self::assertSame('voice_3137', $entity->getSessionData()[$key]);
    }

    public function testUnavailableSelectionsRequireExplicitReplacement(): void
    {
        [$service, $entity] = $this->service();
        $entity->setSessionData([...$entity->getSessionData(),
            'brain_avatar' => 'local', 'comfyui_workflow' => 'old', 'threadId' => 'previous',
        ]);
        self::assertTrue($service->manageSession('42'));
        self::assertStringContainsString('Assistant', $service->selectionError());
        self::assertSame('local', $entity->getSessionData()['brain_avatar']);
        self::assertTrue($service->updateUserSetting('brain_avatar', 'second'));
        self::assertStringContainsString('Workflow', $service->selectionError());
        self::assertSame('old', $entity->getSessionData()['comfyui_workflow']);
        self::assertTrue($service->updateUserSetting('comfyui_workflow', 'test'));
        self::assertNull($service->selectionError());
        self::assertSame('previous', $entity->getSessionData()['threadId']);
    }

    public function testTextAndPhotoDeliveryRetriesBypassAgentAndPhotoDownload(): void
    {
        foreach ([['text' => 'Question'], ['photo' => [[
            'file_id' => 'photo', 'file_unique_id' => 'unique', 'width' => 10, 'height' => 10,
        ]]]] as $content) {
            [$service] = $this->service('Cached answer');
            // No Telegram transport is initialized: accessing it for getFile would fail.
            $update = $this->contentUpdate($content);
            $service->processUpdate($update);
            $service->processUpdate($update);
            self::assertSame(['Cached answer'], $service->sent);
        }
    }

    public function testVoiceDeliveryFailureRetriesCachedAnswerWithoutTranscribing(): void
    {
        [$service, $entity] = $this->service('Cached voice answer');
        $audio = $this->createMock(\App\Services\Audio\AudioServiceInterface::class);
        $audio->method('isAvailable')->willReturn(true);
        $audio->method('resolveVoice')->willReturn('voice');
        $audio->expects(self::never())->method('transcribe');
        $audio->expects(self::exactly(2))->method('speech')->with('Cached voice answer', 'voice', 'opus')
            ->willThrowException(new \RuntimeException('Speech delivery unavailable'));
        $transport = $this->createMock(\Phptg\BotApi\Transport\TransportInterface::class);
        $transport->expects(self::exactly(2))->method('post')
            ->with(self::stringEndsWith('/sendChatAction'), self::anything(), self::anything())
            ->willReturn(new \Phptg\BotApi\Transport\ApiResponse(200, '{"ok":true,"result":true}'));
        $api = new \Phptg\BotApi\TelegramBotApi('test', transport: $transport);
        new ReflectionProperty(TelegramService::class, 'audioService')->setValue($service, $audio);
        new ReflectionProperty(TelegramService::class, 'telegramAudioService')->setValue($service,
            new TelegramAudioService($api, $audio, new NullLogger(), $this->createStub(SpeechEmotionResolver::class)));
        $update = $this->contentUpdate(['voice' => [
            'file_id' => 'voice', 'file_unique_id' => 'unique', 'duration' => 1,
        ]]);
        for ($attempt = 0; $attempt < 2; $attempt++) {
            try {
                $service->processUpdate($update);
                self::fail('Voice delivery error must propagate');
            } catch (\RuntimeException $error) {
                self::assertSame('Speech delivery unavailable', $error->getMessage());
            }
            if ($attempt === 0) {
                $entity->setSessionData([...$entity->getSessionData(), 'threadId' => 'new-conversation']);
            }
        }
        self::assertSame(['Cached voice answer'], $service->sent);
        self::assertSame('new-conversation', $entity->getSessionData()['threadId']);
        self::assertNull(new ReflectionProperty(TelegramService::class, 'deliveryCheckpoint')->getValue($service));
    }

    public static function voiceDecisions(): iterable
    {
        yield 'emotion selected' => [true, SpeechEmotion::Warm];
        yield 'classifier fallback' => [true, null];
        yield 'disabled' => [false, null];
    }

    #[DataProvider('voiceDecisions')]
    public function testVoiceRetryUsesTheStoredDecisionAndChunkBudget(bool $enabled, ?SpeechEmotion $emotion): void
    {
        $budget = SpeechTextSplitter::MAX_CHARS - ($enabled ? SpeechEmotion::MAX_PREFIX_LENGTH : 0);
        $first = str_repeat("\u{00E9}", $budget);
        $tail = str_repeat('b', 5);
        $response = $first . $tail . ' &#91;emotion=happy&#93; **fin**';
        [$service, $entity] = $this->service($response);
        $key = AudioServiceInterface::VOICE_SESSION_KEY;
        $entity->setSessionData([...$entity->getSessionData(), $key => 'voice_3137']);
        $journal = $this->journal($service);
        $id = TelegramJournal::id('test', 'update:42');

        $resolver = $this->createMock(SpeechEmotionResolver::class);
        $resolver->expects(self::once())->method('isEnabledFor')->with('voice_3137')->willReturnCallback(
            static function () use (&$enabled): bool {
                return $enabled;
            },
        );
        $resolver->expects($enabled ? self::once() : self::never())->method('resolve')
            ->willReturnCallback(static function (string $text) use (
                $service, $response, $first, $tail, $emotion,
            ): ?SpeechEmotion {
                self::assertSame([$response], $service->sent);
                self::assertSame($first . $tail . ' fin', $text);

                return $emotion;
            });
        $audio = $this->createMock(AudioServiceInterface::class);
        $audio->method('isAvailable')->willReturn(true);
        $audio->expects(self::once())->method('resolveVoice')->with('voice_3137')->willReturn('voice_3137');
        $audio->expects(self::never())->method('transcribe');
        $chunks = [];
        $plan = ['voice' => 'voice_3137', 'emotion' => $emotion?->value, 'maxChars' => $budget];
        $audio->expects(self::exactly(3))->method('speech')->willReturnCallback(
            static function (string $text, string $voice, string $format, ?SpeechEmotion $tone) use (
                $journal, $id, $plan, $emotion, &$chunks,
            ): SpeechResult {
                self::assertSame($plan, $journal->load($id)['deliveries']['_voice_plan']);
                self::assertSame(['voice_3137', 'opus', $emotion], [$voice, $format, $tone]);
                self::assertLessThanOrEqual(4096, mb_strlen($text, 'UTF-8') + strlen($tone?->prefix() ?? ''));
                $chunks[] = $text;

                return new SpeechResult('opus', 'audio/opus', 'opus');
            },
        );
        $this->configureVoiceDelivery($service, $audio, $resolver, failSend: 2);
        $update = $this->voiceUpdate();

        try {
            $service->processUpdate($update);
            self::fail('Voice send failure must propagate');
        } catch (\RuntimeException $error) {
            self::assertSame('Voice send timeout', $error->getMessage());
        }
        self::assertSame('confirmed', $journal->load($id)['deliveries']['voice:0']['status']);
        self::assertSame('uncertain', $journal->load($id)['deliveries']['voice:1']['status']);

        $enabled = ! $enabled;
        $entity->setSessionData([...$entity->getSessionData(), $key => 'voice_3141']);
        $service->processUpdate($update);
        $service->processUpdate($update);
        self::assertTrue($journal->load($id)['delivered']);
        self::assertSame([$first, $tail . ' fin', $tail . ' fin'], $chunks);
        self::assertSame([$response], $service->sent);
    }

    public function testHistoricalPartialKeepsItsVoiceGroupIdsAndSkipsEmotion(): void
    {
        $first = implode(' ', array_fill(0, 300, 'already'));
        $long = str_repeat("\u{00E9}", 4096);
        $middle = $long . ' ' . implode(' ', array_fill(0, 299, 'suite'));
        [$service] = $this->service($first . ' ' . $middle . ' confirmed');
        $journal = $this->journal($service);
        $id = TelegramJournal::id('test', 'update:42');
        $record = $journal->load($id);
        $record['deliveries'] = [
            'text' => ['status' => 'confirmed'],
            'voice:0' => ['status' => 'confirmed'],
            'voice:1' => ['status' => 'uncertain'],
            'voice:2' => ['status' => 'confirmed'],
        ];
        $journal->save($id, $record);

        $resolver = $this->createMock(SpeechEmotionResolver::class);
        $resolver->expects(self::never())->method('isEnabledFor');
        $resolver->expects(self::never())->method('resolve');
        $audio = $this->createMock(AudioServiceInterface::class);
        $audio->method('isAvailable')->willReturn(true);
        $audio->expects(self::once())->method('resolveVoice')->willReturn('voice_592');
        $chunks = [];
        $audio->expects(self::exactly(3))->method('speech')->willReturnCallback(
            static function (string $text, string $voice, string $format, ?SpeechEmotion $emotion) use (
                &$chunks,
            ): SpeechResult {
                self::assertSame(['voice_592', 'opus', null], [$voice, $format, $emotion]);
                $chunks[] = $text;

                return new SpeechResult('opus', 'audio/opus', 'opus');
            },
        );
        $this->configureVoiceDelivery($service, $audio, $resolver, failSend: 2);

        try {
            $service->processUpdate($this->voiceUpdate());
            self::fail('Voice send failure must propagate');
        } catch (\RuntimeException $error) {
            self::assertSame('Voice send timeout', $error->getMessage());
        }
        $service->processUpdate($this->voiceUpdate());
        $tail = substr($middle, strlen($long));
        self::assertSame([$long, $tail, $tail], $chunks);
        self::assertSame([], $service->sent);
        $record = $journal->load($id);
        self::assertSame(
            ['voice' => 'voice_592', 'emotion' => null, 'maxChars' => null],
            $record['deliveries']['_voice_plan'],
        );
        self::assertTrue($record['delivered']);
    }

    public function testStoppedVoiceReplyOnlyDeliversText(): void
    {
        [$service] = $this->service('Partial answer');
        $journal = $this->journal($service);
        $id = TelegramJournal::id('test', 'update:42');
        $record = $journal->load($id);
        $record['stopped'] = true;
        $journal->save($id, $record);

        $resolver = $this->createMock(SpeechEmotionResolver::class);
        $resolver->expects(self::never())->method('isEnabledFor');
        $resolver->expects(self::never())->method('resolve');
        $audio = $this->createMock(AudioServiceInterface::class);
        $audio->method('isAvailable')->willReturn(true);
        $audio->expects(self::never())->method('resolveVoice');
        $audio->expects(self::never())->method('speech');
        $this->configureVoiceDelivery($service, $audio, $resolver);
        $service->processUpdate($this->voiceUpdate());

        self::assertSame(["Partial answer\n\nGénération arrêtée."], $service->sent);
        self::assertArrayNotHasKey('_voice_plan', $journal->load($id)['deliveries']);
    }

    public function testConfirmedTextChunksAreNotResentAfterLaterChunkTimeout(): void
    {
        $first = str_repeat('a', 3000);
        $second = str_repeat('b', 2000);
        [$service] = $this->service($first . "\n" . $second);
        $service->useTransport = true;
        $requests = [];
        $transport = $this->createMock(\Phptg\BotApi\Transport\TransportInterface::class);
        $transport->expects(self::exactly(3))->method('post')->willReturnCallback(
            static function (string $url, string $body) use (&$requests): \Phptg\BotApi\Transport\ApiResponse {
                self::assertStringEndsWith('/sendMessage', $url);
                $requests[] = json_decode($body, true, flags: JSON_THROW_ON_ERROR)['text'];
                if (count($requests) === 2) {
                    throw new \RuntimeException('Transport timeout');
                }
                return new \Phptg\BotApi\Transport\ApiResponse(200,
                    '{"ok":true,"result":{"message_id":1,"date":1,"chat":{"id":42,"type":"private"}}}');
            },
        );
        new ReflectionProperty(TelegramService::class, 'telegramBotApi')->setValue($service,
            new \Phptg\BotApi\TelegramBotApi('test', transport: $transport));
        new ReflectionProperty(TelegramService::class, 'telegramMarkdown')->setValue($service,
            new \App\Services\TelegramMarkdown());
        $update = $this->contentUpdate(['text' => 'Question']);
        try {
            $service->processUpdate($update);
            self::fail('Transport timeout must propagate');
        } catch (\RuntimeException $error) {
            self::assertSame('Transport timeout', $error->getMessage());
        }
        $service->processUpdate($update);
        $service->processUpdate($update);
        self::assertSame([$first, $second . "\n", $second . "\n"], $requests);
    }

    private function contentUpdate(array $content): Update
    {
        return Update::fromJson(json_encode([
            'update_id' => 42,
            'message' => ['message_id' => 1, 'date' => 1,
                'chat' => ['id' => 42, 'type' => 'private'],
                'from' => ['id' => 42, 'is_bot' => false, 'first_name' => 'Test'], ...$content],
        ], JSON_THROW_ON_ERROR));
    }

    private function voiceUpdate(): Update
    {
        return $this->contentUpdate(['voice' => [
            'file_id' => 'voice', 'file_unique_id' => 'unique', 'duration' => 1,
        ]]);
    }

    private function journal(TelegramService $service): TelegramJournal
    {
        $manager = new ReflectionProperty(TelegramService::class, 'entityManager')->getValue($service);

        return new TelegramJournal($manager->getConnection());
    }

    private function configureVoiceDelivery(
        TelegramService $service,
        AudioServiceInterface $audio,
        SpeechEmotionResolver $resolver,
        ?int $failSend = null,
    ): void {
        $transport = $this->createStub(TransportInterface::class);
        $transport->method('post')->willReturn(new ApiResponse(200, '{"ok":true,"result":true}'));
        $transport->method('postWithFiles')->willReturnCallback(static function () use ($failSend): ApiResponse {
            static $attempt = 0;
            if (++$attempt === $failSend) {
                throw new \RuntimeException('Voice send timeout');
            }

            return new ApiResponse(200,
                '{"ok":true,"result":{"message_id":1,"date":1,"chat":{"id":42,"type":"private"}}}',
            );
        });
        $api = new TelegramBotApi('test', transport: $transport);
        new ReflectionProperty(TelegramService::class, 'audioService')->setValue($service, $audio);
        new ReflectionProperty(TelegramService::class, 'telegramAudioService')->setValue(
            $service,
            new TelegramAudioService($api, $audio, new NullLogger(), $resolver),
        );
    }

    public function testMediaPreparationFailuresRemainRetryableBeforeAgentEntry(): void
    {
        foreach (['photo', 'document', 'voice', 'audio'] as $type) {
            $provider = new FakeAIProvider(new AssistantMessage('Answer'));
            [$service] = $this->service(provider: $provider);
            $sql = new ReflectionProperty(TelegramService::class, 'entityManager')->getValue($service)->getConnection();
            $journal = new \App\Services\TelegramJournal($sql);
            $turns = new \App\Services\ChatTurnJournal($sql);
            $id = \App\Services\TelegramJournal::id('test', 'update:42');
            $fail = true;
            $preparing = static function () use ($journal, $turns, $id): void {
                self::assertFalse($journal->load($id)['attempted']);
                self::assertNull($turns->get($id));
            };
            $transport = $this->createMock(\Phptg\BotApi\Transport\TransportInterface::class);
            $transport->expects(self::exactly(2))->method('get')->willReturnCallback(
                static function () use ($type, &$fail, $preparing): \Phptg\BotApi\Transport\ApiResponse {
                    $preparing();
                    if ($type === 'photo' && $fail) {
                        $fail = false;
                        throw new \RuntimeException('Preparation unavailable');
                    }
                    return new \Phptg\BotApi\Transport\ApiResponse(200,
                        '{"ok":true,"result":{"file_id":"media","file_unique_id":"unique","file_path":"media.bin"}}');
                });
            $transport->expects(self::exactly($type === 'photo' ? 1 : 2))->method('downloadFile')->willReturnCallback(
                static function () use ($type, &$fail, $preparing) {
                    $preparing();
                    if ($type === 'document' && $fail) {
                        $fail = false;
                        throw new \RuntimeException('Preparation unavailable');
                    }
                    $stream = fopen('php://temp', 'r+b');
                    fwrite($stream, 'media bytes');
                    rewind($stream);
                    return $stream;
                });
            $transport->method('post')->willReturn(new \Phptg\BotApi\Transport\ApiResponse(200, '{"ok":true,"result":true}'));
            $transport->method('postWithFiles')->willReturn(new \Phptg\BotApi\Transport\ApiResponse(200,
                '{"ok":true,"result":{"message_id":1,"date":1,"chat":{"id":42,"type":"private"}}}'));
            $api = new \Phptg\BotApi\TelegramBotApi('test', transport: $transport);
            $audio = $this->createMock(\App\Services\Audio\AudioServiceInterface::class);
            $audio->method('isAvailable')->willReturn(true);
            $audio->method('maxUploadBytes')->willReturn(1000);
            $audio->method('resolveVoice')->willReturn('voice');
            $audio->method('speech')->willReturn(new \App\Services\Audio\SpeechResult('voice', 'audio/opus', 'opus'));
            $audio->expects(self::exactly(in_array($type, ['audio', 'voice'], true) ? 2 : 0))->method('transcribe')
                ->willReturnCallback(static function () use (&$fail, $preparing): array {
                    $preparing();
                    if ($fail) {
                        $fail = false;
                        throw new \RuntimeException('Preparation unavailable');
                    }
                    return ['text' => 'Prepared question'];
                });
            $settings = new ReflectionProperty(TelegramService::class, 'settings')->getValue($service);
            foreach ([
                'telegramBotApi' => $api, 'audioService' => $audio,
                'telegramAudioService' => new TelegramAudioService(
                    $api, $audio, new NullLogger(), $this->createStub(SpeechEmotionResolver::class),
                ),
                'telegramChatActionHeartbeat' => new \App\Services\TelegramChatActionHeartbeat(
                    $settings, new NullLogger(), static function (): void {}),
                'filesystem' => $this->createStub(\League\Flysystem\Filesystem::class),
            ] as $property => $value) {
                new ReflectionProperty(TelegramService::class, $property)->setValue($service, $value);
            }
            $media = ['file_id' => 'media', 'file_unique_id' => 'unique', 'duration' => 1,
                'width' => 10, 'height' => 10, 'file_name' => 'media.txt'];
            $update = $this->contentUpdate([$type => $type === 'photo' ? [$media] : $media]);
            try {
                $service->processUpdate($update);
                self::fail('Preparation must fail once');
            } catch (\RuntimeException $error) {
                self::assertSame('Preparation unavailable', $error->getMessage());
                self::assertNotInstanceOf(\App\Services\Queue\NonRetryableJobException::class, $error);
            }
            self::assertFalse($journal->load($id)['attempted']);
            self::assertNull($turns->get($id));
            self::assertSame([], $service->sent);
            $provider->assertNothingSent();
            $service->processUpdate($update);
            $service->processUpdate($update);
            self::assertSame('succeeded', $turns->get($id)['status']);
            self::assertTrue($journal->load($id)['delivered']);
            self::assertSame(['Answer'], $service->sent);
            $provider->assertCallCount(1);
        }
    }

    /** @return array{LifecycleTelegramService, SessionEntity} */
    private function service(?string $cachedResponse = null, ?FakeAIProvider $provider = null): array
    {
        $entity = new SessionEntity();
        $entity->setSessionData([Auth::AUTHENTICATED => true, Auth::USERID => 'user-42', 'brain_avatar' => 'first']);
        $repository = $this->createStub(TelegramSessionRepository::class);
        $repository->method('findOrCreateByTelegramId')->willReturn($entity);
        $manager = $this->createStub(\Doctrine\ORM\EntityManager::class);
        $manager->method('getRepository')->willReturn($repository);
        $connection = \Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        require_once Settings::getAppRoot() . '/test/Support/TelegramSqlSchema.php';
        \App\Test\Support\TelegramSqlSchema::create($connection);
        require_once Settings::getAppRoot() . '/test/Support/ChatTurnSqlSchema.php';
        \App\Test\Support\ChatTurnSqlSchema::create($connection);
        $manager->method('getConnection')->willReturn($connection);
        $settings = new Settings([
            'tools' => ['comfyui' => ['enabled' => true, 'default_workflow' => 'test']],
            'session' => ['defaultParams' => ['brain_avatar' => 'first']],
            'redis' => ['prefix' => 'test:'],
            'telegram' => ['bot_token' => 'test'],
        ]);
        $provider ??= new FakeAIProvider(new AssistantMessage('Answer'));
        $container = $this->createStub(ContainerInterface::class);
        $container->method('get')->willReturnCallback(static fn (string $class): mixed => match ($class) {
            FakeAIProvider::class => $provider,
            \Doctrine\DBAL\Connection::class => $connection,
            Settings::class => $settings,
            \Psr\Log\LoggerInterface::class => new NullLogger(),
            default => throw new \LogicException('Unexpected test dependency: ' . $class),
        });
        $connection->executeStatement('CREATE TABLE addon (id TEXT PRIMARY KEY, version INTEGER, active INTEGER)');
        foreach (['test', 'brain-1', 'brain-2'] as $id) {
            $connection->insert('addon', ['id' => $id, 'version' => 1, 'active' => 1]);
        }
        $addons = $this->createStub(\App\Repository\AddonRepository::class);
        $addons->method('active')->willReturnMap([
            ['brain', [
                'first' => ['id' => 'brain-1', 'definition' => ['name' => 'First', 'instruction' => 'Test']],
                'second' => ['id' => 'brain-2', 'definition' => ['name' => 'Second', 'instruction' => 'Test']],
            ]],
            ['workflow', ['test' => ['id' => 'test', 'definition' => ['label' => 'Test', 'workflow' => 'unused.json']]]],
        ]);
        require_once Settings::getAppRoot() . '/test/Support/FixtureBrainRegistry.php';
        $registry = new FixtureBrainRegistry($settings, $container, $addons, LifecycleBrain::class);
        $workflows = new ComfyUIWorkflowRegistry($settings, $addons);
        $service = new ReflectionClass(LifecycleTelegramService::class)->newInstanceWithoutConstructor();
        if ($cachedResponse !== null) {
            $record = ['userId' => 'user-42', 'threadId' => 'stable-thread', 'botId' => 'test',
                'updateId' => 'update:42', 'attempted' => true, 'response' => $cachedResponse];
            $journal = new \App\Services\TelegramJournal($connection);
            $journal->save(\App\Services\TelegramJournal::id('test', 'update:42'), $record);
        }
        $stateRedis = $this->createStub(\App\Services\RedisClient::class);
        $stateRedis->method('hgetall')->willReturn([]);
        $stateRedis->method('hset')->willReturn(1);
        $generation = new \App\Services\TelegramGeneration($settings, $connection,
            new \App\Services\ChatGenerationState($stateRedis, $settings));
        foreach ([
            'entityManager' => $manager,
            'telegramGeneration' => $generation,
            'telegramSession' => new TelegramSession($manager),
            'settings' => $settings,
            'brainRegistry' => $registry,
            'comfyUIWorkflowRegistry' => $workflows,
            'logger' => new NullLogger(),
        ] as $property => $value) {
            new ReflectionProperty(TelegramService::class, $property)->setValue($service, $value);
        }
        return [$service, $entity];
    }

    private function update(string $command): Update
    {
        return Update::fromJson(json_encode([
            'update_id' => 1,
            'message' => [
                'message_id' => 1, 'date' => 1,
                'chat' => ['id' => 42, 'type' => 'private'],
                'from' => ['id' => 42, 'is_bot' => false, 'first_name' => 'Test'],
                'text' => $command,
            ],
        ], JSON_THROW_ON_ERROR));
    }
}

final class LifecycleTelegramService extends TelegramService
{
    public bool $useTransport = false;

    /** @var list<string> */
    public array $sent = [];

    public function sendMessage(int $telegramChatId, string $text): void
    {
        if ($this->useTransport) {
            parent::sendMessage($telegramChatId, $text);
            return;
        }
        $this->sent[] = $text;
    }
}

final class LifecycleBrain extends Agent
{
    public function __construct(ContainerInterface $container, SessionInterface $session, ?string $threadId = null)
    {
        parent::__construct($container, $session, $threadId);
        $connection = $container->get(\Doctrine\DBAL\Connection::class);
        TestCase::assertSame('running', $connection->fetchOne('SELECT status FROM chat_turn WHERE thread_id = ?', [$threadId]));
        $this->setAiProvider($container->get(FakeAIProvider::class));
        $this->setContextWindow(10000);
    }

    protected function middleware(): array
    {
        return [];
    }

    protected function resolveTools(): array
    {
        return \NeuronAI\Agent\Agent::resolveTools();
    }

    public function getOpeningText(): string
    {
        return 'Welcome';
    }
}
