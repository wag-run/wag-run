# Workspaces

A workspace holds a team's workflows and runs, the people who work on them, and the values and sign-in details those workflows share. Each workspace is separate: a workflow can only use the data store, secrets, and credentials of its own workspace, and can only start workflows in its own workspace.

Switch workspaces with the menu at the top of the sidebar. If you're in more than one organization, the menu groups workspaces by organization, and opening one moves you into its organization. Organization admins create, rename, and delete workspaces. See [Organization administration](02-administration.md#workspaces).

## Overview

**Overview** is the workspace's home page. It shows its workflows, the approvals and tasks waiting on you in this workspace, and shortcuts to its data store, secrets, credentials, and members.

## Members and roles

**Settings → Members** lists who can use the workspace and their role. Organization admins aren't listed, because they act as Admin in every workspace.

| | Guest | Viewer | Editor | Admin |
|---|:-:|:-:|:-:|:-:|
| Answer approvals and tasks sent to them | ✓ | ✓ | ✓ | ✓ |
| See workflows, runs, and members | | ✓ | ✓ | ✓ |
| See the data store's entries and their values | | ✓ | ✓ | ✓ |
| See the names of secrets and credentials | | ✓ | ✓ | ✓ |
| Build, publish, test, and run workflows, and cancel runs | | | ✓ | ✓ |
| Add, change, and delete data store entries | | | ✓ | ✓ |
| Manage members, secrets, and credentials | | | | ✓ |
| Reveal secret values | | | | ✓ |
| Change workspace settings and read the audit log | | | | ✓ |

**Guest** is the role for people outside the team who only need to answer requests, such as a manager who approves refunds.

### Adding people

Under **Add or invite by email**, enter an email address, choose a role, and click **Add**.

- If the person is already in your organization and has confirmed their email address, they're added straight away.
- If not, including someone whose account hasn't confirmed its email address, they're emailed an invitation to join, creating an account if they don't have one. Invitations expire after 7 days. Until then, they're listed under **Pending invitations**, where you can **Revoke** them.

To change someone's role, pick a new one next to their name. To take away their access, click **Remove**. Removing someone from a workspace doesn't delete their account.

![The Members page with several people and their roles, the Add or invite by email form with its role picker, and an invitation under Pending invitations with Revoke](../images/workspace-members.png)

## Data store

The data store keeps typed values for the whole workspace between runs. Use it for settings people type in, such as a base URL or a threshold, and for data workflows write, such as the time of the last fetch, tickets already handled, or a count of failures in a row.

