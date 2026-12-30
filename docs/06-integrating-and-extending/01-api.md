# API and MCP server

Scripts, other apps, and AI assistants can list workflows, start runs, and follow them. There are two ways in, and they do the same things:

- **The REST API**, at `/api/v1`, for scripts and other apps.
- **The MCP server**, at `/mcp`, for AI assistants such as Claude that support the [Model Context Protocol](https://modelcontextprotocol.io).

A workflow can also be published as an MCP server of its own, with just the tools you design. See the [MCP server trigger](../02-building-workflows/02-triggers.md#mcp-server).

Both act as you. They can only do what your role allows in each workspace: a Viewer can see runs but not start them, for example. Both also answer with the same JSON.

## Connecting an AI assistant

The MCP server is on unless the install's administrator turned it off with `MCP_SERVER_ENABLED=false` (see [Self-hosting](../05-self-hosting/01-self-hosting.md#settings)). When it's off, **Preferences** has no **MCP servers** page.

1. Open **Preferences → MCP servers** and copy the **MCP server URL**. It's your install's address followed by `/mcp`, such as `https://wag.example.com/mcp`.
2. In the assistant, add it as a custom connector or remote MCP server.
3. The assistant opens a wag.run page asking you to sign in and approve it. Choose **Authorize**.

The assistant then shows up under **Connected apps** on the same page, with what it can do: full access to your workflows and runs, or, if it only signed in to [workflows' own MCP servers](../02-building-workflows/02-triggers.md#mcp-server), their tools only. Choose **Disconnect** to take its access away. An install accepts up to 10 new assistant registrations a minute.

![The wag.run page an AI assistant opens when it connects, asking you to approve it, with the Authorize button](../images/mcp-authorize.png)

![Preferences › MCP servers, with the MCP server URL and its copy button, and Connected apps: Cursor, which can only call the tools of workflows published as MCP servers, and Claude, with full access to your workflows and runs](../images/mcp-servers.png)

The assistant gets these tools:

| Tool | What it does |
|---|---|
| `list-workspaces` | The workspaces you belong to |
| `list-workflows` | A workspace's workflows, with the inputs each one takes |
| `get-workflow` | One workflow, its inputs, and its definition |
| `get-node-catalog` | The node types a workflow in the workspace can use, actions and triggers of imported APIs included, and the settings, outputs, and ports of the ones you name |
| `get-workspace-options` | The workspace's people, authentication settings, and secret names, for node settings to refer to. Never a secret or authentication value. |
| `create-workflow` | Create a workflow from a definition, as an unpublished draft |
| `update-draft` | Replace a workflow's draft |
| `test-draft` | Start a test run of a workflow's draft |
| `start-run` | Start a run of a workflow's published version |
| `list-runs` | A workspace's runs, newest first, optionally for one workflow, one status, a search, or a range of days |
| `get-run` | One run with its input, output, error, the current values of its workflow variables, and every step |
| `cancel-run` | Cancel a run that's queued or still going |

### Building workflows with an assistant

An assistant can build a workflow for you: it reads the node catalog, creates the workflow from a [definition](#workflow-definitions), changes its draft until it's right, and tests it. You need the **Editor** or **Admin** role in the workspace.

- **It brings its own guide.** The server provides a skill, `wag-run-workflow-builder`, that an assistant supporting [skills over MCP](https://modelcontextprotocol.io/extensions/skills/overview) picks up when it connects. It has the assistant ask about your process, write it out as plain steps for you to correct, plan for what can go wrong, and then build and test. It comes with 21 example workflows to start from. Other assistants can read it as a resource.
- **It can't publish.** `create-workflow` and `update-draft` only save a draft. Open the workflow in the [editor](../02-building-workflows/01-editor.md) and choose **Publish** when you're happy with it.
- **It tells you what's wrong.** Both tools answer with the draft's `problems`: what would stop it from being published or tested, the same list the editor shows.
- **It won't overwrite your edits.** `update-draft` takes the `draft_revision` the assistant last read. If you changed the draft in the editor since then, nothing is saved, and the assistant has to get the workflow again.
- **A test run is real.** `test-draft` works like **Test draft** in the editor: it sends the emails and messages and calls the other systems, and its approvals and tasks land in people's inboxes. The assistant is told to say what a test will do and ask you first. It needs the `runs:write` scope when the assistant uses an API token.
- **Authentication settings stay in their workspace.** A definition that names an authentication setting from another workspace has that setting left empty, as with an [import](../02-building-workflows/01-editor.md#export-and-import).

An assistant that can't connect through OAuth can use an [API token](#api-tokens) instead, sent as a bearer token. It's limited to the token's scopes.

## API tokens

Under **Preferences → API tokens**, give the token a name, choose what it may do, and choose **Create token**. Copy the token right away: it's shown only once. Tokens expire after a year, and you can revoke one at any time. Changing or resetting your password revokes all of your tokens and signs out the apps you connected, such as Claude, so you'll need to create new tokens and connect those apps again.

| Scope | What it allows |
|---|---|
| `workflows:read` | List workspaces and workflows, and, through the MCP server, read the node catalog and the workspace's options |
| `workflows:write` | Create workflows and change their drafts, through the MCP server |
| `runs:read` | List runs and see their steps |
| `runs:write` | Start and cancel runs, including calling the tools of workflows published as [MCP servers](../02-building-workflows/02-triggers.md#mcp-server) for **Members of this workspace** |

Send the token in the `Authorization` header:

```bash
curl https://wag.example.com/api/v1/workspaces \
  -H "Authorization: Bearer $WAG_TOKEN" \
  -H "Accept: application/json"
```

![Preferences › API tokens, with the API URL and its copy button, the Create token button, and two tokens with their scopes and expiry](../images/api-tokens.png)

Creating and revoking tokens is recorded in the audit log.

## REST API

Every path below starts with `/api/v1`. A workspace is named by its slug, the part of its address after `/w/`: its name and a short random string, such as `sales-k3x9q2`. Renaming a workspace gives it a new slug. Each person can send up to 120 requests a minute, counting all their tokens and the MCP server together.

| Method and path | What it does | Scope |
|---|---|---|
| `GET /workspaces` | List your workspaces | `workflows:read` |
| `GET /workspaces/{workspace}/workflows` | List a workspace's workflows | `workflows:read` |
| `GET /workspaces/{workspace}/workflows/{id}` | Show a workflow, its inputs, and its definition | `workflows:read` |
| `POST /workspaces/{workspace}/workflows/{id}/runs` | Start a run | `runs:write` |
| `GET /workspaces/{workspace}/runs` | List runs, newest first | `runs:read` |
| `GET /workspaces/{workspace}/runs/{id}` | Show a run, its steps, and its `variables`: the current value of each [workflow variable](../02-building-workflows/01-editor.md#variables), by name | `runs:read` |
| `POST /workspaces/{workspace}/runs/{id}/cancel` | Cancel a run that's queued or in progress | `runs:write` |

### Workflow definitions

A workflow's `definition` is its draft: its nodes, connections, variables, and settings, in the same format as an [exported](../02-building-workflows/01-editor.md#export-and-import) workflow. It never holds secret or credential values. Showing one workflow always includes it. Listing workflows leaves it out unless you add `?include=definition`:

```bash
curl "https://wag.example.com/api/v1/workspaces/ops/workflows?include=definition" \
  -H "Authorization: Bearer $WAG_TOKEN"
```

A workflow's `draft_revision` goes up by one each time its draft changes.

A workflow can call these endpoints itself with the [wag.run nodes](../02-building-workflows/03-actions.md#wagrun), for example to back up every workflow.

### Starting a run

A run starts from the workflow's [Manual trigger](../02-building-workflows/02-triggers.md#manual), which lists the inputs it takes. They're also in the workflow's `inputs`. Send their values under `input`:

```bash
curl -X POST https://wag.example.com/api/v1/workspaces/ops/workflows/$WORKFLOW_ID/runs \
  -H "Authorization: Bearer $WAG_TOKEN" \
  -H "Content-Type: application/json" \
  -d '{"input": {"order_id": 991}}'
```

The answer is `201` with the new run. A workflow without a Manual trigger starts at its first trigger with no input. A workflow whose `enabled` is `false` has been [turned off](../02-building-workflows/01-editor.md#workflow-settings) and can't be started over the API. The run shows **API** as its trigger, and you as the person who started it.

The request returns as soon as the run starts. To follow it, get the run until its `status` is `complete`, `failed`, `cancelled`, or `skipped`. A run that waits for an approval can stay `waiting` for a long time, and a run past the workflow's [runs per minute](../03-running-workflows/01-runs.md#runs-per-minute) starts as `queued`.

### Loops in a run's steps

A step that ran inside a [For loop](../02-building-workflows/03-actions.md#for-loop) has an `iteration`, such as `L12.0`: the first iteration of the loop whose step `id` is 12. A step in a loop inside that one has `L12.0/L15.3`. A step outside every loop has `null`.

The loop's own step has only `count` in its `output`: how many iterations the [For loop](../02-building-workflows/03-actions.md#for-loop) or [While loop](../02-building-workflows/03-actions.md#while-loop) ran. What each iteration produced is in that iteration's steps, so the list holds every output once. To read a loop's results, group the steps by `iteration`.

A run that ends with a loop still has the loop's `results` in the run's own `output`.

### Listing runs

`GET /workspaces/{workspace}/runs` takes these query parameters:

| Parameter | What it does |
|---|---|
| `workflow` | Only runs of this workflow id |
| `status` | Only runs with this status: `queued`, `running`, `waiting`, `complete`, `failed`, `cancelled`, or `skipped` |
| `q` | Only runs whose reference or id matches this, or whose input, output, or error contains it, ignoring case. Up to 200 characters. |
| `from` | Only runs started on or after this day, as `YYYY-MM-DD` in UTC |
| `to` | Only runs started on or before this day, as `YYYY-MM-DD` in UTC |
| `per_page` | Runs per page, 1 to 100. 25 by default. |
| `page` | The page, from 1 |

The answer has the runs under `data`, and the page details under `meta` and `links`.

### Errors

| Status | When |
|---|---|
| `401` | The token is missing, expired, or revoked |
| `403` | The token doesn't have the scope, your role in the workspace doesn't allow it, or your account is deactivated |
| `404` | The workspace, workflow, or run doesn't exist, or you can't see it |
| `422` | The input doesn't match the workflow's inputs, the workflow is disabled or isn't published, or a filter is invalid. `errors` says which field. |
| `429` | Too many requests |

Each error has a `message`.
