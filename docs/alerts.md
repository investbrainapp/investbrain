# Alerts

An alert tells you when something you're watching crosses a line: a stock falling below a price, or a portfolio's gain passing a target. Open **Alerts** in the sidebar to see and manage yours, or use the bell button on a holding or portfolio page to start one with that symbol or portfolio filled in.

## What an alert can watch

| Type | Watches | Checked |
| --- | --- | --- |
| Price | A symbol rising above or falling below a price. The symbol doesn't have to be one you hold. | Each time the price refreshes (every `MARKET_DATA_REFRESH` minutes) |
| Portfolio | One portfolio, or all of them together (wishlists left out), by market gain %, market gain, market value, or day change %. Amounts are in your display currency. | Once a day, after the daily snapshot is captured at `DAILY_CHANGE_TIME` |

Day change % is the change in market value since the previous snapshot, leaving out money put in or taken out by buying and selling.

## When an alert fires

Alerts fire when the value **crosses** the line, not while it stays past it, so you hear about it once rather than on every check.

- A new alert starts by noting which side of the line the value is on. If it's already past the line, the alert waits until the value crosses it again; the form tells you when that's the case.
- **Fire once** alerts turn themselves off after firing. Turn one back on from the list to start watching again.
- **Every crossing** alerts re-arm once the value moves back across the line. For price alerts it has to move back by 1% (for a "below $180" alert, back above $181.80), so a price hovering around the line doesn't fire again and again. A price alert fires at most once a day.
- If a portfolio stops being shared with you, alerts on it turn off and the list shows why.

## Where alerts go

Every alert shows in the [notification bell](getting-started.md#notifications). You can also have it emailed to you (this needs [email set up](self-hosting.md#options)) or posted to a webhook.

## Webhooks

A webhook posts the alert as JSON to a URL you choose, such as a Discord, Slack, or ntfy endpoint, or a Home Assistant automation. Use **Send test** in the alert form to check the address before saving.

```json
{
    "event": "price.triggered",
    "alert_id": "01a2704e-3e4f-72c0-a204-3193ac30c20e",
    "title": "AAPL fell below $180.00",
    "message": "AAPL is at $179.28.",
    "written_by_ai": false,
    "value": 179.28,
    "threshold": 180,
    "url": "https://investbrain.example.com/alerts",
    "fired_at": "2026-12-13T16:48:36+00:00"
}
```

`event` is `price.triggered` or `portfolio.triggered`. Requests time out after 5 seconds and are retried twice. Redirects aren't followed, so use the final address; a redirect counts as a failed delivery. A webhook that fails doesn't stop the bell or the email.

Webhooks to private network addresses are allowed by default, so self-hosters can reach services on their own network. To refuse them, set `ALERT_WEBHOOKS_BLOCK_PRIVATE=true`.
