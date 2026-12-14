<?php

declare(strict_types=1);

namespace AgUi\Bridge\SymfonyAi\Run;

use AgUi\Bridge\SymfonyAi\Activity\Activity;
use AgUi\Bridge\SymfonyAi\Context\AgentContext;
use AgUi\Bridge\SymfonyAi\Mapping\ToolResultMapping;
use AgUi\Bridge\SymfonyAi\Message\ReasoningBlock;
use AgUi\Bridge\SymfonyAi\Message\Transcript;
use AgUi\Bridge\SymfonyAi\Toolbox\ExecutedTool;
use AgUi\Event\ActivitySnapshotEvent;
use AgUi\Event\Event;
use AgUi\Event\ReasoningEncryptedValueEvent;
use AgUi\Event\ReasoningEncryptedValueSubtype;
use AgUi\Event\ReasoningEndEvent;
use AgUi\Event\ReasoningMessageContentEvent;
use AgUi\Event\ReasoningMessageEndEvent;
use AgUi\Event\ReasoningMessageStartEvent;
use AgUi\Event\ReasoningStartEvent;
use AgUi\Event\TextMessageContentEvent;
use AgUi\Event\TextMessageEndEvent;
use AgUi\Event\TextMessageStartEvent;
use AgUi\Event\ToolCallArgsEvent;
use AgUi\Event\ToolCallEndEvent;
use AgUi\Event\ToolCallResultEvent;
use AgUi\Event\ToolCallStartEvent;
use AgUi\Message\Message;
use AgUi\Message\TextMessageRole;
use Symfony\AI\Agent\Execution\Update\Progress;
use Symfony\AI\Agent\Execution\UpdateInterface;
use Symfony\AI\Agent\Toolbox\ToolResult;
use Symfony\AI\Agent\Toolbox\ToolResultConverter;
use Symfony\AI\Platform\Result\Stream\Delta\TextDelta;
use Symfony\AI\Platform\Result\Stream\Delta\ThinkingComplete;
use Symfony\AI\Platform\Result\Stream\Delta\ThinkingDelta;
use Symfony\AI\Platform\Result\Stream\Delta\ThinkingSignature;
use Symfony\AI\Platform\Result\Stream\Delta\ThinkingStart;
use Symfony\AI\Platform\Result\Stream\Delta\ToolCallStart;
use Symfony\AI\Platform\Result\Stream\Delta\ToolInputDelta;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\Component\Uid\Ulid;

/**
 * Translates the updates of one Symfony AI run into AG-UI events: one text message per
 * model round, reasoning with its signature, tool calls whether streamed or whole, and
 * tool results with their activity and mappings. It keeps what is open between updates,
 * so one instance serves one run. It also keeps the run's transcript, for
 * MESSAGES_SNAPSHOT.
 */
final class UpdateTranslator
{
    private Transcript $transcript;
    private string $assistantId;
    private bool $textOpen = false;
    private ?ReasoningBlock $reasoning = null;
    private ?string $lastReasoningId = null;
    /** @var array<string, true> */
    private array $started = [];

    /**
     * @param list<Message> $messages what the client already has, which the transcript continues
     * @param iterable<ToolResultMapping> $mappings
     */
    public function __construct(
        array $messages = [],
        private readonly iterable $mappings = [],
        private readonly ToolResultConverter $converter = new ToolResultConverter(),
    ) {
        $this->transcript = new Transcript($messages);
        $this->assistantId = self::newId('msg');
    }

    /**
     * An update it does not know gives no event. A tool result is told by its payload
     * (a ToolResult, or the bridge's ExecutedTool), whatever stage carries it.
     *
     * @return list<Event>
     */
    public function translate(UpdateInterface $update): array
    {
        if (!$update instanceof Progress) {
            return [];
        }

        $payload = $update->getPayload();

        return match (true) {
            $payload instanceof ExecutedTool => $this->toolResult($payload->result, $payload->contextChanges),
            $payload instanceof ToolResult => $this->toolResult($payload),
            Progress::STAGE_MODEL_REQUEST === $update->getStage() => $this->newRound(),
            Progress::STAGE_DELTA === $update->getStage() => $this->delta($payload),
            Progress::STAGE_TOOL_CALL === $update->getStage() && $payload instanceof ToolCall => $this->toolCall($payload),
            default => [],
        };
    }

    /**
     * The client-facing side of a tool result: its content is what the model read.
     *
     * @param list<string> $contextChanges the agent context the tool changed
     *
     * @return list<Event>
     */
    public function toolResult(ToolResult $result, array $contextChanges = []): array
    {
        $toolCall = $result->getToolCall();
        $content = (string) AgentContext::note($this->converter->convert($result), $contextChanges);
        $messageId = self::newId('tool');

        $this->transcript->addToolResult($messageId, $toolCall->getId(), $content);
        $events = [new ToolCallResultEvent($messageId, $toolCall->getId(), $content, 'tool')];

        $activity = $result->getResult();
        if ($activity instanceof Activity) {
            $events = [...$events, ...$this->activity('act_'.$toolCall->getId(), $activity)];
        }

        foreach ($this->mappings as $mapping) {
            foreach ($mapping->map($result) as $event) {
                $events[] = $event;
            }
        }

        return $events;
    }

