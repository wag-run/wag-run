# Data and placeholders

Each node can use data from the trigger, from the nodes that ran before it, and from the workspace. You bring that data into a node's settings with **placeholders**: expressions between double braces.

```text
Hi {{ trigger.values.name }}, your order of {{ trigger.values.items.length() }} items is on its way.
```

## The data picker

Fields that accept placeholders have an **Insert data** button. It lists everything the node can use, grouped by where it comes from:

- **Trigger:** the trigger's outputs, such as manual inputs, form values, or the webhook body.
- **Each earlier node**, by name, with its outputs. After a For loop or a While loop, that includes the outputs of each node in its last iteration, and after a Merge, the outputs of the last node on each branch.
- **Current item:** in a field checked once for each item of a list, such as a [Filter](03-actions.md#filter)'s condition or a [Map](03-actions.md#map)'s fields, `item` and `index`. Inside a For loop, the loop's own item is then offered as `loop.item`.
- **Loop:** inside a For loop, **Current item**, **Item index**, and **Item count**. Inside a While loop, and in its own condition, **Iteration index** and the outputs of each node in the **Previous iteration**. A While loop's condition is also offered the nodes of the **Iteration just finished**.
- **Error:** on a node connected to an **on error** output, **Error message** and **Attempt**.
- **Variables** of the workflow, and **Data store** entries and **Secrets** of the workspace.
- **Run:** the run's ID, workflow name, and start time, and the trigger's ID, type, and settings.

Pick a value to insert its placeholder at the cursor. If the cursor is already inside a placeholder, such as between the parentheses of `{{ trigger.values.note.default() }}`, the value goes in without braces, as part of that expression. The picker only lists nodes that come before this one on a path to it, because those are the only ones whose output can exist when it runs. A node marked **No input**, because no trigger leads to it, isn't listed either.

Below the data, **Functions** lists the [helper functions](#helper-functions) by category, each with how it's called and what it does. Picking one adds the call to the value it works on: the text you had selected, the value the cursor follows inside a placeholder, or the placeholder the cursor is right after. So picking a value and then `text.upper()` gives `{{ trigger.values.name.upper() }}`, and picking another function after that adds it to the same placeholder. If the function takes anything more, the cursor lands between its parentheses. With no value there yet, the call goes in with the cursor before its dot, ready for you to pick or type one.

![The Insert data picker open on a field, listing Trigger, two earlier nodes with their outputs, Variables, Data store, Secrets, and Run, with Functions below](../images/data-picker.png)

To see what an output really contains, run the workflow once (a [test run](../03-running-workflows/01-runs.md#test-runs) will do) and open the step on the run page.

## Highlighting and preview

In fields that accept placeholders, each `{{ }}` placeholder is highlighted, with function names and quoted text in their own colours. A placeholder that is never closed is underlined in red.

As you type inside a placeholder, the field suggests the data and functions that **Insert data** lists: keep typing to narrow the list, and press Enter or Tab to take a suggestion. After a value, typing a dot suggests the functions you can call on it. Typing `{{` opens the list and adds the closing `}}` for you. Cmd/Ctrl+Z takes back your last change, including something **Insert data** put in. In a field with room for several lines, such as a message, a prompt, or a request body, Cmd/Ctrl+F searches the text.

A JSON field also numbers its lines, closes brackets and quotes as you type, folds objects and arrays from the arrows beside the line numbers, and underlines the place where the JSON stops being valid. Hover over the underline to read what's wrong. **Format** under the field indents the JSON, and placeholders count as values, so a body such as `{"id": {{ trigger.body.id }}}` is still checked.

While such a field has focus, a **Preview** below it shows what the field would become, and its type. It uses the data of the workflow's latest run: what this node saw if it ran, otherwise what that run's trigger and earlier nodes produced. With no runs yet, data reads as empty, but functions and literals still preview. Workflow variables preview as that run left them, and the data store with its current values. Secrets show masked. If an expression can't be worked out, the preview shows the error the run would fail with. A field checked once for each item previews with the list's first item.

![A message field with a highlighted {{ }} placeholder, the suggestions list open while typing inside it, and the Preview below showing the resulting text and its type](../images/placeholder-preview.png)

## What placeholders can read

| Name | What it holds |
|---|---|
| `trigger` | What the trigger received. See [Triggers](02-triggers.md) for each trigger's data. |
| `nodes.<id>.output` | The output of an earlier node. The id is shown in the node's settings, under **Reference its output as**, where you can [change it](01-editor.md#configuring-a-node). |
| `vars.<name>` | One of the workflow's [variables](01-editor.md#variables), as it is in this run when the step runs. One that isn't declared reads as empty. |
| `store.<key>` | An entry of the workspace's [data store](../04-administration/01-workspaces.md#data-store), as it is when the step runs. `store.<key>[<item key>]` is one item of a collection, and `store.<key>` alone is the whole collection as an object. An entry or item that doesn't exist reads as empty. |
| `secrets.<key>` | A workspace [secret](../04-administration/01-workspaces.md#secrets) |
| `execution.id`, `execution.workflow`, `execution.trigger_type`, `execution.started_at` | About the run itself |
| `execution.trigger.id`, `execution.trigger.type`, `execution.trigger.config` | The trigger that started the run: its ID, its node type (such as `core.form_trigger` or `core.schedule_trigger`), and its settings as the run's version has them, such as `execution.trigger.config.title` for a form. Useful when a workflow has more than one trigger. Secret settings hold the secret's name, never its value. |
| `item`, `loop.index`, `loop.count` | Inside a [For loop](03-actions.md#for-loop): the current item, its position from 0, and the number of items |
| `loop.index`, `loop.previous` | Inside a [While loop](03-actions.md#while-loop): the iteration's position from 0, and every node of the iteration before |
| `error.message`, `error.attempt` | On a node reached through an **on error** connection: what went wrong, and on which attempt |

Use dots to reach inside objects, and square brackets for list positions or keys with unusual characters:

```text
{{ nodes.fetch.output.body.customer.email }}
{{ nodes.fetch.output.body.items[0].sku }}
{{ trigger.headers['x-request-id'] }}
```

A path to data that doesn't exist, such as a field the response didn't include or a node on a branch that didn't run, reads as empty instead of failing the run. Use `default()` to supply a fallback: `{{ trigger.note.default("No note") }}`.

### Nodes inside results

Some outputs hold other nodes: a [For loop](03-actions.md#for-loop)'s `results` and `last`, a [While loop](03-actions.md#while-loop)'s `results` and `last` (and `loop.previous` inside it), a [Merge](03-actions.md#merge)'s `branches`, the `results` of [Trigger other workflow](03-actions.md#trigger-other-workflow), and a run's own output. Each node in them reads the same way as `nodes.<id>`:

| Path | What it holds |
|---|---|
| `<id>.output` | What the node produced |
| `<id>.port` | The output it left by, such as `main`, `true`, or `done` |

So a path that works as `nodes.fetch.output.body` inside a loop becomes `nodes.each.output.results[0].fetch.output.body` after it: the part from `fetch` onwards stays the same.

## Text, or a value

How a field uses placeholders depends on what else is in it:

- **Only one placeholder**, with nothing around it: the field gets the value itself, with its type. `{{ nodes.fetch.output.body.items }}` is a list, and `{{ trigger.price * trigger.quantity }}` is a number. Fields that need a list, such as the For loop's **Items**, need this form.
- **Placeholders inside text**: each is turned into text. Empty values become nothing, true and false become words, and lists and objects become JSON.

## Expressions

A placeholder can also calculate with values, compare them, and choose between them:

| Kind | Examples |
|---|---|
| Arithmetic | `trigger.price * 1.2`, `trigger.total - trigger.discount`, `loop.index + 1` |
| Comparisons | `==`, `!=`, `<`, `<=`, `>`, `>=` |
| Logic | `and`, `or`, `not` |
| Lists | `'vip' in trigger.values.tags`, `trigger.status not in ['cancelled', 'refunded']` |
| Text | `trigger.first ~ ' ' ~ trigger.last` joins text. `trigger.email matches '/@example\\.com$/'` tests a regular expression. |
| Choosing | `trigger.values.amount > 100 ? 'large' : 'small'` |
| Fallbacks | `trigger.values.nickname ?? trigger.values.name` |
| Literals | `'text'` or `"text"`, `42`, `true`, `false`, `null`, `[1, 2, 3]`, `{'a': 1}` |

Conditions, such as those of **Conditional logic** and **Filter**, must be a single placeholder that is true or false:

```text
{{ trigger.values.amount > 100 and 'vip' in trigger.values.tags }}
```

If an expression can't be worked out, for example because of a typo, the step fails with an "Expression error" message that says what went wrong.

## Helper functions

Call a helper function on the value it works on, such as `{{ trigger.code.upper() }}`. What comes back is a value too, so you can call another on it, and a chain reads from left to right:

```text
{{ trigger.values.name.trim().title() }}
{{ nodes.fetch.output.body.items.column('price').sum().round(2) }}
```

A function can follow a path, another call, quoted text, a list, an object, or a decimal number. Put anything else in parentheses first, such as arithmetic or a whole number: `{{ (trigger.price * trigger.quantity).round(2) }}` or `{{ (42).string() }}`.

Only the functions listed here can be called. Anything else after a value, as in `nodes.fetch.output.items.count()`, fails with an "Expression error".

Called on data that doesn't exist, a function works on an empty value, so `{{ trigger.note.upper() }}` is empty text when there's no note. Write `?.` before the function to skip it instead: `{{ trigger.note?.upper() ?? 'No note' }}`.

`now()` has no value to work on, so it's always written on its own.

You can also write a call as a function with the value as its first argument: `{{ upper(trigger.code) }}` means the same as `{{ trigger.code.upper() }}`, and `{{ round(sum(column(trigger.values.items, 'price')), 2) }}` the same as the second example above. You can mix the two forms. The tables below show the one called on a value.

### Text

| Function | What it does | Example | Result |
|---|---|---|---|
| `text.lower()` | Lowercase | `'ABC'.lower()` | `abc` |
| `text.upper()` | Uppercase | `'abc'.upper()` | `ABC` |
| `text.capitalize()` | First letter uppercase, the rest lowercase | `'hELLO'.capitalize()` | `Hello` |
| `text.title()` | Each word capitalized | `'jane doe'.title()` | `Jane Doe` |
| `text.trim()` | Removes spaces at both ends | `'  hi '.trim()` | `hi` |
| `text.replace(search, with)` | Replaces every match | `'a-b-c'.replace('-', '/')` | `a/b/c` |
| `text.split(separator, limit)` | Splits into a list. The separator defaults to a comma. | `'a,b,c'.split()` | `['a', 'b', 'c']` |
| `text.slug()` | Makes a URL-friendly slug | `'Hello World!'.slug()` | `hello-world` |
| `pattern.format(values…)` | Fills a `sprintf` pattern | `'%05d'.format(42)` | `00042` |
| `text.escape()` | Escapes HTML, for HTML emails | `'<b>'.escape()` | `&lt;b&gt;` |
| `text.strip_tags()` | Removes HTML tags | `'<p>Hi</p>'.strip_tags()` | `Hi` |
| `value.url_encode()` | Encodes for a URL. An object becomes a query string. | `'a b'.url_encode()` | `a%20b` |

### Numbers

| Function | What it does | Example | Result |
|---|---|---|---|
| `value.int()`, `value.float()` | Converts to a whole or decimal number | `'42'.int()` | `42` |
| `number.round(decimals)` | Rounds | `3.14159.round(2)` | `3.14` |
| `number.abs()` | Absolute value | `(-5).abs()` | `5` |
| `a.min(b, …)`, `a.max(b, …)` | Smallest or largest of the values. Called on a list, the smallest or largest in it. | `[3, 7].max()` | `7` |
| `number.number_format(decimals, point, thousands)` | Formats for display | `1234.5.number_format(2)` | `1,234.50` |

### Lists and objects

| Function | What it does | Example | Result |
|---|---|---|---|
| `value.length()` | Number of items, or characters in text | `[1, 2, 3].length()` | `3` |
| `list.first()`, `list.last()` | First or last item | `['a', 'b'].first()` | `a` |
| `list.slice(start, length)` | Part of a list or text | `[1, 2, 3, 4].slice(1, 2)` | `[2, 3]` |
| `list.join(glue)` | Joins into text | `['a', 'b'].join(', ')` | `a, b` |
| `list.column(key)` | One field from each object in a list | `nodes.fetch.output.body.items.column('id')` | `[1, 2, 3]` |
| `list.sum()` | Adds up the numbers | `trigger.values.items.column('price').sum()` | `59.97` |
| `list.sort()`, `list.reverse()`, `list.unique()` | Sorts, reverses, or removes duplicates | `[1, 1, 2].unique()` | `[1, 2]` |
| `a.merge(b)` | Combines two lists or objects | `[1].merge([2])` | `[1, 2]` |
| `object.keys()`, `object.values()` | An object's keys or values | `{'a': 1}.keys()` | `['a']` |
| `value.empty()` | True for empty text, lists, and nothing | `[].empty()` | `true` |
| `value.default(fallback)` | The fallback when the value is empty | `''.default('n/a')` | `n/a` |

### Dates

| Function | What it does | Example |
|---|---|---|
| `now()` | The current time, as ISO 8601 | `2026-11-22T14:05:00+00:00` |
| `value.date(format, timezone)` | Formats a date or timestamp. The format defaults to `Y-m-d H:i:s`. | `trigger.created_at.date('j M Y', 'Europe/Paris')` |
| `value.add_days(days)` | A date some days later, or earlier with a negative number | `now().add_days(7)` |
| `value.timestamp()` | Seconds since 1970 | `'2026-01-01'.timestamp()` |

Date formats use [PHP's format letters](https://www.php.net/manual/en/datetime.format.php), such as `Y-m-d` for `2026-11-22` or `D, j M` for `Sun, 22 Nov`.

### Encoding

| Function | What it does |
|---|---|
| `value.json_encode()` | Turns a value into JSON text |
| `text.json_decode()` | Reads JSON text into a value |
| `value.string()` | Turns a value into text. Lists and objects become JSON. |
| `text.base64_encode()`, `text.base64_decode()` | Base64 |
| `text.sha256()` | SHA-256 hash, in hex |

### Reading files

| Function | What it does |
|---|---|
| `file.text()` | Reads a [file](#files) as text. Fails if the file isn't text. |
| `file.base64()` | Reads a file's bytes as base64 text |

`{{ nodes.fetch.output.file.text() }}` is the file's text, and `{{ nodes.fetch.output.file.base64() }}` its bytes as base64. They read the file into the run's data, so they work only on files up to 1 MB.

To go the other way, [Create file](03-actions.md#create-file) turns text or base64 into a file.

## Files

Runs can receive, make, and pass on files: an image posted to a webhook, a PDF someone uploads in a form, a backup an HTTP call downloads. A file travels through a run as a small reference, and nodes that take files, such as **Upload to S3** and **Send email**, read the bytes from it.

A file reference has a `name`, a `mime` (its type, such as `image/png`), and a `size` in bytes. For a file in `nodes.fetch.output.file`, `{{ nodes.fetch.output.file.name }}` is its name.

### Where files come from

| Source | Where the file is |
|---|---|
| A [Webhook](02-triggers.md#webhook) request with uploaded files | `trigger.files`, by field name |
| A webhook request whose body isn't text, such as an image posted as it is | `trigger.body`, as a file named `body` with an extension for its type |
| A **File upload** input or field on a [Manual trigger](02-triggers.md#manual) or a [Form](02-triggers.md#form) | `trigger.values.<key>` |
| A **File upload** field on a [Task](../03-running-workflows/02-people.md) | `nodes.<id>.output.values.<key>` |
| [HTTP call](03-actions.md#http-call) with **Save the response as a file** on, or a response that isn't text | `nodes.<id>.output.file` |
| [Create file](03-actions.md#create-file) | `nodes.<id>.output.file` |
| [Download from S3](03-actions.md#download-from-s3) | `nodes.<id>.output.file` |
| [Browse](03-actions.md#browse) with **Take a screenshot** on | `nodes.<id>.output.screenshot` |
| [MCP tool call](03-actions.md#mcp-tool-call), for each image or audio part of the tool's answer | `nodes.<id>.output.files`, a list |

### What nodes do with files

Give these settings a file, or a list of files, as the whole value, such as `{{ nodes.fetch.output.file }}`:

| Node | Setting | What happens |
|---|---|---|
| [Upload to S3](03-actions.md#upload-to-s3) | **Content** | The file is uploaded byte for byte |
| [Send email](03-actions.md#send-email) | **Attachments** | The files are attached |
| [HTTP call](03-actions.md#http-call) | **Body** set to **A file**, or a **Form fields** value | The file is sent as the body, or uploaded as part of a multipart form |
| [LLM call](03-actions.md#llm-call) | **Images and documents** | The model reads images, PDFs, and text files |

A file can't be part of text. `Report: {{ nodes.fetch.output.file }}` fails; use the file as the whole value, or read it with [`text()` or `base64()`](#reading-files).

### Files on the run page

Files in a run's trigger input, or in a step's input or output, are listed with a download link, their type, and their size. Downloads are always sent as attachments, never shown in the page.

### Size and how long files are kept

A file can be up to 50 MB. Self-hosters can lower this with `WORKFLOW_FILES_MAX_MB` (see [Self-hosting](../05-self-hosting/01-self-hosting.md#settings)). A file is deleted with its run's logs, after the [retention period](../03-running-workflows/01-runs.md#how-long-runs-are-kept).

## Secrets in logs

Secret values show as `********` in run logs: on the run page, in the [API](../06-integrating-and-extending/01-api.md), and through MCP. A value is masked when:

- **It's a known secret**: a workspace [secret](../04-administration/01-workspaces.md#secrets), or a credential's secret field.
- **It sits under a name that sounds secret**, at any depth: headers such as **Authorization**, **Cookie**, **Set-Cookie**, and **X-Api-Key**, and fields such as `token`, `password`, `secret`, `api_key`, and `client_secret`, or ending in `_token`, `_secret`, or `_password`. Matching ignores case, dashes, and underscores, so `api-key`, `API_KEY`, and `apiKey` all match. The full list is under [**Org settings → Masking**](../04-administration/02-administration.md#masking), where you can add your own names.
- **It looks like a secret**: a JWT, `Bearer …` or `Basic …` credentials, a PEM private key block, a key with a known prefix (GitHub `ghp_`, GitLab `glpat-`, OpenAI and Anthropic `sk-`, Stripe `sk_live_`, `rk_live_`, and `whsec_`, Slack `xoxb-`, `xoxp-`, and `xapp-`, AWS `AKIA`, Google `AIza`, SendGrid `SG.`, npm `npm_`, and others), a Slack or Discord webhook URL, or a password or token in a URL or connection string, such as `user:pass@host`, `?access_token=`, or `AccountKey=`.
- **The node says so**, on its [**Masking**](01-editor.md#masking) tab.

Once a run has masked a value, it masks it wherever else it shows up in that run: a token a login step received is masked in a later step's URL, in a message, or in an error.

Once a node's **Never mask** has let a value through, the rest of the run doesn't mask it again by its name or its shape. For example, if a step lists workflow definitions and lets the placeholders in them through, those placeholders stay readable in a loop over the definitions and in the step that saves them. A workspace secret or a credential is masked anyway, and so is anything in a later node's **Always mask**.

Masking doesn't stop the workflow from using the values. While the run is going, later steps read the real ones: `{{ nodes.login.output.body.token }}` sends the real token in the next request, a token in a webhook body still reads as `{{ trigger.body.token }}`, and both keep working after a wait or an approval. The real values are kept encrypted only while the run is in progress, and are removed as soon as it completes, is cancelled, or is skipped. A run that fails at a step keeps them for 24 hours, so it can be [re-run from the failed step](../03-running-workflows/01-runs.md#re-running-from-the-failed-step), and then they are removed too. Nobody can reveal them: finished runs and the editor's data preview show masks.

Masking doesn't catch everything:

- **Bodies that aren't JSON.** In XML, HTML, or plain text, only values that look like secrets and secrets the run already knows are masked, not values by name.
- **Saved files.** [Files](#files) a run saves aren't scanned.
- **Changed values.** A token that has been changed, such as Base64-encoded or cut into parts, no longer matches the one the run knows.
- **Another workflow's output.** A workflow started with [Trigger other workflow](03-actions.md#trigger-other-workflow) that the run waits for hands back its output masked, so the run can't use a secret from it.

Even so, avoid sending secrets anywhere they could be read back, such as into an email body.
