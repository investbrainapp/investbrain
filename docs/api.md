# REST API

Investbrain has a JSON REST API for reading and managing your portfolios, transactions, and holdings, reading the dividends you received, stock splits, and each portfolio's performance history, looking up market data, and exporting a backup of your account. Use it to build scripts, sync data from a brokerage, feed a spreadsheet, or integrate with other tools.

[Alerts](alerts.md) and the notification bell are not part of the REST API. This is intentional: manage them in the app or through the [MCP server](mcp.md#available-tools), and use an alert's email or webhook delivery to be told when it fires.

## Creating an API token

The API authenticates with personal access tokens.

1. Sign in to Investbrain and open **API Tokens** from the user menu (or go to `/user/api-tokens`).
2. Under **Create API Token**, enter a **Token Name** that reminds you what it's for, such as "Home spreadsheet" or "Brokerage sync script".
3. Click **Create**.
4. Copy the token from the dialog. **It's only shown once.** If you lose it, delete it and create a new one.

![The API Token dialog shown after creating a token](images/api-token-created.png) 

The token acts as you: it can see and change everything your account can, across every portfolio you have access to. Keep it secret and don't commit it to source control.

### Managing tokens

The **Manage API Tokens** section on the same page lists your active tokens and when each was created. Click **Delete** next to a token to revoke it immediately. Any script using it will start receiving `401 Unauthorized` responses.

API tokens work only with the REST API. They can't be used with the [MCP server](mcp.md), which uses OAuth instead. The reverse is also true: access granted to an AI assistant through the MCP server can't be used to call the REST API, which returns `403 Forbidden`.

## Making requests

**Base URL**

The API lives at `https://<your-investbrain-host>/api` (for a default local install, `http://localhost:8000/api`). The examples on this page use `https://<your-investbrain-host>`; replace it with your own address.

**Headers**

Send your token as a bearer token, and ask for JSON so errors are returned as JSON too:

```
Authorization: Bearer <your-token>
Accept: application/json
```

Send request bodies as JSON with `Content-Type: application/json`.

**Example: check that your token works**

_Request:_

```bash
curl https://<your-investbrain-host>/api/me \
  -H "Authorization: Bearer $INVESTBRAIN_TOKEN" \
  -H "Accept: application/json"
```

_Response:_

```json
{
  "id": "3f8e2b4c-...",
  "name": "Jane Doe",
  "email": "jane@example.com",
  "profile_photo_url": "https://...",
  "options": {
    "display_currency": "USD",
    "locale": "en_US"
  },
  "created_at": "2025-01-04T18:22:10.000000Z",
  "updated_at": "2026-10-30T09:12:45.000000Z"
}
```

Single records are returned as a plain JSON object. Lists are wrapped in `data` with pagination details (see below).

## Pagination, sorting, filtering, and search

The list endpoints (`GET /portfolio`, `GET /transaction`, `GET /holding`, `GET /dividend`, `GET /split`, and `GET /portfolio/{id}/performance`) share the same query parameters. The last three don't take `search`.

| Parameter | Example | Description |
| --- | --- | --- |
| `page` | `page=2` | Page number, starting at 1. |
| `itemsPerPage` | `itemsPerPage=50` | Results per page. Default 15, maximum 100. |
| `sort` | `sort=-date,symbol` | Comma-separated columns. Prefix with `-` for descending. |
| `filter[<name>]` | `filter[symbol]=AAPL,MSFT` | Exact match. Separate values with commas to match any of them. For true/false filters, use `true`/`false` or `1`/`0`. `GET /transaction`, `GET /dividend`, `GET /split`, and `GET /portfolio/{id}/performance` also take `filter[date_from]` and `filter[date_to]` (`YYYY-MM-DD`) for a range of dates. |
| `search` | `search=apple` | Case-insensitive partial match on the endpoint's search columns. |

Using a sort or filter that isn't supported for that endpoint returns a `422` validation error listing the allowed values.

Without `sort`, results come back in no particular order. If you page through results, pass `sort` so the order stays the same from page to page.

Each portfolio comes with a `totals` object: its cost basis, market value, unrealized gain, realized gain, and dividends earned across all holdings, converted to your display currency (the `currency` inside `totals`).

A holding's `total_market_value` and `market_gain_dollars` are in that holding's own currency (its `currency` field), not your display currency, so convert them before adding up holdings in different currencies. You can sort holdings by these and by `market_gain_percent`, for example `sort=-total_market_value`; the sort compares the figures as they are, without converting currencies.

List responses look like this (`links` and `meta` are shortened here):

```json
{
  "data": [ { "...": "..." } ],
  "links": {
    "first": "https://<your-investbrain-host>/api/transaction?page=1",
    "last": "https://<your-investbrain-host>/api/transaction?page=4",
    "prev": null,
    "next": "https://<your-investbrain-host>/api/transaction?page=2"
  },
  "meta": {
    "current_page": 1,
    "last_page": 4,
    "per_page": 15,
    "total": 52
  }
}
```

The `links` keep your other query parameters, so you can follow `next` until it's `null` to read every page.

## Dividends, splits, and performance history

Three read-only endpoints cover what has happened to your portfolios over time. Each returns the newest entries first unless you pass `sort`.

| Endpoint | Returns |
| --- | --- |
| `GET /dividend` | The dividends your portfolios received: one entry per portfolio, symbol, and payment date, with the dividend per share, the shares owned that day, and the total received. Amounts are in the dividend's own currency. Dividends paid while a portfolio owned no shares are left out. Filter by `symbol`, `portfolio_id`, `date_from`, and `date_to`. |
| `GET /split` | Stock splits of symbols you owned at the time, with `split_amount` as the new shares for each old share (`4` is a 4-for-1 split, `0.1` is a 1-for-10 reverse split). Filter by `symbol`, `portfolio_id`, `date_from`, and `date_to`. |
| `GET /portfolio/{id}/performance` | One entry per weekday since the portfolio's first transaction: market value, cost basis, unrealized gain, realized gain, and dividends earned up to that day, converted to your display currency. Filter by `date_from` and `date_to`. |

For example, to read a portfolio's performance for the first quarter, oldest day first:

```bash
curl "https://<your-investbrain-host>/api/portfolio/<portfolio-id>/performance?filter[date_from]=2026-01-01&filter[date_to]=2026-03-31&sort=date&itemsPerPage=100" \
  -H "Authorization: Bearer <your-token>" \
  -H "Accept: application/json"
```

## Exporting a backup

The API can export the same backup workbook as the [Import / Export](import-export.md) page. The workbook is built in the background, so exporting takes three steps:

1. Start an export with `POST /export`. The response is `202 Accepted` with the export's `id` and a `status` of `pending`.
2. Check on it with `GET /export/{id}` every few seconds until `status` is `success` (or `failed`).
3. Download the workbook from the `download_url` in that response (`GET /export/{id}/download`).

_Request:_

```bash
curl -X POST https://<your-investbrain-host>/api/export \
  -H "Authorization: Bearer $INVESTBRAIN_TOKEN" \
  -H "Accept: application/json"
```

_Response:_

```json
{
  "id": "9d2f6c1e-...",
  "status": "pending",
  "download_url": null,
  "created_at": "2026-11-25T14:03:11.000000Z",
  "completed_at": null,
  "expires_at": "2026-11-26T14:03:11.000000Z"
}
```

Once `status` is `success`, save the workbook:

```bash
curl https://<your-investbrain-host>/api/export/9d2f6c1e-.../download \
  -H "Authorization: Bearer $INVESTBRAIN_TOKEN" \
  -o investbrain_backup.xlsx
```

A few things to know:

- Exports are shared with the Import / Export page. If an export is already being prepared, `POST /export` returns that one instead of starting another.
- Only your latest export is kept. Starting a new one deletes the previous workbook.
- An export can be downloaded for 24 hours after it's started (see `expires_at`).
- You can start up to 3 exports per minute. Past that, `POST /export` returns `429 Too Many Requests`.
- If `status` is `failed`, start a new export to try again.

## Permissions

The API follows the same permissions as the web app: you can read any portfolio you have access to, but creating, changing, or deleting anything requires [full access](getting-started.md#access-levels) to the portfolio.

## Errors

| Status | Meaning |
| --- | --- |
| `200 OK`, `201 Created`, `202 Accepted`, `204 No Content` | Success. `201` is returned when a portfolio or transaction is created, `202` when an export is started, and `204` after a delete. |
| `401 Unauthorized` | Missing, invalid, expired, or revoked token. |
| `403 Forbidden` | You don't have access to that portfolio, or you only have read-only access and tried to change something. |
| `404 Not Found` | The record doesn't exist, the symbol isn't recognized, or the export isn't ready to download. |
| `422 Unprocessable Content` | Validation failed. See the `errors` object for details. |
| `429 Too Many Requests` | You've hit a [rate limit](#rate-limits). Wait the number of seconds in the `Retry-After` header, then try again. |

Validation errors look like this:

```json
{
  "message": "The quantity must not be greater than the available quantity.",
  "errors": {
    "quantity": ["The quantity must not be greater than the available quantity."]
  }
}
```

If you get an HTML login page instead of a JSON error, add the `Accept: application/json` header.

## Rate limits

Each user can make 60 requests per minute across the whole API; all endpoints share that budget. Over the limit, the API returns `429 Too Many Requests` with a `Retry-After` header saying how many seconds to wait. Every response includes `X-RateLimit-Limit` and `X-RateLimit-Remaining` headers so you can slow down before you hit it.

## OpenAPI specification

A machine-readable OpenAPI specification of the API is kept in this repository at [`docs/openapi.json`](https://github.com/investbrainapp/investbrain/blob/main/docs/openapi.json). You can import into Postman, Insomnia, or Bruno to browse endpoints and try requests. 

If the spec and this page ever disagree, please [open an issue](https://github.com/investbrainapp/investbrain/issues).
