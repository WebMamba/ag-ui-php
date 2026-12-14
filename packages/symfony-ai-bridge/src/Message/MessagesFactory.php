<?php

declare(strict_types=1);

namespace AgUi\Bridge\SymfonyAi\Message;

use AgUi\Message\AssistantMessage;
use AgUi\Message\FunctionCall;
use AgUi\Message\Message;
use AgUi\Message\ReasoningMessage;
use AgUi\Message\ToolCall as AgUiToolCall;
use AgUi\Message\ToolMessage;
use AgUi\Message\UserMessage;
use Symfony\AI\Platform\Message\AssistantMessage as PlatformAssistantMessage;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Message\ToolCallMessage;
use Symfony\AI\Platform\Message\UserMessage as PlatformUserMessage;
use Symfony\AI\Platform\Result\ToolCall;

/**
 * Turns a Symfony AI conversation into the AG-UI messages a client keeps, for a
 * MESSAGES_SNAPSHOT: the inverse of MessageBagFactory::messageBag(), for a server that
 * stores the conversation (ADR 0004 leaves room for one).
 *
 *  - Every message keeps its id, so the client and the store name it alike.
 *  - Signed thinking goes before its assistant turn, as a reasoning message with its
 *    encrypted value: what messageBag() reads back into a thinking block.
 *  - System messages are the server's instructions: the client never sees them.
 */
final class MessagesFactory
{
    /**
     * @return list<Message>
     */
    public static function fromMessageBag(MessageBag $messages): array
    {
        $agUi = [];

        foreach ($messages as $message) {
            $id = $message->getId()->toRfc4122();

            if ($message instanceof PlatformUserMessage) {
                $agUi[] = new UserMessage($message->asText() ?? '', $id);
            } elseif ($message instanceof PlatformAssistantMessage) {
                foreach ($message->getThinking() as $i => $thinking) {
                    $agUi[] = new ReasoningMessage($id.'-reasoning-'.$i, $thinking->getContent(), $thinking->getSignature());
                }

                $toolCalls = array_values(array_map(self::toolCall(...), $message->getToolCalls()));
                $agUi[] = new AssistantMessage($id, $message->asText(), [] === $toolCalls ? null : $toolCalls);
            } elseif ($message instanceof ToolCallMessage) {
                $agUi[] = new ToolMessage($id, $message->asText() ?? '', $message->getToolCall()->getId());
            }
        }

        return $agUi;
    }

    private static function toolCall(ToolCall $call): AgUiToolCall
    {
        return new AgUiToolCall($call->getId(), new FunctionCall(
            $call->getName(),
            json_encode((object) $call->getArguments(), \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE),
        ));
    }
}
