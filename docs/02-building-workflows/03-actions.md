# Actions

Actions are the nodes that do the work after a trigger. They're grouped in the palette as **Flow**, **Data**, **Integrations**, **Storage**, **wag.run**, **AI**, **Messaging**, and **People**. [Node packages](../04-administration/02-administration.md#custom-nodes), such as GitHub and Google, add groups of their own and are documented with their package. So do [imported APIs](../06-integrating-and-extending/02-importing-apis.md), whose actions come from an OpenAPI file.

Each node's outputs are available to the nodes after it as `nodes.<id>.output`, where `<id>` is shown in the node's settings under **Reference its output as**. For example, the status code of an HTTP call with the id `fetch` is `{{ nodes.fetch.output.status }}`. See [Data and placeholders](04-data-and-placeholders.md).

Every action can retry on failure: turn on **Retry on failure**, then set **Retries** and **Backoff (s)**. Every action except Merge, Terminate, Respond to webhook, and Respond to MCP call can also **Add an "on error" output**. See [Retries and error outputs](../03-running-workflows/01-runs.md#retries-and-error-outputs).

## Flow

### Conditional logic

Sends the run down **true** or **false**, depending on a condition.

| Setting | What it does |
|---|---|
| **Condition** | One `{{ }}` placeholder that is true or false, such as `{{ nodes.fetch.output.status == 200 and trigger.values.amount > 100 }}` |

Output: `result`, true or false.

Publishing is refused if the condition isn't a single placeholder. Plain text like `trigger.values.amount > 100`, without the braces, would otherwise always count as true.

### Switch

Sends the run down one of several outputs, by comparing a value with a list of cases.

| Setting | What it does |
|---|---|
| **Value** | What to compare, such as `{{ trigger.plan }}` |
| **Cases** | Up to 20 values to compare against. Each case gets its own output, labelled with its value, such as **= pro**, or **case 1**, **case 2**, and so on while the value is empty. |
| **Case insensitive** | Treat `Pro` and `pro` as equal |

The first case equal to the value is taken. If none is, the run goes down **default**.

Outputs: `value` (what was compared), `matched` (the output taken, such as `case_2` or `default`) and `case` (the case it equalled, or empty for default).

### For loop

Runs part of the workflow once for each item in a list, one item at a time.

| Setting | What it does |
|---|---|
| **Items** | One placeholder for a list, such as `{{ nodes.fetch.output.body.items }}` |

Connect the steps to repeat to the **each item** output. When the last item is done, the run continues down **done**. A loop can run at most 10,000 items.

Inside the loop, nodes can read:

| Placeholder | What it holds |
|---|---|
| `item` | The current item |
| `loop.index` | Its position, starting at 0 |
| `loop.count` | How many items there are |
| `loop.item` | The current item, the same as `item`. Use it where `item` means something else, such as in a Filter's condition or a Map's fields |

Outputs, on **done**:

- `results`: a list with one entry per iteration. Each entry holds every node that ran in that iteration, keyed by node id, in the [same shape as `nodes.<id>`](04-data-and-placeholders.md#nodes-inside-results).
- `count`: how many iterations ran.
- `last`: the final iteration on its own, like one entry of `results`. Empty if the list had no items.

![A For loop on the canvas with two steps connected to its each item output and a Send notification connected to its done output, with the loop's Items setting in the panel](../images/for-loop.png)

For a loop `each` whose body has a node `line`:

| Placeholder | What it holds |
|---|---|
| `{{ nodes.each.output.results[0].line.output.value }}` | What `line` produced in the first iteration |
| `{{ nodes.each.output.results.column('line').column('output').column('value') }}` | What `line` produced in every iteration, as a list |
| `{{ nodes.each.output.count }}` | How many iterations ran |
| `{{ nodes.each.output.last.line.output.value }}` | What `line` produced in the final iteration |

A node on a path that an iteration didn't take is missing from that iteration's entry. A loop inside the loop appears in each entry with its own `results`.

On the run page, use the arrows on a loop's steps to step through the iterations.

### While loop

Repeats part of the workflow while a condition is true, one iteration at a time. Use it when you don't know up front how many times to repeat: fetching every page of an API, checking a job until it's done, or trying again until a result passes a check.

| Setting | What it does |
|---|---|
| **Condition** | One `{{ }}` placeholder that is true or false, such as `{{ nodes.fetch.output.body.next_cursor }}`. The loop keeps going while it is true. |
| **Check condition after each iteration** | Off: the condition is checked before each iteration, so the loop may not run at all. On: it is checked after each iteration, so the loop runs at least once. The node is then called **Do while loop**. |
| **Maximum iterations** | The most iterations the loop may run. 100 by default, 10,000 at most. |

Connect the steps to repeat to the **each iteration** output. When the condition is false, the run continues down **done**.

Turning **Check condition after each iteration** on or off never changes what the condition means, only when it is first checked. Publishing is refused if the condition isn't a single placeholder.

If the condition is still true after **Maximum iterations**, the loop fails. Like any failed step, it then follows its [**on error** output](../03-running-workflows/01-runs.md#retries-and-error-outputs) if it has one, or fails the run.

#### What the condition reads

A check that follows an iteration reads the run's data the way a node inside that iteration does, so `nodes.fetch` is what `fetch` produced in the iteration that just finished.

The check before the first iteration has no iteration to read. Nodes inside the loop read as empty there, so allow for it: `{{ nodes.fetch == null or nodes.fetch.output.body.next_cursor }}`. With **Check condition after each iteration** on there is no such check, and `{{ nodes.fetch.output.body.next_cursor }}` is enough.

#### Inside an iteration

Nodes in an iteration can read the nodes before them in the same iteration as `nodes.<id>`, and:

| Placeholder | What it holds |
|---|---|
| `loop.index` | The iteration's position, starting at 0 |
| `loop.previous` | Every node of the iteration before this one, keyed by node id, in the [same shape as `nodes.<id>`](04-data-and-placeholders.md#nodes-inside-results). Empty on the first iteration. |

`loop.previous` is how one iteration hands data to the next. An HTTP call `fetch` asks for the next page with the cursor the previous iteration got: `https://api.example.com/issues?cursor={{ loop.previous.fetch.output.body.next_cursor.url_encode() }}`. On the first iteration the cursor is empty, so it gets the first page.

An iteration can read only the iteration before it. To keep something across more iterations, such as a running total or everything collected so far, use a [workflow variable](01-editor.md#variables) and an [Update variable](#update-variable) node.

A While loop inside a [For loop](#for-loop) can still read the For loop's `item`.

#### Outputs

On **done**, the same three as a [For loop](#for-loop):

- `results`: a list with one entry per iteration. Each entry holds every node that ran in that iteration, keyed by node id, in the [same shape as `nodes.<id>`](04-data-and-placeholders.md#nodes-inside-results).
- `count`: how many iterations ran.
- `last`: the final iteration on its own, like one entry of `results`. Empty if no iteration ran.

For a loop `pages` whose body has a node `fetch`:

| Placeholder | What it holds |
|---|---|
| `{{ nodes.pages.output.last.fetch.output.body }}` | What `fetch` got in the final iteration |
| `{{ nodes.pages.output.results[0].fetch.output.body }}` | What `fetch` got in the first iteration |
| `{{ nodes.pages.output.count }}` | How many iterations ran |

#### Waiting between iterations

The loop has no delay of its own. To check something every so often, put a [Wait](#wait) node inside the iteration:

1. A **While loop** with **Check condition after each iteration** on and the condition `{{ nodes.status.output.body.state != "done" }}`.
2. On **each iteration**, a **Wait** of 30 seconds.
3. After it, an **HTTP call** `status` that asks for the job's state.

The run is **Waiting** between checks and holds no worker. Set **Maximum iterations** to cover how long you're willing to wait: 120 iterations of 30 seconds is an hour.

On the run page, a While loop's steps are labelled **Iteration 1**, **Iteration 2**, and so on, with no total, since the loop doesn't know how many times it will run.

### Merge

Waits for parallel branches to finish, then continues once.

It waits for every branch that can still reach it. A branch that was never taken, such as the unused side of a condition, isn't waited for.

Any other node can wait the same way: turn on **Wait for all incoming branches** in its [settings](01-editor.md#configuring-a-node). Use **Merge** when you also want the branches' outputs gathered in one place.

Output: `branches`, the last node on each branch, keyed by node id, in the [same shape as `nodes.<id>`](04-data-and-placeholders.md#nodes-inside-results). For a branch that ends in a node `fetch`, `{{ nodes.join.output.branches.fetch.output.body }}` is that node's body.

### Wait

Pauses the run.

| Setting | What it does |
|---|---|
| **Wait** | **For a duration**, or **Until a time** |
| **Amount** and **Unit** | For a duration: how long, in **Seconds**, **Minutes**, **Hours**, or **Days**. Defaults to 5 minutes. |
| **Until** | For a time: a date and time, such as `2026-12-01 09:00` or `{{ trigger.send_at }}`. Times without a time zone are read as UTC. |

A time that has already passed doesn't wait. While it waits, the run is **Waiting**, and the run page shows when it resumes.

Output: `waited_until`.

### Trigger other workflow

Starts another workflow in the same workspace.

| Setting | What it does |
|---|---|
| **Workflow** | The workflow to start. It must be published and [enabled](01-editor.md#workflow-settings), and can't be this workflow. |
| **Mode** | **Wait for it to finish**, or **Start it and move on** |
| **Input** | Keys and values passed to the other workflow, which it reads as `trigger.values.<key>`, the same as a manual trigger's inputs or a form's answers. If the other workflow's first trigger is a Manual or Form trigger with **Required** inputs, give each one, or the other run and this step fail. |

Outputs:

- **Wait for it to finish**: `results`, the last node on each path of the other workflow, keyed by node id, in the [same shape as `nodes.<id>`](04-data-and-placeholders.md#nodes-inside-results). For a workflow that ends in a node `reply`, `{{ nodes.call.output.results.reply.output.value }}` is that node's value. Also `execution_id`, the ID of the other run. If the other run fails or is cancelled, this step fails.
- **Start it and move on**: `execution_id` and `status` of the run it started.

See [What a run returns](../03-running-workflows/01-runs.md#what-a-run-returns) for which nodes of the other workflow that includes, and how the other workflow can return a value it chooses.

The other run shows **Another workflow** as its trigger and links back to this run. Chains of workflows starting workflows stop at the organization's **Maximum chain depth** (10 by default), so workflows that start each other can't loop forever. The same goes for an **HTTP call** to one of this install's own webhook URLs: the run it starts counts as one level deeper in the chain.

### Terminate

Ends the run here.

| Setting | What it does |
|---|---|
| **End as** | **Complete**, **Failed**, or **Cancelled** |
| **Output** | Optional. Becomes [what the run returns](../03-running-workflows/01-runs.md#what-a-run-returns), in place of the last node on each path. |

Other branches still going are stopped too.

### Respond to webhook

Answers the request that started the run, when its [Webhook trigger](02-triggers.md#webhook) has **Respond** set to **Using a Respond to webhook node**. The run carries on after this node, so a workflow can answer quickly and then do the slow work.

| Setting | What it does |
|---|---|
| **Status code** | From 200 to 599. Defaults to 200. |
| **Headers** | Headers to send, with placeholders. A redirect is a `302` with a `Location` header. `Set-Cookie`, `Clear-Site-Data`, `Content-Security-Policy`, `Content-Length`, `Transfer-Encoding`, and `Connection` can't be set. |
| **Body** | **None**, **JSON** (the default), **Text**, or **HTML**. Sets the `Content-Type` header, unless you set one yourself. |
| **Body content** | The body, with placeholders. A JSON body must be valid JSON once the placeholders are filled in. Up to 1 MB. |

Placeholders are filled in with real values, [secrets](../04-administration/01-workspaces.md#secrets) included, just as in an [HTTP call](#http-call). Whatever the body holds goes to whoever called the webhook, so check what you send, especially if the trigger verifies requests by **Nothing**. The step's input in the run still shows secrets masked.

Only the first answer is sent. The node never fails because nothing was sent; its output says what happened:

| Output | What it holds |
|---|---|
| `sent` | `true` if the answer reached the waiting caller in time |
| `status` | The status code |
| `reason` | When nothing was sent: `not_waiting` (the caller already got the `202`), `already_responded` (another Respond to webhook node answered first), or `no_caller` (the run wasn't started by a Webhook trigger set to wait, such as a test run, a manual run, or a run of another workflow) |

A workflow can branch on `{{ nodes.reply.output.sent }}` if it needs to know. A workflow with this node can't be published unless one of its Webhook triggers is set to wait.

For example, a chat slash command must be answered within a few seconds, but the work behind it takes longer. Connect the Webhook trigger to a Respond to webhook node with:

```json
{"text": "Working on it, {{ trigger.body.user_name }}…"}
```

then follow it with the slow steps, ending in a [Chat message](#chat-message) with the result. The caller gets the acknowledgement at once, and the message arrives when the work is done.

### Respond to MCP call

Answers the tool call or resource read that started the run, through the workflow's [MCP server trigger](02-triggers.md#mcp-server). The run carries on after this node, so a workflow can answer an assistant quickly and then do the slow work, such as waiting for an approval.

Without this node, the caller gets what the run's path ends with. Use it to choose exactly what goes back, to answer before the run ends, or to report an error in your own words.

| Setting | What it does |
|---|---|
| **Answer with** | **JSON** (the default) or **Text** |
| **Content** | The answer, with placeholders. JSON must be valid once the placeholders are filled in. Up to 1 MB. |
| **Report it as an error** | Tells the caller the call failed, with the content as the reason |

Placeholders are filled in with real values, [secrets](../04-administration/01-workspaces.md#secrets) included, and sent to whoever called the server. The step's input in the run still shows secrets masked.

Only the first answer is sent. The node never fails because nothing was sent; its output says what happened:

| Output | What it holds |
|---|---|
| `sent` | `true` if the answer reached the waiting caller in time |
| `reason` | When nothing was sent: `not_waiting` (the caller stopped waiting), `already_responded` (another Respond to MCP call node answered first), or `no_caller` (the run wasn't started through the MCP server trigger, such as a test run or a manual run) |

A workflow with this node can't be published without an MCP server trigger.

For example, a `refund_order` tool whose refunds need approval: connect the tool's output to a Respond to MCP call node with

```json
{"status": "waiting_for_approval", "order": "{{ trigger.arguments.order_id }}"}
```

then an [Approval](#approval), then the HTTP call that issues the refund. The assistant hears at once that the refund is waiting, and the refund goes out when someone approves it.

## Data

### Compose

Builds a value from earlier outputs.

| Setting | What it does |
|---|---|
| **Value** | Text with placeholders, such as `Order {{ trigger.id }} shipped`, or a single placeholder, which keeps its type: `{{ item.price * item.quantity }}` is a number |
| **Parse the result as JSON** | Turn text that holds JSON into a value later nodes can read into |

Output: `value`.

Compose is useful for working something out once and using it in several places, and for building a JSON body for an HTTP call.

### Filter

Keeps the items of a list that match a condition.

| Setting | What it does |
|---|---|
| **Array** | One placeholder for a list, such as `{{ nodes.fetch.output.body.items }}` |
| **Condition** | One placeholder checked for each item, such as `{{ item.amount > 100 }}`. `item` is the item and `index` its position. Inside a For loop, the loop's own item is `loop.item`. |

Outputs: `items` (the ones that match), `count` (how many match), and `removed` (the ones that don't).

### Map

Turns each item of a list into a new item with the fields you list. Use it to pick out and rename the fields you need, or to work out new ones, without a For loop.

| Setting | What it does |
|---|---|
| **Array** | One placeholder for a list, such as `{{ nodes.fetch.output.body.items }}` |
| **Fields** | The fields each new item has, each with how to work it out, such as `email` from `{{ item.user.email.lower() }}`. `item` is the item and `index` its position. Inside a For loop, the loop's own item is `loop.item`. |

Each new item has only the fields you list. A value that is a single placeholder keeps its type, and anything else is text:

| Field | Value | Gives |
|---|---|---|
| `id` | `{{ item.id }}` | `7`, a number |
| `total` | `{{ item.price * item.qty }}` | `42.5`, a number |
| `tags` | `{{ item.tags }}` | `["a", "b"]`, a list |
| `label` | `Order #{{ item.id }}` | `"Order #7"` |
| `status` | `pending` | `"pending"` |

A field name is used as it is, so `customer.email` makes a field with a dot in its name. To nest fields, give an object: `customer` from `{{ {email: item.email, name: item.name} }}`.

Outputs: `items` (the new items, in the same order) and `count` (how many there are).

If a field can't be worked out for an item, the step fails with that item's position, such as `Item 3: …`. A list with no items gives an empty `items`.

### Extract from HTML

Scrapes values out of a web page's HTML with CSS selectors. Fetch the page with an [HTTP call](#http-call), then point this node at its body. It reads the HTML it is given and doesn't run the page's JavaScript, so a page that builds its content in the browser may have little to extract. For those, and for pages you have to click through, use [Browse](#browse), which has the same fields.

To find a selector, open the page in your browser, right-click what you want, and choose **Inspect**: the element's tag and classes, such as `span class="price"`, give the selector `span.price`.

| Setting | What it does |
|---|---|
| **HTML** | The page's HTML, such as `{{ nodes.fetch.output.body }}` |
| **Repeat for each** | Optional. A CSS selector, such as `.product`. Each match becomes an item, and the fields are looked for inside it. Leave it empty to read the page once. |
| **Fields** | The values to pick out. Each has a name, a **CSS selector** such as `h1`, `.price`, or `a.next`, what to **Read** (its text, its inner HTML, its outer HTML, or an attribute such as `href`), and whether to read **Every match** as a list instead of the first. A field with no selector reads the element it is looked for in, such as each match of **Repeat for each**. |
| **Base URL** | Optional. The page's address, such as `https://example.com/shop`. Links read from `href`, `src`, `action`, and `poster` are made absolute against it. |

Text is the element's text with its tags removed and runs of spaces and line breaks made one space. A field whose selector matches nothing is `null`, or an empty list with **Every match**.

For a shop page with `<div class="product"><a href="/p/7">Lamp</a><span class="price">$20</span></div>` for each product, set **Repeat for each** to `.product` and add these fields:

| Name | CSS selector | Read |
|---|---|---|
| `name` | `a` | Its text |
| `url` | `a` | The attribute `href` |
| `price` | `.price` | Its text |

With the base URL `https://example.com/shop`, the first item is `{"name": "Lamp", "url": "https://example.com/p/7", "price": "$20"}`.

Outputs, without **Repeat for each**: `data` (the fields) and `text` (the text of the whole page). With it: `items` (one per match, in page order), `count` (how many there are), and `text`.

Publishing refuses a selector that isn't valid CSS.

### Create file

Makes a file from text, or from base64, such as an encoded image an API sent back. Use it to give a node that takes a file, such as [Upload to S3](#upload-to-s3), a [Send email](#send-email) attachment, or an [HTTP call](#http-call) upload, something to send. See [Files](04-data-and-placeholders.md#files).

| Setting | What it does |
|---|---|
| **File name** | What the file is called, such as `report-{{ now().date('Y-m-d') }}.csv` |
| **Content** | The text, or the base64 text. A list or object is saved as JSON. |
| **Content is** | **Text**, or **Base64**, which is decoded into the file's bytes |
| **Content type** | Optional, such as `image/png`. Left empty, it's guessed from the file name. |

Output: `file`.

### Update data store

Changes an entry of the workspace's [data store](../04-administration/01-workspaces.md#data-store), which keeps typed values between runs: the time of the last fetch, tickets already handled, a count of failures in a row. A later run, or another workflow, can read what this one saved.

There's no node to read the store. Read an entry with a placeholder, `{{ store.cursor }}`, or one item of a collection with `{{ store.seen_tickets[trigger.body.id] }}`. A placeholder reads the value as it is when its step runs, so a step sees what earlier steps of the same run wrote.

| Setting | What it does |
|---|---|
| **Entry** | The entry to change. Add entries on the workspace's **Data store** page first: this node never creates one. |
| **Item key** | For a collection, which item to change, such as `{{ trigger.body.id }}`. An item that isn't there yet is added. |
| **Operation** | **Set**, **Append**, or **Increment**. Only the ones that fit the entry's type are offered. |
| **Value** | For Set and Append. Text, or a single placeholder to keep its type, so `{{ nodes.fetch.output.body }}` saves an object or an array. |
| **Amount** | For Increment. 1 by default; a negative number subtracts. |

| Operation | Works on | What it does |
|---|---|---|
| **Set** | Every type | Replaces the value. |
| **Append** | String, Array | Adds text to the end of a String, or one item to the end of an Array. Appending an array adds it as a single item: `[1, 2]` plus `[3, 4]` is `[1, 2, [3, 4]]`. |
| **Increment** | Number | Adds the amount. |

In a collection, Append and Increment on an item that isn't there yet start from empty text, an empty array, or 0, so a Number collection counts per item key with no setup.

Outputs: `entry`, `item_key`, `operation`, `before` (the value before this step, or empty for a new item), and `after`.

The value has to fit the entry's type. [Exact conversions](../04-administration/01-workspaces.md#values-and-types) happen for you, such as the text `42` to a Number. Anything else fails the step, and so does:

- An entry that doesn't exist, or one that is **Read-only**. The editor shows both in the node's settings, and they block publishing.
- A collection with no **Item key**.
- A value over 64 KB, including one that grew past it by appending, or a new value when the workspace already holds 100,000.

How changes to the store behave:

- Each change is a single step, so two runs, or two parallel branches of one run, can't lose each other's Append or Increment. With **Set**, the last one to finish wins. This was [checked with real workers](#how-parallel-changes-were-checked).
- A **step that is retried** after a failure runs again from its start. An Increment or Append adds again if its first attempt saved before the failure, so don't rely on an exact count where one extra matters.
- **Test runs** read and write the real store. Make an entry **Read-only** to keep tests from changing it.
- Values show in the run's step inputs and outputs, and on the Data store page to everyone in the workspace. Don't save secrets in them.

### Update variable

Changes one of the workflow's [variables](01-editor.md#variables) for the rest of the run. Variables are typed values that last for one run, declared under **Variables** in the workflow settings.

There's no node to read a variable. Read it with a placeholder, `{{ vars.total }}`, which gives its value as it is when the step runs, so a step sees what earlier steps of the same run wrote.

| Setting | What it does |
|---|---|
| **Variable** | The variable to change |
| **Operation** | **Set**, **Append**, or **Increment**. Only the ones that fit the variable's type are offered. They work as for [Update data store](#update-data-store). |
| **Value** | For Set and Append. Text, or a single placeholder to keep its type. |
| **Amount** | For Increment. 1 by default; a negative number subtracts. |

Outputs: `variable`, `operation`, `before`, and `after`.

The value has to fit the variable's type. [Exact conversions](../04-administration/01-workspaces.md#values-and-types) happen for you. Anything else fails the step, and so does a value over 64 KB.

How variables behave across a run:

- **Parallel branches.** Append and Increment from branches that run at the same time all apply: two branches that each add 1 add 2. With **Set**, the branch that finishes last wins, and which one that is isn't predictable, so don't Set the same variable from two branches.
- **Loops.** A variable belongs to the run, not to a loop item or iteration. One changed inside a [For loop](#for-loop) or a [While loop](#while-loop) keeps its value for the next item and after the loop, which makes a variable the way to total or collect across items.
- **Retries.** A change is saved together with its step, so a step that fails and is retried never applies its change twice.
- **Other workflows.** A workflow started by [Trigger other workflow](#trigger-other-workflow) has its own variables and doesn't see the caller's. Pass values through its inputs and read its output.
- **Secrets.** A secret, or a token a step received, is masked in the variable as it shows in the run's steps and on the run page. Later steps in the same run still read the real value, so a token saved to a variable can be used until the run ends. See [Secrets in logs](04-data-and-placeholders.md#secrets-in-logs).

#### How parallel changes were checked

Parallel branches run on separate workers, so two of them can change the same value at the same moment. To check that no change is lost, a workflow with ten parallel branches was run 200 times with 2, 4, and 8 workers, on PostgreSQL and on SQLite. Its branches Increment and Append to variables, and Increment a data store entry and a collection item.

| Database | Workers | Result |
|---|---|---|
| PostgreSQL 17 | 2, 4, and 8 | Every run ended with the right values. No step failed or was retried. |
| SQLite | 2 and 8 | The same. |
| PostgreSQL 17, with the locking removed on purpose | 8 | 68 of 200 runs lost an Increment and 29 lost an Append, so the test does catch a lost change. |

MySQL and MariaDB weren't part of this check. They use the same row locks, but if you run on one, treat parallel changes to the same value as untested.

## Integrations

### HTTP call

Makes an HTTP request.

| Setting | What it does |
|---|---|
| **Method** | `GET`, `POST`, `PUT`, `PATCH`, `DELETE`, `HEAD`, or `OPTIONS` |
| **URL** | The address, with placeholders if needed, such as `https://api.example.com/orders/{{ trigger.order_id }}` |
| **Authentication** | Optional. An **HTTP Basic** or **API token** setting from the workspace's [credentials](../04-administration/01-workspaces.md#credentials), or an entry marked **(as the caller)**, which sends a token for the person who started the run ([delegated access](../04-administration/02-administration.md#delegated-access)). |
| **Query parameters** and **Headers** | Keys and values to send |
| **Body** | **None**, **JSON**, **Form fields**, **Raw text**, or **A file** |
| **File** | For **A file**: one placeholder for a file, such as `{{ nodes.make.output.file }}`. It's sent as the body, with the file's content type unless you set a `Content-Type` header. |
| **JSON or raw body** | For **JSON**, a JSON editor: it says whether the JSON is valid as you type, and **Format** indents it. Placeholders count as values, so `{"id": {{ trigger.id }}}` is valid. |
| **Timeout (seconds)** | How long to wait for an answer. Defaults to 30. |
| **Save the response as a file** | Off by default. For downloads such as images, zips, and backups, and for any body over 1 MB. The response comes back as `file`. |
| **Follow redirects** | Follow up to 5 redirects. On by default. The authentication and headers are sent only to the host in the URL, and never over plain HTTP when the URL is HTTPS, so a redirect elsewhere doesn't get your token or password. Query parameters go with the first request only; a redirect's address is used as it is. |
| **Fail on an error status (4xx or 5xx)** | On by default. Turn it off to handle error responses yourself, for example with a condition on `status`. |
| **Allow insecure connections** | Off by default. Skips checking the server's TLS certificate, for an internal server with a self-signed certificate or one that doesn't match its address. See the warning below. |

Outputs: `status` (the status code), `ok` (true for a 2xx status), `headers`, `body`, which is decoded JSON when the response is JSON, or else text, and `file`, the response as a [file](04-data-and-placeholders.md#files), when it was saved as one or isn't text. A body over 1 MB is cut short unless the response is saved as a file.

With **Form fields**, a value that is a file, such as `{{ nodes.make.output.file }}`, is uploaded as a file (multipart).

HTTP calls can't reach private, loopback, or link-local addresses, such as `10.0.0.5` or `localhost`, unless a workspace admin lists them in the [internal-address allowlist](../04-administration/01-workspaces.md#workspace-settings).

> **Warning:** With **Allow insecure connections** on, the connection is still encrypted, but wag.run no longer checks who it's talking to. Anyone between wag.run and the server could read or change the request and the response, including any token or password sent with it. Use it only for internal servers you control. Where you can, give the server a valid certificate instead.

### Browse

Opens a page in a real browser (headless Chrome), runs steps on it such as clicking a button or typing into a field, then picks values out of the page it ends on with CSS selectors, the same way [Extract from HTML](#extract-from-html) does. Use it for pages that build their content with JavaScript, need a search or a form filled in, or load more items when you click or scroll. For a plain page, an [HTTP call](#http-call) and Extract from HTML are faster.

It needs a browser on the server. See [Browser for the Browse node](../05-self-hosting/01-self-hosting.md#browser-for-the-browse-node).

| Setting | What it does |
|---|---|
| **URL** | The page to open, such as `https://example.com/shop` |
| **Steps** | Optional. What to do on the page, in order, after it opens. See the table below. |
| **Repeat for each** and **Fields** | Optional. What to pick out of the page the steps end on, as in [Extract from HTML](#extract-from-html). Links are made absolute against the page's address. |
| **Take a screenshot** | Off by default. Saves a picture of the whole page the steps ended on as a [file](04-data-and-placeholders.md#files). It's saved when a step fails, too, which helps to see what went wrong. |
| **Timeout (seconds)** | How long everything may take, from opening the page to the last step. Defaults to 60, up to 300. |

The steps:

| Action | What it does |
|---|---|
| **Click** | Clicks the element a **CSS selector** matches, such as `button.load-more` |
| **Type into a field** | Replaces what's in the field the selector matches with the **Text to type**, such as `{{ trigger.query }}` |
| **Choose an option** | Chooses the option of a `<select>` whose `value` is the **Option value** |
| **Press a key** | Presses a **Key**, such as `Enter`, `Tab`, or `ArrowDown`, in whatever has focus |
| **Wait for an element** | Waits until something matches the selector, such as results that load after a search |
| **Scroll to the bottom** | Scrolls to the end of the page, for lists that load more as you scroll |
| **Wait a few seconds** | Waits up to 60 **Seconds** |
| **Go to another page** | Opens a **URL** in the same browser, keeping its cookies, such as a page that needs the sign-in an earlier step did |

Every step that names an element waits for it to appear, so you rarely need **Wait a few seconds**. After each step, the page gets a moment to finish loading what the step started, such as a new page after a click. Steps accept placeholders, so a step can type a value from the trigger or a [secret](../04-administration/01-workspaces.md#secrets), which is masked in the run's steps. A screenshot shows the page as it is, though, so it can show text typed into a field that isn't a password field.

To search a shop and list what it finds, set **URL** to the shop, then add **Type into a field** with `#search` and `{{ trigger.query }}`, **Press a key** with `Enter`, and **Wait for an element** with `.result`. Set **Repeat for each** to `.result`, with fields such as `name` from `h3` and `url` from the `href` attribute of `a`.

Outputs: `url` (the address the steps ended on), `title` (that page's title), `html` (its HTML after its scripts ran, empty when larger than 1 MB), the fields as in Extract from HTML (`data`, or `items` and `count` with **Repeat for each**), `text`, and `screenshot` when it is on.

A step that fails, such as a click on something that never appears, fails the node with its number, such as `Step 2 (Click): Nothing matching .next appeared in time.` Like other steps, it's retried if the node has [retries](../03-running-workflows/01-runs.md#retries) set.

The browser can't open private, loopback, or link-local addresses, such as `10.0.0.5` or `localhost`, unless a workspace admin lists them in the [internal-address allowlist](../04-administration/01-workspaces.md#workspace-settings). That holds for every request the page makes, not just the URL you enter: a page that sends the browser to an internal address, or loads something from one, is refused.

### Web search

Searches the web and returns the results, in the same shape whichever search service answers.

| Setting | What it does |
|---|---|
| **Provider** | **DuckDuckGo**, **Perplexity**, **Brave Search**, or **Tavily** |
| **Search API key** | For every provider except DuckDuckGo: a **Search API key** setting from the workspace's [credentials](../04-administration/01-workspaces.md#credentials), with the key from that service |
| **Search for** | The query, with placeholders for data, such as `{{ trigger.values.topic }}` |
| **Maximum results** | Defaults to 5, up to 20 |
| **Timeout (seconds)** | Defaults to 30 |

Outputs:

- `results`: the results, best first, each with a `title`, `url`, and `snippet`.
- `count`: how many results came back.
- `answer`: a short summary, when the service gives one: Tavily writes one from its results, and DuckDuckGo gives its summary of the topic. Empty otherwise.

DuckDuckGo has no official web search API, so this uses its Instant Answer API. It needs no key, but it answers only for well-known topics, such as people, places, and concepts with an encyclopedia entry, with a summary and related links. Most queries come back with no results. For real web results, use Perplexity, Brave Search, or Tavily, which are paid or limited by their own plans.

Searches can't reach private, loopback, or link-local addresses, like [HTTP calls](#http-call).

## Storage

### Upload to S3

Writes a file to a bucket on Amazon S3 or an S3-compatible service, such as MinIO, Cloudflare R2, Backblaze B2, or Wasabi. A file already at the same key is replaced.

| Setting | What it does |
|---|---|
| **Storage** | An **S3-compatible storage** setting from the workspace's [credentials](../04-administration/01-workspaces.md#credentials). It holds the region, endpoint, and access keys, and works for every bucket those keys can write to. |
| **Bucket** | The bucket's name, such as `backups` |
| **Key** | The file's path in the bucket, such as `backups/config-{{ now().date('Y-m-d') }}.xml` |
| **Content** | Text, such as `{{ nodes.fetch.output.body }}`, or a file from an earlier node, such as `{{ nodes.fetch.output.file }}` from an HTTP call that saves its response as a file. Files are uploaded byte for byte. A list or object is saved as JSON. |
| **Content type** | Optional, such as `application/xml`. Left empty, a file keeps its own type, and text gets one guessed from the key's extension. |
| **Storage class** | Optional. **Bucket default** unless you choose **Standard**, **Intelligent-Tiering**, **Standard-Infrequent Access**, **One Zone-Infrequent Access**, **Glacier Instant Retrieval**, **Glacier Flexible Retrieval**, or **Glacier Deep Archive**. The colder classes cost less to keep but more, or longer, to read back. Other S3-compatible services may accept only some of these. |

Outputs: `bucket`, `key`, `url` (the file's address), and `size` (in bytes).

Like HTTP calls, an upload can't reach a storage endpoint on a private, loopback, or link-local address, such as a MinIO server at `10.0.0.5`, unless a workspace admin lists it in the [internal-address allowlist](../04-administration/01-workspaces.md#workspace-settings).

If the storage service refuses the upload, the step fails with its status and message. Server errors, rate limits, request timeouts, and connection problems are retried; other refusals, such as wrong keys or a missing bucket, are not. A bucket name that isn't 3 to 63 lowercase letters, numbers, dots, and hyphens fails the step before anything is sent.

### Download from S3

Saves a file from a bucket on Amazon S3 or an S3-compatible service as a [file](04-data-and-placeholders.md#files) that later nodes can use, such as [Send email](#send-email) as an attachment or [Upload to S3](#upload-to-s3) to copy it to another bucket.

| Setting | What it does |
|---|---|
| **Storage** | An **S3-compatible storage** setting from the workspace's [credentials](../04-administration/01-workspaces.md#credentials), as for Upload to S3. Its keys need permission to read the bucket. |
| **Bucket** | The bucket's name, such as `backups` |
| **Key** | The file's path in the bucket, such as `backups/config-2026-11-27.xml` |

Outputs: `file` (the saved file, named for the last part of the key), `bucket`, `key`, `size` (in bytes), and `content_type`.

A file larger than the workspace's file size limit fails the step, as it does for an HTTP call that saves its response as a file. A key with no file fails the step too, and is not retried. Other failures, and the address and bucket-name checks, work as they do for Upload to S3.

### List S3 files

Lists the files in a bucket, in key order, such as to find the newest backups or to delete old ones in a [For loop](#for-loop).

| Setting | What it does |
|---|---|
| **Storage** | An **S3-compatible storage** setting from the workspace's credentials. Its keys need permission to list the bucket. |
| **Bucket** | The bucket's name, such as `backups` |
| **Prefix** | Optional. Only files whose key starts with this are listed, such as `backups/2026-` |
| **Limit** | Optional. The most files to list. Defaults to 100, and can be at most 1000. |

Outputs: `files` (a list where each item has a `key`, a `size` in bytes, and a `last_modified` time such as `2026-11-27T09:30:00+00:00`), `count` (how many files were listed), and `truncated` (`true` when the bucket has more matching files than the limit, so narrow the prefix to see them).

### Delete from S3

Deletes a file from a bucket. Like S3 itself, it succeeds when there is no file at the key, so a workflow can run again without failing.

| Setting | What it does |
|---|---|
| **Storage** | An **S3-compatible storage** setting from the workspace's credentials. Its keys need permission to delete from the bucket. |
| **Bucket** | The bucket's name, such as `backups` |
| **Key** | The path of the file to delete, such as `backups/config-2026-11-27.xml` |

Outputs: `bucket` and `key`.

## wag.run

These nodes read from wag.run's own [REST API](../06-integrating-and-extending/01-api.md), so a workflow can work with workspaces and workflows, such as backing up every workflow. Each has an **API token**: a **wag.run API token** setting from the workspace's [credentials](../04-administration/01-workspaces.md#credentials), which holds a wag.run [API token](../06-integrating-and-extending/01-api.md#api-tokens) with the `workflows:read` scope. The nodes act as the person who made the token, so they see the workspaces that person belongs to. The nodes call this install unless the setting's **Address** names another one.

If the API refuses the request, the step fails with its message. Only server errors, rate limits, and request timeouts are retried.

### List workspaces

Lists the workspaces the token's person belongs to.

Outputs: `workspaces`, each with its `slug`, `name`, and `url`, and `count`.

### List workflows

Lists the workflows in **Workspace**, given by its slug, such as `{{ item.slug }}` inside a [For loop](#for-loop) over workspaces. Turn on **Include definitions** to get each workflow's `definition` too: its draft, in the same format as an [exported](01-editor.md#export-and-import) workflow.

Outputs: `workflows`, each with its `id`, `name`, `description`, `enabled`, `published_version`, `inputs`, and `url`; `count`; and `workspace`, the slug you gave, so steps inside a loop over the workflows can still tell which workspace they came from.

### Get workflow

Gets the workflow with **Workflow id** in **Workspace**, with its definition.

Outputs: `workflow` and `workspace`.

### Example: backing up every workflow

This saves every workflow to an S3 bucket each week, one file per workflow, in a folder named for the day, such as `2026-11-27 wag-run workflows`. Each file can be [imported](01-editor.md#export-and-import) as it is.

1. A [Schedule](02-triggers.md#schedule) trigger on the cron schedule `0 0 * * 5`: Fridays at midnight.
2. **List workspaces**.
3. A **For loop** over `{{ nodes.workspaces.output.workspaces }}`.
4. On its **each item** output, **List workflows** with **Workspace** `{{ item.slug }}` and **Include definitions** on.
5. A second **For loop** over `{{ nodes.workflows.output.workflows }}`.
6. On its **each item** output, [Upload to S3](#upload-to-s3) with **Content** `{{ item.definition }}` and this **Key**:

```text
{{ execution.started_at.date('Y-m-d') }} wag-run workflows/{{ nodes.workflows.output.workspace }}/{{ item.name.slug() }}-{{ item.id }}.workflow.json
```

The folder is named for the day the run started, so a run that crosses midnight still fills one folder.

## AI

### LLM call

Sends a prompt to a large language model and returns its answer.

| Setting | What it does |
|---|---|
| **AI provider key** | An **AI provider key** setting from the workspace's [credentials](../04-administration/01-workspaces.md#credentials) |
| **Model** | The provider's model name, such as `claude-sonnet-5-5`. Click **Load models** to list the models your key can use, then pick one from **Choose a model**. You can still type a name the list doesn't have, such as a model that just came out or a deployment name. |
| **Instructions** | Optional. A system prompt that sets how the model should behave. |
| **Prompt** | What to ask, with placeholders for data, such as `Summarize this ticket: {{ trigger.body.description }}` |
| **Images and documents** | Optional. One placeholder for a [file](04-data-and-placeholders.md#files) or a list of files for the model to read: images, PDFs, or text files. Any other kind of file fails the step. |
| **Response** | **Free text**, or **Structured data** |
| **Structured fields** | For structured data: the fields the model must return. For each, a **Key**, a **Type** (**Text**, **Number**, **Whole number**, **Yes/no**, or **List of text**), a **Description** to guide the model, and whether it's **Required**. |
| **Timeout (seconds)** | Defaults to 120 |

Outputs:

- **Free text**: `text`, the model's answer.
- **Structured data**: `data`, with one value per structured field, such as `{{ nodes.classify.output.data.category }}`.
- Both: `usage.input_tokens` and `usage.output_tokens`.

Structured data is the way to use an LLM's answer in logic: ask for a `category` or an `urgent` yes/no, then branch on it with **Conditional logic** or **Switch**.

Supported providers are Anthropic, OpenAI, Google Gemini, Mistral, Groq, xAI, DeepSeek, OpenRouter, Cohere, Ollama, and any OpenAI-compatible endpoint.

A **Base URL** on a private, loopback, or link-local address, such as a self-hosted Ollama server, needs the workspace's [internal-address allowlist](../04-administration/01-workspaces.md#workspace-settings). So does Ollama with no base URL, which calls `localhost:11434`.

### MCP tool call

Calls one tool on a remote [MCP](https://modelcontextprotocol.io) server and returns its answer. Use it for any service that offers an MCP server. It's the other side of wag.run's own [MCP server](../06-integrating-and-extending/01-api.md).

| Setting | What it does |
|---|---|
| **Server URL** | The server's streamable HTTP endpoint, such as `https://mcp.example.com/mcp`. Placeholders can be used. |
| **Authentication** | Optional. An **MCP server (OAuth)**, **API token**, **HTTP Basic**, or **OAuth 2.0** setting from the workspace's [credentials](../04-administration/01-workspaces.md#credentials), sent with every request to the server, or an entry marked **(as the caller)** ([delegated access](../04-administration/02-administration.md#delegated-access)). Most hosted MCP servers sign in with an [MCP server (OAuth)](../04-administration/01-workspaces.md#mcp-servers) setting, which needs only the server's URL. |
| **Tool** | The tool's name, such as `search_issues` |
| **Arguments** | A JSON object of the tool's arguments, with placeholders for data, such as `{"query": "{{ trigger.values.query }}", "limit": 10}` |
| **Fail when the tool reports an error** | On by default. Turn it off to carry on with the tool's error message as its output, with `is_error` true. |
| **Timeout (seconds)** | Defaults to 60 |

**Load tools**, under **Tool**, lists the server's tools, using the node's server URL and authentication. Pick one from **Choose a tool** to see what it does and its parameters. If **Arguments** is empty, it's filled in with the tool's required parameters to start from. Loading tools needs a server URL without placeholders.

Outputs:

- `text`: the text the tool returned.
- `data`: the tool's structured content, if it returns any, such as `{{ nodes.search.output.data.total }}`.
- `is_error`: true when the tool said it failed.
- `files`: images and audio the tool returned, as [files](04-data-and-placeholders.md#files).
- `content`: every part of the answer as the server sent it. An image or audio part has a `file` instead of its base64 `data`.

A tool that reports an error, or a server that refuses the request or answers with an error, such as an unknown tool, fails the step without retrying. A server that times out or can't be reached is retried, if the node has **Retries**.

Like an [HTTP call](#http-call), a server on a private, loopback, or link-local address needs the workspace's [internal-address allowlist](../04-administration/01-workspaces.md#workspace-settings). Redirects aren't followed, so the authentication only goes to the server URL. A run started through your own install's MCP server counts as one level deeper in the chain, like one started by [Trigger other workflow](#trigger-other-workflow), so workflows that start each other this way stop at the **Maximum chain depth**.

## Messaging

### Send email

| Setting | What it does |
|---|---|
| **To**, **CC**, **BCC** | Addresses, separated by commas, such as `{{ trigger.email }}, ops@example.com` |
| **Reply to** | Optional |
| **Subject** | |
| **Format** | **Plain text** or **HTML** |
| **Body** | |
| **Attachments** | Optional. One placeholder for a [file](04-data-and-placeholders.md#files) or a list of files, such as `{{ nodes.fetch.output.file }}`. |
| **Send through** | Optional. An **SMTP server** setting from the workspace's [credentials](../04-administration/01-workspaces.md#credentials), or a connected account that can send email, such as a Google account. Leave it empty to send through the organization's [email settings](../04-administration/02-administration.md#email). |

Outputs: `to` (the addresses it was sent to), `subject`, and `message_id`.

Through a Google account, the email is sent with Gmail and comes from that account's address, so the **From address** and **From name** in the email settings don't apply. The account needs the Gmail permission, which Google accounts connected before it was added get when you **Reconnect** them.

### Send notification

Sends a message to people in wag.run. Each person receives it in their [Inbox](../03-running-workflows/02-people.md#the-inbox), by email, or both, as they choose under **Preferences → Notifications**. To email someone no matter what they chose, or someone without an account, use **Send email**.

| Setting | What it does |
|---|---|
| **Recipients** | People with an account |
| **Title** | |
| **Message** | |
| **Link** | Optional. Where opening the item goes. Defaults to this run. It must be a web address that starts with `http://` or `https://`: any other link fails the step. |

Outputs: `recipients` (the user IDs notified) and `count`.

### Chat message

Posts a message to a Slack, Mattermost, Microsoft Teams, Discord, or Google Chat channel, through an **incoming webhook**: a secret address the chat app gives you that posts to one channel.

| Setting | What it does |
|---|---|
| **Chat webhook** | A **Chat webhook** setting from the workspace's [credentials](../04-administration/01-workspaces.md#credentials) |
| **Message** | The text to post |

Outputs: `service` and `status` (the HTTP status the chat service answered with).

#### Setting up a chat webhook

1. In the chat app, add an incoming webhook to the channel and copy its URL.
2. In wag.run, open the workspace's **Credentials** page, choose **Add credential**, and pick the **Chat webhook** type.
3. Give it a **Description**, such as `Slack #releases`, choose the **Service**, and paste the URL into **Webhook URL**.
4. In a workflow, add a **Chat message** node, pick the credential under **Chat webhook**, and write the **Message**. Placeholders work, such as `Released {{ trigger.tag }}`.

Each webhook posts to one channel. To post to several channels, add a webhook and a credential for each.

Anyone who has a webhook URL can post to its channel, so wag.run keeps it encrypted like a secret, and only workspace admins can see it. If a URL leaks, delete the webhook in the chat app, create a new one, and paste it into the credential.

| Service | Choose this **Service** |
|---|---|
| Slack | **Slack (or Mattermost)** |
| Mattermost | **Slack (or Mattermost)** |
| Microsoft Teams | **Microsoft Teams (Workflows webhook)** |
| Discord | **Discord** |
| Google Chat | **Google Chat** |

The service decides the shape of the request. With the wrong service, the chat app usually refuses it and the step fails with its answer, though a Teams workflow may accept the request and then post nothing.

#### Slack

Incoming webhooks belong to a Slack app. You need permission to install apps in the workspace, or a Slack admin's approval.

1. Go to [api.slack.com/apps](https://api.slack.com/apps) and choose **Create New App → From scratch**. Name it something people will recognize as the sender, such as `wag.run`, and pick the workspace.
2. Under **Features → Incoming Webhooks**, turn on **Activate Incoming Webhooks**.
3. Choose **Add New Webhook to Workspace** (or **Add New Webhook**), pick the channel, and choose **Allow**.
4. Copy the URL under **Webhook URLs for Your Workspace**. It starts with `https://hooks.slack.com/services/`.

The same app can have one webhook per channel. To post to a private channel, add the app to the channel first.

Messages use Slack's formatting: `*bold*`, `_italic_`, `` `code` ``, and links written as `<https://example.com|the text>`.

#### Mattermost

Mattermost accepts the same request as Slack.

1. In Mattermost, open the product menu and choose **Integrations → Incoming Webhooks → Add Incoming Webhook**.
2. Give it a title, pick the channel, and save.
3. Copy the URL. It looks like `https://mattermost.example.com/hooks/…`.

If **Integrations** is missing, a system admin needs to turn on incoming webhooks under **System Console → Integrations → Integration Management**.

Messages use Markdown: `**bold**`, `_italic_`, and `[the text](https://example.com)`.

If your Mattermost server is on a private network, a workspace admin must add its address to the workspace's [internal-address allowlist](../04-administration/01-workspaces.md#workspace-settings). Otherwise the step fails because the address is internal.

#### Microsoft Teams

Teams' original incoming webhooks (Office 365 connectors) are being retired. wag.run posts to a webhook made with Teams' **Workflows** app instead, and sends the message as an Adaptive Card, which is what that webhook expects.

1. In Teams, open the channel, choose **⋯ → Workflows**, and pick the template **Send webhook alerts to a channel** (also called **Post to a channel when a webhook request is received**).
2. Name the workflow, sign in if asked, and confirm the team and channel.
3. Choose **Add workflow**, then copy the URL Teams shows. You can find it again later in the Workflows app, on the workflow's **When a Teams webhook request is received** step, as the **HTTP POST URL**.

Keep the template's steps as they are: it loops over the cards in the request and posts each one, which is how wag.run's message arrives. If you build the workflow yourself instead, set **Who can trigger the flow** on the webhook step to **Anyone**. wag.run doesn't sign in to Microsoft.

The workflow posts as **Workflows** on behalf of the person who created it, and runs under their Microsoft 365 account. If that person leaves, the workflow stops, so consider creating it with a shared account. Workflows can't post to private channels as the flow bot.

Messages support a little Markdown: `**bold**`, `_italic_`, lists, and `[the text](https://example.com)`.

#### Discord

You need the **Manage Webhooks** permission on the server.

1. Open **Server Settings → Integrations → Webhooks** and choose **New Webhook**.
2. Name it, such as `wag.run`, pick the channel, and optionally set an avatar.
3. Choose **Copy Webhook URL**. It starts with `https://discord.com/api/webhooks/`.

Discord limits a message to 2,000 characters, so a longer one fails. Messages use Markdown: `**bold**`, `*italic*`, `` `code` ``, and `[the text](https://example.com)`.

#### Google Chat

Webhooks need a Google Workspace account. They can't be added from the Chat mobile app.

1. In Google Chat on the web, open the space, click the arrow next to its name, and choose **Apps & integrations**.
2. Choose **Add webhooks**, give it a name and an optional avatar URL, and choose **Save**.
3. Copy the URL. It starts with `https://chat.googleapis.com/v1/spaces/`.

If **Add webhooks** is missing, your Google Workspace administrator has turned off incoming webhooks for your organization.

Messages use Google Chat's formatting: `*bold*`, `_italic_`, `~strikethrough~`, `` `code` ``, and links written as `<https://example.com|the text>`.

#### Testing a chat webhook

Add a **Chat message** node after a **Manual** trigger and use **Test draft**. The step's output shows `status`, the HTTP status the chat app answered with.

If the step fails, its error includes the chat app's answer. Common causes:

| Answer | Likely cause |
|---|---|
| `404` or `410` | The webhook was deleted, or the URL was copied incompletely |
| `400` | The **Service** doesn't match the app the URL belongs to, or the message is too long |
| `401` or `403` | Slack: the app was removed from the workspace or channel. Teams: the workflow isn't set so that **Anyone** can trigger it |
| `429` | Too many messages. The step is retried if the node has [retries](../03-running-workflows/01-runs.md#retries-and-error-outputs). |
| Internal address | The chat server is on a private network and isn't on the workspace's internal-address allowlist |

## People

### Approval

Pauses the run until enough of the chosen approvers approve, or it's rejected. It continues down **approved** or **rejected**.

### Task

Pauses the run until someone fills in a form, then continues with their answers.

Both are covered in [Approvals, tasks, and the Inbox](../03-running-workflows/02-people.md).
