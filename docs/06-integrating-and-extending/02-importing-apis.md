# Importing APIs

Import an API's OpenAPI file and each request it describes becomes an action, with a field for each parameter and outputs the data picker understands. A GET action that lists items can also become a trigger that starts a run for each new item. Nothing is installed: an imported API is data, so it works the same on any install.

## Importing a file

1. Open **Org settings → Custom nodes** and choose **Import an API** under **Imported APIs**.
2. Upload the file: OpenAPI 3.0 or 3.1, in JSON or YAML. To import a file published at an address, download it first.
3. wag.run reads it as soon as it's chosen and shows what it found:
    - **Name**: the API's title from the file. It names the API's group in the editor's palette.
    - **Base URL**: where requests go, from the file's first server. Each action's path is added to it. Give it yourself if the file has none.
    - **Signs in with**: the kind of credential the nodes take (below).
    - **Actions**, a tab: every action in the file. Check the ones to offer as nodes.
    - **Triggers**, a tab: every GET action, to offer as a [trigger](#triggers-from-list-actions). The ones that look like lists and have a field that identifies an item are checked, with **List** and **Item ID** filled in from the file. A trigger can't be offered without an **Item ID**.
4. Choose **Import**.

![The Import an API form after choosing an OpenAPI file, showing the Name, Base URL, and Signs in with it found, and the Actions tab with checkboxes beside the actions, next to the Triggers tab](../images/import-api.png)

If the file holds something wag.run leaves out, such as a cookie parameter, a note above the name says so.

A file can't be imported when it is a Swagger 2.0 file, larger than 2 MB, has more than 500 actions, or refers to another file or address with a `$ref`. Convert a Swagger 2.0 file to OpenAPI 3 first, for example with the [Swagger Editor](https://editor.swagger.io).

## Using the nodes

Each offered action is in the editor's palette, under the API's name. Its fields come from the file:

| In the file | In the node |
|---|---|
| A path parameter, such as `{id}` | A required field |
| A query or header parameter | A field, required when the file says so |
| A parameter with a list of allowed values | A list to pick from |
| A true-or-false parameter | A switch |
| An object or list parameter | A field for the value as JSON |
| A JSON body whose properties are plain values | A field for each property |
| Any other body | One field for the whole body, as JSON or text |

Fields take [placeholders](../02-building-workflows/04-data-and-placeholders.md) like any other node's.

Every imported node outputs `status`, `headers`, and `body`. When the file describes the successful response, the data picker offers its properties, such as `{{ nodes.get_ticket.output.body.subject }}`.

An answer with an error status fails the step. Only server errors, rate limits, and request timeouts are retried, following the node's retry setting.

## Triggers from list actions

A GET action that returns a list, such as "List tickets", can be a trigger: **New item in List tickets** starts a run for each new ticket. It checks the list every few minutes, so it works with APIs that send no webhooks. For an API that does send them, use a [Webhook trigger](../02-building-workflows/02-triggers.md#webhook) instead.

The file describes requests, not events, so each trigger needs two settings, which an organization admin checks when importing:

| Setting | What it does |
|---|---|
| **List** | Where the list is in the answer, such as `data` or `results.items`. Leave it empty when the answer is the list. |
| **Item ID** | Which field of an item identifies it, such as `id`. Pick one that never changes. |

wag.run fills them in from the response the file describes: a list, or an object holding one list, and a field called `id`, `uuid`, `guid`, or `key`. Check them, because a file's schema isn't always what the API sends. A file can also say them itself, on the action's operation:

```yaml
x-wag-trigger:
  list: data
  id: id
```

In the editor the trigger is under **Triggers**, in a group named for the API, such as **Triggers › Acme Helpdesk**. Its fields are the action's parameters, plus:

| Setting | What it does |
|---|---|
| **Newest item is listed first** | On by default. Turn it off if the API lists the oldest item first, so runs still start oldest first. |
| **Check every (minutes)** | How often to check. Defaults to 15. |

Its fields are filled in at each check, before any run exists, so their placeholders can read only the [data store](../02-building-workflows/04-data-and-placeholders.md) and secrets, such as `{{ store.region }}` or `{{ secrets.api_key }}`. A placeholder that reads anything else, such as `trigger` or `nodes`, stops the workflow from publishing.

**Check now**, in the trigger's settings, sends the request with the settings in the panel, saved or not, and shows how many items it found and the newest three, as a run would receive them. It points out items without an ID. It starts no runs. When test runs of the draft start at this trigger, **Use as test sample** makes an item the sample data for [Test draft](../03-running-workflows/01-runs.md#test-runs).

What the run receives:

| Placeholder | What it holds |
|---|---|
| `trigger.id` | The item's ID, as text |
| `trigger.item` | The whole item, as the API listed it, such as `{{ trigger.item.subject }}` |

How it behaves:

- The first check after publishing only notes the items already there, so publishing starts nothing.
- Each later check starts one run per item it hasn't seen, oldest first.
- When a placeholder in the address or query reads a different value, such as a data store entry pointed at another account, the next check is treated as a first check, so the items already in that list start nothing. A value only in a header, such as a token, doesn't count.
- Only the first page of the list is read. If the API lists the oldest items first, set its sort parameter, if it has one, so the newest are on the first page; otherwise new items are never seen.
- A check that finds more new items than the workflow's [runs per minute](../03-running-workflows/01-runs.md#runs-per-minute) queues the extra runs, which start over the next minutes, oldest first.
- A trigger that's no longer offered, or whose API was deleted, stops checking.

### Credentials

wag.run reads how the API signs in from the file and asks for a credential of the matching kind:

| The file says | The node takes |
|---|---|
| An API key in a header, or a bearer token | An **API token** credential. Set its header name and prefix to what the API expects, such as `X-Api-Key` with no prefix, or `Authorization` with `Bearer`. |
| HTTP Basic | An **HTTP Basic** credential |
| OAuth 2.0 with an authorization code | An **OAuth 2.0** credential, with the authorization and token URLs from the API's docs |

Add the credential under each workspace's [Credentials](../04-administration/01-workspaces.md#credentials). An API that takes a bearer token or OAuth 2.0 can also be called as the person who started the run: choose an entry marked **(as the caller)** under [delegated access](../04-administration/02-administration.md#delegated-access), if the API accepts tokens from your sign-in provider. Triggers don't offer it, since nobody starts their checks. Any other way of signing in, such as an API key in the query string, isn't supported yet, and the nodes send no credentials.

## Changing an imported API

On **Custom nodes**, each imported API lists the actions and triggers it offers and the workflows that use them.

- **Edit** changes the name, the base URL, which actions are offered, and which triggers are offered, with their **List** and **Item ID**. A workflow that uses an action you stop offering can't be published, and its step fails, until you offer it again. One that uses a trigger you stop offering can't be published, and the trigger stops checking.
- The **OpenAPI file** tab, in the Edit dialog, takes an updated version of the API's OpenAPI file, which is read as soon as it's chosen. Review the changes on the **Actions** and **Triggers** tabs, then save:
    - An action still in the file takes its new definition, such as a new path or fields, and stays checked or not as it was in the dialog. So does its trigger, which keeps its **List** and **Item ID**.
    - A new action is marked **New** and isn't offered, as an action or a trigger, until you check it.
    - An action the file no longer has is marked **Not in the file**. It's kept, so workflows that use it keep their settings, but the API may no longer answer it.
    - The name and base URL stay as you set them.

  Actions are matched by their `operationId`, or by method and path when the file gives none, so keep those the same between versions. A field whose parameter was renamed loses the value saved in workflows.
- **Delete** removes the API and its nodes. Workflows that use them stop working. You're asked to confirm first, with how many workflows use them.

Each import, edit, and deletion is recorded in the audit log.

An action's node type is saved in workflows and is fixed when the API is imported, so editing never breaks a workflow that uses an action you still offer.
