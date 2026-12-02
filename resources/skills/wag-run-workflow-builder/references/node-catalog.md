# Node catalog

A map of the usual node types, to find your way. **Get the block's full entry from `get-node-catalog` before relying on a setting**: this list goes out of date, and a workspace can have blocks it doesn't show, or lack ones it does (the GitHub and Google blocks come from a package an admin turns on). Field types worth knowing: `USER`/`USERS` (user IDs, not templated), `CREDENTIAL` (an authentication setting's UUID; leave empty in templates), `SECRET` (a secret's key, such as `"HELPDESK_WEBHOOK_TOKEN"`), `KEY_VALUE` (a JSON object), `LIST` (a list of objects).

Every action node can have `"retry": {"max_retries": n, "backoff_seconds": s}` (each retry waits twice as long as the one before) and `"error_path": true`, which adds an `error` output port. Nodes reached through `error` can read `error.message` and `error.attempt`.

## Contents
- Triggers
- People
- Logic and data
- Messaging
- External calls and files
- Integrations
- Other

## Triggers

| Type | Key settings | Data under `trigger` |
|---|---|---|
| `core.manual_trigger` | `fields`: inputs to ask for (form-field list) | `trigger.values.<key>` |
| `core.form_trigger` | `title`*, `description`, `fields`* (form-field list), `access`* `public` or `members`, `success_message` | `trigger.values.<key>` |
| `core.webhook_trigger` | `method`* `POST`/`GET`/`PUT`/`ANY`, `verification`* `none`/`token`/`signature`/`ip`, `secret` (secret key, for token or signature), `header` (defaults `X-Webhook-Token` / `X-Signature`), `allowed_ips` | `trigger.body`, `trigger.query`, `trigger.headers` (lowercase names) |
| `core.schedule_trigger` | `mode`* `interval` or `cron`, `interval_minutes`, `cron` (5 fields), `timezone` | `trigger.scheduled_at` |
| `github.new_release` | `credential`* (GitHub), `repository`* `owner/name`, `include_prereleases`, `listen` `poll`/`webhook`, `poll_minutes` | `trigger.tag`, `name`, `body`, `url`, `prerelease`, `author`, `published_at`, `repository` |
| `github.new_tag`, `github.workflow_run_failed` | as above | see the catalog |

A trigger has no incoming edges; a workflow can have more than one (`execution.trigger.type` says which fired).

**Form-field list** (form trigger, manual trigger, task): `[{"name": "key", "label": "Label", "type": "text", "required": true, "options": {"value": "Label"}}]`. Types: `text`, `textarea`, `number`, `email`, `date`, `checkbox`, `select` (with `options` as an object), `file`.

## People

| Type | Settings | Ports | Outputs |
|---|---|---|---|
| `core.approval` | `approvers`* (user IDs), `required_approvals`* (default 1), `title`*, `message`, `timeout_hours` (48) | `approved`, `rejected`, `error` (timeout) | `decision`, `comment`, `responded_by`, `responded_by_name`, `approvals`, `rejections`, `responses` |
| `core.task` | `assignee`* (one user ID), `title`*, `instructions`, `fields` (form-field list), `timeout_hours` (48) | `main`, `error` (timeout) | `values.<key>`, `responded_by`, `responded_by_name` |

Approvers and assignees need an active account and a role in the workspace (Guest is enough). A timed-out request fails the step; connect `error` to handle it.

## Logic and data

