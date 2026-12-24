# ADR 0038: Permanent single-owner LAN installation

- Status: Accepted
- Amended by [ADR 0041](0041-hatfield-chat.md): Hatfield runs as part of the installation; there is no ChatGPT connection or callback port.
- Amended by [ADR 0043](0043-daily-backups.md): optional daily backups.
- Date: 2026-12-23
- Extends [0031](0031-local-demo-packaging.md) and [0037](0037-finance-mcp.md)

## Context

The temporary demo and development stacks must coexist with a permanent installation that starts empty and survives Docker restarts and checkout changes.

## Decision

Reuse the production images and Compose files, not a second deployment definition. Host Castor pins the project to `personal-finance-prod`, enables `unless-stopped` for its five services and supplies a private `.env.lan.local` excluded from Git and image builds. This is not a Symfony environment file for prod or dev. Keep application, OAuth, queue and chart data in the project's named volumes. Never invoke demo setup, Alice or volume deletion. Create ordinary users through a terminal, using the admin password rules, Symfony hasher and existing tenant provisioning.

Build before stopping web and worker, allow 60 seconds for shutdown, then migrate central and tenant databases before starting services. Retain the broker volume throughout. SQLite migration plans are transactional per database, not across databases. Do not restart writers on migration failure.

Use one HTTP origin for Finance, Mercure and the ChatGPT return URL. Its hostname without port is the MCP allowlist entry. Keep the OAuth callback loopback-only on a separate port. Only web needs the read-only host inbox. The default bind is loopback; opening it to the trusted LAN is explicit.

## Consequences

HTTP exposes sessions, bearer tokens and financial content to anyone able to observe or change traffic. Restrict the listener to trusted networks. This is neither public hosting nor a substitute for TLS or backups. Keep the private configuration separately from the checkout and protect the volumes. The operator must resolve failed upgrades before resuming service.
