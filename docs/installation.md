---
title: Installation
nav_order: 3
description: Install the plugin from a release archive and generate a personal MCP token.
---

# Installation

1. Download `AdvancedModelContextProtocol-<version>.zip` from [Releases](https://github.com/alejivo/advanced-kanboard-mcp/releases). The archive contains an `AdvancedModelContextProtocol` directory. Extract that directory into your Kanboard `plugins/` folder. If `plugins/ModelContextProtocol` is already there, follow the [upgrade](#upgrade-from-modelcontextprotocol) steps first.
2. Sign in to Kanboard as an administrator. Open **Settings → Plugins** and enable the MCP plugin.
3. Open **Settings → Integrations** (admins) or your user profile **→ Integrations** (every user). Click **Autogenerar**, or **Generate Token** the first time.
4. Copy the MCP configuration. The token is shown once. Copy the **Authorization header** client block: the server URL without a token, plus `headers.Authorization: Bearer …`. A URL that embeds `&token=` is also shown for older clients. Prefer the header.

{: .note }
Each user generates their own token. An administrator looking at another user's profile does not see that user's token.

The next step is [connecting a client]({% link clients.md %}). After the client connects, use the [endpoint gateway]({% link gateway.md %}) to choose which tools that token may call.

## Upgrade from ModelContextProtocol

Remove `plugins/ModelContextProtocol` before you extract this release. Kanboard loads every directory in `plugins/`, so the old copy stays active beside this one.

Point each saved client at the new handler:

`/?controller=AdvancedModelContextProtocolController&action=handle&plugin=AdvancedModelContextProtocol`

The integrations page builds that URL after you generate a token.

## Watch the integrations page

<video class="docs-video" controls playsinline preload="metadata">
  <source src="{{ '/assets/videos/interface.webm' | relative_url }}" type="video/webm">
</video>

The same recording is on the [videos]({% link videos.md %}) page, with the token and gateway walkthroughs.
