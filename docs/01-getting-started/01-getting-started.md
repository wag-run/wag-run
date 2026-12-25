# Getting started

This guide walks you through signing in, finding your way around, and building your first workflow: a large-order alert that checks an amount and notifies you when it is over a limit. It takes about ten minutes.

You need an account on a wag.run install and the **Editor** or **Admin** role in a workspace. If you can't see **Workflows** in the sidebar, ask a workspace admin to change your role.

## 1. Sign in

Open your wag.run address, enter your email, and choose **Continue**. Then sign in with your password, or with a sign-in provider button such as **Sign in with Okta** if your install has one set up. If you're in more than one organization, you first choose which to sign in to. **Not you?** takes you back to change the email.

![The sign-in page after entering an email and choosing Continue, with the password field, a 'Sign in with SSO' button, and the Not you? link](../images/sign-in.png)

- **Invited by email?** Open the invitation link to create your account and join. If your install has a sign-in provider, you can also just sign in with it: that accepts the invitation too. If you weren't invited to a workspace, you get one of your own when you first sign in, unless your organization has turned that off. Invitations expire, so ask for a new one if yours no longer works.
- **First person on a new install?** Register an account, and give your organization a name, or leave it blank to name it after you, such as "Ada's organization". The first account becomes the organization admin, gets a workspace named after it, such as "Ada's workspace", and its email address counts as confirmed. To set up an install, see [Self-hosting](../05-self-hosting/01-self-hosting.md).

Once you're in, open **Preferences** from the account menu at the bottom of the sidebar to turn on two-factor authentication. If your organization requires it, you're asked to set it up the first time you sign in with a password.

Changing your email under **Preferences → Profile** doesn't take effect until you open the link sent to the new address. Until then your account keeps its old email, and **Cancel change** drops the request. Changing or resetting your password signs out your other browsers, API tokens, and connected apps.

## 2. Find your way around

The sidebar shows the current workspace at the top. Use it to switch workspaces. If you're in more than one organization, it lists each organization's workspaces under its name, and **Switch to** opens an organization where you have none. Below it:

| Item | What it's for |
|---|---|
| **Overview** | The workspace's workflows and the approvals and tasks waiting on you |
| **Workflows** | Create, import, and open workflows |
| **Runs** | Every run in the workspace, newest first, searchable and filterable by workflow, status, and date |
| **Data store**, **Secrets**, **Credentials** | Shared values and sign-in details your workflows use |
| **Settings** | A **General** tab for the workspace's own settings (Admins), and a **Members** tab for who's in the workspace and their roles. Admins add, change, and remove people |
| **Audit log** | Changes to the workspace's workflows, secrets, credentials, and membership (Admins) |

On a wide screen, drag the sidebar's right edge to make it wider or narrower. Drag it all the way in to shrink it to icons, and drag it back out, or double-click the edge, to open it again. wag.run remembers the width in your browser.

Organization admins also see **Org settings** in the account menu, for workspaces, users, sign-in, email, masking, and organization-wide defaults.

Your **Inbox** is in the account menu at the bottom of the sidebar. It collects approvals and tasks assigned to you, failed runs of workflows you own, and messages from workflows, across all your workspaces. A red dot on your avatar means something in it is unread.

![The sidebar with the workspace menu at the top, the Overview, Workflows, Runs, Data store, Secrets, Credentials, Settings, and Audit log items, and the account menu open at the bottom showing Inbox with an unread count, Preferences, and Org settings](../images/sidebar.png)

> **Tip:** If your workspace has the demo workflows (**Refund approval**, **Order status updates**, **New hire onboarding**, **Daily post digest**, and **Expense report**), open one to see a finished workflow before building your own.

## 3. Create a workflow

1. Go to **Workflows** and click **New workflow**.
2. Name it `Large order alert` and click **Create and open**.

The editor opens with three areas:

- **Node palette** on the left. Click a node to add it after the selected one or drag it onto the canvas.
- **Canvas** in the middle, where you arrange and connect nodes.
- **Settings panel** on the right, which shows the selected node's settings, or the workflow's settings when nothing is selected.

![The editor with the node palette on the left, the canvas in the middle, the settings panel on the right, and the toolbar along the top showing Draft saved](../images/editor-layout.png)

