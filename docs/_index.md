---
title: "Investbrain"
description: "Investbrain is a smart open-source investment tracker that helps you manage, track, and make informed decisions about your investments."
order: 0
updated_at: "2026-11-07"
---
# Investbrain

## Self-hosted

Investbrain runs on your own server using the [supported compose file](self-hosting.md). You manage your own install and choose your market data providers, AI chat provider, social logins, and other [options](self-hosting.md#options).

You can move your data to a new instance at any time by [exporting it](import-export.md).

## Using Investbrain

- [Getting started](getting-started.md) - the dashboard, portfolios, sharing, transactions, holdings, dividends, splits, search, and AI chat
- [Account settings](account-settings.md) - profile, locale and display currency, password, two-factor authentication, social logins, authorized apps, and deleting your account
- [Import and export](import-export.md) - backing up your data, moving between instances, and bulk-loading transactions from a spreadsheet
- [MCP server](mcp.md) - connecting AI assistants such as Claude, ChatGPT, Cursor, or VS Code to your Investbrain account

## Running your own instance

- [Self-hosting](self-hosting.md) - installing with the supported Docker Compose file, configuration, reverse proxies, updates, backups, and command line utilities
- [Troubleshooting](troubleshooting.md) - fixes for the most common problems
- [Custom currencies](custom-currencies.md) - adding extra Frankfurter-supported currencies that are not in the seeded list
- [Single sign-on (OIDC)](single-sign-on.md) - letting users sign in with your own identity provider, with settings for Authelia, Authentik, and Keycloak

## Contributing

- [Contributing](contributing.md) - how the project is built, setting up a development environment, coding conventions, and making pull requests
- [Developing market data providers](market-data-providers.md) - writing, testing, and contributing a new market data provider
- [How multi-currency works](multi-currency.md) - how transactions, prices, and dividends are converted between currencies, and which exchange rate is used for each number

## API Reference

- [REST API](api.md) - creating an API token and calling the Investbrain API

## Issues and Security

If something isn't covered here, search the [GitHub issues](https://github.com/investbrainapp/investbrain/issues) or open a new one. Security issues should be reported privately through [GitHub security advisories](https://github.com/investbrainapp/investbrain/security/advisories).
