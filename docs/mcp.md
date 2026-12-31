# MCP Server

Investbrain includes a built-in [Model Context Protocol](https://modelcontextprotocol.io) (MCP) server. 

Once connected, an assistant such as Claude, ChatGPT, Cursor, or VS Code can look up your portfolios, record transactions, and check market data for you, in plain conversation.

## What an assistant can do

Everything happens on your behalf, with your permissions. An assistant can:

- Read your profile, portfolios, transactions, and holdings
- Create, update, and delete portfolios and transactions
- Turn dividend reinvestment on or off for a holding
- Look up current market data for any symbol

It can only see portfolios you have access to, and it can only change portfolios where you have [full access](getting-started.md#access-levels). Shared portfolios where you're read-only stay read-only.

## Before you start

You need the address of your MCP endpoint. It's your Investbrain address followed by `/mcp`:

`https://<your-investbrain-host>/mcp`

Where the assistant runs matters:

- **Hosted assistants** (Claude on the web, desktop, or mobile, and ChatGPT) connect from their providers' servers. Your instance must be reachable from the public internet over HTTPS, and `APP_URL` must be set to that public address. See [MCP and OAuth requirements](self-hosting.md#mcp-and-oauth-requirements).
- **Local assistants** (Claude Code, Cursor, VS Code, and other tools running on your own computer) connect from your machine, so a local address such as `http://localhost:8000/mcp` works.

The MCP server is on by default. If you've set `MCP_SERVER_ENABLED` to `false`, set it back to `true` first (see [Turning off the MCP server](self-hosting.md#turning-off-the-mcp-server)).

## Connecting an assistant

The examples below use `https://<your-investbrain-host>/mcp`; replace it with your own endpoint. Menus change between versions, so check your assistant's documentation if a step doesn't match exactly. 

### Claude (web, desktop, and mobile)

1. Open **Settings** and go to **Connectors**.
2. Choose **Add custom connector**.
3. Give it a name, such as "Investbrain", and paste your MCP endpoint URL.
4. Click **Add**, then **Connect**. Claude opens Investbrain in your browser so you can [authorize access](#authorizing-access).

### Claude Code

```bash
claude mcp add --transport http investbrain https://<your-investbrain-host>/mcp
```

Then run `/mcp` inside Claude Code, select **investbrain**, and choose to authenticate. Your browser opens so you can authorize access.

### ChatGPT

Custom MCP connectors are available in ChatGPT's developer mode on supported plans. Turn on developer mode in **Settings**, create a new connector with your MCP endpoint URL, choose OAuth as the authentication method, and follow the prompts to authorize.

### Cursor

Add the server to `~/.cursor/mcp.json` (for all projects) or `.cursor/mcp.json` (for one project):

```json
{
  "mcpServers": {
    "investbrain": {
      "url": "https://<your-investbrain-host>/mcp"
    }
  }
}
```

Cursor will prompt you to log in the first time it uses the server.

### VS Code

Add the server to `.vscode/mcp.json` in your workspace, or to your user configuration:

```json
{
  "servers": {
    "investbrain": {
      "type": "http",
      "url": "https://<your-investbrain-host>/mcp"
    }
  }
}
```

Start the server from the file or the MCP servers list and follow the sign-in prompt.

### Other clients

Any client that supports remote MCP servers over Streamable HTTP with OAuth should work. Point it at your `/mcp` endpoint. The client registers itself with Investbrain automatically. Registration is limited to 10 attempts a minute per IP address, so if a client reports a "Too Many Requests" error while connecting, wait a minute and try again.

To test the server without an assistant, you can use the [MCP Inspector](https://modelcontextprotocol.io/docs/tools/inspector):

```bash
npx @modelcontextprotocol/inspector
```

Choose the Streamable HTTP transport, enter your endpoint URL, and connect.

## Authorizing access

When you connect, your assistant sends you to Investbrain in the browser:

1. Sign in if you aren't already (including your 2FA code, if you use it).
2. Investbrain shows a consent screen: **Authorize _client name_**, with the email of the account being shared and a list of what the app will be able to do (**View and manage your portfolios, transactions, and holdings**).
3. Click **Authorize** to grant access, or **Cancel** to refuse.

![The Investbrain authorization screen for an MCP client](images/mcp-consent-screen.png)

You're then sent back to your assistant, which can start using the tools.

Check the email on the consent screen before authorizing. If you have more than one Investbrain account, make sure you're signed in to the right one.

## Example prompts

Once connected, just ask in plain language:

- "What portfolios do I have in Investbrain?"
- "Show me my holdings in the Roth IRA portfolio, sorted by unrealized gain."
- "Which of my holdings have the highest dividend yield?"
- "I bought 15 shares of MSFT at $410.20 yesterday in my Brokerage portfolio. Record it."
- "Record a sale of 5 shares of NVDA at $135 on October 3 in my Fidelity portfolio."
- "Turn on dividend reinvestment for SCHD in my Roth IRA."
- "Create a wishlist portfolio called 'Ideas to research' and add a hypothetical buy of 10 shares of ASML today."
- "What's the current price and 52-week range of COST?"

Most assistants ask for confirmation before using tools that change data. Read what the assistant is about to do, especially before it deletes anything.

## Available tools

| Tool | Type | Description | Inputs |
| --- | --- | --- | --- |
| `get-current-user` | Read | Your profile, display currency, and locale | none |
| `list-portfolios` | Read | Your portfolios, ordered by title, with owners, totals, transactions, and holdings | `page`, `items_per_page` |
| `show-portfolio` | Read | One portfolio, with its totals, transactions, and holdings | `portfolio_id` |
| `list-portfolio-performance` | Read | One portfolio's daily history, newest day first: market value, cost basis, gains, and dividends earned, in your display currency | `portfolio_id`, `date_from`, `date_to`, `page`, `items_per_page` |
| `create-portfolio` | Write | Create a portfolio | `title` (5 to 255 characters), `notes`, `wishlist` |
| `update-portfolio` | Write | Update a portfolio | `portfolio_id`, plus any of `title`, `notes`, `wishlist` |
| `delete-portfolio` | Destructive | Permanently delete a portfolio and everything in it | `portfolio_id` |
| `list-transactions` | Read | Your transactions across all portfolios, newest first | `portfolio_id`, `symbol`, `transaction_type`, `date_from`, `date_to`, `page`, `items_per_page` |
| `show-transaction` | Read | One transaction | `transaction_id` |
| `create-transaction` | Write | Record a buy or sell | `portfolio_id`, `symbol`, `transaction_type`, `date`, `quantity`, `currency`, `cost_basis` (buys), `sale_price` (sells) |
| `update-transaction` | Write | Update a transaction | `transaction_id`, plus any transaction field |
| `delete-transaction` | Destructive | Permanently delete a transaction | `transaction_id` |
| `list-holdings` | Read | Your holdings across all portfolios, ordered by symbol, or by market value or gain with `sort` | `portfolio_id`, `symbol`, `sort`, `page`, `items_per_page` |
| `show-holding` | Read | One holding | `portfolio_id`, `symbol` |
| `update-holding` | Write | Change holding options | `portfolio_id`, `symbol`, `reinvest_dividends` |
| `list-dividends` | Read | Dividends your portfolios received, newest first, with shares owned and the amount received | `portfolio_id`, `symbol`, `date_from`, `date_to`, `page`, `items_per_page` |
| `list-splits` | Read | Stock splits of symbols you owned at the time, newest first | `portfolio_id`, `symbol`, `date_from`, `date_to`, `page`, `items_per_page` |
| `show-market-data` | Read | Price, currency, market cap, dividend yield, and other data for a symbol | `symbol` |
| `list-notifications` | Read | Notifications in your notification bell, newest first | `unread_only`, `page`, `items_per_page` |
| `mark-notifications-read` | Write | Mark notifications as read | `notification_ids`, or `all` |
| `list-alerts` | Read | Your [alerts](alerts.md), newest first | `type`, `enabled`, `page`, `items_per_page` |
| `show-alert` | Read | One alert, with the last few times it fired | `alert_id` |
| `create-alert` | Write | Create a price alert, portfolio alert, or AI watch (when AI features are on) | `type`, then `symbol`, `portfolio_id`, `metric`, `direction`, `threshold`, `prompt`, `check_frequency`, `repeat`, `notify_email`, `webhook_url`, `ai_message` as they apply |
| `update-alert` | Write | Change an alert or turn it on or off | `alert_id`, `enabled`, and any field `create-alert` takes except `type` |
| `delete-alert` | Destructive | Permanently delete an alert and its history | `alert_id` |

List tools return 15 items per page by default, up to 100. Responses use the same fields as the [REST API](api.md#openapi-specification). The alert and notification tools have no REST equivalent; they are only available here and in the app. A holding's market value and gains are in that holding's own currency, not your display currency.

## Revoking access

Go to **Connections** in the Investbrain user menu. Every assistant you've authorized is listed under **Authorized Apps** with what it can do and when you authorized it. Click **Revoke** to cut off access immediately. The assistant will need to go through authorization again to reconnect.

Access granted to an assistant works only with the MCP server, not the [REST API](api.md). The assistant's access token lasts an hour and is renewed automatically while you keep using it. If an assistant goes unused for 30 days, you'll need to authorize it again.

![The Authorized Apps section listing a connected AI assistant](images/account-settings-authorized-apps.png) 

## Troubleshooting

**The assistant can't reach the server, or authorization fails partway through.**
Check that you signed in to the right account on the consent screen. Hosted assistants need your instance on the public internet over HTTPS, and `APP_URL` must be set to that public HTTPS address. The OAuth metadata is built from `APP_URL`, so a wrong value sends the assistant to an address it can't reach. See [MCP and OAuth requirements](self-hosting.md#mcp-and-oauth-requirements).

**`404 Not Found` from `/mcp`.**
The MCP server is turned off. Set `MCP_SERVER_ENABLED` to `true` and [apply the change](self-hosting.md#applying-configuration-changes).

**`403 Forbidden` from `/mcp`.**
The token doesn't have the `mcp:use` scope. This happens if you paste a personal API token into the client. Remove any manual token or header and let the client use OAuth.

**The assistant used to work but now gets `401 Unauthorized`.**
Access may have been revoked under **Authorized Apps**, or the token expired and couldn't be refreshed. Reconnect or re-authenticate the server in your assistant.

**The assistant says it doesn't have permission to change a portfolio.**
You have read-only access to that portfolio. Ask the owner for full access.

For more, see [Troubleshooting](troubleshooting.md#mcp-clients-cant-connect).
