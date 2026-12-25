# Architecture

Personal finance is a local Symfony application, not a separate chat frontend plus financial API. EasyAdmin owns the authenticated workspace; Twig, AssetMapper, Stimulus and Turbo provide the UI. Hatfield, in its own container, answers the chat and stores the conversations. Symfony AI reads PDF statements and classifies transactions. SQLite stores identities and the list of chats centrally, with a separate authoritative finance database for each ordinary user.

This document describes the current implementation. Accepted [ADRs](docs/adr/README.md) explain decisions; [SPEC.md](SPEC.md) also includes future requirements. [README.md](README.md) covers installation.

## Runtime overview

```mermaid
flowchart LR
    Browser["Browser"]
    Jev["Jev / Decision API"]
    Model["Local model server"]
    ECB["ECB reference feed"]
    Bucket["Private Google Cloud Storage bucket"]
    subgraph Docker["Compose project"]
        PHP["FrankenPHP / Symfony\nEasyAdmin + Twig + Turbo\nfinance tools at /mcp"]
        Broker["sqlite-queue broker\nUnix socket + separate SQLite"]
        Worker["Worker\nimports + Scheduler"]
        ChatWorker["Chat worker\none ACP connection"]
        Hub["Private Mercure hub"]
        Charts["Local Unovis MCP\npackaged HTML runtime"]
        Central[("Central SQLite\nusers + list of chats")]
        Tenants[("Per-user finance SQLite")]
        Files[("Private files\nstatements / charts")]
        subgraph Isolated["Network without internet or host"]
            Hatfield["Hatfield\nbash + files + Python"]
            Conversations[("Conversations\nremembered facts")]
        end
        Proxy["hatfield-proxy\ntwo destinations only"]
        PHP --> Broker
        Broker <--> Worker
        Broker <--> ChatWorker
        PHP --> Central
        PHP --> Tenants
        PHP --> Files
        PHP --> Charts
        PHP -->|"CSV exports"| Hatfield
        PHP -->|"search, read-only"| Conversations
        Worker --> Central
        Worker --> Tenants
        Worker --> Files
        Worker --> Hub
        ChatWorker --> Central
        ChatWorker <-->|"ACP over a Unix socket"| Hatfield
        ChatWorker --> Hub
        Hatfield --> Conversations
        Hatfield --> Proxy
        Proxy -->|"/mcp"| PHP
        PHP --> Hub
    end
    Browser <-->|"HTTP + Turbo/SSE"| PHP
    Proxy --> Model
    Worker -->|"PDF page images"| Model
    Worker <-->|"Column mapping and classification"| Jev
    Worker -->|"Scheduled rates update"| ECB
    Worker -->|"Daily backup, when configured"| Bucket
```

Only the application listener publishes a host port. SSE reaches Mercure through Caddy's application route; the broker, the chart service, Hatfield and the hub have no published ports. The `/mcp` endpoint needs a bearer token. The Unovis service sees only chart staging, not databases or uploads.

Production PHP, broker and worker use the same compiled `--no-dev` image as UID/GID 1000. The one-off `frankenphp_demo_setup` image includes development dependencies solely to invoke the existing dev-mode canonical Alice loader. It is not a production service. `make` delegates to an internal Bash helper to apply Doctrine migrations, append canonical fixtures only to fresh storage and record successful completion. A normal rerun migrates without reseeding; ambiguous/incomplete nonempty storage is refused. `make start`, `make stop` and `make restart` manage an existing demo without provisioning; none purges or removes volumes. Development and QA remain in Castor. See [ADR 0031](docs/adr/0031-local-demo-packaging.md).

## Statement workflow

The authenticated user selects an account/card and uploads a PDF, XLSX or CSV of at most 10 MiB. A PDF is refused when no local model is configured. Symfony stores the bytes privately, saves metadata in the owner's finance database and queues a Messenger import job.

