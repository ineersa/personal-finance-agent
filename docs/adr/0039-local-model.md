# ADR 0039: Optional local Open Responses model

- Status: Accepted
- Amended by [ADR 0041](0041-hatfield-chat.md): the local model is the only model. ChatGPT, its stored choices and the history conversion are removed.
- Date: 2026-12-23
- Amends [0012](0012-configurable-ai-providers.md), [0030](0030-chatgpt-model-selection.md), [0032](0032-revolt-amp-worker-runtime.md) and [0036](0036-direct-pdf-input.md).

## Decision

Configure `LOCAL_MODEL_URL` (server root) and `LOCAL_MODEL_NAME` together. Use Symfony AI's Open Responses bridge without a provider registry. Send `store: false`. Keep existing stored ChatGPT choices and add one stable `local` choice independent of the server alias. It defaults to low reasoning and also supports none, high and xhigh. ChatGPT choices still require a connected account. Preserve the existing request-only history conversion and private owner topic when switching models. Never retry against another provider.

With local inference enabled, PDF extraction always uses the local model at low effort, irrespective of chat settings. Keep the existing schema, validation, and one same-provider correction. Use Poppler via Amp Process to render 150 dpi JPEG pages without blocking the cooperative worker during the subprocess wait. Read the images into memory before removing their private temporary directory. An upload queued for local processing must not switch to ChatGPT if the server is removed. The local model also completes the fields that Jev left open in every import, without reasoning; see [ADR 0021](0021-fixtures-first-jev-import.md).

## Why and consequences

Digital PDF text extraction can lose debit and credit column positions. In one invented 64-row statement without a running balance, direct file input gave seven wrong directions versus zero with page images. Rendering costs memory and time; this does not guarantee accuracy. Review drafts. Jev still receives transaction details and is configured separately.

Map the Docker host gateway for web and worker. Use untraced Amp HTTP with a long idle timeout for local inference, and `Connection: close` for both inference and Jev because plain HTTP/1.1 is affected by the same idle-pool problem as Mercure (#46). Give each Jev request (up to 80 rows, see [ADR 0021](0021-fixtures-first-jev-import.md)) 180 seconds for both idle and total time, rather than limiting the whole import to that duration. Trust the configured server and network: disabling response storage does not control its logs.
