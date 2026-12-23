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
- A **ChatGPT account** for chat.

```bash
git clone https://github.com/ineersa/personal-finance-agent.git
cd personal-finance-agent
make
```

On first setup, enter your Decision API key or confirm reuse of one from your environment. Setup takes a few minutes and includes sample financial data; existing settings are kept.

Open **http://127.0.0.1:8080/** and log in with **demo@test.com / demo**. Connect ChatGPT in **Settings** to start chatting.

Jev is the default Decision API. To use another compatible provider, change `JEV_BASE_URL`, `JEV_MODEL` and `JEV_API_KEY` in the private `.env.prod.local` file.

Use `make stop`, `make start` or `make restart`; your data is kept. The demo does not start by itself after a reboot; run `make start`. `make help` lists commands. Run `make` again to rebuild and update the demo without reloading sample data.

**Use sample data only and keep the demo local.** Statement content is sent to your Decision API provider; chat context is sent to ChatGPT.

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