```mermaid
flowchart TD
    Upload["Upload statement"]
    Queued["Queued\nPrivate bytes and metadata saved"]
    Running["Running: worker reads CSV or XLSX\nUp to 8 sample rows + source context"]
    Layout["PHP: columns that can hold dates, text and amount pairs\nDecision model: choose date, description, optional currency,\nand which amount column is money out\nIdentify header and number format + evidence probabilities"]
    Check{"PHP: layout evidence sufficient\nand mapping consistent?"}
    Parse["PHP parses all original rows\nDates, exact decimal amounts, currency and debit/credit direction"]
    Classify["Decision model: category, meaning and recurrence\nOne request per 80 transactions + category catalog\nChoice + evidence probability for each dimension"]
    Labels["PHP accepts each supported label independently\nOtherwise category unset or meaning / recurrence unknown"]
    Local["Local model: only the fields still open\nUnknown stays allowed; a failure changes nothing"]
    Completed["Completed\nAll rows saved as editable drafts"]
    Review["Review drafts\nEdit, save or delete unwanted rows"]
    Validate{"Approve: all remaining rows valid?"}
    Approved["Approved transactions\nSame rows, no longer drafts"]
    Failed["Failed\nVisible error, no draft results accepted"]
    Upload --> Queued --> Running --> Layout --> Check
    Queued --> PDF["Local model reads the page images\nPHP validates the rows"]
    PDF -->|Valid rows| Classify
    PDF -->|Extraction failed| Failed
    Check -->|Yes| Parse
    Check -->|No| Failed
    Parse -->|Valid rows| Classify
    Parse -->|Invalid rows| Failed
    Classify --> Labels --> Completed --> Review --> Validate
    Labels -->|Open fields and a local model| Local --> Completed
    Validate -->|No, show field errors| Review
    Validate -->|Yes, approve together| Approved
    Queued -->|Queue or worker failure| Failed
    Layout -.->|Provider error| Failed
    Classify -.->|Provider error or invalid answer| Failed
    Failed -->|Manual retry with no transaction rows| Queued
```

Both decision stages use Symfony AI's Decision platform bridge. Jev chooses from supplied options and answers evidence questions; PHP validates those judgments and preserves the original financial facts. Missing or ambiguous layout evidence stops processing. Classification labels are accepted independently at evidence probability **at least 0.7**; uncertainty leaves the label unset/unknown rather than rejecting the row. Jev does not match transfer pairs or infer exchange rates. See [ADR 0021](docs/adr/0021-fixtures-first-jev-import.md).

**Completed means ready for review, not approved.** Approval validates all remaining drafts before clearing their draft flags together; the statement stays Completed, and unknown classifications may remain. Manual retry reuses the stored file and is available only for failed/running statements with no transaction rows.

Parsing/provider work is outside database write transactions. Finance records and statement downloads are owner-scoped; stored filenames are not public URLs. Private Mercure/Turbo updates bring completed results or errors into the review page.

PDF pages are rendered as images and read by the local model under [ADR 0039](docs/adr/0039-local-model.md). XLSX is read locally. OCR remains unresolved. The packaged walkthrough uses CSV and the existing synthetic fixture definitions.

## Chat

```mermaid
sequenceDiagram
    actor User
    participant Web as Web
    participant Broker as sqlite-queue
    participant Worker as Chat worker
    participant Hatfield as Hatfield container
    participant Tools as Finance tools (/mcp)
    participant Model as Local model
    participant Hub as Private Mercure
    User->>Web: Question + reasoning level
    Web->>Broker: Prompt for the owner's chat
    Broker->>Worker: Deliver
    Worker->>Hatfield: Open the session with the owner's token, send the prompt
    loop Until the answer is complete
        Hatfield->>Model: Conversation + tools, through hatfield-proxy
        Model-->>Hatfield: Text or tool call
        opt Finance tool
            Hatfield->>Tools: Call with the owner's token, through hatfield-proxy
            Tools-->>Hatfield: Rows, CSV path, chart or report
        end
        opt Calculation
            Hatfield->>Hatfield: bash or Python inside the container
        end
        Hatfield-->>Worker: Text, thinking and tool updates
        Worker->>Hub: Private Turbo updates
        Hub-->>User: Over authenticated SSE
    end
    User->>Web: Reload
    Web->>Broker: Load the chat
    Worker->>Hatfield: Load the session
    Worker->>Hub: The whole conversation
```

**Hatfield owns the conversation.** The application stores the owner, the session ID, a title and the favourite mark. It keeps no partial reply, run state or copy. The worker holds one connection to one Hatfield process for all chats and closes a chat when nobody uses it. [ADR 0041](docs/adr/0041-hatfield-chat.md) has the limits and their reasons.

