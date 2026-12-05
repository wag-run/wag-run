# Glossary

The terms wag.run uses across the app and these docs, in alphabetical order. Each entry is one line, with a link to the page where the term is covered in full. Terms in **bold** are labels you'll see in the app.

If two terms sound alike, check [Easily confused terms](#easily-confused-terms) at the end.

[A](#a) · [B](#b) · [C](#c) · [D](#d) · [E](#e) · [F](#f) · [G](#g) · [H](#h) · [I](#i) · [L](#l) · [M](#m) · [N](#n) · [O](#o) · [P](#p) · [R](#r) · [S](#s) · [T](#t) · [V](#v) · [W](#w)

## A

### Action

Any node that does work after a [trigger](#trigger), such as an HTTP call, a condition, or sending an email. See [Actions](../02-building-workflows/03-actions.md).

### Admin

The workspace [role](#role) that can do everything an [Editor](#editor) can, and also manage members, [secrets](#secret), [credentials](#credential), and workspace settings, reveal secret values, and read the [audit log](#audit-log). See [Workspaces › Members and roles](../04-administration/01-workspaces.md#members-and-roles).

### API token

A token you create under **Preferences → API tokens** so scripts and other apps can use the REST API as you, limited to the scopes you choose. See [API and MCP server › API tokens](../06-integrating-and-extending/01-api.md#api-tokens).

### Approval

A node, under **People**, that pauses a run until enough of the chosen approvers approve, or until it's rejected. See [Approvals, tasks, and the Inbox › Approval](../03-running-workflows/02-people.md#approval).

### Attempt

One try at running a [step](#step); a step with [retries](#retries) gets more than one. See [Runs › Retries and error outputs](../03-running-workflows/01-runs.md#retries-and-error-outputs).

### Audit log

The record of changes made in a workspace, such as workflows published or rolled back, secrets revealed, members added, and approvals answered from email, with who made each change and when. See [Workspaces › Audit log](../04-administration/01-workspaces.md#audit-log).

## B

### Backoff

How long a failed [step](#step) waits before its first [retry](#retries), set in **Backoff (s)** on the **Behavior** tab. See [Runs › Retries](../03-running-workflows/01-runs.md#retries).

### Branch

A path through a workflow; connecting one [output](#output) to several nodes starts parallel branches. See [The workflow editor › Connecting nodes](../02-building-workflows/01-editor.md#connecting-nodes).

## C

### Canvas

The middle of the [editor](../02-building-workflows/01-editor.md), where you place and connect nodes. See [The workflow editor › The layout](../02-building-workflows/01-editor.md#the-layout).

### Chain depth

How many levels deep a chain of workflows starting other workflows can go, through [Trigger other workflow](#trigger-other-workflow), an HTTP call to the install's own webhooks, or an MCP tool call to its own MCP server. See [Actions › Trigger other workflow](../02-building-workflows/03-actions.md#trigger-other-workflow).

### Chat webhook

A [credential](#credential) type that holds an incoming webhook address from Slack, Mattermost, Microsoft Teams, Discord, or Google Chat. See [Chat webhooks](../02-building-workflows/03-actions.md#setting-up-a-chat-webhook).

### Collection

A [data store entry](#entry) that holds many values of its type, each under an [item key](#item-key), such as one Boolean per ticket already handled or one counter per customer. See [Workspaces › Adding an entry](../04-administration/01-workspaces.md#adding-an-entry).

### Concurrent runs

A [workflow setting](#workflow-settings) that decides what happens when a workflow is started while one of its runs is still going: allow both, **skip new runs**, or have the **new run cancel the previous**. See [Runs › Running one at a time](../03-running-workflows/01-runs.md#running-one-at-a-time).

### Condition

A single `{{ }}` [placeholder](#placeholder) that works out to true or false, such as `{{ trigger.values.amount > 500 }}`. See [Actions › Conditional logic](../02-building-workflows/03-actions.md#conditional-logic).

### Connection

A line on the [canvas](#canvas) from one node's [output](#output) to another node's input. See [The workflow editor › Connecting nodes](../02-building-workflows/01-editor.md#connecting-nodes).

### Credential

Reusable sign-in details for another system, such as an API token, an AI provider key, an SMTP server, or a connected GitHub or Google account. See [Workspaces › Credentials](../04-administration/01-workspaces.md#credentials).

### Cron expression

Five parts (minute, hour, day of the month, month, and day of the week) that tell a **Schedule** trigger when to run, such as `0 9 * * 1-5` for 9:00 on weekdays. See [Triggers › Schedule](../02-building-workflows/02-triggers.md#schedule).

## D

### Data picker

The **Insert data** button on fields that accept [placeholders](#placeholder). See [Data and placeholders › The data picker](../02-building-workflows/04-data-and-placeholders.md#the-data-picker).

### Data store

A workspace's typed values that last between runs, such as a base URL people set, the time of the last fetch, or tickets already handled. See [Workspaces › Data store](../04-administration/01-workspaces.md#data-store).

### Definition

A workflow's nodes, connections, variables, and settings, as saved in an exported `.workflow.json` file. See [API and MCP server › Workflow definitions](../06-integrating-and-extending/01-api.md#workflow-definitions).

### Delegated access

A list, kept for each [sign-in provider](#sign-in-provider), of services that runs may call as the person who started them, with a token the provider issues for that person. Nodes show its entries as **<name> (as the caller)**. See [Organization administration › Delegated access](../04-administration/02-administration.md#delegated-access).

### Disabled

A workflow whose **Enabled** setting is off, so it starts no runs except **Run** and **Test draft** in the editor. See [The workflow editor › Workflow settings](../02-building-workflows/01-editor.md#workflow-settings).

### Draft

Your unpublished changes to a workflow, which do nothing until you [publish](#publish) them. See [The workflow editor › Drafts and publishing](../02-building-workflows/01-editor.md#drafts-and-publishing).

## E

### Editor

The page where you build a workflow, and also the workspace [role](#role) that can build, publish, test, and run workflows. See [The workflow editor](../02-building-workflows/01-editor.md).

### Entry

One named, typed value in the [data store](#data-store), such as `api_base_url`. See [Workspaces › Adding an entry](../04-administration/01-workspaces.md#adding-an-entry).

### Execution

The technical name for a [run](#run), used where developers see it, such as the `execution` placeholder and `execution_id` in webhook answers. See [Data and placeholders › What placeholders can read](../02-building-workflows/04-data-and-placeholders.md#what-placeholders-can-read).

### Expression

What goes inside a [placeholder](#placeholder)'s double braces: a value to read, arithmetic, comparisons, or [helper functions](#helper-function). See [Data and placeholders › Expressions](../02-building-workflows/04-data-and-placeholders.md#expressions).

## F

### File

A file a run receives, makes, or downloads, such as an upload to a form or a backup an HTTP call saves. See [Files](../02-building-workflows/04-data-and-placeholders.md#files).

### For loop

A node that runs part of a workflow once for each item in a list, one item at a time. See [Actions › For loop](../02-building-workflows/03-actions.md#for-loop).

## G

### Guest

The workspace [role](#role) for people who only answer requests, such as a manager who approves refunds. See [Workspaces › Members and roles](../04-administration/01-workspaces.md#members-and-roles).

## H

### Helper function

A function you call inside a [placeholder](#placeholder), such as `upper()`, `length()`, `date()`, or `default()`, for working with text, numbers, lists, dates, encodings, and files. See [Data and placeholders › Helper functions](../02-building-workflows/04-data-and-placeholders.md#helper-functions).

## I

### Inbox

Where everything for you lands, across all your workspaces: [approvals](#approval) and [tasks](#task) assigned to you, failed runs of workflows you own, and messages from **Send notification** nodes. See [Approvals, tasks, and the Inbox › The Inbox](../03-running-workflows/02-people.md#the-inbox).

### Inputs

The fields a **Manual** trigger asks for before a run starts, set under **Inputs to ask for**. See [Triggers › Manual](../02-building-workflows/02-triggers.md#manual).

### Internal-address allowlist

The private, loopback, and link-local hosts a workspace's HTTP calls, S3 uploads, and chat webhooks may reach. See [Workspaces › Workspace settings](../04-administration/01-workspaces.md#workspace-settings).

### Item key

The key that names one item of a data store [collection](#collection), usually taken from data, such as a ticket ID. See [Workspaces › Adding an entry](../04-administration/01-workspaces.md#adding-an-entry).

### Iteration

One time through a loop: once per item in a [For loop](#for-loop), and once each time a [While loop](#while-loop) repeats. See [Runs › Loops](../03-running-workflows/01-runs.md#loops).

## L

### Live

The label on the [version](#version) new runs use, in the editor's **Versions** list. See [The workflow editor › Versions and rolling back](../02-building-workflows/01-editor.md#versions-and-rolling-back).

## M

### Manual trigger

A [trigger](#trigger) that someone starts from inside wag.run, with **Run** in the editor or **Run manually** on the **Workflows** list, after filling in its [inputs](#inputs). See [Triggers › Manual](../02-building-workflows/02-triggers.md#manual).

### Masking

Hiding secret values as `********` in run logs, the API, and MCP, while the run's later steps still use the real values. See [Data and placeholders › Secrets in logs](../02-building-workflows/04-data-and-placeholders.md#secrets-in-logs).

### MCP server

wag.run's connection point for AI assistants, such as Claude, that support the Model Context Protocol. See [API and MCP server › Connecting an AI assistant](../06-integrating-and-extending/01-api.md#connecting-an-ai-assistant).

### MCP server trigger

A [trigger](#trigger) that publishes a workflow as an MCP server of its own, with the tools, resources, prompts, and skills you design, for AI assistants to call. See [Triggers › MCP server](../02-building-workflows/02-triggers.md#mcp-server).

### Merge

A node that waits for parallel [branches](#branch) to finish, then continues once, with the last node of each branch gathered in its `branches` output. See [Actions › Merge](../02-building-workflows/03-actions.md#merge).

## N

### No input

The mark on a node that no trigger leads to, which never runs. See [The workflow editor › Connecting nodes](../02-building-workflows/01-editor.md#connecting-nodes).

### Node

One box on the [canvas](#canvas): a [trigger](#trigger) or an [action](#action). See [The workflow editor › Adding nodes](../02-building-workflows/01-editor.md#adding-nodes).

### Node ID

The name later nodes use to read a node's output in placeholders, as in `nodes.fetch.output`. See [The workflow editor › Configuring a node](../02-building-workflows/01-editor.md#configuring-a-node).

### Node palette

The list of nodes on the left of the [editor](../02-building-workflows/01-editor.md). See [The workflow editor › The layout](../02-building-workflows/01-editor.md#the-layout).

## O

### On error output

An extra **on error** [output](#output) a node gets when you tick **Add an "on error" output** on its **Behavior** tab. See [Runs › The "on error" output](../03-running-workflows/01-runs.md#the-on-error-output).

### Organization admin

Someone who looks after the whole install: user accounts, workspaces, sign-in, email, masking, and defaults such as [retention](#retention-period) and [runs per minute](#runs-per-minute), all under **Org settings**. See [Organization administration](../04-administration/02-administration.md).

### Output

What a node produces, which later nodes read as `nodes.<id>.output`, and also a connection point on the right edge of a node, such as **true** and **false**. See [Data and placeholders › What placeholders can read](../02-building-workflows/04-data-and-placeholders.md#what-placeholders-can-read).

## P

### Placeholder

An [expression](#expression) between double braces, such as `{{ trigger.values.name }}`, that brings data into a node's settings when the step runs. See [Data and placeholders](../02-building-workflows/04-data-and-placeholders.md).

### Polling

How a trigger on another app's events finds out about them when it isn't sent webhooks: wag.run asks the app what's new every few minutes. See [Creating nodes › Polling](../06-integrating-and-extending/03-custom-nodes.md#polling).

### Publish

Turning a workflow's [draft](#draft) into a new numbered [version](#version) that new runs use. See [The workflow editor › Drafts and publishing](../02-building-workflows/01-editor.md#drafts-and-publishing).

### Published version

The [version](#version) that webhooks, forms, schedules, app triggers, **Run**, the API, and other workflows start runs from. See [Getting started › Draft and version](../01-getting-started/01-getting-started.md#draft-and-version).

## R

### Read-only entry

A [data store entry](#entry) that workflows can read but never change. See [Workspaces › Read-only entries](../04-administration/01-workspaces.md#read-only-entries).

### Retention period

How long run logs, and the files in them, are kept before they're deleted. See [Runs › How long runs are kept](../03-running-workflows/01-runs.md#how-long-runs-are-kept).

### Retries

How many more times to try a step after it fails, set on the node's **Behavior** tab. See [Runs › Retries](../03-running-workflows/01-runs.md#retries).

### Role

What someone can do in a workspace: [Admin](#admin), [Editor](#editor), [Viewer](#viewer), or [Guest](#guest). See [Workspaces › Members and roles](../04-administration/01-workspaces.md#members-and-roles).

### Roll back

Going back to an older [version](#version) from the editor's **Versions** list. See [The workflow editor › Versions and rolling back](../02-building-workflows/01-editor.md#versions-and-rolling-back).

### Run

One time a workflow runs, from its trigger to its last step. See [Runs](../03-running-workflows/01-runs.md).

### Run output

What a run returns: by default, the last node on each path, keyed by node ID, or the **Output** of a [Terminate](#terminate) node that ended it. See [Runs › What a run returns](../03-running-workflows/01-runs.md#what-a-run-returns).

### Run page

The page for one run, which draws it on the workflow's [canvas](#canvas) with each step's status. See [Runs › The run page](../03-running-workflows/01-runs.md#the-run-page).

### Runs per minute

The most runs one workflow can start in a minute, which keeps a workflow that fires its own trigger from running away. See [Runs › Runs per minute](../03-running-workflows/01-runs.md#runs-per-minute).

## S

### Secret

A sensitive value, such as a token, password, or signing key, kept by the workspace. See [Workspaces › Secrets](../04-administration/01-workspaces.md#secrets).

### Settings panel

The right side of the editor, which shows the selected node's settings, or the [workflow settings](#workflow-settings) when nothing is selected. See [The workflow editor › Configuring a node](../02-building-workflows/01-editor.md#configuring-a-node).

### Sign-in provider

An OpenID Connect service, such as Okta, Microsoft Entra ID, Google Workspace, Keycloak, or Authentik, that people can sign in with instead of a password. See [Organization administration › Sign-in providers](../04-administration/02-administration.md#sign-in-providers).

### Status

Where a [run](#run) stands: **Queued**, **Running**, **Waiting**, **Complete**, **Failed**, **Cancelled**, or **Skipped**. See [Runs › Statuses](../03-running-workflows/01-runs.md#statuses).

### Step

One node's work within a [run](#run). See [Runs › The run page](../03-running-workflows/01-runs.md#the-run-page).

### Sticky note

A note on the [canvas](#canvas) that explains a workflow to whoever reads it next. See [The workflow editor › Sticky notes](../02-building-workflows/01-editor.md#sticky-notes).

## T

### Task

A node, under **People**, that pauses a run until its assignee fills in a form, then continues with their answers. See [Approvals, tasks, and the Inbox › Task](../03-running-workflows/02-people.md#task).

### Terminate

A node that ends a run straight away as **Complete**, **Failed**, or **Cancelled**, stopping any other branches. See [Actions › Terminate](../02-building-workflows/03-actions.md#terminate).

### Test run

A run of the [draft](#draft) instead of the [published version](#published-version), started with **Test draft**. See [Runs › Test runs](../03-running-workflows/01-runs.md#test-runs).

### Timeout

How long something may take before it fails, such as an [approval](#approval) or [task](#task) waiting for an answer, or an HTTP call. See [Approvals, tasks, and the Inbox › When nobody responds](../03-running-workflows/02-people.md#when-nobody-responds).

### Trigger

The node a workflow starts from, which decides how runs begin and what data they start with. See [Triggers](../02-building-workflows/02-triggers.md).

### Trigger other workflow

An action that starts another workflow in the same workspace, either waiting for it to finish and receiving its [run output](#run-output), or starting it and moving on. See [Actions › Trigger other workflow](../02-building-workflows/03-actions.md#trigger-other-workflow).

### Trigger URLs

The section of the [workflow settings](#workflow-settings) that shows a published workflow's webhook and form addresses, and the status of its triggers on other apps' events. See [The workflow editor › Workflow settings](../02-building-workflows/01-editor.md#workflow-settings).

## V

### Variable

A typed value that lasts for one run, such as a running total or a list built up in a loop. See [The workflow editor › Variables](../02-building-workflows/01-editor.md#variables).

### Version

A numbered, published snapshot of a workflow, created each time you [publish](#publish). See [The workflow editor › Versions and rolling back](../02-building-workflows/01-editor.md#versions-and-rolling-back).

### Viewer

The workspace [role](#role) that can see workflows, runs, members, and the data store, and the names (not values) of secrets and credentials, but can't change or run anything. See [Workspaces › Members and roles](../04-administration/01-workspaces.md#members-and-roles).

## W

### Wait for all incoming branches

A setting on a node's **Behavior** tab that makes a node several [branches](#branch) lead into run once, after all of them finish. See [The workflow editor › Configuring a node](../02-building-workflows/01-editor.md#configuring-a-node).

### Webhook trigger

A [trigger](#trigger) that starts a run when another system sends an HTTP request to the workflow's own address. See [Triggers › Webhook](../02-building-workflows/02-triggers.md#webhook).

### While loop

A node that repeats part of a workflow while a [condition](#condition) is true, one [iteration](#iteration) at a time, up to **Maximum iterations**. See [Actions › While loop](../02-building-workflows/03-actions.md#while-loop).

### Workflow

A graph of connected [nodes](#node) that starts at a [trigger](#trigger) and moves along [connections](#connection) to [actions](#action). See [Getting started › Workflow](../01-getting-started/01-getting-started.md#workflow).

### Workflow settings

The settings for a whole workflow, shown in the [settings panel](#settings-panel) when no node is selected: **Enabled**, name and description, [concurrent runs](#concurrent-runs), retention and run limit overrides, [trigger URLs](#trigger-urls), and [variables](#variable). See [The workflow editor › Workflow settings](../02-building-workflows/01-editor.md#workflow-settings).

### Workspace

Where a team's work happens, with its own workflows, runs, [data store](#data-store), [secrets](#secret), [credentials](#credential), and members. See [Workspaces](../04-administration/01-workspaces.md).

## Easily confused terms

| These | The difference |
|---|---|
| [Variable](#variable), [data store entry](#entry), and [secret](#secret) | A variable lasts for one run. A data store entry lasts between runs and is visible to the workspace. A secret also lasts, but is encrypted and masked, for sensitive values. |
| [Secret](#secret) and [credential](#credential) | A secret is one value you read with a placeholder. A credential is a set of sign-in details, or a connected account, that a node picks from a list. |
| [Draft](#draft) and [published version](#published-version) | The draft is what you're editing, and only [test runs](#test-run) use it. Everything else runs the published version. |
| [Webhook trigger](#webhook-trigger), [chat webhook](#chat-webhook), and a GitHub webhook | A webhook trigger receives requests to start a run. A chat webhook is an address wag.run sends messages to. A GitHub webhook is one wag.run adds to a repository so a GitHub trigger hears about events. |
| [MCP server](#mcp-server), [MCP server trigger](#mcp-server-trigger), and the MCP tool call node | wag.run's MCP server lets an assistant manage workflows and runs as you. An MCP server trigger makes one workflow a server with only the tools you give it. An MCP tool call node goes the other way: a workflow calls a tool on someone else's server. |
| [API token](#api-token) and the **API token** credential | An API token lets others call wag.run's API as you. An **API token** credential holds another service's token, for HTTP calls. To call wag.run from a workflow, store an API token in a **wag.run API token** credential. |
| [Merge](#merge) and [Wait for all incoming branches](#wait-for-all-incoming-branches) | Both wait for every branch. Merge also gathers the branches' outputs in one place. |
| [Admin](#admin) and [organization admin](#organization-admin) | An Admin manages one workspace. An organization admin manages the whole install, and acts as Admin in every workspace. |
| [Run](#run) and [execution](#execution) | The same thing. Run is the word in the app and these docs. Execution is the technical name, in placeholders such as `{{ execution.id }}`, webhook answers, and node outputs such as `execution_id`. |
