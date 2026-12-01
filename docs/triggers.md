# Triggers

A trigger is the node a workflow starts from. It decides how runs begin and what data they start with. That data is available to every later node as `trigger`.

Triggers only fire for the **published** version. Webhook and form addresses, and schedules, are set up when you publish and updated each time you publish again. To try a trigger's data before publishing, use [Test draft](runs.md#test-runs) and give it sample data.

A workflow can have more than one trigger, for example a **Webhook** for another system and a **Manual** trigger for people. Each run starts from the trigger that fired. A run started from another workflow starts from the first trigger.

## Manual

Someone starts the run from inside wag.run: with **Run** in the editor, or **Run manually** on the **Workflows** list. Starting a run needs the **Editor** or **Admin** role.

**Inputs to ask for** lists the fields the person fills in before the run starts. For each input, set:

| Setting | What it does |
|---|---|
| **Key** | The name later nodes use, as in `trigger.values.amount`. Letters, numbers, and underscores. |
| **Label** | What the person sees |
| **Type** | **Text**, **Long text**, **Number**, **Email**, **Date**, **Checkbox**, **Choice**, or **File upload** |
| **Required** | Whether it must be filled in |
| **Choices** | For a **Choice** input, the options, one per line as `value=Label` |

A **File upload** input gives the run a [file](files.md).

The values are under `trigger.values`, as a form's answers are: an input with the key `amount` is `{{ trigger.values.amount }}`. Numbers arrive as numbers and checkboxes as true or false.

A manual trigger with no inputs starts the run straight away.

