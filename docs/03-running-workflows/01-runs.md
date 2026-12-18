# Runs

A run is one time a workflow runs, from its trigger to the last step. wag.run records every run, with each step's input, output, and error, so you can see exactly what happened.

## Starting runs

Runs start when a workflow's trigger fires: a webhook call, a schedule, a form submission, another workflow, or someone clicking **Run**. Every run uses the workflow's **published** version and stays on that version until it finishes, even if a newer one is published while it's going.

To run a workflow by hand, it needs a [Manual trigger](../02-building-workflows/02-triggers.md#manual). Click **Run** in the editor, fill in the inputs, and click **Start run**. You need the **Editor** or **Admin** role.

## Test runs

A test run uses the **draft** instead of the published version, so you can try changes before publishing them.

1. In the editor, click **Test draft**. Once the workflow has been published, it's in the menu next to **Run**.
2. Give the trigger something to work with:
   - For a **Manual** trigger, fill in its inputs.
   - For other triggers, enter sample data as JSON, in the shape the trigger would receive. For a webhook, that could be `{"body": {"order_id": 1042}}`. The editor says whether the JSON is valid, and **Format** indents it.
3. Click **Start test run**.

A test run does everything a real run does, **including sending emails, posting messages, and calling other services**. It's marked **Test** in the run list.

![The Test draft dialog for a webhook-triggered workflow, with sample JSON such as {"body": {"order_id": 1042}} marked valid, the Format button, and Start test run](../images/test-draft-dialog.png)

Webhooks, forms, and schedules keep using the published version while you test.

## The run list

**Runs** in the sidebar lists every run in the workspace, newest first, with its workflow, status, trigger, start time, and duration. The list updates by itself as runs start, are queued, and finish. A queued run shows **Queued** with the time it was queued in place of a start time. Filter it by workflow, by status, or by the days runs started on, from one day to another (in UTC). The search box finds a run by its reference, such as `#3f9c2a1b`, or by any text in its input, output, or error, such as an order number or a customer's email. Values that were [masked](../07-reference/01-glossary.md#masking) are searched as their masks, so a search can't find a run by a secret it used. The **Runs** button in the editor opens the list filtered to that workflow.

![The Runs list with runs of several workflows in different statuses, one marked Test, the workflow and status filters at the top, and the stop button beside a running run](../images/runs-list.png)

## The run page

Open a run to see it drawn on the workflow's canvas. While the run is going, the page updates by itself every couple of seconds: each node shows its status, and the connections being followed are animated.

The controls in the canvas's bottom left corner zoom it, fit the whole workflow in view, lock or unlock it so it can't be moved or clicked, and show it full screen.

Alongside the canvas, **Steps** lists every step in the order it ran. Click a step, on the list or on the canvas, to see:

- Its **Input**: the settings it ran with, with placeholders filled in. Where a setting had placeholders, tick **Show placeholders** to read it as it was typed, such as a While loop's condition. The box is greyed out when none of the step's settings had placeholders. A step that ran more than once in place, such as a While loop checking its condition after each pass, shows what its latest check filled in.
- Its **Output**, or its **Error**.
- Its **Attempts**, if it was retried.
- For an approval or task, who it was sent to and when it's due.
- For **Trigger other workflow**, a link to the run it started.

Inputs and outputs are shown as JSON. Use the arrows beside an object or array to fold it away, and click into the JSON and press Cmd/Ctrl+F to search it. The run's **Trigger input** and **Run output** work the same way.

Click **Back** to return to the list.

To give the canvas more room, hide the steps panel with the panel button in the top right corner, or by double-clicking its left edge. Drag the edge to make the panel wider or narrower. wag.run remembers both in your browser.

![A run page with the run drawn on the canvas, each node showing its status, and an HTTP call step selected beside it, showing its Input with Show placeholders, its Output as folding JSON, and its Attempts](../images/run-page.png)

Also on the page:

- **Trigger input**: what the trigger received.
- **Variables**: the workflow's [variables](../02-building-workflows/01-editor.md#variables) with their values in this run, kept up to date while the run is going. Each **Update variable** step also shows the value before and after in its output.
- **Run output**: [what the run returns](#what-a-run-returns).
- **Not reached yet** or **Not run**: nodes the run hasn't reached, or didn't take.
- **Started by run …**: for a run started by another workflow, a link to the run that started it.
- **Open workflow**: back to the editor.

### Loops

Nodes inside a [For loop](../02-building-workflows/03-actions.md#for-loop) run once per item, and nodes inside a [While loop](../02-building-workflows/03-actions.md#while-loop) once per iteration. Select one, then use **Previous iteration** and **Next iteration** to step through them and see each one's input and output. A For loop's are labelled **Iteration 1 of 3**. A While loop's are labelled **Iteration 1**, with no total, since the loop doesn't know how many times it will run.

![A step inside a For loop selected on the run page, labelled Iteration 2 of 3, with the Previous iteration and Next iteration buttons and that iteration's input and output](../images/run-loop-iterations.png)

### Waiting runs

A waiting run shows what it's waiting for: **Resumes** with a time for a **Wait** node, or **Times out** with a time for an approval or task.

## What a run returns

A run's output is what the workflow returns. A [Trigger other workflow](../02-building-workflows/03-actions.md#trigger-other-workflow) node that waits for the run receives it, the [API and MCP server](../06-integrating-and-extending/01-api.md) return it as the run's `output`, and the run page shows it as **Run output**.

Unless you choose otherwise, a run returns the last node on each path, keyed by node id, in the [same shape as `nodes.<id>`](../02-building-workflows/04-data-and-placeholders.md#nodes-inside-results):

- A workflow with one path returns its last node.
- A workflow that splits into several paths returns the last node of each.
- Paths that meet at a **Merge**, or at a node set to **Wait for all incoming branches**, carry on as one path, so the nodes before it aren't returned.
- A path that ends in a **For loop** returns the loop, with its `results`.
- Nodes in the middle of a path aren't returned. Their outputs are still on the run page.
- A path the run didn't take returns nothing.

For example, a workflow with one path that ends in a node `summary` and another that ends in a node `total` returns:

```json
{
  "summary": { "output": { "value": "3 new orders" }, "port": "main" },
  "total": { "output": { "value": 59.97 }, "port": "main" }
}
```

Because this follows the shape of the workflow, adding a node to the end of a path changes what the run returns. To return a value you choose, end the run with a [Terminate](../02-building-workflows/03-actions.md#terminate) node and set its **Output**. That value becomes the run's output, in place of the last node on each path.

## Statuses

| Status | Meaning |
|---|---|
| **Queued** | Waiting to start, because its workflow has already started as many [runs that minute](#runs-per-minute) as it may |
| **Running** | Steps are being worked on |
| **Waiting** | Paused on a Wait, an approval, a task, or another workflow it started |
| **Complete** | Finished |
| **Failed** | A step failed and nothing handled the error, or a **Terminate** node ended it as failed |
| **Cancelled** | Someone cancelled it, a newer run replaced it, a **Terminate** node ended it as cancelled, it was too many levels deep in a chain of workflows starting workflows, or its workflow already had 1,000 runs [queued](#runs-per-minute) |
| **Skipped** | Never started, because the workflow runs one at a time and another run was going |

When a run fails, the owner of the workflow gets an item in their [Inbox](02-people.md#the-inbox) and an email. They can turn either off under **Preferences → Notifications**.

## Cancelling a run

To stop a run that is queued, running, or waiting, click **Cancel run** on its page, or the stop button beside it in the **Runs** list. You need the **Editor** or **Admin** role. Steps still open are cancelled, any workflows it started are cancelled too, and open approvals and tasks are withdrawn.

## Retries and error outputs

Any step can fail: a service doesn't answer, an expression has a typo, an approval times out. Each action node has two ways to deal with failure, on the **Behavior** tab of its settings.

### Retries

**Retries** is how many more times to try the step after it fails. It's 0 by default. **Backoff (s)** is how long to wait before the first retry, 30 seconds by default. Each retry waits twice as long as the one before, so with 3 retries and a 30-second backoff, the retries happen after 30 seconds, 1 minute, and 2 minutes.

Retries suit failures that might go away on their own, like a service that's briefly down. Some failures are never retried because trying again can't help, such as a setting that isn't valid.

### The "on error" output

Tick **Add an "on error" output** to give the node an **on error** output to connect. If the step still fails after its retries, the nodes connected to **on error** run instead, and the run carries on as if nothing went wrong.

Nodes connected to **on error** can read what happened:

| Placeholder | What it holds |
|---|---|
| `error.message` | The error |
| `error.attempt` | Which attempt failed last |

For example, connect a **Send notification** to an HTTP call's **on error** output with the message `Couldn't update the order: {{ error.message }}`.

### Re-running from the failed step

When a run fails at a step and nothing caught the failure, its page shows **Re-run from failed step**. Use it once whatever went wrong is fixed outside the workflow: a service is back up, a password has been corrected, a file has arrived. You need the **Editor** or **Admin** role.

A re-run carries on in the same run:

- Steps that finished keep their results and aren't run again.
- The failed step runs again as a new attempt, with its retries counted from the start.
- Steps the failure stopped pick up again. A loop carries on from the item it was on, and a merge keeps the branches that had already arrived. A step that was queued, running, or waiting (on a timer, an approval, a task, or another workflow) starts over, so an approval is asked for again.
- The run stays on the workflow version it started on and acts as the same person. To try a changed workflow, publish it and start a new run.

A step that had already done part of its work when it failed, or was stopped halfway, does that work again. Check what the failed step changed before re-running a workflow that isn't safe to repeat.

Runs keep the real values behind their [masks](../02-building-workflows/04-data-and-placeholders.md#secrets-in-logs) only while they're going, and later steps may need them, such as a token a login step received. So a failed run that masked something keeps those values, encrypted, for 24 hours, and its page says when they'll be removed. After that it can't be re-run. A failed run that masked nothing can be re-run until its logs are deleted. Self-hosters can change the 24 hours with `RERUN_KEEP_VALUES_HOURS` (see [Settings](../05-self-hosting/01-self-hosting.md#settings)); `0` keeps nothing.

Some failed runs can't be re-run: a run that failed before its first step or was ended by a **Terminate** node has no failed step to go back to, and a run that another workflow started and waited on is re-run from that workflow's run instead. The run's page says which applies. Every re-run is recorded in the audit log.

## Running one at a time

By default, a workflow can have any number of runs going at once. To change that, open the [workflow settings](../02-building-workflows/01-editor.md#workflow-settings) and set **Concurrent runs**:

- **One at a time, skip new runs**: while a run is going, new ones are recorded as **Skipped**. Good for a schedule that mustn't overlap with itself.
- **One at a time, new run cancels the previous**: a new run cancels the one that's going. Good when only the latest data matters.

A run counts as going while it is **Running** or **Waiting**.

## Runs per minute

Each workflow can start up to 60 runs a minute. This keeps a loop from running away, such as a workflow that creates a GitHub tag and is itself triggered by new tags.

Runs past the limit are recorded as **Queued** and wait their turn. Every minute, queued runs start, oldest first, as far as the limit allows. While a workflow has runs queued, new runs join the queue behind them, so runs always start in the order they came in. A burst of webhooks, or a check that finds more new items than the limit, still runs in full, spread over the following minutes.

A queued run starts like a new one:

- The workflow's [concurrent runs](#running-one-at-a-time) setting applies when the run starts, not when it was queued. A queued run doesn't count as going, so it doesn't make new runs skip or cancel.
- A step waiting on a queued run, such as a **Trigger other workflow** node set to **Wait for it to finish**, keeps waiting until that run starts and finishes.
- A disabled workflow's queued runs stay queued, and start once it's enabled again. To drop them, cancel them from the **Runs** list.

A workflow can have up to 1,000 runs queued. Past that, new runs are recorded as **Cancelled** with the reason. A queue that long usually means a loop.

An organization admin sets the default under **Org settings → General → Maximum runs per minute**. To give one workflow a different limit, turn on **Override run limit** in its [workflow settings](../02-building-workflows/01-editor.md#workflow-settings). Test runs are never limited or queued.

## How long runs are kept

Run logs are deleted once they're older than the retention period, checked every hour. Completed, failed, cancelled, and skipped runs are all removed the same way. Runs that are queued or still going are never removed. The period is set at three levels, and the most specific one wins:

1. **The organization's default**, under **Org settings → General**. 30 days unless changed, or keep forever.
2. **The workspace**, under **Settings → General**, which can use its own period.
3. **The workflow**, under its workflow settings, with **Override log retention**.
