<p align="center"><img src="docs/images/pf-logo.svg" width="80" alt="Personal finance"></p>

# Personal finance

Upload bank statements, review your transactions, and ask questions about your finances—with answers and interactive charts in one chat.

Built for the Symfony AI hackathon. Powered by [Symfony](https://symfony.com/), [Symfony AI](https://symfony.com/ai), [EasyAdmin](https://github.com/EasyCorp/EasyAdminBundle) and our [ChatGPT provider for Symfony AI](https://github.com/ineersa/symfony-ai-openai-chatgpt-platform).

<p align="center">
  <a href="https://youtu.be/nbKGmY-PTqE">
    <img src="https://img.youtube.com/vi/nbKGmY-PTqE/hqdefault.jpg" width="640" alt="Watch the demo on YouTube">
  </a>
</p>

## Run the demo

You'll need:
- Docker with Compose **2.24.4+**, Make and Bash.
- A **Decision API key**, such as [Jev](https://typesafe.ai/), for statement processing.
- A **ChatGPT account** or a [local model](#local-model) for chat and PDF extraction.

```bash
git clone https://github.com/ineersa/personal-finance-agent.git
cd personal-finance-agent
make
```

On first setup, enter your Decision API key or confirm reuse of one from your environment. Setup takes a few minutes and includes sample financial data; existing settings are kept.

If you use the [local model](#local-model), skip the ChatGPT connection step.

Open **http://127.0.0.1:8080/** and log in with **demo@test.com / demo**. Connect ChatGPT in **Settings** to start chatting.

Jev is the default Decision API. To use another compatible provider, change `JEV_BASE_URL`, `JEV_MODEL` and `JEV_API_KEY` in the private `.env.prod.local` file. Statement classification sends up to 80 rows per request, sized for a local decision server. With the hosted Jev endpoint, its documented limit of 64k tokens per request is estimated to fit about 50 rows. A longer statement would then fail to import. This was never tested. Lowering `ROWS_PER_REQUEST` in `src/Import/TransactionInterpreter.php` avoids it.

Use `make stop`, `make start` or `make restart`; your data is kept. The demo does not start by itself after a reboot; run `make start`. `make help` lists commands. Run `make` again to rebuild and update the demo without reloading sample data.

**Use sample data only and keep the demo local.** Statement content is sent to your Decision API provider; chat context goes to the selected model.

## Local model

Set both variables in the demo’s private `.env.prod.local`, the permanent install’s `.env.lan.local`, or the shell before starting the development stack. Recreate the containers (`make` for the demo, `vendor/bin/castor prod:up` for the permanent install, `vendor/bin/castor dev:stack:up` for development).

```dotenv
LOCAL_MODEL_URL=http://host.docker.internal:8052
LOCAL_MODEL_NAME=flash
```

With a local model and `FINANCE_MCP_TOKEN` set, the menu also offers **Hatfield chat (trial)**: a second chat page answered by Hatfield with only the finance tools ([ADR 0040](docs/adr/0040-hatfield-chat-trial.md)). It can change records without asking.

Use the server root **without** `/v1/responses` and its model alias. The example uses Basalt with a vision model supporting Open Responses streaming, tools, image input and JSON schema. Allow the Docker network to reach the server; restrict access to trusted clients. Leave both empty to retain ChatGPT-only behavior.

New chats default to Local / low. To keep ChatGPT available as an optional chat model, connect it **before** enabling local inference. To renew an expired connection, temporarily clear both local variables, recreate the containers and reconnect in Settings. Then restore both variables and recreate the containers. Every PDF is rendered as page images for local extraction, never sent to ChatGPT, even on failure. **Jev is separate**: transaction details still go to `JEV_BASE_URL`. Configure a trusted local decision server too before treating the whole flow as local.

## Permanent install on a trusted home network

**Plain HTTP does not protect passwords, sessions, MCP tokens or financial data in transit.** Use a trusted LAN only. Never expose this service to the internet. On the server, use `main` and [prepare Castor](TESTING.md#prepare-the-tooling-runtime) through `tooling:prepare`.

```sh
vendor/bin/castor prod:up
vendor/bin/castor prod:console -- app:user:create owner@example.org
```

This starts an empty installation on loopback, separate from `make`. Enter a password at the hidden prompt (8+ characters, at most 4096 bytes). The new account has standard categories and exchange rates, no sample transactions. If tenant provisioning fails after saving the account, fix the storage or migration error and rerun `prod:up` to provision the missing database; do not recreate the user.

1. Edit the generated private `.env.lan.local`. For reliable startup after reboot, use a wildcard `FINANCE_HTTP_BIND` (all IPv4 interfaces). This exposes **every interface**; restrict access to the trusted LAN. Binding a specific IP requires that address to be available before Docker starts. Set `FINANCE_MCP_HOST` to the host or IP used in the browser **without port**, `FINANCE_MCP_EMAIL` to the account above, `FINANCE_PROD_INBOX` to an existing absolute directory outside the checkout readable by UID 1000 (mounted read-only), and `JEV_API_KEY` for imports. Keep the generated secrets private.
2. Run `vendor/bin/castor prod:up` again. Open `http://SERVER:8094` and, unless using a local model, connect ChatGPT in Settings from a browser on the server, or forward the loopback callback with `ssh -N -L 1456:127.0.0.1:1456 SERVER` from the browser machine.
3. For Hatfield, use the [configuration below](#manage-finances-from-hatfield-local-development) with `http://SERVER:8094/mcp` and the generated `FINANCE_MCP_TOKEN` in Hatfield's environment, not the development credentials. The token grants full account access.

To update, run `git pull --ff-only` then `vendor/bin/castor prod:up`. A failed build leaves the running app alone. A failed migration leaves web and worker stopped; there is no rollback across databases. Resolve the error before rerunning `prod:up`.

Use `vendor/bin/castor` with `prod:ps`, `prod:logs`, `prod:restart`, `prod:stop` or `prod:down`. Running services return when Docker starts; stopped or removed services need `prod:up`. Named volumes keep databases, statements, OAuth records, charts and queue across stop, down, rebuild and reboot. Keep `.env.lan.local` separately if replacing the checkout. **Volumes are not backups**; back up the private file and stopped volumes yourself. Never prune them.

## Manage finances from Hatfield (local development)

Use the [Castor development stack](TESTING.md), not a public deployment. Add `FINANCE_MCP_EMAIL` (an existing non-admin account) and `FINANCE_MCP_TOKEN` (a private random bearer secret) to the checkout’s uncommitted `.env.local`. Preserve its existing `APP_SECRET`. Export `FINANCE_STATEMENTS_DIR` (an absolute path to a dedicated folder outside the checkout) before `vendor/bin/castor dev:stack:up`; Compose needs the path before Symfony reads `.env.local`. The folder is mounted read-only. Without a token access is denied. Anyone holding it has full access to that account, including deletes and provider uploads.

Start Hatfield here with the same token in its environment. Merge this entry into your private `.hatfield/mcp.json`, replacing the example URL with the printed checkout URL plus `/mcp`:

```json
{
  "mcpServers": {
    "finance": {
      "enabled": true,
      "url": "http://CHECKOUT.finance.localhost/mcp",
      "headers": { "Authorization": "Bearer ${FINANCE_MCP_TOKEN}" }
    }
  }
}
```

Reload Hatfield and use the [finance skill](.agents/skills/finance/SKILL.md). Keep credentials, statements and profiler data private.

## Built with Hatfield

All development was done with [Hatfield](https://github.com/ineersa/agent-core), our coding agent powered by [Symfony AI](https://symfony.com/ai).

## Learn more

[Architecture and diagrams](ARCHITECTURE.md) · [Development and testing](TESTING.md)