    /**
     * @return list<Event>
     */
    public function activity(string $messageId, Activity $activity): array
    {
        $this->transcript->addActivity($messageId, $activity->type, $activity->content);

        return [new ActivitySnapshotEvent($messageId, $activity->type, $activity->content)];
    }

    /**
     * Closes what is still open: reasoning first, then the text message.
     *
     * @return list<Event>
     */
    public function close(): array
    {
        $events = null !== $this->reasoning ? $this->closeReasoning(null) : [];

        return [...$events, ...$this->closeText()];
    }

    /**
     * @return list<Message> the transcript: what the client had, and what this run said
     */
    public function messages(): array
    {
        return $this->transcript->messages();
    }

    /**
     * @return list<Event> one AG-UI assistant message per model round
     */
    private function newRound(): array
    {
        $events = $this->closeText();
        $this->assistantId = self::newId('msg');

        return $events;
    }

    /**
     * @return list<Event>
     */
    private function delta(mixed $payload): array
    {
        $events = [];

        // Some providers never send ThinkingStart: the first delta opens the block.
        if (null === $this->reasoning && ($payload instanceof ThinkingStart || $payload instanceof ThinkingDelta)) {
            $this->reasoning = new ReasoningBlock(self::newId('reasoning'));
            $events[] = new ReasoningStartEvent($this->reasoning->id);
            $events[] = new ReasoningMessageStartEvent($this->reasoning->id);
        }

        if ($payload instanceof ThinkingDelta) {
            if ('' !== $payload->getThinking()) {
                $this->reasoning->content .= $payload->getThinking();
                $events[] = new ReasoningMessageContentEvent($this->reasoning->id, $payload->getThinking());
            }
        } elseif ($payload instanceof ThinkingComplete && null !== $this->reasoning) {
            $events = [...$events, ...$this->closeReasoning($payload->getSignature())];
        } elseif ($payload instanceof ThinkingSignature) {
            // Some providers sign after the block, or sign a block they never streamed.
            if (null !== $this->reasoning) {
                $events = [...$events, ...$this->closeReasoning($payload->getSignature())];
            } elseif (null !== $this->lastReasoningId) {
                $this->transcript->signReasoning($this->lastReasoningId, $payload->getSignature());
                $events[] = new ReasoningEncryptedValueEvent(ReasoningEncryptedValueSubtype::Message, $this->lastReasoningId, $payload->getSignature());
            }
        } elseif ($payload instanceof TextDelta && '' !== $payload->getText()) {
            if (null !== $this->reasoning) {
                $events = [...$events, ...$this->closeReasoning(null)];
            }
            if (!$this->textOpen) {
                $events[] = new TextMessageStartEvent($this->assistantId, TextMessageRole::Assistant);
                $this->textOpen = true;
            }
            $this->transcript->appendText($this->assistantId, $payload->getText());
            $events[] = new TextMessageContentEvent($this->assistantId, $payload->getText());
        } elseif ($payload instanceof ToolCallStart) {
            // The model stopped talking to the user and started talking to the tools.
            $events = [...$events, ...$this->closeText()];
            $this->started[$payload->getId()] = true;
            $events[] = new ToolCallStartEvent($payload->getId(), $payload->getName(), $this->assistantId);
        } elseif ($payload instanceof ToolInputDelta && isset($this->started[$payload->getId()])) {
            $events[] = new ToolCallArgsEvent($payload->getId(), $payload->getPartialJson());
        }

        return $events;
    }

    /**
     * @return list<Event>
     */
    private function toolCall(ToolCall $toolCall): array
    {
        $events = $this->closeText();

        if (!isset($this->started[$toolCall->getId()])) {
            // A provider that does not stream tool calls: announce it whole.
            $this->started[$toolCall->getId()] = true;
            $events[] = new ToolCallStartEvent($toolCall->getId(), $toolCall->getName(), $this->assistantId);
            $events[] = new ToolCallArgsEvent($toolCall->getId(), json_encode((object) $toolCall->getArguments(), \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE));
        }

        $this->transcript->addToolCall($this->assistantId, $toolCall);
        $events[] = new ToolCallEndEvent($toolCall->getId());

        return $events;
    }

    /**
     * @return list<Event>
     */
    private function closeText(): array
    {
        if (!$this->textOpen) {
            return [];
        }

        $this->textOpen = false;

        return [new TextMessageEndEvent($this->assistantId)];
    }

    /**
     * @return list<Event>
     */
    private function closeReasoning(?string $signature): array
    {
        if (null === $this->reasoning) {
            return [];
        }

        $id = $this->reasoning->id;

        $events = [new ReasoningMessageEndEvent($id)];
        $this->transcript->addReasoning($id, $this->reasoning->content);
        if (null !== $signature && '' !== $signature) {
            $this->transcript->signReasoning($id, $signature);
            $events[] = new ReasoningEncryptedValueEvent(ReasoningEncryptedValueSubtype::Message, $id, $signature);
        }
        $events[] = new ReasoningEndEvent($id);

        $this->lastReasoningId = $id;
        $this->reasoning = null;

        return $events;
    }

    private static function newId(string $prefix): string
    {
        return $prefix.'_'.(new Ulid())->toBase32();
    }
}
