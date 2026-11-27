<?php

namespace AskRex\Mcp;

use AskRex\Engine\ToolSetInterface;

/**
 * The tools of one question are the tools the REX server's door offers this user (tools/list), and running a tool is a
 * tools/call on that door. The engine's AgentLoop uses this like it used REX's own ToolRegistry.
 */
class DoorToolSet implements ToolSetInterface
{
    private DoorClient $door;
    /** @var array<int, array<string, mixed>>|null */
    private ?array $definitions = null;

    public function __construct(DoorClient $door)
    {
        $this->door = $door;
    }

    public function definitions(): array
    {
        if ($this->definitions === null) {
            $this->definitions = [];
            foreach ($this->door->listTools() as $tool) {
                $this->definitions[] = [
                    'name' => (string) $tool['name'],
                    'description' => (string) ($tool['description'] ?? ''),
                    'input_schema' => $tool['inputSchema'] ?? ['type' => 'object', 'properties' => new \stdClass()],
                ];
            }
        }
        return $this->definitions;
    }

    public function execute(string $name, array $input): array
    {
        try {
            $result = $this->door->callTool($name, $input);
        } catch (DoorException $e) {
            // Every tool_use needs a tool_result, so a failed door call becomes an error result the model can explain.
            return ['content' => 'The REX server could not run this tool right now (' . $e->getMessage() . ').', 'is_error' => true, 'output' => []];
        }
        $text = '';
        foreach ((array) ($result['content'] ?? []) as $block) {
            if (($block['type'] ?? '') === 'text') {
                $text .= (string) $block['text'];
            }
        }
        $output = $result['structuredContent'] ?? [];
        return ['content' => $text, 'is_error' => !empty($result['isError']), 'output' => is_array($output) ? $output : []];
    }
}
