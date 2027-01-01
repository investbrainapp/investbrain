# Import and Export

Investbrain can export everything in your account to a single Excel workbook and import that workbook back. Use it to:

- Keep regular backups of your portfolios and transactions
- Move your data from one Investbrain instance to another
- Bulk-load years of transaction history from a spreadsheet instead of typing it in
- Make bulk edits to existing transactions

Open **Import / Export Data** from the user menu to get started.

![The Import / Export page](images/import-export-page.png) 

## Exporting your data

1. Click **Generate Export**. While it's generating, you can leave the page and check back later.
2. When it's ready, click **Download Export**. 

You'll get a portable Excel file like `2026_11_01_investbrain_backup.xlsx` containing 4 sheets:

- **Portfolios:** Every portfolio you have access to, including portfolios shared with you
- **Transactions:** Every transaction in those portfolios
- **Daily Change:** Each portfolio's daily history: market value, cost basis, realized gains, dividends earned, and any annotations
- **Configs:** name, locale, display currency, and which holdings have dividend reinvestment turned on

You can also export a backup with the [REST API](api.md#exporting-a-backup).

## Importing into Investbrain

Investbrain imports `.xlsx` workbooks of up to 2 MB. The easiest starting point is the import template: click **Download import template** on the Import / Export page to get an empty workbook with the right sheets and headings. An Investbrain export uses the same format, so you can also add rows to an existing export and import it again.

![The import template opened in a spreadsheet app, showing its four sheets](images/import-export-template-workbook.png)

### Running an import

1. Click **Select a file** and choose your workbook.
2. Click **Import**.

The import runs in the background, so you can click **Dismiss** and keep using Investbrain. When it finishes, the result shows up in your [notification bell](getting-started.md#notifications). You'll also get an email, once you've [set up email](self-hosting.md#email).

![The import progress dialog](images/import-export-progress.png)

After the import finishes, Investbrain refreshes dividends for the imported holdings, recalculates them, and rebuilds each portfolio's daily history in the background. On a large import this can take several minutes, so charts and totals may fill in gradually.

### How imports work

- **Only fill in the sheets you need.** Every sheet is optional, and a sheet you don't need can be left empty or removed. Most people only need the Transactions sheet. 
- **Keep the sheet names and the heading row as they are.** Columns are matched by their heading, so their order doesn't matter and extra columns are ignored. 
- **Rows are created or updated.** A row with a blank ID is created as a new record. A row whose ID matches an existing record updates that record. 
- **The whole file is checked before anything is saved.** If anything is wrong, nothing is imported. The import page lists every problem with its sheet, row, column, and the value that caused it, so you can fix them all and upload the file again. 

## Portfolios sheet

| Column | Required | Description |
| --- | --- | --- |
| Portfolio ID | Optional | Leave blank to create a new portfolio. Use an existing ID to update that portfolio. You can also enter a new UUID of your own, so that the Transactions sheet can refer to the portfolio (see [Referring to portfolios](#referring-to-portfolios)). Each ID can only appear once. |
| Title | Required | The name of the portfolio, up to 255 characters. |
| Notes | Optional | Free text. |
| Wishlist | Optional | `TRUE` or `FALSE`. Defaults to `FALSE`. |
| Created, Updated | Optional | Included in exports for reference. Ignored on import. |

## Transactions sheet

| Column | Required | Description |
| --- | --- | --- |
| Transaction ID | Optional | Leave blank to add a new transaction. Use an existing ID to update that transaction. Each ID can only appear once. |
| Symbol | Required | The ticker as your market data provider lists it, such as `AAPL`, `BRK-B`, or `VOD.L`. |
| Portfolio ID | Required | The ID of a portfolio in the Portfolios sheet of the same file, or in your account. |
| Transaction Type | Required | `BUY` or `SELL`. |
| Quantity | Required | Number of shares. Must be greater than zero, except on split rows from older backups (see [Stock splits](#stock-splits)). |
| Cost Basis | Optional | Price paid per share. Leave blank or use `0` for shares you received for free. Leave blank on `SELL` rows to use your average cost (see [Sales](#sales)). |
| Sale Price | Optional | Price received per share. Only used for `SELL` rows. |
| Currency | Optional | Currency of the prices, such as `USD`. Defaults to the currency the symbol trades in (see [Currencies](#currencies)). |
| Split | Optional | Only found in backups from older versions, which recorded a stock split as its own row (see [Stock splits](#stock-splits)). Exports no longer include it, and you should leave it out of new files. Defaults to `FALSE`. |
| Reinvested Dividend | Optional | `TRUE` if the row is a `BUY` paid for with a dividend. Defaults to `FALSE`. |
| Date | Required | Trade date, such as `2024-03-15`. Excel date cells work too. Dates before 1970-01-01 or in the future aren't accepted. |
| Created, Updated | Optional | Included in exports for reference. Ignored on import. |

### Referring to portfolios

The Portfolio ID column must contain a portfolio's ID (a UUID such as `9d6c1f3e-5b1a-4c0e-8f5e-2a7b9c3d4e5f`). Portfolio titles aren't accepted. To get an ID:

- **For an existing portfolio**, open it in Investbrain and copy the ID from the address bar (`/portfolio/<id>`), or take it from an export.
- **For a new portfolio**, generate a UUID yourself (for example with `uuidgen` or an online UUID generator). Put it in the Portfolio ID column on the Portfolios sheet, and use the same value on the Transactions sheet.

### Currencies

If you leave the currency column blank, Investbrain uses the currency each symbol trades in. If you fill it in, use that same trading currency. Unlike the transaction form in the app, imports don't convert a price from another currency into the trading currency. So, a price entered in a different currency shows up with the wrong value.

### Reinvested dividends

Record a reinvested dividend as a `BUY` row with Reinvested Dividend set to `TRUE`. Set Quantity to the number of shares bought and Cost Basis to the price paid per share.

You don't need rows for cash dividends. Investbrain works out dividends earned from your market data provider's dividend history and the shares you held on each date.

### Stock splits

You don't need rows for splits. Enter each transaction's Quantity and prices as your broker shows them today, already adjusted for every split since the trade. Investbrain applies splits that happen after the import by adjusting your earlier transactions (see [Stock splits](getting-started.md#stock-splits)), and doesn't go back and apply earlier ones.

Older versions of Investbrain recorded a split as its own row, with Split set to `TRUE`, a Cost Basis of `0`, and the shares added (or, for a reverse split, a negative number of shares removed) as the Quantity. Backups that contain these rows still import, and the rows count toward your shares as before. Once imported, they are ordinary transactions and are no longer marked as splits.

### Sales

A `SELL` row can't sell more shares than the portfolio holds on that date. Shares already in your account count, and purchases on the same day count toward the shares held.

If you leave Cost Basis blank on a `SELL` row, Investbrain uses the average cost of the shares bought before the sale, just like the transaction form.

### Symbols

Every symbol must be known to your market data provider. Symbols Investbrain hasn't seen before are validated, and any symbols it can't find are reported.

## Daily Changes sheet

This sheet stores your portfolios' daily history and is only needed to restore a backup. Market values are recalculated after the import, so only these columns are read:

| Column | Required | Description |
| --- | --- | --- |
| Date | Required | The day the row describes. |
| Portfolio ID | Required | The ID of the portfolio. You need full access to it. |
| Annotation | Optional | A note for that day. |

## Config sheet

This sheet stores your account settings and is only needed to restore a backup. You generally shouldn't touch this sheet.

| Column | Required | Description |
| --- | --- | --- |
| Key | Required | One of `name`, `locale`, `display_currency`, or `reinvested_dividends`. Other keys are ignored. |
| Value | Required | The value for that setting. For `reinvested_dividends`, a JSON list of holdings, such as `[{"portfolio_id": "...", "symbol": "SCHD"}]`. |

## Formatting tips

- Spreadsheet date cells and text dates such as `2024-03-15` both work.
- `BUY` and `SELL` can be in any case, and symbols are converted to upper case.
- For true/false columns, `TRUE`/`FALSE`, `Yes`/`No`, and `1`/`0` are all accepted. A blank cell means `FALSE`.
- Currency symbols such as `$`, `€`, `£`, or `¥` and spaces in front of prices are removed. Don't use thousands separators: `1,000` isn't read as a number.
- Formulas are fine. The import uses their calculated values.
