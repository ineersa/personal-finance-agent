# ADR 0037: Local finance management over HTTP MCP

- Status: Accepted
- Amended by [ADR 0041](0041-hatfield-chat.md): the chat uses this server too, with `create_chart` and `export_sql`. Imports ask for no consent.
- Date: 2026-12-23

## Context

The owner wants to work from Hatfield without replacing the management pages or adding a second management workflow to chat. This installation is local and single-owner.

## Decision

Expose only the finance tool namespace through one Symfony MCP Bundle HTTP server on the checkout hostname. A stateless Symfony access-token firewall compares one configured bearer secret and authenticates the configured email. Use the finance voter, authenticated tenant manager, entity constraints, database foreign keys, shared statement workflow and ADR 0025's read-only query. Neither the user nor a database path is a tool argument.

Mount an inbox read-only. Accept the path of a regular file in it, including subfolders, but no symlinks or paths that leave it; store a private copy using the normal upload service. Keep provider disclosure in the upload tool and teach confirmation, review and local history classification in the project skill. Do not send recategorization batches to Jev.

The SDK runs tool calls inside a Fiber it resumes itself. Amp also needs to resume that Fiber during broker I/O. For MCP only, dispatch queued uploads and retries at `kernel.response`, outside the tool Fiber but before sending the response. Check status for dispatch failures. Web requests dispatch immediately. Remove the deferral if the SDK stops running tools in a Fiber.

Discard the bundle's MCP log channel before normal handlers and turn off finance DBAL parameter logging. The development profiler and the client still handle sensitive data.

## Alternatives and consequences

No OAuth, scopes or token database: possession grants full owner access. Keep the endpoint local and rotate the secret through local configuration. The existing charts MCP client remains independent. A client other than Hatfield must enforce its own confirmation workflow.
