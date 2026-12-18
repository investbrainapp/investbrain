<?php

declare(strict_types=1);

namespace App\Ai\Tools;

use App\Support\Ai;
use Illuminate\Container\Container;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Approvals\Approval;
use Laravel\Ai\Concerns\InteractsWithApprovals;
use Laravel\Ai\Contracts\Approvable;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Laravel\Mcp\Server\Tool as McpServerTool;
use Laravel\Mcp\Server\ToolInvoker;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Laravel\Mcp\Transport\JsonRpcRequest;
use Laravel\Mcp\Transport\JsonRpcResponse;
use ReflectionClass;
use Stringable;

/**
 * Lets an AI SDK agent call one of the app's MCP server tools in-process, with the same
 * validation, authorization, and error handling the tool gets when called over MCP.
 *
 * Results are wrapped as untrusted data, since they can hold text other people wrote, such as the notes
 * on a portfolio shared with the user.
 */
class McpTool implements Approvable, Tool
{
    use InteractsWithApprovals;

    public function __construct(public readonly McpServerTool $tool) {}

    /**
     * Wrap each of the given MCP server tools for use by an agent.
     *
     * @param  array<int, class-string<McpServerTool>>  $tools
     * @return array<int, self>
     */
    public static function wrap(array $tools): array
    {
        return array_map(
            fn (string $tool): self => new self(Container::getInstance()->make($tool)),
            $tools,
        );
    }

    /**
     * Wrap each of the given MCP server tools, making those that change anything wait for the user to
     * approve each call, so text the model reads can't get it to change or send data on its own.
     *
     * @param  array<int, class-string<McpServerTool>>  $tools
     * @return array<int, self>
     */
    public static function wrapWithApprovalForChanges(array $tools): array
    {
        $readOnly = self::readOnly($tools);

        return array_map(
            fn (self $tool): self => in_array($tool->tool::class, $readOnly, true) ? $tool : $tool->requireApproval(),
            self::wrap($tools),
        );
    }

    /**
     * The tools among those given that only read, for agents that must not change anything.
     *
     * @param  array<int, class-string<McpServerTool>>  $tools
     * @return array<int, class-string<McpServerTool>>
     */
    public static function readOnly(array $tools): array
    {
        return array_values(array_filter(
            $tools,
            fn (string $tool): bool => (new ReflectionClass($tool))->getAttributes(IsReadOnly::class) !== [],
        ));
    }

    /**
     * Get the name the model calls the tool by.
     */
    public function name(): string
    {
        return $this->tool->name();
    }

    /**
     * Get the description of the tool's purpose.
     */
    public function description(): Stringable|string
    {
        return $this->tool->description();
    }

    /**
     * Execute the tool.
     */
    public function handle(Request $request): Stringable|string
    {
        $jsonRpcRequest = new JsonRpcRequest(
            id: 'chat:'.$this->name(),
            method: 'tools/call',
            params: ['name' => $this->name(), 'arguments' => $request->all()],
        );

        // the MCP tool resolves its request arguments from this binding, as it does when called over MCP
        $container = Container::getInstance();
        $parentRequest = $container->bound('mcp.request') ? $container->make('mcp.request') : null;
        $container->instance('mcp.request', $jsonRpcRequest->toRequest());

        try {
            $responses = (new ToolInvoker(mirrorStructuredContent: false))->invoke($this->tool, $jsonRpcRequest);
            $responses = $responses instanceof JsonRpcResponse ? [$responses] : $responses;

            $result = [];

            foreach ($responses as $response) {
                $result = $response->toArray()['result'] ?? $result;
            }
        } finally {
            if ($parentRequest !== null) {
                $container->instance('mcp.request', $parentRequest);
            } else {
                $container->forgetInstance('mcp.request');
            }
        }

        $text = collect($result['content'] ?? [])
            ->pluck('text')
            ->filter()
            ->implode("\n");

        $text = Ai::untrusted($text, 'tool:'.$this->name());

        return ($result['isError'] ?? false) ? 'Error: '.$text : $text;
    }

    /**
     * Tools run without approval unless requireApproval() is called.
     */
    protected function needsApproval(Request $request): Approval|bool
    {
        return false;
    }

    /**
     * Get the tool's schema definition.
     *
     * @return array<string, mixed>
     */
    public function schema(JsonSchema $schema): array
    {
        return $this->tool->schema($schema);
    }
}