Your changes save to a draft as you go. The toolbar shows **Draft saved** with the time.

## 4. Set up the trigger

Every workflow starts with a trigger. A new workflow already has one: the **Run manually** node on the canvas, a Manual trigger that starts the run by hand.

1. Click the **Run manually** node to select it.
2. In the settings panel, find **Inputs to ask for** and click **Add** twice to add two inputs:

   | Key | Label | Type | Required |
   |---|---|---|---|
   | `customer` | Customer | Text | Yes |
   | `amount` | Amount | Number | Yes |

Whoever runs the workflow fills in these inputs. Later nodes can read them as `trigger.values.customer` and `trigger.values.amount`.

![The Run manually trigger selected, with its settings panel showing Inputs to ask for: a required Text input with the key customer and a required Number input with the key amount](../images/manual-trigger-inputs.png)

## 5. Add a condition

1. With the trigger selected, click **Conditional logic** in the palette. It's added and connected after the trigger.
2. Set **Condition** to:

   ```text
   {{ trigger.values.amount > 500 }}
   ```

The node now has two outputs, **true** and **false**. A condition must be one `{{ }}` placeholder that is true or false, and publishing is refused if it isn't.

## 6. Send a notification

1. Drag **Send notification** from the palette onto the canvas.
2. Drag from the condition's **true** output to the new node's input to connect them.
3. In its settings:
   - **Recipients**: choose yourself.
   - **Title**: `Large order from {{ trigger.values.customer }}`
   - **Message**: `{{ trigger.values.customer }} placed an order for {{ trigger.values.amount.number_format(2) }}.`

Instead of typing placeholders, you can click **Insert data** on a field and pick a value from the trigger or an earlier node.

Leave the **false** output unconnected. When the amount is 500 or less, the run takes that output and finishes there.

![The Large order alert workflow on the canvas: Run manually connected to Conditional logic, whose true output connects to Send notification and whose false output is left unconnected](../images/large-order-alert-canvas.png)

## 7. Test the draft

1. Click **Test draft** in the toolbar. (Once the workflow is published, **Test draft** moves into the menu next to **Run**.)
2. Enter a customer and an amount over 500, then click **Start test run**.

A test run does everything a real run does, including sending emails and calling other services, so be careful with workflows that contact people outside your team.

You land on the run page. The canvas shows how far the run got, and you can click any step to see its input, output, and any error. You should also have a new item in your Inbox.

![The run page for a completed test run of Large order alert, marked Test, with every step complete on the canvas and the Send notification step selected, showing its input and output](../images/large-order-alert-test-run.png)

Run another test with an amount under 500. This time the run stops after the condition and no notification is sent.

If something is wrong, the editor lists what to fix under **Fix these before testing the draft**.

## 8. Publish and run

1. Back in the editor, click **Publish**. The workflow becomes version 1, and the toolbar shows **Published v1**.
2. Click **Run**, which now appears in the toolbar, fill in the inputs, and click **Start run**.

This time the run uses the published version.

From now on, your edits go into a new draft. The published version keeps running unchanged until you publish again. If you change your mind, use **Discard draft** to go back to the published version.

## 9. Follow your runs

**Runs** in the sidebar lists every run in the workspace, with its trigger, status, start time, and duration. Open one to see it on the canvas:

- Each step shows its status. Click it for its input, output, and error, and each attempt if it was retried.
- A waiting run shows what it's waiting for, such as **Resumes** with a time for a Wait node, or **Times out** for an approval.
- Editors and Admins can **Cancel run** while it's running or waiting.

Run logs are kept for the workspace's retention period, then removed.

## 10. Try an approval

To see people in the loop, add an approval before the notification:

1. Right-click the connection from **true** to **Send notification** and choose **Delete connection**.
2. Select the condition node and click **Approval** in the palette. It's added and connected to the **true** output.
3. Set **Approvers** to yourself, **Approvals needed** to `1`, and **Title** to `Approve order for {{ trigger.values.customer }}`.
4. Connect the approval's **approved** output to **Send notification**.
5. Test the draft with an amount over 500.

The run's status changes to **Waiting**. Open **Inbox** from the account menu, open the request, and click **Approve**. The run continues and sends the notification. Click **Reject** instead, and it continues down the **rejected** output.

