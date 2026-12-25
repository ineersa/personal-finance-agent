# ADR 0041: The chat is answered by Hatfield in its own container

- Status: Accepted
- Date: 2026-12-23
- Supersedes: [0040](0040-hatfield-chat-trial.md), [0022](0022-local-chatgpt-connection.md), [0024](0024-basic-chatgpt-worker-chat.md), [0028](0028-native-chat-search.md), [0029](0029-native-chat-store.md), [0030](0030-chatgpt-model-selection.md), [0034](0034-chat-stop-mailbox.md), the agent loop and context handoff of [0013](0013-symfony-ai-agent-runtime.md), the tool executor of [0032](0032-revolt-amp-worker-runtime.md) and the ChatGPT input of [0036](0036-direct-pdf-input.md)

## Context

The trial of ADR 0040 showed that a chat page can be a thin view of Hatfield. The application's own agent loop, history, search index and Stop mailbox then duplicate it. The owner also wants answers that need real calculation, which takes bash and Python. A model that runs commands must not reach the application's data, the internet or the home network.

## Decision

### Container

Hatfield runs in its own Compose service with bash, common command-line tools and Python 3 with numpy and pandas. It has no application source, environment file, key, database or Docker socket. As the owner decided, the folder with their original statements is mounted read-only, so the assistant lists and reads it with bash and imports a file by its path; there is no listing tool. It runs as an ordinary user, without capabilities, on a read-only root filesystem.

Its network is internal and also isolated from the host: a Docker network without internet access still reaches every port of the host through its gateway. A small forwarder, `hatfield-proxy`, is the only way out. It passes on two things: the local model, and `/mcp` of the finance application. It has no application settings, secrets or volumes.

Hatfield stores its home, settings and conversations in one private volume. Query results that scripts read are in a second volume, which the application writes and Hatfield can only read. The application names those files and deletes them after a day, when it writes a new one.

Files that the user sends with a message are in a third volume, which the application writes and Hatfield can only read, with one folder per chat. Hatfield takes only text over ACP, so the application saves a file when the message is sent and adds a reference to it, as Hatfield's terminal does: `[File #1: <path> — a statement, import it with upload_statement]`. The conversation keeps the reference, and the page, the title and the search show the file's name instead. The application stores nothing else about these files. `upload_statement` takes such a path only when the chat belongs to the token's owner.

Pasted and dropped images go the same way, with the terminal's own words: `[Image #1: <path> — inspect this file with the view_image tool]`. The user sees `[Image #1]` in the text and the picture above it. The number is part of the file name, so numbers go on after a reload without being stored. JPEG, PNG, GIF and WebP are accepted by their content, up to 10 MiB and 4096 x 4096 pixels. These are the limits of `view_image`, with its height raised from 2000 so that a screenshot of a whole 4K screen fits. The page, the application and Hatfield's settings must keep the same numbers. The container has no image library, so an image goes to the model in its original size. The application shows a picture only to the chat's owner.

The terminal's words alone were not enough: in a chat with earlier figures the local model often answered from those, or from invented ones, without opening the picture. The application therefore ends such a message with one more line, which the terminal does not have: `You cannot see a picture in this message, only its path. Open every picture with view_image before you do anything else.` The page, the title and the search leave it out. With the recorded chat and an invented picture, the model opened it first in 25 of 40 tries without the line and in 119 of 120 with it, at the default reasoning level. At the low level it was 14 of 20 and 96 of 100. So the line makes a skipped picture rare, not impossible. Hatfield's ACP prompt refuses images, so sending the picture itself would need a change there.

**Accepted limit:** all users of an installation share this container, so bash can read the conversations, attached files and exported results of other users. The installation is used by its owner alone.

### Conversation

The worker holds one connection to one `hatfield acp` process for all chats, over a private socket. A chat is closed 30 seconds after its page was left, and at most four unused chats stay open, because an open chat takes about 425 MB. At most five replies run at once and more wait, so the container stays below its 4 GB.

Hatfield owns the conversation. The application stores the owner, the session ID, a title and the favourite mark. A page loads the conversation from Hatfield and shows it. A page opened during a reply does this again when the reply ends, because the text being written is not stored yet.

The message that starts a reply is acknowledged as soon as the reply has started. A killed worker therefore loses the reply and never asks the question again, which could change records twice. Long replies also cannot keep Stop waiting in the queue. The chat worker has no time limit for the same reason: a restart would cut a reply.

Nothing about a reply is stored in the application.

Search reads Hatfield's files with `rg`, without an index. Only questions and answers of the user's own chats count. The files are untrusted, because bash can write them.

Deleting a chat deletes the Hatfield session, the chat's charts and PDF reports, and its attached files. Deleting an account deletes the attached files of its chats too.

### Tools and instructions

The model gets the finance tools, bash, read, write and edit. Three finance tools are new: `create_chart` saves a chart privately for the user, `export_sql` writes a query result as CSV for scripts, and `share_report` hands over a PDF. The model may use every finance tool, including those that edit and delete, without a confirmation step; the owner chose this. Only the skill tells it when to ask first. There are no extensions, subagents or web tools.

