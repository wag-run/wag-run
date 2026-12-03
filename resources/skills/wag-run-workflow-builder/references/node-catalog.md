# Node catalog

The catalog is not in this file. It lives in the person's workspace, and you get it with the `get-node-catalog` tool: the blocks differ from one workspace to the next (an admin can turn packages of blocks on and off, and add their own), and their settings change between versions. This file says how to ask for it and how to read the answer.

## Contents
- Getting the catalog
- Reading a block's entry
- What goes in each kind of setting
- What the catalog doesn't say

## Getting the catalog

1. **List everything, once.** Call `get-node-catalog` with only the `workspace`. You get a short entry for every block: `type` (what goes in a node's `"type"`), `label` (its name in the editor, to use with the person), `description`, `kind` (`trigger` or `action`) and `group` (where it sits in the palette). Use this list to match the steps of the story to blocks, and to see which other apps the workspace has blocks for. A type that starts with `api.` is one action or trigger of an API the organization imported, such as `api.helpdesk.create_ticket`: prefer it to a hand-written **HTTP call** to the same system.
2. **Get the full entry of every block you'll use.** Call it again with `types`, such as `["core.form_trigger", "core.approval", "core.send_email"]`. Ask for all of them in one call. Write a block's settings only from its full entry.

If a block you expected isn't in the list, the workspace doesn't have it. Say so, and suggest the closest thing it does have, or that an admin turn the package on.

## Reading a block's entry

- **`inputs`** are its settings: each goes in the node's `config` under its `name`.
  - `required`: the draft has a problem until it's filled.
  - `default`: what it is when left out.
  - `templated`: whether it can hold `{{ }}`. A setting that isn't templated takes a fixed value only.
  - `options`: for a `select`, the allowed values (the keys, not the labels).
  - `visible_when`: the setting only applies while another setting has one of these values. Leave it out otherwise.
  - `fields`: for a `list`, the settings of each item.
  - `description`: read it. It often says what shape the value takes.
- **`outputs`** are what later steps can read: `nodes.<node id>.output.<name>`, and `children` go one level further (`...output.body.id`). A trigger's outputs are read as `trigger.<name>` instead.
- **`ports`** are the names connections leave from, for an edge's `source_port`. Most blocks have just `main`.
- **`has_error_port`**: whether the block can have an `error` output (see below).
- **`joins_branches`**: the block waits for every branch connected into it before it runs.

## What goes in each kind of setting

| Setting `type` | What to write |
|---|---|
| `text`, `textarea` | Text, with `{{ }}` if `templated` |
| `number`, `boolean` | A number, or `true`/`false` |
| `select` | One of the keys of `options` |
| `users`, `user` | A list of member ids, or one member id, from `get-workspace-options`. Never `{{ }}`: people can't be chosen from data. |
| `credential` | The id of a connected account from `get-workspace-options`, whose `type` is one of the setting's `credential_types`. Empty in a file to share. |
| `secret` | A secret's key from `get-workspace-options`, such as `"HELPDESK_WEBHOOK_TOKEN"`. Never the value. |
| `key_value` | A JSON object, such as headers: `{"Accept": "application/json"}` |
| `list` | A list of objects, each with the item settings in `fields` |
| `schema` | A list of `{"name", "type", "description", "required"}`, for structured AI output |
| `variable` | The name of a variable declared in the graph's `variables` |
| `workflow` | The id of another workflow, from `list-workflows` |
| `store_entry` | The name of a data store entry that already exists in the workspace. No tool lists these: ask the person. |
| `cron`, `timezone` | A five-part cron expression; a time zone name such as `Europe/London` |
| `mcp_tool` | The name of a tool on the MCP server the node's `server_url` names, such as `"search_issues"`. No tool lists a server's tools: ask the person, or leave it for them to pick with **Load tools** in the editor. |
| `json` | A JSON object as text, with `{{ }}` inside it if `templated`, such as `"{\"query\": \"{{ trigger.values.query }}\"}"` |

## What the catalog doesn't say

- **Retries and the error output are on the node, not in `config`.** Any action whose `has_error_port` is true can have `"retry": {"max_retries": n, "backoff_seconds": s}` (each retry waits twice as long as the one before) and `"error_path": true`, which adds an `error` port. Steps reached through `error` can read `error.message` and `error.attempt`. For an approval or a task, `error` is where a timeout goes.
- **Some ports come from the settings.** A Switch lists only `default`: each case adds `case_1`, `case_2`, and so on, in order. If a connection's port is wrong, the draft's problems say so.
- **Triggers** have no incoming connections. A workflow can have more than one; `execution.trigger.type` says which one fired.
- **Form fields** (a form or manual trigger's `fields`, a task's `fields`) look like `[{"name": "key", "label": "Label", "type": "text", "required": true}]`. A `select` also has `"options": {"value": "Label"}`. What was entered is read as `trigger.values.<name>`, or `nodes.<task id>.output.values.<name>`.
- **People** named in an approval, task or notification need an active account and a role in the workspace. Guest is enough.
- **Conditions** (Conditional logic, Filter, While loop) must be exactly one `{{ }}`.
- **A loop's results** are keyed by node id for each pass: `column(column(column(nodes.each.output.results, 'line'), 'output'), 'value')` gives the value of the `line` step from every pass.
- **A block's `description` is one line.** When it doesn't settle how a block behaves, find the closest workflow in `examples.md` and read how that file uses it, then prove it with a test run.
