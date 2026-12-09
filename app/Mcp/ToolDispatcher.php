<?php

namespace App\Mcp;

use Throwable;

/**
 * Calling one tool, wherever the call came from.
 *
 * There are two front doors now - the JSON-RPC endpoint a desktop MCP client
 * talks to, and the in-page WebMCP bridge a browser agent talks to (F40) -
 * and exactly one thing behind them. Finding the tool, enforcing the
 * arguments it declared, running it and turning a refusal into an answer the
 * model can read are the same job either way, so they live here rather than
 * in each controller.
 *
 * Keeping it in one place is not tidiness. Two copies of this would be two
 * places where a required argument might stop being checked, and the
 * December review found exactly that bug once already (F07).
 */
class ToolDispatcher
{
    public function __construct(private PortalTools $tools) {}

    /** Every tool, in the shape MCP discovery publishes. */
    public function inventory(): array
    {
        return array_map(fn (array $tool) => [
            'name' => $tool['name'],
            'title' => $tool['title'],
            'description' => $tool['description'],
            'inputSchema' => $tool['schema'],
            'annotations' => [
                'readOnlyHint' => !$tool['writes'],
                'destructiveHint' => in_array($tool['name'], self::DESTRUCTIVE, true),
            ],
        ], ToolRegistry::tools());
    }

    /** Tools that remove something, so a client can ask before running them. */
    public const DESTRUCTIVE = ['delete_folder', 'trash_files'];

    /**
     * Run one tool.
     *
     * @return array{isError:bool,content:array,structuredContent?:array}
     */
    public function call(string $name, array $arguments): array
    {
        $tool = ToolRegistry::find($name);
        if (!$tool) return $this->refuse('No such tool: '.$name.'.');

        if ($missing = $this->missingArguments($tool, $arguments)) {
            return $this->refuse(
                count($missing) === 1
                    ? 'Required argument missing: '.$missing[0].'.'
                    : 'Required arguments missing: '.implode(', ', $missing).'.'
            );
        }

        try {
            $result = $this->tools->{$tool['method']}($arguments);
        } catch (Throwable $e) {
            // A refusal is the portal answering, not the server failing, so it
            // comes back as a tool error the model can read and act on.
            return $this->refuse($e->getMessage());
        }

        return [
            'isError' => false,
            'content' => [['type' => 'text', 'text' => json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]],
            'structuredContent' => $result,
        ];
    }

    /**
     * The arguments the tool declared it needs and did not get.
     *
     * Discovery has always published a `required` list; nothing checked it
     * before dispatch, so calling get_file without file_id reached PHP and
     * came back as `Undefined array key "file_id"` - an internal warning
     * rather than a field error (review F07). The contract is enforced where
     * it is published.
     *
     * @return array<int,string>
     */
    public function missingArguments(array $tool, array $arguments): array
    {
        $required = (array) ($tool['schema']['required'] ?? []);

        return array_values(array_filter(
            $required,
            fn ($field) => !array_key_exists($field, $arguments)
                || $arguments[$field] === null
                || $arguments[$field] === ''
                || $arguments[$field] === []
        ));
    }

    public function refuse(string $message): array
    {
        return [
            'isError' => true,
            'content' => [['type' => 'text', 'text' => $message]],
        ];
    }
}