For a value that only matters during one run, such as a running total, use a [workflow variable](../02-building-workflows/01-editor.md#variables) instead.

Each value lives in an **entry** that you declare on the **Data store** page. Workflows read an entry with a placeholder and change it with the [Update data store](../02-building-workflows/03-actions.md#update-data-store) node:

```text
{{ store.api_base_url }}/orders/{{ trigger.order_id }}
```

![The Data store page with entries of several types, one marked Read-only, one collection showing its item count, and how many values the workspace has used](../images/data-store.png)

### Adding an entry

Click **Add entry** and give it:

- A **Name** of up to 100 letters, numbers, and underscores that doesn't start with a number. It's what comes after `store.` in a placeholder.
- A **Type**: String, Number, Boolean, Object, Array, or Date & time.
- What it **Holds**: a single value, or a collection.
- Its **Current value**, for a single value. Left empty, it starts as empty text, 0, false, an empty object or array, or no date. An Object or an Array is written as JSON, in an editor that underlines what isn't valid as you type; **Format** indents it.
- An optional **Description**.

The name, type, and whether it's a collection can't change once the entry is created. To change them, delete the entry and add it again.

A **collection** holds many values of its type under **item keys** that come from data, such as a ticket ID or a customer's name. A Boolean collection can record the tickets you've already handled, and a Number collection is a set of counters, such as failures per customer. Read one item by its key:

```text
{{ store.seen_tickets[trigger.body.id] }}
```

An item nobody has saved yet reads as empty. `{{ store.seen_tickets }}` on its own is the whole collection as an object, for helpers such as `keys()` and `length()`. Click the item count on the page to browse, search, add, edit, and delete a collection's items.

### Values and types

A value has to fit its entry's type. Where the conversion is exact, it happens for you, on the page and in workflows:

| Given | Becomes |
|---|---|
| The text `42` or `1.5` | A Number |
| The text `true` or `false` | A Boolean |
| ISO 8601 text, such as `2026-01-31T09:00:00Z` | A Date & time |
| JSON text, such as `{"a": 1}` or `[1, 2]` | An Object or an Array |
| A number or a boolean | A String |

Anything else is refused: the page shows why, and a workflow step fails.

### Read-only entries

Turn on **Read-only** for an entry that workflows should read but never change, such as an API base URL. An Update data store node that targets it can't be published, and a step that tries fails. People can still edit a read-only entry here.

### Who can do what

Everyone in the workspace except Guests sees every entry's name, type, and value. Editors and Admins add entries, edit values and items, switch **Read-only**, and delete. Changes people make here go in the [audit log](#audit-log); changes workflows make don't, but each one shows in its run as an Update data store step.

Changing a value affects every run from then on, without republishing. Deleting an entry deletes everything saved in it. A workflow that reads a deleted entry gets an empty value, a step that updates it fails, and the workflow can't be published again until the reference is fixed.

### Limits

A value or collection item can be up to 64 KB once saved as JSON, and a workspace can hold 100,000 values, collection items included. The page shows how many are used. An entry stays until someone deletes it.

Values aren't secret: they show here, to everyone who can open the workspace, and in the step inputs and outputs of runs. Use a [secret](#secrets) for anything sensitive.

## Secrets

Secrets are for sensitive values, such as tokens, passwords, and signing keys. They're encrypted where they're stored, and wherever a secret's value would show in a run's step input or output, it's masked.

Read one in a placeholder as `{{ secrets.<key> }}`, for example in an HTTP call header:

```text
Authorization: Bearer {{ secrets.billing_api_token }}
```

Webhook triggers also use secrets for their [shared token or signing secret](../02-building-workflows/02-triggers.md#verifying-requests).

Admins add and edit secrets. When editing, leave the value empty to keep the current one. Viewers and Editors see only secret names, so they can tell which secrets a workflow uses. Admins can reveal a secret's value, and each reveal is recorded in the audit log.

If you delete a secret, workflows that use it fail until it's replaced.

## Credentials

Credentials are reusable sign-in details for other systems. Nodes pick them from a list instead of you typing credentials into each one, and their secret fields are encrypted and masked like secrets.

Click **Add credential**, choose a **Type**, and give it a **Description**, such as `Billing API token`. Nodes list settings by their description, so each one in a workspace must be different.

| Type | Used by | Fields |
|---|---|---|
| **HTTP Basic** | HTTP call, MCP tool call, New item in a feed or list trigger, imported API actions | **Username** and **Password** |
| **API token** | HTTP call, MCP tool call, New item in a feed or list trigger, imported API actions | **Header name** (defaults to `Authorization`), **Value prefix** (defaults to `Bearer`; leave it empty to send the token alone) and **Token** |
| **AI provider key** | LLM call | **Provider**, **API key** (not needed for a local Ollama server), and **Base URL** (optional, but needed for an OpenAI-compatible endpoint) |
| **Search API key** | Web search | **API key**, from Perplexity, Brave Search, or Tavily. DuckDuckGo needs none. |
| **SMTP server** | Send email | **Host**, **Port**, **Encryption**, **Username**, **Password**, **From address**, and **From name**. Lets a workspace send email through its own server instead of the organization's. |
| **Chat webhook** | Chat message | **Service** (Slack or Mattermost, Microsoft Teams, Discord, or Google Chat) and **Webhook URL**. See [Chat webhooks](../02-building-workflows/03-actions.md#setting-up-a-chat-webhook) for getting one from each app. |
| **S3-compatible storage** | Upload to S3, Download from S3, List S3 files, Delete from S3, New file in S3 bucket trigger | **Access key ID**, **Secret access key**, **Region** (defaults to `us-east-1`; Cloudflare R2 uses `auto`), **Endpoint** (leave empty for Amazon S3), and **Address style**: **Virtual-hosted** (the default, usual for Amazon S3) or **Path-style** (usual for MinIO) |
| **wag.run API token** | wag.run nodes | **Address** (leave empty for this install) and **Token**: a wag.run [API token](../06-integrating-and-extending/01-api.md#api-tokens) with the `workflows:read` scope |
| **OAuth 2.0** | MCP tool call, imported API actions | **Authorization URL**, **Token URL**, **Client ID**, **Client secret**, and **Scopes**, from the OAuth app you registered with the provider |
| **MCP server (OAuth)** | MCP tool call | **Server URL**, and optionally **Scopes**, **Client ID**, and **Client secret**. See [MCP servers](#mcp-servers). |

[Node packages](02-administration.md#custom-nodes) can add credential types of their own, such as GitHub's and Google's, documented with their package.

The **Used by** column shows how many of the workspace's workflows use each credential, in their draft or their published version. Hover over the count to see which workflows, and click one to open it. A credential no workflow uses is marked **Unused**, so you know it's safe to delete.

![The Credentials page with several credentials of different types, the Used by count on one hovered to show which workflows use it, one marked Unused, and the Add credential button](../images/credentials.png)

### Connecting an account

OAuth 2.0 and MCP server (OAuth) settings, and some credential types from node packages, such as GitHub's and Google's, connect to an account instead of holding a password.

A type whose app the install has set up, such as GitHub or Google, is connected with a **Connect** button, from either place:

- **On this page:** choose **Add credential**, pick the type, and choose **Connect**. You come back here with the new account listed.
- **From a node:** in the editor, select a node that uses it and choose **Connect** under its account field. You come back to the same node with the new account filled in.

Either way, you approve the connection at the provider, and wag.run describes the setting by the account, such as `GitHub (octocat)`. On this page you can then **Reconnect** it (to connect a different account, or after access was revoked at the provider), change its description, or delete it. Only workspace admins can connect accounts; on a node, others see a note asking them to ask an admin. If the install's OAuth app isn't set up yet, the form and the node say which settings to add instead of showing the button.

**OAuth 2.0** settings are added under **Add credential**, with the provider's app details. When you save one, wag.run sends you to the provider to approve the connection, then back to **Credentials**, where the setting shows the account it's connected as.

The connection acts as the account that approved it, so use an account with access to everything the workflows need, such as a bot account. wag.run refreshes the access token on its own when the provider gives it a refresh token, as Google does. An MCP tool call that uses one of these settings sends its access token as a bearer token.

For GitHub and Google, an administrator sets up the install's OAuth apps (see [Connecting GitHub and Google](../05-self-hosting/01-self-hosting.md#connecting-github-and-google)), and their package's docs cover the rest. For an OAuth 2.0 setting, register an app with the provider using the **Callback URL** shown in the form. Its token URL follows the same [internal-address rules](#workspace-settings) as an HTTP call.

### MCP servers

An **MCP server (OAuth)** setting signs in to a remote MCP server for [MCP tool call](../02-building-workflows/03-actions.md#mcp-tool-call) nodes, the way the MCP specification describes. Most servers need only the **Server URL**, such as `https://mcp.example.com/mcp`. When you save it, wag.run:

1. Asks the server where to sign in.
2. Registers itself there as an app, unless the setting has a **Client ID**.
3. Sends you to approve the connection, then back to **Credentials**.

Leave **Scopes** empty to ask for the ones the server suggests. Fill in a **Client ID** and **Client secret** only for a server that doesn't register apps automatically: the error after saving says so. Register its app with the **Callback URL** shown in the form.

The access token is only sent to the setting's own server. An MCP tool call node whose **Server URL** is on another host, or an HTTP call to another host, fails instead of sending it. Like an HTTP call, a server on an internal address needs the [internal-address allowlist](#workspace-settings).

Servers that take an API key instead, sent as a header, use an **API token** setting.

## Workspace settings

Admins can change these under **Settings → General**:

- **Run log retention**: how long this workspace's run logs are kept. Turn on **Use a workspace-specific retention period** to set your own number of days. Otherwise, the organization default applies. A workflow can override this too. See [How long runs are kept](../03-running-workflows/01-runs.md#how-long-runs-are-kept).
- **Internal-address allowlist**: by default, HTTP call nodes can't reach private, loopback, or link-local addresses, so a workflow can't be used to probe your internal network. List the internal hosts this workspace's workflows may call, one per line: a hostname, a wildcard such as `*.corp.internal`, an IP address, or a CIDR range such as `10.0.0.0/8`. Cloud metadata addresses, such as `169.254.169.254`, stay blocked even if an entry covers them. The hosted version of wag.run has no allowlist: workflows there never reach internal addresses, and this setting isn't shown.

## Audit log

**Audit log** lists changes to this workspace: workflows created, imported, published, rolled back, or deleted; paths added to or removed from a node's [masking](../02-building-workflows/01-editor.md#masking); data store entries and items added, changed, or deleted by people; secrets and credentials created, changed, deleted, connected, or revealed; delegated access added, changed, deleted, or used by a run; members added, removed, or given a new role; invitations; and approvals and tasks answered from their email. Each entry shows who did it and when.

Admins can read it. The dropdown at the top switches between the workspaces whose log you can read, and the action filter narrows entries by type. Organization admins also see **Org-wide**: every entry in the organization, including those that belong to no workspace, such as sign-ins (with how each person signed in), users promoted, demoted, deactivated, or reactivated, sign-in providers, organization settings, and deleted workspaces.

![The workspace Audit log with entries such as a workflow published, a secret revealed, and a member added, with the workspace dropdown and the action filter at the top](../images/audit-log.png)