## Keyboard shortcuts in the editor

| Action | Shortcut |
|---|---|
| Undo | ⌘Z or Ctrl+Z |
| Redo | ⇧⌘Z or Ctrl+Y |
| Copy, cut, paste | ⌘C, ⌘X, ⌘V or Ctrl+C, Ctrl+X, Ctrl+V |
| Delete selected | ⌫ |

Right-click a node or the canvas for the same actions.

## Key concepts

For a quick definition of any term, see the [Glossary](../07-reference/01-glossary.md).

### Organization

The top level: one per wag.run install. Organization admins manage users, workspaces, sign-in options, email settings, and organization-wide defaults. Everyone else is a **Member**, and their access comes from the workspaces they belong to.

### Workspace

Each workspace has its own workflows, runs, data store, secrets, credentials, and members. People are added to a workspace with one of four roles: **Admin**, **Editor**, **Viewer**, or **Guest**. See [Members and roles](../04-administration/01-workspaces.md#members-and-roles) for what each can do.

Organization admins act as Admin in every workspace.

### Workflow

A graph of connected nodes. It starts at a **trigger** and moves along the connections to **actions**. Some nodes have more than one output, such as **Conditional logic** (true and false) or **Approval** (approved and rejected), and only the connections from the output that was taken run. Connecting one output to several nodes runs them in parallel.

Connections can't loop back on themselves. To repeat steps, use a **For loop** or a **While loop** node.

### Draft and version

Changes you make in the editor save automatically to a **draft**. The draft does nothing until you **publish** it, which creates a new numbered version. Webhooks, forms, schedules, and manual runs always use the published version. A run stays on the version it started with, even if you publish again while it is going.

### Run

One time a workflow runs, from its trigger to its last step. A run has a status: **Queued**, **Running**, **Waiting**, **Complete**, **Failed**, **Cancelled**, or **Skipped**. See [Statuses](../03-running-workflows/01-runs.md#statuses) for what each means.

A **test run** works like a real run but uses the draft instead of the published version, so you can try changes before publishing.

### Data and placeholders

Every node can use data from the trigger and from the nodes before it. Fields that accept data show an **Insert data** picker, or you can type a placeholder yourself:

```text
Order {{ trigger.order_id }} shipped to {{ nodes.lookup.output.body.name }}
```

A placeholder can read the `trigger`, the outputs of earlier nodes, variables, the data store, secrets, and details of the run. See [What placeholders can read](../02-building-workflows/04-data-and-placeholders.md#what-placeholders-can-read) for the full list.

Placeholders can also do arithmetic, comparisons, and simple transformations, such as `{{ trigger.values.name.upper() }}` or `{{ trigger.values.price * trigger.values.quantity }}`. A field that holds only one placeholder keeps the value's type, so `{{ nodes.fetch.output.body.items }}` stays a list instead of turning into text.

A path to data that doesn't exist, such as the output of a branch that didn't run, reads as empty rather than failing the run.

### People in the loop

**Approval** and **Task** nodes pause a run and create a request for a named person. The request appears in their **Inbox** and arrives by email too, unless they've turned email off under **Preferences → Notifications**. When they respond, the run carries on. If nobody responds before the node's timeout (48 hours by default), the step fails.

Requests land in your **Inbox**, along with failed runs of workflows you own and messages from workflows. See [Find your way around](#2-find-your-way-around).

### The data store, secrets, and credentials

A workspace keeps shared values its workflows use:

- **Data store**: typed values that last between runs, such as a base URL people set or a counter workflows update. Any workflow can read an entry, and the Update data store node changes one. For a value that only matters during one run, a workflow declares its own **variables** in its settings.
- **Secrets**: sensitive values, encrypted at rest and masked in run logs, while workflows still use the real values.
- **Credentials**: reusable sign-in details for other systems, such as HTTP Basic, an API token, an AI provider key, an SMTP server, or a chat webhook, which nodes pick from a list.

## Next steps

- Learn the rest of [the editor](../02-building-workflows/01-editor.md), then browse the [triggers](../02-building-workflows/02-triggers.md) and [actions](../02-building-workflows/03-actions.md) you can build with.
- Open the demo workflows to see webhooks, forms, schedules, loops, tasks, variables, and error handling working together.
