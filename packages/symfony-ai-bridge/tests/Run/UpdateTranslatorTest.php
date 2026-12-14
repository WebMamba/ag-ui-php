<?php

declare(strict_types=1);

namespace AgUi\Bridge\SymfonyAi\Tests\Run;

use AgUi\Bridge\SymfonyAi\Run\UpdateTranslator;
use AgUi\Event\Event;
use AgUi\Event\RunFinishedEvent;
use AgUi\Event\RunStartedEvent;
use AgUi\Event\TextMessageContentEvent;
use AgUi\Event\ToolCallArgsEvent;
use AgUi\Event\ToolCallResultEvent;
use AgUi\Message\AssistantMessage;
use AgUi\Message\UserMessage;
use AgUi\Stream\EventSequenceVerifier;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Agent\Execution\Update\Progress;
use Symfony\AI\Agent\Execution\Update\Result;
use Symfony\AI\Agent\Toolbox\ToolResult;
use Symfony\AI\Platform\Result\Stream\Delta\TextDelta;
use Symfony\AI\Platform\Result\Stream\Delta\ThinkingDelta;
use Symfony\AI\Platform\Result\TextResult;
use Symfony\AI\Platform\Result\ToolCall;

/**
 * Feeds the translator the updates a Symfony AI run yields, as another runner than the
 * bridge's own would, and checks the events form a valid event stream.
 */
final class UpdateTranslatorTest extends TestCase
{
    public function testTextDeltasBecomeOneTextMessage(): void
    {
        $translator = new UpdateTranslator();

        $events = $this->translate($translator, [
            new Progress(Progress::STAGE_MODEL_REQUEST, payload: 'model'),
            new Progress(Progress::STAGE_DELTA, payload: new TextDelta('Westerly, ')),
            new Progress(Progress::STAGE_DELTA, payload: new TextDelta('15 knots.')),
        ]);

        self::assertSame(['TEXT_MESSAGE_START', 'TEXT_MESSAGE_CONTENT', 'TEXT_MESSAGE_CONTENT', 'TEXT_MESSAGE_END'], $this->types($events));
        self::assertSame(['Westerly, ', '15 knots.'], array_map(static fn (TextMessageContentEvent $event): string => $event->delta, array_values(array_filter($events, static fn (Event $event): bool => $event instanceof TextMessageContentEvent))));
    }

    public function testAToolCallThatWasNotStreamedIsAnnouncedWholeAndClosesTheText(): void
    {
        $translator = new UpdateTranslator();

        $events = $this->translate($translator, [
            new Progress(Progress::STAGE_DELTA, payload: new TextDelta('Let me check.')),
            new Progress(Progress::STAGE_TOOL_CALL, payload: new ToolCall('call_1', 'get_forecast', ['harbour' => 'Sauzon'])),
        ]);

        self::assertSame(['TEXT_MESSAGE_START', 'TEXT_MESSAGE_CONTENT', 'TEXT_MESSAGE_END', 'TOOL_CALL_START', 'TOOL_CALL_ARGS', 'TOOL_CALL_END'], $this->types($events));
        $args = $events[4];
        self::assertInstanceOf(ToolCallArgsEvent::class, $args);
        self::assertSame('{"harbour":"Sauzon"}', $args->delta);
    }

    public function testAnUpdateCarryingAToolResultBecomesAToolCallResultWhateverItsStage(): void
    {
        $translator = new UpdateTranslator();
        $call = new ToolCall('call_1', 'get_forecast', ['harbour' => 'Sauzon']);

        $events = $this->translate($translator, [
            new Progress(Progress::STAGE_TOOL_CALL, payload: $call),
            new Progress('runner.tool_executed', payload: new ToolResult($call, 'Westerly, 15 knots.')),
        ]);

        $result = end($events);
        self::assertInstanceOf(ToolCallResultEvent::class, $result);
        self::assertSame('call_1', $result->toolCallId);
        self::assertSame('Westerly, 15 knots.', $result->content);
    }

    public function testReasoningWithoutAStartIsOpenedByItsFirstDeltaAndClosedByTheText(): void
    {
        $translator = new UpdateTranslator();

        $events = $this->translate($translator, [
            new Progress(Progress::STAGE_DELTA, payload: new ThinkingDelta('The wind backs west.')),
            new Progress(Progress::STAGE_DELTA, payload: new TextDelta('Westerly.')),
        ]);

        self::assertSame(['REASONING_START', 'REASONING_MESSAGE_START', 'REASONING_MESSAGE_CONTENT', 'REASONING_MESSAGE_END', 'REASONING_END', 'TEXT_MESSAGE_START', 'TEXT_MESSAGE_CONTENT', 'TEXT_MESSAGE_END'], $this->types($events));
    }

    public function testAnUpdateItDoesNotKnowGivesNoEvent(): void
    {
        $translator = new UpdateTranslator();

        self::assertSame([], $translator->translate(new Result(new TextResult('Done.'))));
        self::assertSame([], $translator->translate(new Progress('runner.something', payload: 'else')));
    }

    public function testTheTranscriptContinuesWhatTheClientHad(): void
    {
        $translator = new UpdateTranslator([new UserMessage('Quel temps à Sauzon ?', 'user_1')]);

        $this->translate($translator, [new Progress(Progress::STAGE_DELTA, payload: new TextDelta('Westerly.'))]);

        $messages = $translator->messages();
        self::assertCount(2, $messages);
        self::assertInstanceOf(UserMessage::class, $messages[0]);
        self::assertInstanceOf(AssistantMessage::class, $messages[1]);
        self::assertSame('Westerly.', $messages[1]->content);
    }

    /**
     * Translates the updates, closes the translator, and checks the result is a valid
     * event stream once framed by RUN_STARTED and RUN_FINISHED.
     *
     * @param list<Progress> $updates
     *
     * @return list<Event>
     */
    private function translate(UpdateTranslator $translator, array $updates): array
    {
        $events = [];
        foreach ($updates as $update) {
            $events = [...$events, ...$translator->translate($update)];
        }
        $events = [...$events, ...$translator->close()];

        $verifier = new EventSequenceVerifier();
        foreach ([new RunStartedEvent('thread_1', 'run_1'), ...$events, new RunFinishedEvent('thread_1', 'run_1')] as $event) {
            $verifier->verify($event);
        }

        return $events;
    }

    /**
     * @param list<Event> $events
     *
     * @return list<string>
     */
    private function types(array $events): array
    {
        return array_map(static fn (Event $event): string => $event->type()->value, $events);
    }
}
