# Documentation

### Getting started

| Page | What it covers |
|---|---|
| [Getting started](01-getting-started/01-getting-started.md) | Signing in, finding your way around, building, testing, and publishing your first workflow, and the key concepts behind it all |

### Building workflows

| Page | What it covers |
|---|---|
| [The workflow editor](02-building-workflows/01-editor.md) | The canvas, connecting nodes, the settings panel, sticky notes, drafts and versions, workflow settings, import and export |
| [Triggers](02-building-workflows/02-triggers.md) | Manual, webhook, schedule, form, MCP server, new-item-in-a-feed-or-list, and new-file-in-an-S3-bucket triggers, and triggers from imported APIs |
| [Actions](02-building-workflows/03-actions.md) | Every built-in action node: flow, data, integrations, storage, wag.run, AI, messaging, and people, with how to get a chat webhook from Slack, Mattermost, Microsoft Teams, Discord, and Google Chat |
| [Data and placeholders](02-building-workflows/04-data-and-placeholders.md) | Using earlier outputs, the data picker, `{{ }}` expressions, helper functions, and the files that runs receive, make, and pass between nodes |

### Running workflows

| Page | What it covers |
|---|---|
| [Runs](03-running-workflows/01-runs.md) | Test runs, the run page, statuses, retries, error outputs, re-running a failed run, concurrency, runs per minute and queued runs, and log retention |
| [Approvals, tasks, and the Inbox](03-running-workflows/02-people.md) | Bringing people into a run, and responding to requests |

### Administration

| Page | What it covers |
|---|---|
| [Workspaces](04-administration/01-workspaces.md) | Members and roles, the data store, secrets, credentials, workspace settings, and the audit log |
| [Organization administration](04-administration/02-administration.md) | Users, workspaces, sign-in, sign-in providers (with guides for Authentik, Authelia, Keycloak, Microsoft Entra ID, and Google Workspace), delegated access, email, masking, custom nodes, organization defaults, and the audit log |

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

