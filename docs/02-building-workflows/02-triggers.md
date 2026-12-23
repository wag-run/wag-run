# Triggers

A trigger is the node a workflow starts from. It decides how runs begin and what data they start with. That data is available to every later node as `trigger`.

Triggers only fire for the **published** version. Webhook and form addresses, and schedules, are set up when you publish and updated each time you publish again. To try a trigger's data before publishing, use [Test draft](../03-running-workflows/01-runs.md#test-runs) and give it sample data.

A workflow can have more than one trigger, for example a **Webhook** for another system and a **Manual** trigger for people. It can have at most one [MCP server](#mcp-server) trigger. Each run starts from the trigger that fired. A run started from another workflow starts from the first trigger.

**New item in a feed or list** starts a run for each new item in an RSS or Atom feed, or in a JSON API's list. **New file in S3 bucket** starts a run for each file uploaded to a bucket. An API imported from an OpenAPI file can add triggers too, each starting a run for every new item in one of its lists. See [Triggers from list actions](../06-integrating-and-extending/02-importing-apis.md#triggers-from-list-actions).

## Manual

Someone starts the run from inside wag.run, with **Run** in the editor. A new workflow's Manual trigger is named **Run manually**. Starting a run needs the **Editor** or **Admin** role.

**Inputs to ask for** lists the fields the person fills in before the run starts. For each input, set:

| Setting | What it does |
|---|---|
| **Key** | The name later nodes use, as in `trigger.values.amount`. Letters, numbers, and underscores. |
| **Label** | What the person sees |
| **Type** | **Text**, **Long text**, **Number**, **Email**, **Date**, **Checkbox**, **Choice**, or **File upload** |
| **Required** | Whether it must be filled in |
| **Choices** | For a **Choice** input, the options, one per line as `value=Label` |

A **File upload** input gives the run a [file](04-data-and-placeholders.md#files).

The values are under `trigger.values`, as a form's answers are: an input with the key `amount` is `{{ trigger.values.amount }}`. Numbers arrive as numbers and checkboxes as true or false.

A manual trigger with no inputs starts the run straight away.

When another workflow starts this one with [Trigger other workflow](03-actions.md#trigger-other-workflow) and this is the workflow's first trigger, it must give every **Required** input under its key. A run missing one fails before its first step, with a message naming the missing inputs, and the step that started it fails too.

## Webhook

Another system starts the run by sending an HTTP request to the workflow's own address. After you publish, select the trigger and copy its **Webhook URL** from the [settings panel](01-editor.md#configuring-a-node). It looks like:

```text
https://wag.example.com/hooks/9f2c…
```

![A published workflow's Webhook trigger selected, with the Webhook URL and its copy button under Reference its data as, and the Method, Verify requests by, and Respond settings](../images/webhook-trigger.png)

### Settings

| Setting | What it does |
|---|---|
| **Method** | The HTTP method to accept: **POST** (the default), **GET**, **PUT**, or **Any method** |
| **Verify requests by** | How to check that a request really comes from the sender you expect. See below. |
| **Token or signing secret** | For token, signature, and Slack checks: a [secret](../04-administration/01-workspaces.md#secrets) from this workspace |
| **Header** | For token and signature checks: which header holds the token or signature. Defaults to `X-Webhook-Token` or `X-Signature`. |
| **Allowed IPs** | For an IP allowlist: one IP address or CIDR range per line, such as `203.0.113.7` or `10.0.0.0/8` |
| **Respond** | **Immediately** (the default) answers `202` as soon as the run starts. **Using a Respond to webhook node** holds the request until a [Respond to webhook](03-actions.md#respond-to-webhook) node answers it, for up to 30 seconds. See [Waiting for the workflow's response](#waiting-for-the-workflows-response). |

### Verifying requests

- **Nothing (the URL is the secret)**: any request to the address starts a run. The address is long and random, but anyone who learns it can use it.
- **Shared token**: the sender includes the secret's value in the header, or as a `token` query parameter.

  ```bash
  curl -X POST https://wag.example.com/hooks/9f2c… \
    -H "X-Webhook-Token: $TOKEN" \
    -H "Content-Type: application/json" \
    -d '{"order_id": 1042, "status": "shipped"}'
  ```

- **HMAC-SHA256 signature**: the sender signs the raw request body with the secret and sends the signature, in hex, in the header. A `sha256=` prefix is allowed, as GitHub and others send it.
- **Slack signing secret**: checks Slack's [request signature](https://api.slack.com/authentication/verifying-requests-from-slack). Save the app's **Signing Secret** (under **Basic Information** in your Slack app's settings) as a workspace secret and choose it. Slack signs the timestamp and the body together; a request whose `X-Slack-Request-Timestamp` is more than 5 minutes from now is refused, so a captured request can't be replayed. When you set the address as an Events API **Request URL**, Slack sends a `url_verification` challenge first; the trigger answers it without starting a run.
- **IP allowlist**: only requests from the listed addresses are accepted.

To handle a Slack slash command, choose **Slack signing secret**, set **Respond** to **Using a Respond to webhook node**, and put a [Respond to webhook](03-actions.md#respond-to-webhook) node early in the workflow: Slack expects an answer within 3 seconds. The command's fields, such as `{{ trigger.body.text }}` and `{{ trigger.body.response_url }}`, are under `trigger.body`.

### What the sender gets back

| Response | When |
|---|---|
| `202` with `{"execution_id": "…", "status": "running"}` | The run was accepted. The status is `skipped` instead if the workflow runs one at a time and another run was going, or `queued` if the workflow has started as many [runs that minute](../03-running-workflows/01-runs.md#runs-per-minute) as it may. With **Respond** set to **Using a Respond to webhook node**, the `202` comes only if the workflow doesn't answer in time; a queued run answers at once. |
| What the workflow sets | **Respond** is set to **Using a Respond to webhook node** and a Respond to webhook node answered in time |
| `200` or `500` with `{"execution_id": "…", "status": "complete"}` | **Respond** is set to **Using a Respond to webhook node**, and the run ended before any Respond to webhook node answered: `200` if it completed, `500` if it failed or was cancelled |
| `403` | The request failed verification |
| `404` | The address doesn't exist, or the workflow has no published version |
| `405` | The request used a method the trigger doesn't accept |
| `409` | The workflow is [disabled](01-editor.md#workflow-settings). No run is recorded. |
| `413` | A file sent with the request is larger than the file limit, 50 MB by default (see `WORKFLOW_FILES_MAX_MB`). No run is recorded. |
| `429` | Too many requests: each caller can send up to 120 webhook requests a minute, and each workflow can have only 1,000 runs queued behind its [runs per minute](../03-running-workflows/01-runs.md#runs-per-minute). A run refused for a full queue is still recorded, as **Cancelled**. |

### Waiting for the workflow's response

By default the webhook answers as soon as the run starts. Set **Respond** to **Using a Respond to webhook node** to let the workflow choose the answer instead, with a [Respond to webhook](03-actions.md#respond-to-webhook) node. This makes a workflow work as a small API, a slash-command handler, or a form processor that replies with a result.

The request is held until the first of these:

- A Respond to webhook node runs. The caller gets its status code, headers, and body, and the run carries on with the steps after it.
- The run ends. The caller gets `200` or `500` with only the run's id and status, never its output.
- 30 seconds pass. The caller gets the usual `202` and the run carries on. A Respond to webhook node that runs later sends nothing.

The steps run on the app's queue workers, which check for new work once a second, so a Respond to webhook node right after the trigger answers in about a second.

If the run is waiting only on people (an [Approval](03-actions.md#approval) or a [Task](03-actions.md#task)), or on a [Wait](03-actions.md#wait) that ends after the 30 seconds, the caller gets the `202` at once instead of being held.

Each held request keeps one of the app's web workers busy. Only 8 can be held at once by default; past that, callers get the `202` straight away. Self-hosters can change this with `WEBHOOK_MAX_WAITING` (see [Settings](../05-self-hosting/01-self-hosting.md#settings)).

Every answer a workflow sets is sent with `Content-Security-Policy: sandbox` and `X-Content-Type-Options: nosniff`, because hook addresses share the app's address. An HTML answer can still be shown, but it can't run scripts as the app.

### What the run receives

| Placeholder | What it holds |
|---|---|
| `trigger.body` | The request body: decoded JSON, form fields, or else the raw text |
| `trigger.query` | Query string parameters |
| `trigger.headers` | Request headers, by lowercase name. Cookies and the `Authorization`, `X-Webhook-Token`, `X-Signature`, and `X-Slack-Signature` headers are left out. A header you name in **Header** is not. |
| `trigger.method` | The HTTP method |
| `trigger.ip` | The caller's IP address |
| `trigger.files` | Files sent with the request, by field name, such as `{{ trigger.files.report }}`. A field sent more than once is a list. See [Files](04-data-and-placeholders.md#files). |

For the example request above, `{{ trigger.body.order_id }}` is `1042`.

## Schedule

The run starts on a timetable.

| Setting | What it does |
|---|---|
| **Run** | **Every N minutes**, or **On a cron schedule** |
| **Every (minutes)** | For an interval: how many minutes between runs. Defaults to 60. |
| **Cron expression** | For a cron schedule: when to run, such as `0 9 * * 1-5` for 9:00 on weekdays. **Presets** fills in a common schedule. |
| **Time zone** | For a cron schedule: the time zone the expression is read in, chosen from a list grouped by region, such as **Europe → London**. Defaults to `UTC`. |

A cron expression has five parts: minute, hour, day of the month, month, and day of the week. Some examples:

| Expression | Runs |
|---|---|
| `*/15 * * * *` | Every 15 minutes |
| `0 * * * *` | At the start of every hour |
| `30 8 * * *` | At 8:30 every day |
| `0 9 * * 1` | At 9:00 every Monday |
| `0 0 1 * *` | At midnight on the first of each month |

Under the expression, the editor puts the schedule into words, such as **At 09:00 on weekdays**, and lists its next three runs in the chosen time zone. A schedule with both a day of the month and a day of the week runs on either, as cron does: `30 6 5 * 4` reads **At 06:30 on day 5 of the month or on Thursday**. A schedule it can't put into words, such as one with steps in the day fields (`*/2`), still shows its next runs. An expression that isn't valid, or a time zone the server doesn't know, is flagged there and stops the workflow from being published.

![A Schedule trigger set to On a cron schedule with 0 9 * * 1-5 and a time zone of Europe → London, showing At 09:00 on weekdays and the next three runs under the expression](../images/schedule-trigger.png)

`{{ trigger.scheduled_at }}` holds the time the run was due.

If a run is still going when the next one is due, the workflow's **Concurrent runs** setting decides what happens. See [workflow settings](01-editor.md#workflow-settings).

## Form

People start the run by filling in a web form. In the palette it's named **Form submitted**. After you publish, select the trigger, copy its **Form URL** from the [settings panel](01-editor.md#configuring-a-node), and share it.

| Setting | What it does |
|---|---|
| **Form title** and **Description** | Shown at the top of the form |
| **Fields** | The questions, set up the same way as a manual trigger's [inputs](#manual) |
| **Who can submit** | **Anyone with the link**, or **Signed-in members of this workspace**, which leaves out guests. People who aren't signed in are sent to the sign-in page first. |
| **Message after submitting** | What people see once they've sent the form |

![A form trigger's public form as a person filling it in sees it, with the form title, description, a few fields of different types, and the submit button](../images/form-trigger.png)

What the run receives:

| Placeholder | What it holds |
|---|---|
| `trigger.values.<key>` | Each field's answer, such as `{{ trigger.values.email }}` |
| `trigger.submitted_at` | When the form was sent |
| `trigger.submitted_by` | The user ID of the person who sent it, if they were signed in. Always set for a members-only form, and empty when someone who isn't signed in sends a public form. |

Form answers and a manual trigger's inputs are both under `trigger.values`. When another workflow starts this one with [Trigger other workflow](03-actions.md#trigger-other-workflow) and the form is the workflow's first trigger, it must give an answer for every **Required** field, the same as for a [manual trigger](#manual).

## MCP server

Publishes the workflow as an [MCP](https://modelcontextprotocol.io) server of its own, which AI assistants and other MCP clients connect to. You decide what it offers: a support team's assistant could get a `get_order` tool and a `refund_order` tool, without being able to do anything else in wag.run.

This is different from [wag.run's own MCP server](../06-integrating-and-extending/01-api.md#connecting-an-ai-assistant), which lets an assistant manage workflows and runs as you.

A workflow can have at most one MCP server trigger, alongside any other triggers.

### What the server offers

| List | What each entry is | Starts a run |
|---|---|---|
| **Tools** | Something the assistant can call, with a **Name**, a **Description** that tells the assistant when to use it, the **Arguments** it takes (each with a **Type**: **Text**, **Number**, **Whole number**, **True or false**, **List**, or **Object**), and **What it does**: **Only reads data**, **Changes data**, or **Deletes or overwrites data**. Clients use that to decide whether to ask the person first. | Yes |
| **Resources** | Something a client can read by its **Address (URI)**, such as `orders://{id}`. **Answered by** is **The workflow** or **Fixed text**, whose **Text** is sent as is. **Content type** defaults to `text/plain`. | Only when the workflow answers it |
| **Prompts** | A message a person picks in their client, often as a slash command: a **Name**, a **Description**, the **Arguments** the person types, and the **Message**. `{order_id}` in the message is replaced with what they typed for `order_id`. | No |
| **Skills** | Instructions an assistant loads when a task calls for them, such as how to handle a refund: a **Name**, a **Description**, and the **Instructions**. | No |

In the settings panel, each entry folds to one line with a short summary, such as "Only reads data · 2 arguments". Select it to open it.

![An MCP server trigger selected, with its settings panel listing two tools folded to one line each with summaries such as Only reads data · 2 arguments, and the trigger on the canvas with one output per tool](../images/mcp-server-trigger.png)

**Server name** is what clients list the server as: lowercase letters and numbers with dashes between words, such as `support-desk`. A server needs at least one tool, resource, prompt, or skill, and can offer at most 30 tools, 30 resources, 20 prompts, and 20 skills. Tools, resources, prompts, and skills each need a name of their own, and resources an address of their own. Argument names, for tools and prompts, use letters, numbers, and underscores, so that placeholders can read them.

Each tool, and each resource the workflow answers, gets its own output on the trigger. A call starts a run down that output, so connect each one to the steps that do its work.

An address with `{placeholders}`, as in `orders://{id}`, answers every address of that shape, and the run gets the values. Placeholder names use letters, numbers, and underscores. Tool and prompt names use letters, numbers, dashes, dots, and underscores. A skill's name is lowercase words joined by dashes, such as `handle-refunds`.

**Instructions for the assistant** go to every client that connects. Use them to say what the server is for and how its tools fit together.

Listing what the server offers never starts a run. Everything comes from the **published** version, so publishing a change updates it for every client.

### Who can connect

| Setting | Who gets in | Who started the run, in run history |
|---|---|---|
| **Members of this workspace** (the default) | Anyone in the workspace except guests. Their client opens wag.run so they can sign in and approve it, the first time. | The person who called |
| **Members who sign in with …** | Members whose account signs in with that [sign-in provider](../04-administration/02-administration.md#sign-in-providers). Offered for providers with [delegated access](../04-administration/02-administration.md#delegated-access). A client that isn't signed in yet goes straight to the provider. | The person who called |
| **Anyone with the token** | Any client that sends the chosen [secret](../04-administration/01-workspaces.md#secrets) as a bearer token | Nobody |
| **Anyone with the address (public)** | Any client. The address is long and random, but anyone who learns it can use it. | Nobody |

Steps that [act as the caller](../04-administration/02-administration.md#delegated-access) need callers who are people, so a workflow with such steps can't be published with **Anyone with the token** or **Anyone with the address**. Choose **Members who sign in with …** so every caller has a sign-in the provider can issue tokens for.

A client that signs in gets access to workflows' MCP servers only. It can't manage workflows or runs through [wag.run's own MCP server](../06-integrating-and-extending/01-api.md#connecting-an-ai-assistant) or the API. People see it under **Preferences → MCP servers**, marked as able to call only workflows' tools, and can disconnect it there.

### Connecting a client

After you publish, select the trigger and copy its **Server URL** from the [settings panel](01-editor.md#configuring-a-node). It stays the same each time you publish, and looks like this:

```text
https://wag.example.com/mcp/s/9f2c…
```

**Connect a client** shows the command and the config-file entry to add it with.

Workflows' MCP servers are off while the install has `MCP_SERVER_ENABLED=false` (see [Self-hosting](../05-self-hosting/01-self-hosting.md#settings)).

### What the caller gets back

The caller waits for the run, for up to 30 seconds:

- **A [Respond to MCP call](03-actions.md#respond-to-mcp-call) node answers**, if the run reaches one. The run carries on after it.
- **Otherwise, when the run completes**, the caller gets the output of the last step on the path. If the path forked, it gets each last step's output by node ID. This is the output as the run page shows it, with [masked](../04-administration/02-administration.md#masking) values still masked.
- **When the run fails**, the caller gets an error. For a signed-in member, it says why, even when a step was refused by another system, so the assistant can explain. A caller using **Anyone with the token** or **Anyone with the address** is told only that the run ended as Failed, because a step's error can name internal hosts and addresses.
- **When the workflow has already started as many [runs that minute](../03-running-workflows/01-runs.md#runs-per-minute) as it may**, the run is queued. The caller is told so at once, with the run's ID, and nothing more is sent to it when the run later starts.
- **When the run is still going**, for example waiting on an approval, the caller is told so, with the run's ID, and the run carries on. Signed-in members get a link to the run too.

A call with a missing or mistyped argument, or one made while the workflow is disabled, is answered with what's wrong and starts no run.

Each waiting call keeps one of the app's web workers busy, as a [held webhook](#waiting-for-the-workflows-response) does, and the two share one limit: 8 at once by default (`WEBHOOK_MAX_WAITING`). A call past that is told to try again, and starts no run.

### What the run receives

| Placeholder | What it holds |
|---|---|
| `trigger.kind` | `tool` for a tool call, `resource` for a read |
| `trigger.name` | The name of the tool or resource |
| `trigger.arguments.<name>` | Each argument of a tool call, such as `{{ trigger.arguments.order_id }}`, or each value in a resource's address |
| `trigger.uri` | The address that was read, for a resource |
| `trigger.caller` | For a signed-in member: `user_id`, `name`, and `email`. Empty otherwise. |

To try it before publishing, use [Test draft](../03-running-workflows/01-runs.md#test-runs) with sample data that names a tool, such as `{"kind": "tool", "name": "get_order", "arguments": {"order_id": "A-17"}}`. A test run has no caller waiting, so a Respond to MCP call node sends nothing.

## New item in a feed or list

The run starts for each new item in an RSS or Atom feed, or in a list a JSON API returns, for blogs, changelogs, status pages, and APIs that send no webhooks. It checks the address every few minutes.

| Setting | What it does |
|---|---|
| **URL** | The feed's or API's address |
| **Format** | **RSS or Atom feed**, or **List in a JSON answer** |
| **Authentication** | Optional. An **HTTP Basic** or **API token** setting from the workspace's [credentials](../04-administration/01-workspaces.md#credentials). |
| **Headers** | Optional headers to send, such as an API key |
| **List** | For JSON: where the list is in the answer, in dot notation, such as `data.items`. Leave it empty when the answer is the list. |
| **Item ID** | For JSON: which field of an item identifies it, such as `id`. Pick one that never changes, or the item starts a run again. |
| **Newest item is listed first** | For JSON: on by default. Turn it off if the API lists the oldest item first, so runs still start oldest first. |
| **Check every (minutes)** | How often to check. Defaults to 15. |

The URL and headers are filled in at each check, before any run exists, so their placeholders can read only the [data store](04-data-and-placeholders.md) and secrets, such as `{{ store.feed_url }}` or `{{ secrets.api_key }}`. A placeholder that reads anything else, such as `trigger` or `nodes`, stops the workflow from publishing. The authentication and headers go only to the URL's own host: a redirect to another host, or from HTTPS to plain HTTP, gets neither.

**Check now**, in the trigger's settings, fetches the address with the settings in the panel, saved or not, and shows how many items it found and the newest three, as a run would receive them. It points out items without an ID. It starts no runs. When test runs of the draft start at this trigger, **Use as test sample** makes an item the sample data for [Test draft](../03-running-workflows/01-runs.md#test-runs).

![A New item in a feed or list trigger after clicking Check now, showing how many items it found and the newest three, with Use as test sample on each](../images/feed-check-now.png)

What the run receives from a feed:

| Placeholder | What it holds |
|---|---|
| `trigger.id` | The entry's `guid` or `id`, or its link when it has neither |
| `trigger.title` | The entry's title |
| `trigger.link` | The entry's link |
| `trigger.summary` | Its summary or content as plain text, up to 10,000 characters |
| `trigger.author` | Its author |
| `trigger.published_at` | When it was published or updated, in ISO 8601 |

From a JSON list:

| Placeholder | What it holds |
|---|---|
| `trigger.id` | The item's ID, as text |
| `trigger.item` | The whole item, as the API listed it, such as `{{ trigger.item.title }}` |

How it behaves:

- The first check after publishing only notes the items already there, so publishing starts nothing.
- Each later check starts one run per item it hasn't seen, oldest first.
- When a placeholder in the URL now reads another value, such as a data store entry pointing at another feed, the next check is a first check again: the items already in the new feed start nothing.
- Only what one request returns is read, so a JSON API's later pages aren't.
- Answers over 5 MB are refused. Like an [HTTP call](03-actions.md#http-call), it can't reach a private, loopback, or link-local address unless a workspace admin lists it in the [internal-address allowlist](../04-administration/01-workspaces.md#workspace-settings).
- A feed that declares entities of its own is refused.

## New file in S3 bucket

The run starts for each new file in an Amazon S3 or S3-compatible bucket, for files another system drops off: exports, uploads, reports. It lists the bucket every few minutes.

| Setting | What it does |
|---|---|
| **Storage** | An **S3-compatible storage** setting from the workspace's [credentials](../04-administration/01-workspaces.md#credentials). Its access keys need to be able to list the bucket. |
| **Bucket** | The bucket's name, such as `inbox` |
| **Prefix** | Optional. Only files whose key starts with this start a run, such as `incoming/`. |
| **Check every (minutes)** | How often to check. Defaults to 15. |

**Check now**, in the trigger's settings, lists the bucket with the settings in the panel, saved or not, and shows how many files it found and the newest three, as a run would receive them. It starts no runs.

What the run receives:

| Placeholder | What it holds |
|---|---|
| `trigger.bucket` | The bucket's name |
| `trigger.key` | The file's full key, such as `incoming/orders.csv` |
| `trigger.name` | The key without its folders, such as `orders.csv` |
| `trigger.size` | The file's size in bytes |
| `trigger.last_modified` | When the file was uploaded, in ISO 8601 |

The run gets the file's key, not the file. To read it, add a [Download from S3](03-actions.md#download-from-s3) node with the key `{{ trigger.key }}`.

How it behaves:

- The first check after publishing only notes the files already there, so publishing starts nothing. The first check after you change the storage, bucket, or prefix doesn't start runs either.
- Each later check starts one run per file it hasn't seen, oldest first.
- A file uploaded again at the same key starts a run again.
- Folder markers, keys that end in `/`, are left out.
- A check reads up to 5,000 files. With more than that under the prefix, the check fails and says so, since files it couldn't read would never start a run. Set a narrower prefix, or have the workflow move or [delete](03-actions.md#delete-from-s3) each file once it's processed.
- Like an [HTTP call](03-actions.md#http-call), it can't reach a private, loopback, or link-local address unless a workspace admin lists it in the [internal-address allowlist](../04-administration/01-workspaces.md#workspace-settings).
