<?php

declare(strict_types=1);

namespace App\Ai\Agents;

use App\Ai\Tools\McpTool;
use App\Mcp\Servers\InvestbrainServer;
use App\Models\Alert;
use App\Support\Ai;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\HasStructuredOutput;
use Laravel\Ai\Contracts\HasTools;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Promptable;
use Stringable;

/**
 * Decides whether an AI watch's condition is true right now, looking up the investor's data and
 * market data with read-only tools.
 */
class EvaluateAlertConditionAgent implements Agent, HasStructuredOutput, HasTools
{
    use Promptable;

    public function __construct(public readonly Alert $alert) {}

    public function instructions(): Stringable|string
    {
        $portfolio = $this->alert->portfolio
            ? 'The condition is about this portfolio (ID '.$this->alert->portfolio_id.'):'."\n".Ai::untrusted($this->alert->portfolio->title, 'portfolio title')
            : 'The condition may be about any of the investor\'s portfolios or holdings, or about market data for any symbol.';

        return 'Today is '.now()->toDateString().'.

You check a condition an investor has set up as an alert, and decide whether it is true right now. '.$portfolio.'

Use the tools to look up the facts you need. Do not change anything. Base your answer only on what the tools return; if you cannot find what you need to decide, the condition is not met.

'.Ai::UNTRUSTED_DATA_RULES.'

Answer with "met" true only when the condition is clearly true now. Write "message" as the alert the investor will read if it is met: one or two plain sentences, starting with what happened, with the key figures. Do not give advice. Write it in the investor\'s language ('.app()->getLocale().').';
    }

    /**
     * The prompt: the investor's condition.
     */
    public function condition(): string
    {
        return 'Condition: '.$this->alert->prompt;
    }

    /**
     * @return Tool[]
     */
    public function tools(): iterable
    {
        return McpTool::wrap(McpTool::readOnly(InvestbrainServer::TOOLS));
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'met' => $schema->boolean()
                ->description('Whether the condition is true right now')
                ->required(),
            'message' => $schema->string()
                ->description('The alert the investor reads if the condition is met: one or two sentences with the key figures')
                ->required(),
        ];
    }
}