**PDF reports:** the model writes the document with Python in its container, with the layout of the skill (`examples/report.py`). The application has no PDF renderer. `share_report` copies the finished file from `/hatfield/project/reports` to the private charts, and the chat shows a card with a download link. Bash can write that folder, so the tool refuses links, files over 20 MB, and copied bytes that are not a complete PDF. The file is served only to its owner, as a download. The folder is emptied when the container starts; the owner's copy goes with its chat.

WeasyPrint, Matplotlib, NumPy and pandas come from PyPI at fixed versions, because Debian's packages would add 700 MB to the image instead of 200 MB. The font Inter covers Latin, Greek and Cyrillic text.

Hatfield has no allowlist that accepts MCP tools, so the start script lists the built-in tools to exclude. A newer Hatfield can bring a tool that this list does not name. This is accepted: whatever the tool does, it stays inside the container and its network.

The system prompt holds only what every answer needs. The rest is a skill in `.agents/skills/finance`, shared with terminal clients and read when needed.

The assistant keeps wishes about how to answer in `AGENTS.md` in Hatfield's project folder. Hatfield adds that file to a chat when it starts or opens again. An open chat keeps the older text until it has been closed. The file is private, survives updates, and is shared by all users like the rest of the container. Facts about the owner's money are rules since [ADR 0042](0042-owner-rules.md).

Each session gets a bearer token for its owner, derived from the owner's email and `APP_SECRET` with HMAC. Nothing is stored, and changing the secret revokes every token.

### Settings

| Setting | Value | Reason |
| --- | --- | --- |
| Context window | 262144 | The local model's window. |
| Automatic compaction | On, after 200000 tokens | Hatfield's default leaves too little room for one large query result. |
| Kept word for word | The latest 20000 tokens | |
| Output limit | None | |
| Model input | Text and images | For `view_image`. |
| Largest image | 4096 x 4096 pixels, 10 MiB | Hatfield's height limit of 2000 refuses a 4K screenshot. |
| Reasoning | None, low, high or extra high; high for a new chat | Sent with each question. Hatfield keeps it with the session. |
| Context use | Shown in the message box, such as `38k / 262k` | Hatfield sends it (`usage_update`) after each model answer and when a chat is loaded. The app calculates and stores nothing, and shows nothing while it is unknown. |
| Thinking format | `mistral` | The only format that sends "none" to the model. |

### Version

The image takes the latest Hatfield release and checks it against that release's checksum file. A normal build picks up a new release; it does not touch a running container. No version is pinned. The version tested for this decision is v0.5.5. The context use needs v0.6.1; an older version shows nothing.

After an update, look at the tools the model gets, and record the browser journey again when it fails ([TESTING.md](../../TESTING.md#recorded-model-answers)).

### ChatGPT

ChatGPT is removed: the sign-in, the callback port and the provider. PDF import works with the local model only ([ADR 0039](0039-local-model.md)) and says so when none is configured. CSV and XLSX import do not change. The upload no longer asks for consent, as the owner decided. The Decision API still receives transaction details, and the upload page names it.

### Migration

One generated migration drops the tables of the old chat and the ChatGPT columns of `user`. No chat is converted.

**The owner approved one exception to the rule that migrations are only generated**, as in [ADR 0028](0028-native-chat-search.md): the line `DROP TABLE chat_search` is written by hand, because Doctrine cannot read an FTS5 table. The schema filter that existed for this table is gone. The migration cannot be reverted and says so.

The migration does not touch files. The volume with the private files keeps old ChatGPT credentials (`chatgpt-auth`, `chatgpt-attempts`), and the chart volume keeps the charts of old chats, until the operator deletes them.

## Alternatives

- **Keeping run state or partial replies in the application:** rejected. It creates a second source of truth.
- **Hatfield in the application's container:** rejected. Bash would reach the databases and keys.
- **One Hatfield process per action,** as in the trial: rejected. Every action waited for a process start.
- **A new search index:** rejected. Reading the files is fast enough for one owner.

## Consequences

Measured on the development machine: the Hatfield container uses 583 MB with one open chat and 1.01 GB with two. Memory falls again when they close.

Known limits, accepted to keep the application free of its own run state:

- Two tabs with the same chat share one session. Leaving one of them closes the session after 30 seconds, which ends a command still running in the background. The next question opens the chat again.
- With more than four unused chats open, the oldest is closed, even when a page still shows it.
- A page reloaded in the middle of a reply to a follow-up question misses the beginning of that text until the reply ends.
- The demo reset removes the chats from the application, but not the conversations and the remembered facts in Hatfield's volume.
- Hatfield sends no progress token with its tool calls (ineersa/agent-core#1263). The finance server sends a progress notification every second during an import, with the request ID as the token. Without it, Stop would wait until the import has finished.

When Hatfield stops during a compaction or is killed during a model request, the next question in that chat waits for up to 60 seconds and then works (ineersa/agent-core#1246).

A worker that is killed, or that reaches its memory limit, cuts the running replies. The page then shows the question without an answer after a reload, and the user can send again.
