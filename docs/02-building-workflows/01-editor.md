# The workflow editor

You build workflows in the editor, which opens when you open a workflow from **Workflows**. You need the **Editor** or **Admin** role to change a workflow. **Viewers** can open the editor but see it read-only.

## The layout

- **Node palette** on the left, grouped into **Triggers**, **Flow**, **Data**, **Integrations**, **Storage**, **wag.run**, **AI**, **Messaging**, and **People**. Click a group to open it, and the back arrow to go up a level. Drag the palette's right edge to make it wider or narrower, and double-click the edge to put it back. Triggers on another app's events, and an [imported API's](../06-integrating-and-extending/02-importing-apis.md) triggers, are under **Triggers**, in a group named for the app, such as **Triggers › GitHub**. [Node packages](../04-administration/02-administration.md#custom-nodes) add groups of their own, and so does each imported API, named for the API. Searching lists every match with the group it's in.
- **Canvas** in the middle. Scroll or drag the background to move around, and turn on the minimap with the map button in the corner to jump to a part of a large workflow. It's off until you turn it on, and the editor remembers your choice in that browser.
- **Settings panel** on the right. It shows the selected node's settings, or the workflow's settings when nothing is selected. Hide it with the panel button in the top right corner, under the toolbar, or by double-clicking its left edge, to make more room for the canvas. Drag its left edge to make it wider or narrower. The editor remembers whether it's shown, and its width, in that browser.
- **Toolbar** along the top, with undo and redo, **Runs**, **Versions**, **Export**, **Run** or **Test draft**, and **Publish**.

![The editor with its four areas labelled: the node palette on the left, the canvas in the middle, the settings panel on the right, and the toolbar along the top](../images/editor-layout.png)

## Adding nodes

- **Click** a node in the palette to add it after the selected node, already connected. With nothing selected, it's added to the right of the existing nodes.
- **Drag** a node from the palette to drop it exactly where you want it, unconnected.

Every workflow needs at least one trigger. A workflow can have more than one, for example a **Webhook** for another system and a **Manual** trigger for testing. Whichever one fires, the run starts from it.

## Connecting nodes

Drag from a node's output on its right edge to another node's input on its left edge.

- **Several outputs.** Some nodes have more than one output, such as **true** and **false** on **Conditional logic**. Only the connections from the output the node takes are followed.
- **Parallel branches.** Connect one output to several nodes to run them at the same time. Use **Merge** to wait for all of them before carrying on.
- **Branches that meet.** A node with several incoming connections runs once for each one that arrives, as soon as it arrives. To run it once, after all of them, turn on **Wait for all incoming branches** on the **Behavior** tab of its settings, or put a **Merge** in front of it.
- **No cycles.** A connection can't lead back to an earlier node. To repeat steps, use a **For loop** or a **While loop**.
- **Triggers have no inputs.** Nothing can connect into a trigger.
- **Unconnected nodes don't run.** A run starts at a trigger and follows the connections from it. A node no trigger leads to is drawn faded with a dashed border and marked **No input**, even if it connects into a node that does run. Its outgoing connections are drawn dashed too. Leave a node like that to set it aside, or connect something that runs into it to bring it back.

To remove a connection, right-click it and choose **Delete connection**.

![A workflow on the canvas showing a Conditional logic node with true and false outputs, one output connected to two nodes running in parallel that meet at a Merge, and a faded node with a dashed border marked No input](../images/editor-connections.png)

## Configuring a node

Select a node to see its settings in the settings panel. Its **Name**, what the node is called on the canvas and on the run page, is at the top. **Reference its output as**, under the name, is how later nodes refer to this node's output in placeholders, such as `nodes.http_request.output`. The ID in it is set when you add the node and doesn't change when you change the **Name**. To change it, click the pencil beside it, type a new ID, and click **Save** (or press Enter; Esc cancels). An ID starts with a letter or underscore and uses only letters, numbers, and underscores, and no two nodes can share one. Saving moves the node's connections and updates every placeholder in the draft that read the old ID, such as `nodes.fetch.output` or `nodes['fetch']`. **Undo** puts the old ID back.

Triggers keep the ID they were added with, because their webhook URL, form link, schedule, or subscription is tied to it; they show **Reference its data as** `trigger` instead. Once the workflow is published, a trigger also shows:

- **Webhook** and **Form** triggers: the **Webhook URL** or **Form URL**, ready to copy.
- **MCP server** triggers: the **Server URL** and a **Connect a client** button (see [MCP server](02-triggers.md#mcp-server)).
- Triggers on another app's events, such as GitHub or Google Sheets: when it last checked, or whether its webhook is registered, and what's wrong if it isn't working.

Below the name and ID, the panel lists anything that would stop the workflow from publishing, such as a placeholder that reads a variable the workflow doesn't declare. The rest is split into tabs. The panel keeps the tab you chose as you click from node to node, and a tab a node doesn't need isn't shown.

- **Settings**: the node's own fields. Fields marked as accepting placeholders have an **Insert data** button for picking values from earlier nodes. See [Data and placeholders](04-data-and-placeholders.md). A trigger's fields are filled in before a run exists, so **Insert data** offers only the data store and secrets. A trigger that checks a list, such as one [from an imported API](../06-integrating-and-extending/02-importing-apis.md#triggers-from-list-actions), also has **Check now**, which shows what a check would find with the settings in the panel.
- **Behavior**: what an action does when it fails or when several branches lead into it. Triggers don't have this tab.
  - **Retry on failure**, with **Retries** and **Backoff (s)**: how many times to try again if the node fails, and how long to wait before the first retry. Each retry waits twice as long as the one before.
  - **Add an "on error" output**: if the node still fails after its retries, the nodes connected to that output run instead of the run failing.
  - **Wait for all incoming branches**: for a node with several incoming connections. It runs once, after every branch leading into it has finished, instead of once for each connection. A branch the run doesn't take, such as the unused side of a condition, isn't waited for.
- **Outputs**: what the node produces, which later nodes can use.
- **Masking**: what the node's output masks in run logs. Nodes without outputs don't have this tab. See [Masking](#masking).

![The settings panel for a selected HTTP call node, showing its Name, Reference its output as with the pencil beside the ID, and the Settings, Behavior, Outputs, and Masking tabs with the Settings tab open and an Insert data button on a field](../images/node-settings-panel.png)

Changes save to the draft as you type.

### Masking

Values a node receives or sends that are secret, such as tokens, cookies, and keys, are masked in run logs, the API, and MCP, while later steps in the run can still use them. See [Secrets in logs](04-data-and-placeholders.md#secrets-in-logs) for what's masked and why. The **Masking** tab adjusts it for one node, and its label counts the values masked the last time the node ran, as in **Masking · 2**:

- **Masked in the last run** lists each place in the node's output that was masked, with the reason: a built-in header or name, a name your organization added (also inside JSON text, such as a request body), **Always mask**, a value that looks like a secret, or a secret the run already knew. Places in a list show as `[*]`. For a trigger, the places are in the run's trigger data, as in `body.token`.
- **Don't mask** beside a row adds its place to **Never mask**. The row stays until the node runs again. Rows from **Always mask** don't have it (remove the path from **Always mask** instead), and neither do secrets the run already knew.
- **Always mask** takes places to mask whatever they hold, such as `body.data[*].license_key`. Join keys with dots, write `[*]` for every item of a list, and put a key with a dot in it in quotes, as in `body["a.b"]`.
- **Never mask** takes places that look secret but aren't, by name, such as `body.next_page_token`, or by value, such as a sample `Bearer …` string in a workflow definition. The path names one place on this node, and what it lets through stays unmasked for the rest of that run: in later nodes' inputs and outputs, and in the items a loop goes through. To mask it on a later node, add its place there to **Always mask**. A workspace secret, a credential, or a value the run masked somewhere else is masked anyway.

The paths are saved with the node, so they show in version history and in exports. Adding or removing one is recorded in the workspace's [audit log](../04-administration/01-workspaces.md#audit-log).

![A node's Masking · 2 tab, listing two places masked in the last run with their reasons and a Don't mask button beside each, above the Always mask and Never mask lists](../images/node-masking-tab.png)

## Selecting, copying, and deleting

Click a node to select it. Right-click a node for **Copy**, **Cut**, **Delete**, and **Node settings**. When several nodes are selected, right-click the selection to copy, cut, or delete them together. Right-click the canvas for **Paste here**, **Undo**, **Redo**, **Add sticky note**, and **Workflow settings**. Pasted nodes keep the connections between them. You're asked to confirm before nodes are deleted, and their connections are deleted with them.

| Action | Shortcut |
|---|---|
| Undo | ⌘Z or Ctrl+Z |
| Redo | ⇧⌘Z or Ctrl+Y |
| Copy | ⌘C or Ctrl+C |
| Cut | ⌘X or Ctrl+X |
| Paste | ⌘V or Ctrl+V |
| Delete selected | ⌫ |
| Select all nodes | ⌘A or Ctrl+A |
| Clear the selection | Esc |
| Move the selected nodes | Arrow keys (hold Shift for bigger steps) |

### Working with several nodes

To select several nodes, hold **Shift** and click each one, or hold **Shift** and drag a box across the canvas. Dragging the canvas without Shift still moves the view.

With two or more nodes selected, the settings panel shows how many are selected, with buttons that act on all of them:

- **Copy**, **Cut**, **Duplicate**, and **Delete**. Duplicate adds copies a little below and to the right, keeps the connections between them, and leaves the clipboard as it is.
- **Align** lines the nodes up on their left, center, right, top, middle, or bottom.
- **Distribute** spaces three or more nodes evenly between the first and the last, horizontally or vertically.

Drag any selected node to move them all, or use the arrow keys. Moving, aligning, or distributing several nodes is one change, so one **Undo** puts them all back.

## Sticky notes

Sticky notes explain a workflow to whoever reads it next. They never run and can't be connected.

Add one by right-clicking the canvas and choosing **Add sticky note**. Select it to edit:

- **Text**: supports basic Markdown, such as `**bold**`, `_italic_`, lists, and links.
- **Color**: **Yellow**, **Blue**, **Green**, **Pink**, **Gray**, or a hex code such as `#fde68a`.
- **Opacity**: how see-through the note is.

![A yellow sticky note with bold text and a short list on the canvas beside a workflow, selected so its Text, Color, and Opacity settings show in the panel](../images/sticky-note.png)

## Drafts and publishing

Every change you make goes into the workflow's **draft**. The toolbar shows when the draft was last saved, and **Unpublished draft** when it differs from the published version.

The draft doesn't run on its own. Webhooks, forms, schedules, and **Run** always use the **published version**. To try a draft without publishing, use **Test draft** (see [Runs](../03-running-workflows/01-runs.md#test-runs)).

When you click **Publish**, the editor checks the workflow first. If something needs fixing, such as a required setting left empty or a condition without `{{ }}`, it lists the problems under **Fix these before publishing**. Otherwise the draft becomes a new numbered version, and new runs use it straight away. Runs already going stay on the version they started with.

![The editor after clicking Publish on a workflow with problems, listing them under Fix these before publishing, such as a required setting left empty and a condition without {{ }}](../images/publish-problems.png)

To throw away your changes, click **Discard draft**. The draft goes back to the published version. You can undo a discard until you leave the editor.

### Working on a workflow with other people

The toolbar shows everyone else who has the workflow open. People who can only view it have an eye on their picture. When someone opens a node's settings, their picture appears on that node.

![The editor toolbar showing the pictures of two other people who have the workflow open, one with an eye for view-only, and one of their pictures on the node whose settings they have open](../images/editor-collaborators.png)

Two people can change the same draft. Moving, adding, connecting, and deleting nodes from both editors are all kept, and each person's canvas updates about a second after the other's change. An update waits while you are dragging or typing.

The editor refuses to save a node's settings when someone else has changed that node since you opened it, and to save the workflow settings when someone else has changed those. It tells you and offers to reload.

If your editor has not caught up yet, such as after losing its connection, the toolbar shows **Changed by** and the person's name; click it to reload. Until then, the editor refuses the actions that would lose the other person's work or publish changes you haven't seen: **Undo**, **Redo**, **Publish**, **Discard draft**, and rolling back to a version.

Catching up with someone else's change clears your undo history. If you have a node's settings open and nobody else changed that node, what you typed stays.

## Versions and rolling back

**Versions** lists every published version, newest first, with who published it and when. The one new runs use is marked **Live**.

To go back to an old version, click **Roll back** next to it. This publishes a copy of that version as a new version, so history is never rewritten. Your current draft is replaced.

![The Versions list with several published versions, newest first, each with who published it and when, the current one marked Live, and a Roll back button beside the older ones](../images/versions.png)

## Workflow settings

Click an empty part of the canvas, or right-click it and choose **Workflow settings**, to see the workflow's settings in the panel:

- **Enabled**: turn it off to stop the workflow from starting runs without deleting or unpublishing it. While it's off:
  - Its webhook answers `409`, its forms say they aren't accepting responses, and its schedules and triggers on other apps' events, such as GitHub's, start nothing. What they miss isn't run later when you turn it back on.
  - The [API](../06-integrating-and-extending/01-api.md), the MCP server, and [Trigger other workflow](03-actions.md#trigger-other-workflow) can't start it.
  - **Run** and **Test draft** in the editor still work, so you can fix it before turning it back on. Runs already going carry on.

  The **Workflows** list shows it as **Disabled**. Only people who can publish workflows can change it, and publishing doesn't change it.
- **Name** and **Description**: shown on the **Workflows** list.
- **Concurrent runs**: what happens when the workflow is started while a run is already going:
  - **Allow concurrent runs**: both run (the default).
  - **One at a time, skip new runs**: the new run is recorded as **Skipped** and doesn't start.
  - **One at a time, new run cancels the previous**: the running one is cancelled and the new one starts.
- **Override log retention**: keep this workflow's run logs for a different number of days than the workspace default.
- **Override run limit**: let this workflow start a different number of runs a minute than the organization default (60). See [Runs per minute](../03-running-workflows/01-runs.md#runs-per-minute).

Click **Save settings** to apply them. These settings take effect immediately and aren't part of the draft.

### Variables

A workflow variable is a typed value that lasts for one run: a running total, a list you build up in a loop, a flag one branch sets and a later node checks. To keep a value for the next run, use the workspace's [data store](../04-administration/01-workspaces.md#data-store) instead.

Under **Variables** in the workflow settings, click **Add variable** and give it:

- A **Name**, with letters, numbers, and underscores. Nodes read it as `{{ vars.<name> }}`. The name can't change later.
- A **Type**: String, Number, Boolean, Object, Array, or Date & time.
- A **Starting value**, worked out once when a run starts. It can be plain, such as `0`, or use placeholders that read the trigger, the data store, or the run, such as `{{ trigger.values.customer }}` or `{{ store.cursor }}`. It can't read other variables, node outputs, or secrets. **Insert data** under the field lists what it can read, along with the helper functions. While you type a placeholder, a **Preview** under it shows what the variable would start as, already converted to its type, using the latest run's trigger input and the data store as it is now. If the starting value would stop a run from starting, the preview shows why. Left empty, or when it reads something that isn't there, the variable starts as empty text, 0, false, an empty object or array, or no date.

![The Variables section of the workflow settings with two variables, one Number with a starting value of 0 and one String whose starting value is a placeholder, with the Preview under it showing the value it would start as](../images/workflow-variables.png)

Change a variable during a run with the [Update variable](03-actions.md#update-variable) node.

Variables are **part of the draft**, unlike the settings above: adding, editing, or deleting one is saved with the draft, can be undone, and takes effect when you publish. A run uses the variables of the version it started with. A workflow can declare up to 50 variables, and each value can be up to 64 KB.

Publishing is blocked, with the reason listed, while a placeholder reads a variable that isn't declared, an Update variable node names one that isn't declared or uses an operation that doesn't fit its type, or a starting value couldn't start a run, such as `lots` for a Number.

If a starting value can't be worked out when a run starts, for example because a trigger input isn't a number, the run fails before its first step and says which variable.

## Export and import

Click **Export** in the toolbar, or **Export JSON** on the **Workflows** list, to download the workflow as a `.workflow.json` file. The file contains the nodes and connections. It contains no secret values: only the names of the secrets the workflow uses, and the IDs of its credentials.

To bring a workflow in, click **Import** on the **Workflows** list and choose the file. It's created as a new workflow with an unpublished draft. Any secrets it refers to must exist in the workspace, under the same names, before it can run. Credentials only carry over when you import into the workspace the workflow came from; elsewhere, nodes that used one are left empty, so choose the setting again in each before publishing.

A site can also offer a workflow for one-click install, such as an example on a web page. Choosing it opens an **Install** page on your install, after you sign in. Nothing is installed until you choose **Install** there. If you can edit workflows in more than one workspace, choose the workspace first. It arrives as an unpublished draft, the same as an import, and the editor asks whether to **Keep workflow** or **Cancel install**, which deletes it. The install link expires after an hour.

## Deleting a workflow

On the **Workflows** list, open a workflow's menu and choose **Delete**. This deletes the workflow, all its versions, and its run history, and can't be undone.
