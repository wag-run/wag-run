# wag.run documentation

wag.run is a workflow automation app for teams. You build a workflow on a visual canvas by connecting a **trigger** (what starts it) to **actions** (what it does), publish it, and then watch every run step by step. When a workflow needs a person, such as an approval or a form to fill in, it pauses and puts a request in that person's inbox.

## Guides

The guides are grouped into folders, numbered in the order to read them.

### Getting started

| Page | What it covers |
|---|---|
| [Getting started](01-getting-started/01-getting-started.md) | Signing in, finding your way around, building, testing, and publishing your first workflow, and the key concepts behind it all |

### Building workflows

| Page | What it covers |
|---|---|
| [The workflow editor](02-building-workflows/01-editor.md) | The canvas, connecting nodes, the settings panel, sticky notes, drafts and versions, workflow settings, import and export |
| [Triggers](02-building-workflows/02-triggers.md) | Manual, webhook, schedule, form, and new-item-in-a-feed-or-list triggers, and triggers from imported APIs |
| [Actions](02-building-workflows/03-actions.md) | Every built-in action node: flow, data, integrations, storage, wag.run, AI, messaging, and people, with how to get a chat webhook from Slack, Mattermost, Microsoft Teams, Discord, and Google Chat |
| [Data and placeholders](02-building-workflows/04-data-and-placeholders.md) | Using earlier outputs, the data picker, `{{ }}` expressions, helper functions, and the files that runs receive, make, and pass between nodes |

### Running workflows

| Page | What it covers |
|---|---|
| [Runs](03-running-workflows/01-runs.md) | Test runs, the run page, statuses, retries, error outputs, concurrency, and log retention |
| [Approvals, tasks, and the Inbox](03-running-workflows/02-people.md) | Bringing people into a run, and responding to requests |

### Administration

| Page | What it covers |
|---|---|
| [Workspaces](04-administration/01-workspaces.md) | Members and roles, the data store, secrets, credentials, workspace settings, and the audit log |
| [Organization administration](04-administration/02-administration.md) | Users, workspaces, sign-in, sign-in providers (with guides for Authentik, Authelia, Keycloak, Microsoft Entra ID, and Google Workspace), email, and organization defaults |

### Self-hosting

| Page | What it covers |
|---|---|
| [Self-hosting](05-self-hosting/01-self-hosting.md) | Running wag.run with Docker: settings, HTTPS, backups, and upgrades |

### Integrating and extending

| Page | What it covers |
|---|---|
| [API and MCP server](06-integrating-and-extending/01-api.md) | API tokens, the REST API, and connecting AI assistants such as Claude |
| [Importing APIs](06-integrating-and-extending/02-importing-apis.md) | Turning an API's OpenAPI file into action nodes |
| [Creating nodes](06-integrating-and-extending/03-custom-nodes.md) | Setting up a checkout to work on the code, writing your own actions, triggers, and credential types as PHP classes, and packaging, publishing, and getting a node package approved |

### Reference

| Page | What it covers |
|---|---|
| [Glossary](07-reference/01-glossary.md) | The key terms used across wag.run and these docs, with links to where each is covered |

## What you can do with it

- **Build visually.** Drag nodes onto a canvas and draw connections between them. Each node's outputs can be used by the nodes after it, through a data picker or `{{ }}` placeholders.
- **Start workflows many ways.** Run one by hand, call it from another system with a webhook or the API, run it on a schedule, let people start it by filling in a form, start it for each new item in an RSS or Atom feed or a JSON API's list, or start it from another app's events with nodes from a package an admin has enabled under [Available nodes](04-administration/02-administration.md#available-nodes), such as a new GitHub release or Google Sheets row.
- **Call other systems.** Make HTTP requests, work with GitHub and Google Sheets through their node packages, send email, post to Slack, Teams, Discord, or Google Chat, send in-app notifications, call an LLM, or start another workflow.
- **Add logic.** Branch on a condition, switch on a value, loop over or filter a list, wait, merge parallel branches, or end a run early.
- **Remember things.** Keep typed values in workflow variables for the length of a run, to total or collect as it goes, and in the workspace data store between runs, to share a setting, skip what you've already handled, pick up where the last run stopped, or count in a row.
- **Bring people in.** Approvals pause a run until enough approvers say yes. Tasks pause it until someone fills in a form.
- **Change safely.** Edits stay in a draft until you publish. Every publish is a numbered version, and you can test a draft, discard it, or roll back to an older version.
- **See what happened.** Every run is recorded with each step's input, output, and error, shown on the same canvas you built it on.
