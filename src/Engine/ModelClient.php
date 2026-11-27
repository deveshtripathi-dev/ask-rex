<?php

namespace AskRex\Engine;

/**
 * Something that answers a Messages API request: Claude, or the keyword-based demo client.
 */
interface ModelClient
{
    /**
     * @param array $system     System content blocks
     * @param array $tools      Tool definitions
     * @param array $messages   Conversation, oldest first
     * @param bool  $allowTools false forces a final text answer
     * @return object Message response (content, stop_reason, usage)
     */
    public function createMessage(array $system, array $tools, array $messages, bool $allowTools = true): object;
}
