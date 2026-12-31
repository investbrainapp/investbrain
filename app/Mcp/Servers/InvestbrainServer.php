<?php

declare(strict_types=1);

namespace App\Mcp\Servers;

use App\Mcp\Tools\CreateAlertTool;
use App\Mcp\Tools\CreatePortfolioTool;
use App\Mcp\Tools\CreateTransactionTool;
use App\Mcp\Tools\DeleteAlertTool;
use App\Mcp\Tools\DeletePortfolioTool;
use App\Mcp\Tools\DeleteTransactionTool;
use App\Mcp\Tools\GetAuthenticatedUserTool;
use App\Mcp\Tools\ListAlertsTool;
use App\Mcp\Tools\ListDividendsTool;
use App\Mcp\Tools\ListHoldingsTool;
use App\Mcp\Tools\ListNotificationsTool;
use App\Mcp\Tools\ListPortfolioPerformanceTool;
use App\Mcp\Tools\ListPortfoliosTool;
use App\Mcp\Tools\ListSplitsTool;
use App\Mcp\Tools\ListTransactionsTool;
use App\Mcp\Tools\MarkNotificationsReadTool;
use App\Mcp\Tools\ShowAlertTool;
use App\Mcp\Tools\ShowHoldingTool;
use App\Mcp\Tools\ShowMarketDataTool;
use App\Mcp\Tools\ShowPortfolioTool;
use App\Mcp\Tools\ShowTransactionTool;
use App\Mcp\Tools\UpdateAlertTool;
use App\Mcp\Tools\UpdateHoldingTool;
use App\Mcp\Tools\UpdatePortfolioTool;
use App\Mcp\Tools\UpdateTransactionTool;
use Laravel\Mcp\Server;
use Laravel\Mcp\Server\Attributes\Instructions;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Version;
use Laravel\Mcp\Server\Tool;

#[Name('Investbrain Server')]
#[Version('0.0.1')]
#[Instructions('Manage Investbrain portfolios, transactions, and holdings, read dividends received, stock splits, and portfolio performance history, look up market data, read the notification bell, and manage price, portfolio, and AI watch alerts. All tools operate on behalf of the authenticated user and only expose data they have access to.')]
class InvestbrainServer extends Server
{
    /**
     * The tools this server offers, which the in-app AI chat also uses.
     *
     * @var array<int, class-string<Tool>>
     */
    public const array TOOLS = [
        GetAuthenticatedUserTool::class,

        ListPortfoliosTool::class,
        CreatePortfolioTool::class,
        ShowPortfolioTool::class,
        UpdatePortfolioTool::class,
        DeletePortfolioTool::class,
        ListPortfolioPerformanceTool::class,

        ListTransactionsTool::class,
        CreateTransactionTool::class,
        ShowTransactionTool::class,
        UpdateTransactionTool::class,
        DeleteTransactionTool::class,

        ListHoldingsTool::class,
        ShowHoldingTool::class,
        UpdateHoldingTool::class,

        ListDividendsTool::class,
        ListSplitsTool::class,

        ShowMarketDataTool::class,

        ListNotificationsTool::class,
        MarkNotificationsReadTool::class,

        ListAlertsTool::class,
        CreateAlertTool::class,
        ShowAlertTool::class,
        UpdateAlertTool::class,
        DeleteAlertTool::class,
    ];

    protected array $tools = self::TOOLS;

    protected array $resources = [
        //
    ];

    protected array $prompts = [
        //
    ];
}
