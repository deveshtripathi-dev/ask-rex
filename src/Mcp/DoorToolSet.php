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
                    'input_schema' => self::schema($tool['inputSchema'] ?? ['type' => 'object']),
                ];
            }
        }
        return $this->definitions;
    }

    /**
     * The door's JSON is decoded into arrays, so an empty "properties": {} comes back as [] and would be sent to the
     * model as a list, which the model APIs refuse (Gemini: "value for properties ... must be an object").
     *
     * @param array<string, mixed> $schema
     * @return array<string, mixed>
     */
    private static function schema(array $schema): array
    {
        if (($schema['type'] ?? '') === 'object' && empty($schema['properties'])) {
            $schema['properties'] = new \stdClass();
        }
        foreach ((array) ($schema['properties'] ?? []) as $name => $property) {
            if (is_array($property)) {
                $schema['properties'][$name] = self::schema($property);
            }
        }
        if (isset($schema['items']) && is_array($schema['items'])) {
            $schema['items'] = self::schema($schema['items']);
        }
        return $schema;
    }

    public function execute(string $name, array $input): array
    {
        try {
            $result = $this->door->callTool($name, $input);
        } catch (DoorException $e) {
            // Every tool_use needs a tool_result, so a failed door call becomes an error result the model can act on.
            return ['content' => self::doorError($name, $e), 'is_error' => true, 'output' => []];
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

    /** What the model is told when the door refused or failed a tool call (docs/contracts/door-protocol.md, Errors). */
    private static function doorError(string $name, DoorException $e): string
    {
        switch ($e->getCode()) {
            case -32002:
            case -32602:
                return "Tool $name is not available to this user. Use only the tools in your tool list; do not try it again.";
            case -32003:
                return 'Too many tool calls this minute. Answer with what you have, or tell the user to ask again in a minute.';
            default:
                return 'The REX server could not run this tool right now (' . $e->getMessage() . ').';
        }
    }
}
