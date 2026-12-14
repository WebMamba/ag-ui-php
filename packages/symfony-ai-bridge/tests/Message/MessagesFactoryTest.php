<?php

declare(strict_types=1);

namespace AgUi\Bridge\SymfonyAi\Tests\Message;

use AgUi\Bridge\SymfonyAi\Message\MessageBagFactory;
use AgUi\Bridge\SymfonyAi\Message\MessagesFactory;
use AgUi\Message\AssistantMessage;
use AgUi\Message\ReasoningMessage;
use AgUi\Message\ToolMessage;
use AgUi\Message\UserMessage;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Message\Content\Thinking;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Result\ToolCall;

final class MessagesFactoryTest extends TestCase
{
    public function testAStoredConversationBecomesTheClientsMessagesWithTheSameIds(): void
    {
        $call = new ToolCall('call_1', 'get_forecast', ['harbour' => 'Sauzon']);
        $conversation = new MessageBag(
            $question = Message::ofUser('Quel temps à Sauzon ?'),
            $asked = Message::ofAssistant($call),
            $result = Message::ofToolCall($call, 'Westerly, 15 knots.'),
            $answer = Message::ofAssistant('Westerly, 15 knots tomorrow.'),
        );

        $messages = MessagesFactory::fromMessageBag($conversation);

        self::assertCount(4, $messages);
        self::assertInstanceOf(UserMessage::class, $messages[0]);
        self::assertSame([$question->getId()->toRfc4122(), 'Quel temps à Sauzon ?'], [$messages[0]->id, $messages[0]->content]);
        self::assertInstanceOf(AssistantMessage::class, $messages[1]);
        self::assertSame($asked->getId()->toRfc4122(), $messages[1]->id);
        self::assertSame('call_1', $messages[1]->toolCalls[0]->id ?? null);
        self::assertSame('{"harbour":"Sauzon"}', $messages[1]->toolCalls[0]->function->arguments ?? null);
        self::assertInstanceOf(ToolMessage::class, $messages[2]);
        self::assertSame([$result->getId()->toRfc4122(), 'Westerly, 15 knots.', 'call_1'], [$messages[2]->id, $messages[2]->content, $messages[2]->toolCallId]);
        self::assertInstanceOf(AssistantMessage::class, $messages[3]);
        self::assertSame([$answer->getId()->toRfc4122(), 'Westerly, 15 knots tomorrow.'], [$messages[3]->id, $messages[3]->content]);
    }

    public function testSignedThinkingComesBeforeItsTurnAsAReasoningMessage(): void
    {
        $messages = MessagesFactory::fromMessageBag(new MessageBag(Message::ofAssistant(new Thinking('The wind backs west.', 'sig_1'), 'Westerly.')));

        self::assertCount(2, $messages);
        self::assertInstanceOf(ReasoningMessage::class, $messages[0]);
        self::assertSame(['The wind backs west.', 'sig_1'], [$messages[0]->content, $messages[0]->encryptedValue]);
        self::assertInstanceOf(AssistantMessage::class, $messages[1]);
    }

    public function testTheServersInstructionsAreNotSentToTheClient(): void
    {
        $messages = MessagesFactory::fromMessageBag(new MessageBag(Message::forSystem('You plan passages.'), Message::ofUser('Bonjour')));

        self::assertCount(1, $messages);
        self::assertInstanceOf(UserMessage::class, $messages[0]);
    }

    public function testAConversationReadBackByTheBridgeSaysTheSame(): void
    {
        $call = new ToolCall('call_1', 'get_forecast', ['harbour' => 'Sauzon']);
        $conversation = new MessageBag(
            Message::ofUser('Quel temps à Sauzon ?'),
            Message::ofAssistant($call),
            Message::ofToolCall($call, 'Westerly, 15 knots.'),
            Message::ofAssistant('Westerly, 15 knots tomorrow.'),
        );

        $readBack = MessageBagFactory::messageBag(MessagesFactory::fromMessageBag($conversation));

        self::assertSame(
            array_map(static fn ($message): array => [$message->getRole()->value, $message->asText()], $conversation->getMessages()),
            array_map(static fn ($message): array => [$message->getRole()->value, $message->asText()], $readBack->getMessages()),
        );
    }
}
