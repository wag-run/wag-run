# Glossary

The terms wag.run uses across the app and these docs, in alphabetical order. Each entry links to the pages where the term is covered in full. Terms in **bold** are labels you'll see in the app.

If two terms sound alike, check [Easily confused terms](#easily-confused-terms) at the end.

[A](#a) · [B](#b) · [C](#c) · [D](#d) · [E](#e) · [F](#f) · [G](#g) · [H](#h) · [I](#i) · [L](#l) · [M](#m) · [N](#n) · [O](#o) · [P](#p) · [R](#r) · [S](#s) · [T](#t) · [V](#v) · [W](#w)

## A

### Action

Any node that does work after a [trigger](#trigger), such as an HTTP call, a condition, or sending an email. In the [node palette](#node-palette), actions are grouped as **Flow**, **Data**, **Integrations**, **Storage**, **wag.run**, **AI**, **Messaging**, and **People**.

**Used in:** [Actions](actions.md) · [Overview › Workflow](README.md#workflow) · [Creating nodes](custom-nodes.md#an-action)

### Admin

The workspace [role](#role) that can do everything an [Editor](#editor) can, and also manage members, [secrets](#secret), [credentials](#credential), and workspace settings, reveal secret values, and read the [audit log](#audit-log). Not to be confused with an [organization admin](#organization-admin), who acts as Admin in every workspace.

**Used in:** [Workspaces › Members and roles](workspaces.md#members-and-roles) · [Overview › Workspace](README.md#workspace)

### API token

A token you create under **Preferences → API tokens** so scripts and other apps can use the REST API as you, limited to the scopes you choose: `workflows:read`, `workflows:write`, `runs:read`, and `runs:write`. It's shown only once and expires after a year.

**Used in:** [API and MCP server › API tokens](api.md#api-tokens) · [Actions › wag.run](actions.md#wagrun)

### Approval

A node, under **People**, that pauses a run until enough of the chosen approvers approve, or until it's rejected. Each approver gets a request in their [Inbox](#inbox) and by email. The run then continues down the node's **approved** or **rejected** output. **Approvals needed** sets how many yeses it takes.

**Used in:** [Approvals, tasks, and the Inbox › Approval](people.md#approval) · [Getting started › Try an approval](getting-started.md#10-try-an-approval) · [Actions › Approval](actions.md#approval)

### Attempt

One try at running a [step](#step). A step that fails and has [retries](#retries) gets more attempts, each shown on the [run page](#run-page). On an [on error output](#on-error-output), `error.attempt` says which attempt failed last.

**Used in:** [Runs › Retries and error outputs](runs.md#retries-and-error-outputs) · [Runs › The run page](runs.md#the-run-page)

### Audit log

The record of changes made in a workspace, such as workflows published or rolled back, secrets revealed, members added, and approvals answered from email, with who made each change and when. [Admins](#admin) can read it. Organization admins also see an **Org-wide** view.

**Used in:** [Workspaces › Audit log](workspaces.md#audit-log) · [Organization administration › Audit log](administration.md#audit-log)

## B

### Backoff

How long a failed [step](#step) waits before its first [retry](#retries), set in **Backoff (s)** on the **Behavior** tab. Each retry waits twice as long as the one before. 30 seconds by default.

**Used in:** [Runs › Retries](runs.md#retries) · [The workflow editor › Configuring a node](editor.md#configuring-a-node)

### Branch

A path through a workflow. Connecting one [output](#output) to several nodes starts parallel branches, which run at the same time. To bring them back together, use a [Merge](#merge) or turn on [Wait for all incoming branches](#wait-for-all-incoming-branches).

**Used in:** [The workflow editor › Connecting nodes](editor.md#connecting-nodes) · [Actions › Merge](actions.md#merge) · [Runs › What a run returns](runs.md#what-a-run-returns)

## C

### Canvas

The middle of the [editor](editor.md), where you place and connect nodes. The [run page](#run-page) draws each run on the same canvas.

**Used in:** [The workflow editor › The layout](editor.md#the-layout) · [Getting started › Create a workflow](getting-started.md#3-create-a-workflow)

### Chain depth

How many levels deep a chain of workflows starting other workflows can go, through [Trigger other workflow](#trigger-other-workflow), an HTTP call to the install's own webhooks, or an MCP tool call to its own MCP server. A run past the limit is **Cancelled**, so workflows that start each other can't loop forever. Set under **Org settings → General → Maximum chain depth**, 10 by default.

**Used in:** [Actions › Trigger other workflow](actions.md#trigger-other-workflow) · [Organization administration › General settings](administration.md#general-settings) · [Runs › Statuses](runs.md#statuses)

### Chat webhook

A [credential](#credential) type that holds an incoming webhook address from Slack, Mattermost, Microsoft Teams, Discord, or Google Chat. The **Chat message** action posts to its channel. Not the same as a [webhook trigger](#webhook-trigger), which receives requests.

**Used in:** [Chat webhooks](chat-webhooks.md) · [Actions › Chat message](actions.md#chat-message) · [Workspaces › Credentials](workspaces.md#credentials)

### Collection

A [data store entry](#entry) that holds many values of its type, each under an [item key](#item-key), such as one Boolean per ticket already handled or one counter per customer. Read one item as `{{ store.<name>[<item key>] }}`.

**Used in:** [Workspaces › Adding an entry](workspaces.md#adding-an-entry) · [Actions › Update data store](actions.md#update-data-store)

### Concurrent runs

A [workflow setting](#workflow-settings) that decides what happens when a workflow is started while one of its runs is still going: allow both, **skip new runs**, or have the **new run cancel the previous**.

**Used in:** [Runs › Running one at a time](runs.md#running-one-at-a-time) · [The workflow editor › Workflow settings](editor.md#workflow-settings)

### Condition

A single `{{ }}` [placeholder](#placeholder) that works out to true or false, such as `{{ trigger.values.amount > 500 }}`. **Conditional logic**, **Filter**, and the [While loop](#while-loop) use one. Publishing is refused if a condition isn't a single placeholder.

**Used in:** [Actions › Conditional logic](actions.md#conditional-logic) · [Data and placeholders › Expressions](data-and-placeholders.md#expressions) · [Getting started › Add a condition](getting-started.md#5-add-a-condition)

### Connection

A line on the [canvas](#canvas) from one node's [output](#output) to another node's input. A run follows connections from the trigger onwards. Connections can't loop back to an earlier node.

**Used in:** [The workflow editor › Connecting nodes](editor.md#connecting-nodes) · [Overview › Workflow](README.md#workflow)

### Credential

Reusable sign-in details for another system, such as an API token, an AI provider key, an SMTP server, or a connected GitHub or Google account. Nodes pick a credential from a list instead of you typing details into each one. Secret fields are encrypted and [masked](#masking). Workspace [Admins](#admin) manage them.

**Used in:** [Workspaces › Credentials](workspaces.md#credentials) · [Overview › The data store, secrets, and credentials](README.md#the-data-store-secrets-and-credentials) · [Creating nodes › A credential type](custom-nodes.md#a-credential-type)

### Cron expression

Five parts (minute, hour, day of the month, month, and day of the week) that tell a **Schedule** trigger when to run, such as `0 9 * * 1-5` for 9:00 on weekdays. It's read in the trigger's **Time zone**.

**Used in:** [Triggers › Schedule](triggers.md#schedule)

## D

### Data picker

The **Insert data** button on fields that accept [placeholders](#placeholder). It lists what the node can use, such as the trigger, earlier nodes, [variables](#variable), the [data store](#data-store), [secrets](#secret), and [helper functions](#helper-function), and inserts the placeholder for you.

**Used in:** [Data and placeholders › The data picker](data-and-placeholders.md#the-data-picker) · [Getting started › Send a notification](getting-started.md#6-send-a-notification)

### Data store

A workspace's typed values that last between runs, such as a base URL people set, the time of the last fetch, or tickets already handled. Each value lives in an [entry](#entry). Workflows read an entry with `{{ store.<name> }}` and change it with the **Update data store** node.

**Used in:** [Workspaces › Data store](workspaces.md#data-store) · [Actions › Update data store](actions.md#update-data-store) · [Overview › The data store, secrets, and credentials](README.md#the-data-store-secrets-and-credentials)

### Definition

A workflow's nodes, connections, variables, and settings, as saved in an exported `.workflow.json` file. The API and the wag.run nodes return a workflow's draft in this format. It never holds secret or credential values.

**Used in:** [API and MCP server › Workflow definitions](api.md#workflow-definitions) · [The workflow editor › Export and import](editor.md#export-and-import) · [Actions › wag.run](actions.md#wagrun)

### Disabled

A workflow whose **Enabled** setting is off. It starts no runs from webhooks, forms, schedules, other apps, the API, or other workflows, but **Run** and **Test draft** still work in the editor. What it misses while disabled isn't run later.

**Used in:** [The workflow editor › Workflow settings](editor.md#workflow-settings) · [Triggers › Webhook](triggers.md#webhook)

### Draft

Your unpublished changes to a workflow. Edits save to the draft as you make them, and it does nothing until you [publish](#publish) it. Try it with a [test run](#test-run), or throw it away with **Discard draft**.

**Used in:** [The workflow editor › Drafts and publishing](editor.md#drafts-and-publishing) · [Overview › Draft and version](README.md#draft-and-version) · [Runs › Test runs](runs.md#test-runs)

## E

### Editor

1. The page where you build a workflow, with the [node palette](#node-palette), [canvas](#canvas), and [settings panel](#settings-panel).
2. The workspace [role](#role) that can build, publish, test, and run workflows, cancel runs, and manage the [data store](#data-store).

**Used in:** [The workflow editor](editor.md) · [Workspaces › Members and roles](workspaces.md#members-and-roles)

### Entry

One named, typed value in the [data store](#data-store), such as `api_base_url`. Its name, type, and whether it's a [collection](#collection) are fixed when it's created. Types are String, Number, Boolean, Object, Array, and Date & time.

**Used in:** [Workspaces › Adding an entry](workspaces.md#adding-an-entry) · [Workspaces › Values and types](workspaces.md#values-and-types)

### Execution

The technical name for a [run](#run), used where developers see it: the `execution` placeholder (the run's ID, workflow, trigger, and start time), `execution_id` in webhook answers and in what [Trigger other workflow](actions.md#trigger-other-workflow) returns, `execution_ids` in app event webhook answers, and the `workflows:purge-runs` command. Everything else, such as **Run log retention**, says run.

**Used in:** [Data and placeholders › What placeholders can read](data-and-placeholders.md#what-placeholders-can-read) · [Triggers › Webhook](triggers.md#webhook) · [Actions › Trigger other workflow](actions.md#trigger-other-workflow)

### Expression

What goes inside a [placeholder](#placeholder)'s double braces. Besides reading a value, it can do arithmetic, comparisons, `and` / `or` / `not`, fallbacks with `??`, and call [helper functions](#helper-function). A typo fails the step with an "Expression error".

**Used in:** [Data and placeholders › Expressions](data-and-placeholders.md#expressions)

## F

### File

A file a run receives, makes, or downloads, such as an upload to a form or a backup an HTTP call saves. It travels through the run as a small reference with a `name`, `mime` type, and `size`, and nodes such as **Upload to S3** and **Send email** read its bytes. Up to 50 MB, and deleted with the run's logs.

**Used in:** [Files](files.md) · [Data and placeholders › Files](data-and-placeholders.md#files)

### For loop

A node that runs part of a workflow once for each item in a list, one item at a time. Nodes on its **each item** output read the current item as `item`. Each time through is an [iteration](#iteration).

**Used in:** [Actions › For loop](actions.md#for-loop) · [Runs › Loops](runs.md#loops) · [Data and placeholders › Nodes inside results](data-and-placeholders.md#nodes-inside-results)

## G

### Guest

The workspace [role](#role) for people who only answer requests, such as a manager who approves refunds. Guests see the approvals and tasks assigned to them, and none of the workspace's workflows, runs, or settings.

**Used in:** [Workspaces › Members and roles](workspaces.md#members-and-roles) · [Approvals, tasks, and the Inbox › Who can receive requests](people.md#who-can-receive-requests)

## H

### Helper function

A function you call inside a [placeholder](#placeholder), such as `upper()`, `length()`, `date()`, or `default()`, for working with text, numbers, lists, dates, encodings, and files. The [data picker](#data-picker) lists them under **Functions**.

**Used in:** [Data and placeholders › Helper functions](data-and-placeholders.md#helper-functions)

## I

### Inbox

Where everything for you lands, across all your workspaces: [approvals](#approval) and [tasks](#task) assigned to you, failed runs of workflows you own, and messages from **Send notification** nodes. It's in the account menu at the bottom of the sidebar. A red dot on your avatar means something is unread.

**Used in:** [Approvals, tasks, and the Inbox › The Inbox](people.md#the-inbox) · [Overview › People in the loop](README.md#people-in-the-loop) · [Actions › Send notification](actions.md#send-notification)

### Inputs

The fields a **Manual** trigger asks for before a run starts, set under **Inputs to ask for**. Later nodes read them as `trigger.values.<key>`, the same as a form's answers. The API and **Trigger other workflow** pass values for them too.

On the [run page](#run-page), a step's **Input** is something else: the settings it ran with, placeholders filled in.

**Used in:** [Triggers › Manual](triggers.md#manual) · [API and MCP server › Starting a run](api.md#starting-a-run) · [Runs › The run page](runs.md#the-run-page)

### Internal-address allowlist

The private, loopback, and link-local hosts a workspace's HTTP calls, S3 uploads, and chat webhooks may reach. Without it, those addresses are blocked, so a workflow can't be used to probe your internal network. Workspace [Admins](#admin) set it under **Settings**.

**Used in:** [Workspaces › Workspace settings](workspaces.md#workspace-settings) · [Actions › HTTP call](actions.md#http-call)

### Item key

The key that names one item of a data store [collection](#collection), usually taken from data, such as a ticket ID. An item nobody has saved yet reads as empty.

**Used in:** [Workspaces › Adding an entry](workspaces.md#adding-an-entry) · [Actions › Update data store](actions.md#update-data-store)

### Iteration

One time through a loop: once per item in a [For loop](#for-loop), and once each time a [While loop](#while-loop) repeats. Inside a While loop, nodes can read the iteration before as `loop.previous`. On the run page, a step inside a loop is labelled with its iteration, such as **Iteration 2 of 5** in a For loop or **Iteration 2** in a While loop, which doesn't know how many times it will run. Step through them with **Previous iteration** and **Next iteration**.

**Used in:** [Runs › Loops](runs.md#loops) · [Actions › For loop](actions.md#for-loop) · [Actions › While loop](actions.md#while-loop) · [API and MCP server › Loops in a run's steps](api.md#loops-in-a-runs-steps)

## L

### Live

The label on the [version](#version) new runs use, in the editor's **Versions** list.

**Used in:** [The workflow editor › Versions and rolling back](editor.md#versions-and-rolling-back)

## M

### Manual trigger

A [trigger](#trigger) that someone starts from inside wag.run, with **Run** in the editor or **Run manually** on the **Workflows** list, after filling in its [inputs](#inputs). The API also starts a workflow from it. New workflows start with one.

**Used in:** [Triggers › Manual](triggers.md#manual) · [Runs › Starting runs](runs.md#starting-runs) · [Getting started › Set up the trigger](getting-started.md#4-set-up-the-trigger)

### Masking

Hiding secret values as `********` in run logs, the API, and MCP, while the run's later steps still use the real values. Values are masked when they're a [secret](#secret) or credential, sit under a name that sounds secret (such as `token`), or look like one (such as a `Bearer …` string). A node's **Masking** tab adjusts it with **Always mask** and **Never mask**.

**Used in:** [Data and placeholders › Secrets in logs](data-and-placeholders.md#secrets-in-logs) · [The workflow editor › Masking](editor.md#masking) · [Organization administration › Masking](administration.md#masking)

### MCP server

wag.run's connection point for AI assistants, such as Claude, that support the Model Context Protocol. It lets them list workflows, start runs, and follow them, acting as you. Its address is your install's address followed by `/mcp`.

**Used in:** [API and MCP server › Connecting an AI assistant](api.md#connecting-an-ai-assistant) · [Self-hosting › Settings](self-hosting.md#settings)

### Merge

A node that waits for parallel [branches](#branch) to finish, then continues once, with the last node of each branch gathered in its `branches` output.

**Used in:** [Actions › Merge](actions.md#merge) · [The workflow editor › Connecting nodes](editor.md#connecting-nodes)

## N

### No input

The mark on a node that no trigger leads to. It's drawn faded with a dashed border and never runs, which lets you set a node aside without deleting it.

**Used in:** [The workflow editor › Connecting nodes](editor.md#connecting-nodes) · [Data and placeholders › The data picker](data-and-placeholders.md#the-data-picker)

### Node

One box on the [canvas](#canvas): a [trigger](#trigger) or an [action](#action). Each has settings, and most have [outputs](#output) that later nodes can use.

**Used in:** [The workflow editor › Adding nodes](editor.md#adding-nodes) · [Actions](actions.md) · [Creating nodes › How a node fits in](custom-nodes.md#how-a-node-fits-in)

### Node ID

The name later nodes use to read a node's output in placeholders, as in `nodes.fetch.output`. It's shown under **Reference its output as** in the node's settings. It doesn't change when you rename the node, but you can edit it, and wag.run updates the placeholders that use it.

**Used in:** [The workflow editor › Configuring a node](editor.md#configuring-a-node) · [Data and placeholders › What placeholders can read](data-and-placeholders.md#what-placeholders-can-read)

### Node palette

The list of nodes on the left of the [editor](editor.md). Click a node to add it after the selected one, already connected, or drag it onto the canvas.

**Used in:** [The workflow editor › The layout](editor.md#the-layout) · [Getting started › Create a workflow](getting-started.md#3-create-a-workflow)

## O

### On error output

An extra **on error** [output](#output) a node gets when you tick **Add an "on error" output** on its **Behavior** tab. If the step still fails after its [retries](#retries), the nodes connected to it run instead of the run failing, and can read `error.message` and `error.attempt`.

**Used in:** [Runs › The "on error" output](runs.md#the-on-error-output) · [Approvals, tasks, and the Inbox › When nobody responds](people.md#when-nobody-responds)

### Organization admin

Someone who looks after the whole install: user accounts, workspaces, sign-in, email, masking, and defaults such as [retention](#retention-period) and [runs per minute](#runs-per-minute), all under **Org settings**. They act as [Admin](#admin) in every workspace. The first account on a new install is one.

**Used in:** [Organization administration](administration.md) · [Overview › Organization](README.md#organization)

### Output

1. What a node produces, which later nodes read as `nodes.<id>.output`, such as an HTTP call's `status` and `body`. The settings panel's **Outputs** tab lists them.
2. A connection point on the right edge of a node. Some nodes have several, such as **true** and **false**, and a run only follows the one the node took. Placeholders call this the node's `port`.

**Used in:** [Data and placeholders › What placeholders can read](data-and-placeholders.md#what-placeholders-can-read) · [Data and placeholders › Nodes inside results](data-and-placeholders.md#nodes-inside-results) · [The workflow editor › Connecting nodes](editor.md#connecting-nodes)

## P

### Placeholder

An [expression](#expression) between double braces, such as `{{ trigger.values.name }}`, that brings data into a node's settings when the step runs. A field holding only one placeholder keeps the value's type. Placeholders inside other text become text.

**Used in:** [Data and placeholders](data-and-placeholders.md) · [Overview › Data and placeholders](README.md#data-and-placeholders)

### Polling

How a trigger on another app's events finds out about them when it isn't sent webhooks: wag.run asks the app what's new every few minutes. The first check after publishing only notes what already exists. Triggers from node packages, such as GitHub's and Google Sheets', use it.

**Used in:** [Creating nodes › Polling](custom-nodes.md#polling)

### Publish

Turning a workflow's [draft](#draft) into a new numbered [version](#version) that new runs use. wag.run checks the workflow first and lists anything to fix. Publishing also sets up webhook and form addresses, schedules, and app triggers.

**Used in:** [The workflow editor › Drafts and publishing](editor.md#drafts-and-publishing) · [Getting started › Publish and run](getting-started.md#8-publish-and-run) · [Triggers](triggers.md)

### Published version

The [version](#version) that webhooks, forms, schedules, app triggers, **Run**, the API, and other workflows start runs from. A run stays on the version it started with, even if you publish again while it's going.

**Used in:** [Overview › Draft and version](README.md#draft-and-version) · [Runs › Starting runs](runs.md#starting-runs)

## R

### Read-only entry

A [data store entry](#entry) that workflows can read but never change. An Update data store node that targets it can't be published. People can still edit it on the **Data store** page.

**Used in:** [Workspaces › Read-only entries](workspaces.md#read-only-entries) · [Actions › Update data store](actions.md#update-data-store)

### Retention period

How long run logs, and the files in them, are kept before they're deleted. It's set for the whole install (30 days by default), and a workspace or a single workflow can set its own. The most specific one wins.

**Used in:** [Runs › How long runs are kept](runs.md#how-long-runs-are-kept) · [Workspaces › Workspace settings](workspaces.md#workspace-settings) · [Files › Size and how long files are kept](files.md#size-and-how-long-files-are-kept)

### Retries

How many more times to try a step after it fails, set on the node's **Behavior** tab. 0 by default. Each retry waits longer than the last (see [Backoff](#backoff)). Failures that trying again can't fix, such as an invalid setting, aren't retried.

**Used in:** [Runs › Retries](runs.md#retries) · [The workflow editor › Configuring a node](editor.md#configuring-a-node)

### Role

What someone can do in a workspace: [Admin](#admin), [Editor](#editor), [Viewer](#viewer), or [Guest](#guest). A person can have a different role in each workspace.

**Used in:** [Workspaces › Members and roles](workspaces.md#members-and-roles) · [Overview › Workspace](README.md#workspace)

### Roll back

Going back to an older [version](#version) from the editor's **Versions** list. It publishes a copy of that version as a new version, so history is never rewritten, and replaces your current draft.

**Used in:** [The workflow editor › Versions and rolling back](editor.md#versions-and-rolling-back)

### Run

One time a workflow runs, from its trigger to its last step. wag.run records each run with every [step](#step)'s input, output, and error. Every run has a [status](#status). Where developers see it, such as in placeholders and webhook answers, a run is called an [execution](#execution).

**Used in:** [Runs](runs.md) · [Overview › Run](README.md#run) · [Getting started › Follow your runs](getting-started.md#9-follow-your-runs)

### Run output

What a run returns: by default, the last node on each path, keyed by node ID, or the **Output** of a [Terminate](#terminate) node that ended it. **Trigger other workflow**, the API, and the run page all show it.

**Used in:** [Runs › What a run returns](runs.md#what-a-run-returns) · [Actions › Terminate](actions.md#terminate)

### Run page

The page for one run, which draws it on the workflow's [canvas](#canvas) with each step's status. Click a step to see its input, output, error, and attempts. It also shows the trigger input, [variables](#variable), and [run output](#run-output).

**Used in:** [Runs › The run page](runs.md#the-run-page) · [Getting started › Test the draft](getting-started.md#7-test-the-draft)

### Runs per minute

The most runs one workflow can start in a minute, 60 by default, which keeps a workflow that fires its own trigger from running away. Runs past it are recorded as **Queued** and start, oldest first, as the limit frees up. Test runs don't count.

**Used in:** [Runs › Runs per minute](runs.md#runs-per-minute) · [Organization administration › General settings](administration.md#general-settings) · [The workflow editor › Workflow settings](editor.md#workflow-settings)

## S

### Secret

A sensitive value, such as a token, password, or signing key, kept by the workspace. Read it as `{{ secrets.<key> }}`. It's encrypted where it's stored and [masked](#masking) in run logs, while steps still get the real value. Only [Admins](#admin) can add, edit, or reveal one.

**Used in:** [Workspaces › Secrets](workspaces.md#secrets) · [Data and placeholders › Secrets in logs](data-and-placeholders.md#secrets-in-logs) · [Triggers › Verifying requests](triggers.md#verifying-requests)

### Settings panel

The right side of the [editor](editor.md). It shows the selected node's settings, split into **Settings**, **Behavior**, **Outputs**, and **Masking** tabs, or the [workflow settings](#workflow-settings) when nothing is selected.

**Used in:** [The workflow editor › Configuring a node](editor.md#configuring-a-node) · [The workflow editor › The layout](editor.md#the-layout)

### Sign-in provider

An OpenID Connect service, such as Okta, Microsoft Entra ID, Google Workspace, Keycloak, or Authentik, that people can sign in with instead of a password. It can be limited to email domains and can create accounts for new people.

**Used in:** [Organization administration › Sign-in providers](administration.md#sign-in-providers) · [Organization administration › Email domains](administration.md#email-domains) · [Getting started › Sign in](getting-started.md#1-sign-in)

### Status

Where a [run](#run) stands:

- **Queued**: waiting to start, because its workflow already started as many [runs per minute](#runs-per-minute) as it may.
- **Running**: steps are being worked on.
- **Waiting**: paused on a Wait, an approval, a task, or another workflow.
- **Complete**: finished.
- **Failed**: a step failed and nothing handled it, or a Terminate node ended it as failed.
- **Cancelled**: someone cancelled it, a newer run replaced it, a Terminate node ended it, or it went past a limit such as [chain depth](#chain-depth) or the queue behind [runs per minute](#runs-per-minute).
- **Skipped**: never started, because the workflow runs one at a time and another run was going.

**Used in:** [Runs › Statuses](runs.md#statuses) · [Overview › Run](README.md#run) · [API and MCP server › Listing runs](api.md#listing-runs)

### Step

One node's work within a [run](#run). A node runs as one step, or as one step per [iteration](#iteration) inside a loop. The run page lists them under **Steps**.

**Used in:** [Runs › The run page](runs.md#the-run-page) · [API and MCP server › Loops in a run's steps](api.md#loops-in-a-runs-steps)

### Sticky note

A note on the [canvas](#canvas) that explains a workflow to whoever reads it next. It never runs and can't be connected.

**Used in:** [The workflow editor › Sticky notes](editor.md#sticky-notes)

## T

### Task

A node, under **People**, that pauses a run until its assignee fills in a form, then continues with their answers. With no form fields, it works as a to-do the assignee marks done.

**Used in:** [Approvals, tasks, and the Inbox › Task](people.md#task) · [Actions › Task](actions.md#task) · [Files › Where files come from](files.md#where-files-come-from)

### Terminate

A node that ends a run straight away as **Complete**, **Failed**, or **Cancelled**, stopping any other branches. Its optional **Output** becomes the [run output](#run-output).

**Used in:** [Actions › Terminate](actions.md#terminate) · [Runs › What a run returns](runs.md#what-a-run-returns)

### Test run

A run of the [draft](#draft) instead of the [published version](#published-version), started with **Test draft**. It does everything a real run does, including sending emails and calling other services. It's marked **Test** in the run list.

**Used in:** [Runs › Test runs](runs.md#test-runs) · [Getting started › Test the draft](getting-started.md#7-test-the-draft)

### Timeout

How long something may take before it fails. An [approval](#approval) or [task](#task) expires after its **Timeout (hours)**, 48 by default, and an HTTP call or LLM call gives up after its **Timeout (s)**.

**Used in:** [Approvals, tasks, and the Inbox › When nobody responds](people.md#when-nobody-responds) · [Actions › HTTP call](actions.md#http-call) · [Actions › LLM call](actions.md#llm-call)

### Trigger

The node a workflow starts from. It decides how runs begin (by hand, a [webhook](#webhook-trigger), a schedule, a form, or another app's event) and what data they start with, which every later node reads as `trigger`. A workflow can have more than one.

**Used in:** [Triggers](triggers.md) · [Overview › Workflow](README.md#workflow) · [Creating nodes › A trigger](custom-nodes.md#a-trigger)

### Trigger other workflow

An action that starts another workflow in the same workspace, either waiting for it to finish and receiving its [run output](#run-output), or starting it and moving on. Chains of these stop at the [chain depth](#chain-depth).

**Used in:** [Actions › Trigger other workflow](actions.md#trigger-other-workflow) · [Runs › What a run returns](runs.md#what-a-run-returns)

### Trigger URLs

The section of the [workflow settings](#workflow-settings) that shows a published workflow's webhook and form addresses, and the status of its triggers on other apps' events.

**Used in:** [The workflow editor › Workflow settings](editor.md#workflow-settings) · [Triggers › Webhook](triggers.md#webhook) · [Triggers › Form](triggers.md#form)

## V

### Variable

A typed value that lasts for one run, such as a running total or a list built up in a loop. Declared under **Variables** in the [workflow settings](#workflow-settings), read as `{{ vars.<name> }}`, and changed with the **Update variable** node. Variables are part of the [draft](#draft).

**Used in:** [The workflow editor › Variables](editor.md#variables) · [Actions › Update variable](actions.md#update-variable) · [Runs › The run page](runs.md#the-run-page)

### Version

A numbered, published snapshot of a workflow. Each [publish](#publish) creates the next one. **Versions** in the editor lists them, with the one new runs use marked [Live](#live).

**Used in:** [The workflow editor › Versions and rolling back](editor.md#versions-and-rolling-back) · [Overview › Draft and version](README.md#draft-and-version)

### Viewer

The workspace [role](#role) that can see workflows, runs, members, and the data store, and the names (not values) of secrets and credentials, but can't change or run anything.

**Used in:** [Workspaces › Members and roles](workspaces.md#members-and-roles)

## W

### Wait for all incoming branches

A setting on a node's **Behavior** tab. With it on, a node that several [branches](#branch) lead into runs once, after all of them finish, instead of once for each. Branches the run didn't take aren't waited for.

**Used in:** [The workflow editor › Configuring a node](editor.md#configuring-a-node) · [Actions › Merge](actions.md#merge)

### Webhook trigger

A [trigger](#trigger) that starts a run when another system sends an HTTP request to the workflow's own address. It can check requests with a shared token, an HMAC signature, Slack's request signing, or an IP allowlist. The request's body, query, and headers are under `trigger`.

**Used in:** [Triggers › Webhook](triggers.md#webhook) · [Files › Where files come from](files.md#where-files-come-from)

### While loop

A node that repeats part of a workflow while a [condition](#condition) is true, one [iteration](#iteration) at a time, up to **Maximum iterations**. With **Check condition after each iteration** on, it's called a **Do while loop** and always runs at least once.

**Used in:** [Actions › While loop](actions.md#while-loop) · [Runs › Loops](runs.md#loops)

### Workflow

A graph of connected [nodes](#node) that starts at a [trigger](#trigger) and moves along [connections](#connection) to [actions](#action). You build it in the [editor](editor.md), [publish](#publish) it, and watch each [run](#run).

**Used in:** [Overview › Workflow](README.md#workflow) · [Getting started](getting-started.md) · [The workflow editor](editor.md)

### Workflow settings

The settings for a whole workflow, shown in the [settings panel](#settings-panel) when no node is selected: **Enabled**, name and description, [concurrent runs](#concurrent-runs), retention and run limit overrides, [trigger URLs](#trigger-urls), and [variables](#variable). Apart from variables, they take effect straight away and aren't part of the draft.

**Used in:** [The workflow editor › Workflow settings](editor.md#workflow-settings)

### Workspace

Where a team's work happens. Each has its own workflows, runs, [data store](#data-store), [secrets](#secret), [credentials](#credential), and members, and a workflow can only use those of its own workspace. Switch workspaces from the top of the sidebar.

**Used in:** [Workspaces](workspaces.md) · [Overview › Workspace](README.md#workspace)

## Easily confused terms

| These | The difference |
|---|---|
| [Variable](#variable), [data store entry](#entry), and [secret](#secret) | A variable lasts for one run. A data store entry lasts between runs and is visible to the workspace. A secret also lasts, but is encrypted and masked, for sensitive values. |
| [Secret](#secret) and [credential](#credential) | A secret is one value you read with a placeholder. A credential is a set of sign-in details, or a connected account, that a node picks from a list. |
| [Draft](#draft) and [published version](#published-version) | The draft is what you're editing, and only [test runs](#test-run) use it. Everything else runs the published version. |
| [Webhook trigger](#webhook-trigger), [chat webhook](#chat-webhook), and a GitHub webhook | A webhook trigger receives requests to start a run. A chat webhook is an address wag.run sends messages to. A GitHub webhook is one wag.run adds to a repository so a GitHub trigger hears about events. |
| [API token](#api-token) and the **API token** credential | An API token lets others call wag.run's API as you. An **API token** credential holds another service's token, for HTTP calls. To call wag.run from a workflow, store an API token in a **wag.run API token** credential. |
| [Merge](#merge) and [Wait for all incoming branches](#wait-for-all-incoming-branches) | Both wait for every branch. Merge also gathers the branches' outputs in one place. |
| [Admin](#admin) and [organization admin](#organization-admin) | An Admin manages one workspace. An organization admin manages the whole install, and acts as Admin in every workspace. |
| [Run](#run) and [execution](#execution) | The same thing. Run is the word in the app and these docs. Execution is the technical name, in placeholders such as `{{ execution.id }}`, webhook answers, and node outputs such as `execution_id`. |
