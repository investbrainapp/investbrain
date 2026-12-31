# Getting Started

This guide covers the basics of Investbrain.

## Key concepts

Investbrain is built around four key things:

| Concept | What it is |
| --- | --- |
| **Portfolio** | A container for investments, usually one per brokerage account (for example "Fidelity IRA" or "Robinhood Brokerage"). |
| **Transaction** | A single buy or sell of a security on a given date. Transactions are the source of truth used to build your holdings and performance data. |
| **Holding** | A position in one security within one portfolio. Holdings are generated and managed automatically based on your transactions. |
| **Market data** | Prices, fundamentals, dividends, and splits for each security, updated automatically from a market data provider. You [choose the provider](self-hosting.md#market-data-providers). |

## The dashboard

The dashboard is the first thing you see after logging in. It rolls up every portfolio you have access to, **except [wishlists](#wishlists)**.

- **Performance chart** - your combined market gain over time. You can switch to market value or cost basis and pick a time range (1 month, 3 months, year to date, 1 year, 3 years, all time). Ranges longer than a year show one point per week, and longer than three years one per month, each taken from the last trading day of that week or month.
- **Summary cards** - market gain/loss, total cost basis, total market value, realized gain/loss, and dividends earned. These are shown in your [display currency](account-settings.md#locale-and-display-currency).
- **My portfolios** - every portfolio you own or that has been shared with you. Wishlists are marked with a badge.
- **Recent activity** - your latest transactions across all portfolios.
- **Top performers** - your best performing holdings.

A brand new account shows two shortcuts: **Import / Export Data** and **Create your first portfolio!**

### The welcome tour

The first time you open the dashboard, Investbrain walks you through its key features. Every step has a **Skip tour** link, and the tour only runs once.

If you don't have a portfolio yet, the tour shows a **sample portfolio** with a few example holdings so the chart and summary cards have something to display. The sample is removed automatically when the tour ends, when you close it early, or the next time you load a page if you leave part-way through. If you already have access to a portfolio, for example because someone invited you to theirs, the tour uses it and creates no sample data.

Accounts that existed before the tour was added aren't shown it.

![The Investbrain dashboard](images/user-guide-dashboard.png) 

## Portfolios

### Creating a portfolio

Click **Create Portfolio** in the sidebar (or the button on an empty dashboard) and fill in:

| Field | Notes |
| --- | --- |
| Title | Required, at least 5 characters. |
| Notes | Optional free-form text, for example the account number or brokerage. |
| Wishlist | Optional. See [wishlists](#wishlists). |

You are the **owner** of portfolios you create.

### Viewing a portfolio

Each portfolio has its own page with:

- A performance chart and the same five summary cards as the dashboard, scoped to this portfolio
- A **Holdings** table (see [Holdings](#holdings))
- **Recent activity** for the portfolio
- **Top performers** within the portfolio
- An **AI chat** window, when [AI chat](#ai-chat) is available

![A portfolio page with its chart, summary cards, and holdings table](images/user-guide-portfolio-page.png) 

### Editing or deleting a portfolio

Click the pencil icon next to the portfolio title to open **Manage Portfolio**. From here you can change the title, notes, and wishlist setting, manage who has access, or click **Delete Portfolio**.

Deleting a portfolio permanently deletes all of its transactions, holdings, and history. There is no undo, so consider [exporting a backup](import-export.md#exporting-your-data) first.

Only users with _full access_ to a portfolio to edit or delete it. If you have read-only access you'll see an eye icon instead of the pencil.

### Wishlists

Toggle **wishlist** to treat a portfolio as a watchlist of ideas rather than real money. A wishlist works like any other portfolio (you can add transactions to it to model hypothetical positions), but:

- Its holdings are left out of the dashboard totals and the dashboard performance chart
- It is labeled with a **wishlist** badge in the sidebar, on the dashboard, and on the portfolio page

## Sharing portfolios

You can share a portfolio with anyone by email, which is handy for a spouse, friends, a financial advisor, or an accountant.

1. Open the portfolio and click the pencil icon to open **Manage Portfolio**.
2. Under **People with access**, click **Add People**.
3. Enter the person's email address.
4. Optionally turn on **Grant full access**.
5. Click **Share**.

![The Share Portfolio dialog and the People with access list](images/user-guide-portfolio-sharing.png)

The people you share a portfolio with will receive an email invitation. If they don't have an Investbrain account yet, one is created for them and the invitation link lets them set a password. Invitations only arrive once you've [set up email](self-hosting.md#email).

### Access levels

| Level | View the portfolio | Add, edit, and delete transactions | Edit portfolio details, manage sharing, and delete the portfolio |
| --- | --- | --- | --- |
| Owner | ✅ | ✅ | ✅ |
| Full access | ✅ | ✅ | ✅ |
| Read only | ✅ | ❌ | ❌ |

From **People with access** you can switch someone between **Read only** and **Full access** at any time, or click the **x** next to their name to remove them. Removed users lose access immediately. The owner can't be removed.

### Leaving a shared portfolio

Portfolios shared with you show the owner's name as a badge next to the title. Click it to see your access level, then click **Leave Portfolio**. You'll lose access until the owner shares it with you again.

## Transactions

Every holding, gain, and chart in Investbrain is calculated from your transactions, so keeping them accurate matters.

### Recording a transaction

You can create a transaction from:

- The portfolio page (**Create Transaction**)
- The holding page (**Create transaction**, with the symbol filled in for you)
- The **Transactions** page in the sidebar (you'll also pick which portfolio it belongs to)

| Field | Notes |
| --- | --- |
| Portfolio | Only shown on the Transactions page. Lists portfolios you have full access to. |
| Symbol | The ticker symbol, for example `AAPL` or `VOO`. It must be recognized by your market data provider. Symbols are always stored in upper case. |
| Transaction Type | **Buy** or **Sell**. |
| Transaction Date | The trade date. Can't be in the future. |
| Quantity | Number of shares or units. Must be greater than zero. Fractional quantities are allowed. |
| Cost Basis | Buys only. The price paid **per share**. |
| Sale Price | Sells only. The price received **per share**. |
| Currency | The currency you paid or received, picked from the drop-down next to the price. Defaults to your display currency (or, on a holding page, the security's trading currency). See [Multiple currencies](#multiple-currencies). |

![The Create Transaction form](images/user-guide-transaction-create.png)

When you save a buy or sell transaction, Investbrain:

- Creates the holding if this is the first transaction for that symbol in the portfolio
- Re-calculates the holding's quantity, average cost basis, realized gains, and dividends earned
- Updates the portfolio's daily history so the performance chart reflects the change

### Rules for sells

- You can't sell more shares than you owned **as of the sale date**. 
- You don't enter a cost basis for a sale. Investbrain uses the average cost of the shares you own on the sale date, and uses it to calculate the realized gain. A sale doesn't change the average cost of the shares you keep, and once you've sold every share the average starts over with your next buy.

### Editing and deleting transactions

To edit a transaction, open its holding page and click the transaction in **Recent activity**. (Clicking a transaction on the dashboard or a portfolio page takes you to the holding page first.) Use **Delete Transaction** to remove it.

After an edit or delete, the affected holding (or holdings, if you changed the symbol) is recalculated automatically.

### The Transactions page

**Transactions** in the sidebar lists every transaction across all of your portfolios, 10 per page and newest first. You can:

- Sort by any column
- Filter by transaction type (buy or sell) and by portfolio
- Click a row to jump to that holding

![The Transactions page with filters](images/user-guide-transactions-page.png) 

The **Type** column shows **BUY** and **SELL**, plus a special label for transactions Investbrain created for you:

- **REINVEST** - shares bought by [reinvesting a dividend](#reinvesting-dividends)

## Holdings

A holding is your position in one symbol within one portfolio. You don't create or update holdings yourself; they'll appear or re-calculate when you record a transaction for a symbol.

### The holdings table

The **Holdings** table on a portfolio page shows, for each holding:

- Symbol and name
- Quantity
- Average cost basis and total cost basis
- Current market value per share and total market value
- Market gain/loss (unrealized), with an up or down badge
- Realized gain/loss
- Dividends earned
- 52-week low and high
- Number of transactions

Values in this table are shown in each security's own trading currency.

By default the table only shows **open positions** (quantity above zero). Turn off the **Open positions** filter to include holdings you've completely sold. You can also build custom filters on the symbol, name, or market value, and sort by any column. Click a row to open the holding.

![The holdings table on a portfolio page](images/user-guide-holdings-table.png)

### The holding page

Each holding has a page with:

- **Market data** - current price and your position's performance
- **Fundamentals** - market cap, forward and trailing P/E, book value, 52-week range, dividend yield, and the last dividend date, when your market data provider supplies them
- **Recent activity** - every transaction for this symbol in this portfolio
- **Dividends** - dividends paid while you held the position, with the amount you received
- **Splits** - stock splits since you started holding it
- **AI chat**, when [AI chat](#ai-chat) is available

![A holding page with market data, fundamentals, activity, dividends, and splits](images/user-guide-holding-page.png) 

### Holding options

Click the pencil icon next to the holding name to open **Holding Options**. The only option today is [Reinvest Dividends](#reinvesting-dividends).

## Dividends

Investbrain captures dividend history for every symbol you hold and calculates how much you've earned based on how many shares you owned on each dividend date. Dividend data is refreshed automatically three times a week (Monday, Wednesday, and Friday).

### Reinvesting dividends

Turn on **Reinvest Dividends** in a holding's options to have Investbrain create a buy transaction for each new dividend. The number of shares bought is the dividend amount multiplied by the shares you owned on the dividend date, divided by the current price. These transactions have a cost basis of zero and are labeled **REINVEST**.

Reinvestment applies to dividends discovered after you turn the option on. It doesn't go back and create transactions for dividends that were already recorded.

## Stock splits

Investbrain checks for new stock splits every day. When a split is found for a symbol you hold, the transactions dated before the split are adjusted, the way most brokers do it. No new transaction is added. The quantity is multiplied by the split ratio and the price per share is divided by it, so the total you paid and any gains you realized stay the same.

- **Forward split** - for a 1:4 split, a purchase of 10 shares at $200 becomes 40 shares at $50.
- **Reverse split** - for a 10:1 reverse split, a purchase of 100 shares at $2 becomes 10 shares at $20. A fractional share left over is kept (15 shares become 1.5). If your broker paid you cash for the fraction instead, record that as a sale.

The split appears in the holding's **Splits** card, and an adjusted transaction shows which splits it was adjusted for when you open it.

**Enter transactions as your broker shows them today.** When you add or edit a transaction dated before a split that has already happened, Investbrain takes the numbers to be split-adjusted already and doesn't adjust them again. The transaction form reminds you when the date is before a split.

If you upgraded from an older version, the zero-cost **SPLIT** transactions it created were folded into your earlier transactions automatically during the upgrade.

## Multiple currencies

Investbrain tracks prices in the currency each security trades in, and converts using daily exchange rates.

- **Trading currency** - each symbol has a trading currency from your market data provider (for example USD for `AAPL` or GBP for a London-listed stock). The holdings table and holding page show prices and gains in this currency.
- **Transaction currency** - when you record a transaction you can enter the price in any supported currency. If it differs from the trading currency, Investbrain converts it using the exchange rate on the transaction date.
- **Display currency** - dashboard and portfolio totals and performance charts are converted into your personal display currency. Change it under [Locale and display currency](account-settings.md#locale-and-display-currency).

Exchange rates are refreshed daily. Some exchanges quote prices in minor units; Investbrain has aliases built-in for GBX (British pence), ZAC (South African cents), and RMB (a.k.a. Chinese Yuan) and adjusts them automatically.

For a worked example and which exchange rate is used for each number, see [How multi-currency works](multi-currency.md).

## Performance charts

The dashboard and every portfolio page include a performance chart built from a daily snapshot of each portfolio's market value and cost basis.

- Choose the time range from the drop-down: 1 month, 3 months, year to date, 1 year, 3 years, or all time.
- The chart shows **Market Gain** by default. Click **Market Value** or **Cost Basis** in the legend to show those lines too.
- Snapshots are captured once every weekday. The time is set by `DAILY_CHANGE_TIME` (11 PM by default, see [Configuration](self-hosting.md#options)).
- When you add or change a transaction dated in the past, the portfolio's history is re-built from the market data provider.

## Search

Press `Cmd+K` (Mac) or `Ctrl+K` (Windows and Linux) anywhere in the app, or click the search box in the top bar, to search your portfolios by title and your holdings by symbol or company name.

- Partial words match, so `msf` finds MSFT and `vang total` finds Vanguard Total Stock Market ETF.
- Closest matches come first: an exact symbol or title, then ones that start with what you typed, then everything else.
- Holdings you've fully sold are marked **Closed**, and holdings in a wishlist portfolio are marked **Wishlist**. Closed positions are listed after open positions that match equally well.
- Press Enter to open the top result, or use the arrow keys to pick another one.

![The search dialog showing portfolio and holding results](images/user-guide-search.png) 

## Notifications

The bell in the top bar lists your latest notifications, such as an [alert](alerts.md) that fired or the result of an [import](import-export.md#importing-into-investbrain), with a count of the ones you haven't read. Admins of a self-hosted instance also see a notice there when a new version of Investbrain is out.

- Click a notification to mark it read and open what it's about.
- Click **Mark all read** to clear the count.
- Click **View all notifications** to see every notification, read or not.
- The bell checks for new notifications once a minute, so you don't need to reload the page.
- Read notifications are deleted after 90 days.

AI assistants connected through the [MCP server](mcp.md) can read your notifications and mark them read.

## AI chat

When AI chat is available, every portfolio and holding page shows an **AI Chat** window. It's off until you [enable it and choose an AI provider](self-hosting.md#ai-chat). The assistant is given the details of that portfolio or holding (quantities, cost basis, market value, gains, and dividends) so you can ask questions like:

- "Which holding is most successful in this portfolio?"
- "Is my portfolio diverse enough?"
- "What are the key risks for this holding?"

The assistant can also use the same tools as the [MCP server](mcp.md), so it can look up your other portfolios, holdings, transactions, and market data, and make changes when you ask it to:

- "How does this compare with my other portfolios?"
- "Record a purchase of 10 shares of AAPL at $190 yesterday."
- "Rename this portfolio to Retirement."

The assistant only sees and changes what your account can. Before it creates, changes, or deletes anything, the chat shows what it wants to do and nothing happens until you click **Confirm**. Click **Dismiss** to refuse. Portfolios can be shared with you by anyone who knows your email, so read each change before confirming it, especially deletions and alerts that post to a webhook. Reload the page to see the changes.

Suggested prompts are shown to get you started. Your conversation for each portfolio or holding is saved for you, and other people with access to the same portfolio can't see it.

![The AI chat window on a portfolio page](images/user-guide-ai-chat.png) 

## Appearance and language

- **Light and dark mode** - use the theme toggle in the top bar.
- **Sidebar** - collapse or expand it with the menu button in the top bar.
- **Language and number formatting** - set your locale in [account settings](account-settings.md#locale-and-display-currency). Investbrain is currently available in English, French, and Spanish.