| Type | Settings | Ports | Outputs |
|---|---|---|---|
| `core.conditional` | `condition`*: exactly one placeholder | `true`, `false` | |
| `core.switch` | `value`*, `cases`* `[{"value": "x"}, ...]`, `ignore_case` | `case_1`...`case_n`, `default` | |
| `core.for_loop` | `items`*: one placeholder for a list | `item` (runs per item, `item`, `loop.index`, `loop.count`), `done` | `count`, `results` (per item, keyed by node id), `last` |
| `core.while_loop` | `condition`*, `check_after`, `max_passes`* | `pass`, `done` | `results`, `last`; inside: `loop.index`, `loop.previous` |
| `core.filter` | `items`* (one placeholder), `condition`* (one placeholder, `item`, `index`) | `main` | `items`, `count`, `removed` |
| `core.compose` | `template`, `parse_json` | `main` | `value` |
| `core.merge` | none: waits for every incoming branch | `main` (no error port) | `branches` |
| `core.wait` | `mode` `duration` (`amount`, templated; `unit` seconds/minutes/hours/days) or `until` (`until`, templated date) | `main` | |
| `core.variable_update` | `variable`*, `operation`* `set`/`append` (string or array)/`increment` (number), `value`, `amount` | `main` | |
| `core.store_update` | `entry`* (a data store entry that must exist in the workspace), `item_key`, `operation`, `value`, `amount` | `main` | |
| `core.terminate` | `status`* `complete`/`failed`/`cancelled`, `output` | none | |
| `core.run_workflow` | `workflow`* (a workflow ID), `mode`, `input` (key-value) | `main` | `results` or `execution_id`/`status` |

Reading results after a loop: `column(column(column(nodes.each.output.results, 'line'), 'output'), 'value')` gives every `line` Compose's value.

## Messaging

| Type | Settings | Outputs |
|---|---|---|
| `core.send_email` | `to`*, `cc`, `bcc`, `reply_to`, `subject`*, `format` text/html, `body`*, `attachments`, `credential` (SMTP; empty uses the app's mail) | `to`, `subject`, `message_id` |
| `core.send_notification` | `recipients`* (user IDs), `title`*, `message`, `link` | `recipients`, `count` |
| `core.chat_message` | `credential`* (chat webhook: Slack, Teams, ...), `message`* | `service`, `status` |

## External calls and files

| Type | Settings | Outputs |
|---|---|---|
| `core.http_request` | `method`*, `url`*, `credential` (HTTP basic or API token), `query`, `headers` (key-value), `body_type` none/json/form/raw/file, `body`, `form`, `file`, `timeout` (30), `follow_redirects`, `fail_on_error` (true), `save_as_file`, `allow_insecure` | `status`, `ok`, `headers`, `body` (decoded JSON or text), `file` |
| `core.s3_upload` | `credential`* (S3), `bucket`*, `key`*, `content`*, `content_type`, `storage_class` | `bucket`, `key`, `url`, `size` |
| `core.create_file` | `name`*, `content`, `encoding`, `content_type` | the file |
| `core.llm` | `credential`* (AI provider), `model`*, `system`, `prompt`*, `attachments`, `output`* `text`/`structured`, `schema` `[{"name", "type": string/number/integer/boolean/array, "description", "required"}]`, `timeout` (120) | `text`, or `data.<field>`; `usage` |

With `fail_on_error: false`, an HTTP call answering 5xx doesn't fail the step; branch on `ok` or `status` instead (good for health checks). Connection failures still fail it.

## Integrations

| Type | Notes |
|---|---|
| `google.append_sheet_row` | `credential`* (Google), `spreadsheet`* (URL or id), `sheet`* (Sheet1), `values`* `[{"value": "..."}]`. Outputs `range`, `rows` |
| `github.add_comment`, `github.create_issue`, `github.create_release`, `github.run_actions_workflow` | GitHub connection credential; see each class |
| `wag_run.list_workspaces`, `wag_run.list_workflows` (`workspace`*, `include_definitions`), `wag_run.get_workflow` | `credential`* (a wag.run API token). Outputs `workspaces`/`count`; `workflows`/`count`/`workspace` |
| `investbrain.*` | Investbrain portfolio actions and the `investbrain.new_transaction` trigger |

## Other

`core.note`: `text` (markdown), `color` (preset or hex), `opacity`. Not connectable.
