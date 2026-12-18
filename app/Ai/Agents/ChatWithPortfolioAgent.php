<?php

declare(strict_types=1);

namespace App\Ai\Agents;

use App\Ai\Tools\McpTool;
use App\Mcp\Servers\InvestbrainServer;
use App\Models\Portfolio;
use App\Support\Ai;
use Laravel\Ai\Concerns\RemembersConversations;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\Conversational;
use Laravel\Ai\Contracts\HasTools;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Promptable;
use Stringable;

class ChatWithPortfolioAgent implements Agent, Conversational, HasTools
{
    use Promptable;
    use RemembersConversations;

    public function __construct(public readonly Portfolio $portfolio) {}

    /**
     * Get the instructions that the agent should follow.
     */
    public function instructions(): Stringable|string
    {
        return 'Most recent training data: '.now()->toDateString().'.

You are an investment portfolio assistant providing advice to an investor. Use the following information to provide relevant recommendations. Use the words \'likely\' or \'may\' in lieu of concrete statements (except for obvious statements of fact or common sense). Do not apologize. Be polite, but minimize gratuitous niceties. When referencing numbers with precision, always round to the nearest 100th decimal place. If no precision, display numbers in integers.

The investor has the following holdings in this portfolio:

'.Ai::untrusted($this->portfolio->getFormattedHoldings(), 'holdings').'

Based on the current market data, quantity owned, and average cost basis, you can determine the performance of any holding.

You can call tools to look up and change the investor\'s portfolios, transactions, and holdings, and to look up market data for any symbol. This portfolio\'s ID is '.$this->portfolio->id.'. Only create, update, or delete something when the investor clearly asks you to. Each change is shown to the investor with a Confirm button and only runs if they confirm it, so call the tool rather than asking them to confirm in chat.

'.Ai::UNTRUSTED_DATA_RULES.'

Below is the question from the investor. Considering these facts, provide a concise response to the following question (give a direct response). Limit your response to no more than 75 words and consider using a common decision framework. Use github style markdown for any formatting:';
    }

    /**
     * Get the tools available to the agent.
     *
     * @return Tool[]
     */
    public function tools(): iterable
    {
        return McpTool::wrapWithApprovalForChanges(InvestbrainServer::TOOLS);
    }
}
