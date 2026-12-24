# ADR 0040: Trial chat answered by Hatfield

- Status: Superseded by [ADR 0041](0041-hatfield-chat.md)
- Date: 2026-12-23

## Context

The existing chat runs its own agent loop, history, search and Stop mailbox. Hatfield already has an agent loop and stored sessions, and the finance tools are available to it over MCP (ADR 0037). The owner wants to know whether a chat page can be a thin view of Hatfield. The existing chat stays unchanged.

## Decision

A separate worker service talks to `hatfield acp` through `ineersa/acp-sdk`. The released Hatfield PHAR is part of the image, pinned by version and checksum. Its home, settings and sessions live in one private volume; nothing from the host is mounted.

Hatfield owns the conversation. The application stores only the owner, the Hatfield session ID and a title. A reload asks Hatfield to load the session and shows the result. A page opened during a reply shows the rest of that reply and loads the conversation once when it ends. No partial reply, run state or transcript is stored.

Hatfield may use only the finance tools. It has no allowlist that accepts MCP tools, so `App\Hatfield\Hatfield` lists every built-in tool to exclude. **Compare that list with the built-in tools at every Hatfield upgrade:** a new tool would otherwise be available to the model.

The model may use every finance tool, including those that edit and delete, without asking. The owner chose this over confirmations. The page says that the chat can change records.

Each session gets a bearer token for its owner, derived from the owner's email and `APP_SECRET` with HMAC. External clients hold `FINANCE_MCP_TOKEN`, so it must not sign tokens for other users. Nothing is stored, and changing the secret revokes every token. A chart tool on the finance MCP server saves charts privately for that owner.

Hatfield runs on the local model only. `App\Hatfield\Hatfield` sets these values instead of relying on Hatfield's defaults:

| Setting | Value | Reason |
| --- | --- | --- |
| Context window | 262144 | The local model's window. |
| Automatic compaction | On, after 200000 tokens | Hatfield's default of 250000 leaves too little room for one large query result, and an overflow does not start a compaction. |
| Kept word for word | The latest 20000 tokens | |
| Output limit | None | Hatfield v0.5.1 sends no limit to the model. |
| Reasoning | None, low, high or extra high; high for a new chat | Chosen with the slider of the existing chat and sent with each question. Hatfield keeps it with the session. |
| Thinking format | `mistral` | The only format that sends "none" to the model. Without it the model thinks at its own default. |
| Subagents | Off | |
| Extensions | None, no automatic updates | Hatfield enables its SafeGuard extension by default. |

## Stand-in until a newer Hatfield

The intended design is one Hatfield process held by the worker. Hatfield v0.5.1 cannot close a session, and it refuses to load one that is already open, so one process would never show a conversation twice. Until ineersa/personal-finance-agent#56 switches to a release with ineersa/agent-core#1238, every load and every prompt starts its own process and ends it. Only `App\Hatfield\Hatfield` knows this.

## Alternatives and consequences

Keeping partial replies or run state in the application was rejected: it creates a second source of truth.

Hatfield v0.5.1 does not answer a question that arrives while it compacts the conversation. Compaction starts after a reply, so the next question in a chat above the threshold can wait forever (ineersa/agent-core#1242).

The stand-in makes each action wait for a process start, and Send stays unavailable until the process has exited. The first request of a new session can lack the finance tools (ineersa/agent-core#1237).

Hatfield calls the model itself, so the recorded provider replies used by the browser tests cannot serve it. The browser stack does not start this service, and the trial has no automated scenario.