When another workflow starts this one with [Trigger other workflow](actions.md#trigger-other-workflow) and this is the workflow's first trigger, it must give every **Required** input under its key. A run missing one fails before its first step, with a message naming the missing inputs, and the step that started it fails too.

## Webhook

Another system starts the run by sending an HTTP request to the workflow's own address. After you publish, find it under **Trigger URLs** in the [workflow settings](editor.md#workflow-settings). It looks like:

```text
https://wag.example.com/hooks/9f2c…
```

### Settings

| Setting | What it does |
|---|---|
| **Method** | The HTTP method to accept: **POST** (the default), **GET**, **PUT**, or **Any method** |
| **Verify requests by** | How to check that a request really comes from the sender you expect. See below. |
| **Token or signing secret** | For token and signature checks: a [secret](workspaces.md#secrets) from this workspace |
| **Header** | For token and signature checks: which header holds the token or signature. Defaults to `X-Webhook-Token` or `X-Signature`. |
| **Allowed IPs** | For an IP allowlist: one IP address or CIDR range per line, such as `203.0.113.7` or `10.0.0.0/8` |
| **Respond** | **Immediately** (the default) answers `202` as soon as the run starts. **When the workflow responds** holds the request until a [Respond to webhook](actions.md#respond-to-webhook) node answers it, for up to 30 seconds. See [Waiting for the workflow's response](#waiting-for-the-workflows-response). |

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
- **IP allowlist**: only requests from the listed addresses are accepted.

### What the sender gets back

| Response | When |
|---|---|
| `202` with `{"execution_id": "…", "status": "running"}` | The run was accepted. The status is `skipped` instead if the workflow runs one at a time and another run was going. With **Respond** set to **When the workflow responds**, the `202` comes only if the workflow doesn't answer in time. |
| What the workflow sets | **Respond** is set to **When the workflow responds** and a Respond to webhook node answered in time |
| `200` or `500` with `{"execution_id": "…", "status": "complete"}` | **Respond** is set to **When the workflow responds**, and the run ended before any Respond to webhook node answered: `200` if it completed, `500` if it failed or was cancelled |
| `403` | The request failed verification |
| `404` | The address doesn't exist, or the workflow has no published version |
| `405` | The request used a method the trigger doesn't accept |
| `409` | The workflow is [disabled](editor.md#workflow-settings). No run is recorded. |
| `429` | Too many requests: each caller can send up to 120 webhook requests a minute, and each workflow can start only so many runs a minute (see [Runs per minute](runs.md#runs-per-minute)). A run refused for the workflow's limit is still recorded, as **Cancelled**. |

### Waiting for the workflow's response

By default the webhook answers as soon as the run starts. Set **Respond** to **When the workflow responds** to let the workflow choose the answer instead, with a [Respond to webhook](actions.md#respond-to-webhook) node. This makes a workflow work as a small API, a slash-command handler, or a form processor that replies with a result.

The request is held until the first of these:

- A Respond to webhook node runs. The caller gets its status code, headers, and body, and the run carries on with the steps after it.
- The run ends. The caller gets `200` or `500` with only the run's id and status, never its output.
- 30 seconds pass. The caller gets the usual `202` and the run carries on. A Respond to webhook node that runs later sends nothing.

The steps run on the app's queue workers, which check for new work once a second, so a Respond to webhook node right after the trigger answers in about a second.

If the run is waiting only on people (an [Approval](actions.md#approval) or a [Task](actions.md#task)), or on a [Wait](actions.md#wait) that ends after the 30 seconds, the caller gets the `202` at once instead of being held.

Each held request keeps one of the app's web workers busy. Only 8 can be held at once by default; past that, callers get the `202` straight away. Self-hosters can change this with `WEBHOOK_MAX_WAITING` (see [Advanced settings](self-hosting.md#advanced-settings)).

Every answer a workflow sets is sent with `Content-Security-Policy: sandbox` and `X-Content-Type-Options: nosniff`, because hook addresses share the app's address. An HTML answer can still be shown, but it can't run scripts as the app.

### What the run receives

| Placeholder | What it holds |
|---|---|
| `trigger.body` | The request body: decoded JSON, form fields, or else the raw text |
| `trigger.query` | Query string parameters |
| `trigger.headers` | Request headers, by lowercase name. Cookies, the `Authorization` header, and the token or signature headers are left out. |
| `trigger.method` | The HTTP method |
| `trigger.ip` | The caller's IP address |
| `trigger.files` | Files sent with the request, by field name, such as `{{ trigger.files.report }}`. A field sent more than once is a list. See [Files](files.md). |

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

`{{ trigger.scheduled_at }}` holds the time the run was due.

If a run is still going when the next one is due, the workflow's **Concurrent runs** setting decides what happens. See [workflow settings](editor.md#workflow-settings).

## Form

People start the run by filling in a web form. After you publish, find the form's address under **Trigger URLs** in the [workflow settings](editor.md#workflow-settings) and share it.

| Setting | What it does |
|---|---|
| **Form title** and **Description** | Shown at the top of the form |
| **Fields** | The questions, set up the same way as a manual trigger's [inputs](#manual) |
| **Who can submit** | **Anyone with the link**, or **Signed-in members of this workspace**. People who aren't signed in are sent to the sign-in page first. |
| **Message after submitting** | What people see once they've sent the form |

What the run receives:

| Placeholder | What it holds |
|---|---|
| `trigger.values.<key>` | Each field's answer, such as `{{ trigger.values.email }}` |
| `trigger.submitted_at` | When the form was sent |
| `trigger.submitted_by` | The user ID of the person who sent it, for a members-only form. Empty for a public form. |

Form answers and a manual trigger's inputs are both under `trigger.values`. When another workflow starts this one with [Trigger other workflow](actions.md#trigger-other-workflow) and the form is the workflow's first trigger, it must give an answer for every **Required** field, the same as for a [manual trigger](#manual).

## GitHub

Three triggers start a workflow on a GitHub repository's events: **New tag**, **New release**, and **Actions run failed**. They're under **Triggers › Other apps › GitHub** in the palette. Each needs a **GitHub connection** that can see the repository: a GitHub account, which you can connect right from the node with **Connect GitHub** (see [Connecting an account](workspaces.md#connecting-an-account)), or a personal access token or GitHub App (see [Other ways to connect GitHub](workspaces.md#other-ways-to-connect-github)), and the **Repository**, as `owner/name`.

### Polling or a webhook

**Find out about new events by** decides how wag.run hears about them:

- **Checking every few minutes** (the default): wag.run asks GitHub what's new every **Check every (minutes)**, 5 by default. It works even when GitHub can't reach your install. The first check after publishing only notes what already exists, so publishing doesn't start runs for old tags or releases.
- **A webhook on the repository**: when you publish, wag.run adds a webhook to the repository, and GitHub sends each event as it happens. GitHub must be able to reach your install's `APP_URL`, and the connected account needs admin access to the repository. Changing the trigger, unpublishing it, or deleting the workflow removes the webhook.

Under **Trigger URLs** in the [workflow settings](editor.md#workflow-settings), each GitHub trigger shows when it last checked or whether its webhook is registered, and what's wrong if it isn't working. Runs it starts show **Another app** as their trigger.

### New tag

Fires when a tag is pushed. Polling reads every tag in the repository, up to 5,000, because GitHub doesn't list them newest first.

| Placeholder | What it holds |
|---|---|
| `trigger.tag` | The tag's name, such as `v1.2.0` |
| `trigger.sha` | The commit it points to |
| `trigger.repository` | `owner/name` |
| `trigger.url` | The tag on GitHub |

### New release

Fires when a release is published. Drafts don't count until they're published. Turn off **Include pre-releases** to skip pre-releases.

| Placeholder | What it holds |
|---|---|
| `trigger.tag`, `trigger.name` | The release's tag and title |
| `trigger.body` | The release notes |
| `trigger.url` | The release on GitHub |
| `trigger.prerelease` | Whether it's a pre-release |
| `trigger.author` | Who published it |
| `trigger.published_at` | When it was published |
| `trigger.repository` | `owner/name` |

### Actions run failed

Fires when a GitHub Actions run fails. Set **Actions workflow** (its name, such as `CI`, or its file name, such as `ci.yml`) or **Branch** to only hear about some runs.

| Placeholder | What it holds |
|---|---|
| `trigger.id`, `trigger.run_number` | The run's ID and number |
| `trigger.workflow` | The Actions workflow's name |
| `trigger.branch`, `trigger.sha` | The branch and commit it ran on |
| `trigger.event` | What started the run, such as `push` |
| `trigger.actor` | Who started it |
| `trigger.url` | The run on GitHub |
| `trigger.repository` | `owner/name` |

A workflow that a GitHub trigger starts, and that changes the same repository, can start itself again, for example by creating a tag. Each workflow can start only so many [runs a minute](runs.md#runs-per-minute), but check that its actions can't fire its own trigger.

## Google

### New row in sheet

Fires when a row is added to a sheet of a Google Sheets spreadsheet. It's under **Triggers › Other apps › Google** in the palette, and needs a **Google account**, which you can connect right from the node with **Connect Google** (see [Connecting an account](workspaces.md#connecting-an-account)), the **Spreadsheet**'s URL or ID, and the **Sheet**'s name.

Google Sheets doesn't send webhooks, so wag.run reads the sheet every **Check every (minutes)**, 5 by default, and remembers how many rows it had. Each row below those is new, and starts a run, up to 100 a check: the rest start runs at the next check. The first check after publishing only notes what's already there, so publishing doesn't start runs for old rows. Under **Trigger URLs** in the [workflow settings](editor.md#workflow-settings), the trigger shows when it last checked, and what's wrong if it isn't working.

The run gets the row as [Read rows from sheet](actions.md#read-rows-from-sheet) gives it:

| Placeholder | What it holds |
|---|---|
| `trigger.row` | The row's number in the sheet |
| `trigger.value` | The row's values by the headers in the sheet's first row, such as `trigger.value.Email`, or `trigger.value['First name']` for a header with a space |

Because it counts rows, a few things are worth knowing:

- A row is new as soon as anything is in it, so a row someone is still typing in can start a run with only its first values. Add rows in one go, such as from a form or another app, or have the workflow wait or check the row first.
- Deleting rows lowers the count, so rows added in their place are new again.
- Inserting a row between others pushes the last row down, and that last row is taken for new.

A workflow that this trigger starts, and that adds a row to the same sheet with [Add row to sheet](actions.md#add-row-to-sheet), starts itself again.

## Investbrain

### New transaction

Fires when a buy or a sale is added to a portfolio in [Investbrain](https://investbra.in). It's under **Triggers › Other apps › Investbrain** in the palette, and needs an **API token**: an **Investbrain API token** setting from the workspace's [credentials](workspaces.md#credentials).

Leave **Portfolio** and **Symbol** empty to hear about every transaction you can see, or set them to only hear about one portfolio (its ID or its address in Investbrain) or one ticker symbol. **Type** narrows it to **Buys** or **Sales**. Investbrain adds transactions of its own for stock splits and reinvested dividends; turn on **Include splits and reinvested dividends** to start runs for those too.

Investbrain doesn't send webhooks, so wag.run checks for new transactions every **Check every (minutes)**, 5 by default. Each check reads the 100 transactions added most recently. The first check after publishing only notes what already exists, so publishing doesn't start runs for old transactions. Importing transactions into Investbrain starts a run for each one, up to 100 a check. Under **Trigger URLs** in the [workflow settings](editor.md#workflow-settings), the trigger shows when it last checked, and what's wrong if it isn't working.

| Placeholder | What it holds |
|---|---|
| `trigger.id` | The transaction's ID |
| `trigger.portfolio_id` | The portfolio it's in |
| `trigger.symbol` | The ticker symbol, such as `AAPL` |
| `trigger.transaction_type` | `BUY` or `SELL` |
| `trigger.quantity` | How many shares |
| `trigger.cost_basis`, `trigger.sale_price` | What each share cost, and for a sale what each fetched |
| `trigger.currency` | The currency of those prices |
| `trigger.date` | The transaction's date, such as `2026-11-25` |
| `trigger.split`, `trigger.reinvested_dividend` | Whether Investbrain added it for a stock split or to reinvest a dividend |
| `trigger.created_at` | When it was added |

A workflow that this trigger starts, and that adds a transaction with [Add transaction](actions.md#add-transaction), can start itself again. Set **Portfolio**, **Symbol**, or **Type** so the transactions it adds don't match.
