<?php

namespace AskRex\Engine;

/**
 * The tools one Ask REX run may use (each app has its own set: the backoffice ToolRegistry, the field app's own tools).
 */
interface ToolSetInterface
{
    /**
     * The tool definitions sent to the model.
     *
     * @return array<int, array<string, mixed>> name, description, input_schema
     */
    public function definitions(): array;

    /**
     * Runs one tool the model asked for. A tool may return output for the chat panel (rows, link, photos) and a
     * proposal (action, payload, title, summary, warnings) that AgentLoop stores as a Confirm card.
     *
     * @param array<string, mixed> $input
     * @return array{content: string, is_error: bool, output?: array<string, mixed>}
     */
    public function execute(string $name, array $input): array;
}