**Bash is harmless because of where it runs.** The container has no application file, key or database, and its network reaches only `hatfield-proxy`, which passes on the model and `/mcp`. The finance tools take the owner from the token, never from an argument.

Search runs `rg` over Hatfield's conversation files, mounted read-only in the web container. It treats them as untrusted, because bash can write them.

The SQL tools open only the owner's finance file read-only, with a default-deny SQLite authorizer and bounded input and result sizes. **They have no hard execution deadline.** SQLite arithmetic and aggregates may be approximate. Draft visibility is intentional; leaving drafts out of ordinary answers is prompt guidance.

Unovis renders charts locally with its packaged runtime. The application chooses the output path and keeps the document privately with the chat. It serves charts only to the owner, inside an iframe with `sandbox="allow-scripts"` and a restrictive CSP, without same-origin privileges or network access. Model-written JavaScript is never run in the browser. PDF reports are written in Hatfield's container, copied to the same private storage and served only as downloads.

## Storage and trust boundaries

```mermaid
flowchart TB
    subgraph Host["Host / local operator trust boundary"]
        Env["Private .env.prod.local\napp + Mercure secrets / Jev config"]
        subgraph App["PHP + worker application boundary"]
            Gate["Authenticated principal\nowner resolved server-side"]
        end
        subgraph Data["app_data volume"]
            Central[("app.db\nidentity + list of chats")]
            Alice[("tenants / owner A.db\nA's finance records")]
            Bob[("tenants / owner B.db\nB's finance records")]
            Statements["statements/\nprivate raw bytes"]
        end
        Private["app_private volume\nlocks"]
        Retained["app_charts volume\nprivate charts and reports per chat"]
        Queue["broker_data volume\nbroker DB + Unix socket\nnot the application DB"]
        Staging["chart_output volume\nprivate internal staging"]
        MCP["Unovis service\nno DB / credentials / uploads"]
        subgraph Untrusted["Hatfield container: runs model-written commands"]
            Talks["hatfield_data volume\nconversations + remembered facts"]
            Exports["hatfield_exports volume\nCSV files, deleted after a day"]
            Attached["chat_files volume\nattached files, one folder per chat"]
        end
    end
    Providers["Jev and the local model\nfinancial context leaves the containers"]
    Env --> App
    Gate --> Central
    Gate -->|"Only the resolved owner"| Alice
    Gate -->|"Only the resolved owner"| Bob
    Gate --> Statements
    App --> Private
    App --> Retained
    App <--> Queue
    App <--> Staging
    MCP <--> Staging
    App <--> Providers
    App -->|"writes"| Exports
    App -->|"writes"| Attached
    Talks -->|"read-only, for search"| App
    Untrusted -->|"model and /mcp only"| Providers
```

Administrators manage central users; that role does not confer access to tenant finances. HTTP endpoints, EasyAdmin actions, handlers, tools, downloads and event subscriptions must resolve ownership, not just test roles. The central database locates tenants; the model cannot choose a tenant path. Worker calls use the persisted conversation/statement owner, not a browser-supplied identity.

Volumes are Compose-project scoped and shared at identical paths by the relevant nonroot processes. Private records are protected by OS permissions, not encryption at rest; another process with the same UID or access to Docker can read them. Keep the environment file and all related volumes together when retaining an installation. Caches and image-compiled assets are not placed in the data volume. The worker can upload a daily archive of the databases, private files and conversations; only it mounts the key for that ([ADR 0043](docs/adr/0043-daily-backups.md)). Restoring is a manual procedure in the [README](README.md#restore-a-backup).

All users of an installation share the Hatfield container, so bash can read the conversations, attached files and exports of other users. This is accepted for an installation with one owner.

Uploaded bytes, record text, Markdown, conversation files and model/tool output are untrusted. Rendered prose is sanitized/escaped; chart execution is isolated from the parent application. Do not log or commit raw statements, model exchanges or credentials. Structured Monolog output does not sanitize sensitive data automatically.

## Verification boundaries

[TESTING.md](TESTING.md) defines the small Playwright-only suite. It runs against an isolated stack with the real worker, broker, Mercure, chart service, finance tools and Hatfield container. Model and Decision API answers are genuine recordings. A successful image smoke, source inspection or Compose validation is not proof of provider access, a completed import/chat journey, failure recovery or security certification. Special-case verification requires explicit owner approval.
