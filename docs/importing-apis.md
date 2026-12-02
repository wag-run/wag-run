# Importing APIs

Import an API's OpenAPI file and its operations become action nodes, with a field for each parameter and outputs the data picker understands. Nothing is installed: an imported API is data, so it works the same on any install.

## Importing a file

1. Open **Org settings → Third-party nodes** and choose **Import an API** under **Imported APIs**.
2. Upload the file, or choose **From an address** and give its URL. The file is OpenAPI 3.0 or 3.1, in JSON or YAML.
3. Choose **Read file**. wag.run shows what it found:
    - **Name**: the API's title from the file. It names the API's group in the editor's palette.
    - **Base URL**: where requests go, from the file's first server. Each operation's path is added to it. Give it yourself if the file has none.
    - **Signs in with**: the kind of credential the nodes take (below).
    - **Operations**: every operation in the file. Check the ones to offer as nodes.
4. Choose **Import**.

If the file holds something wag.run leaves out, such as a cookie parameter, a note above the name says so.

A file can't be imported when it is a Swagger 2.0 file, larger than 2 MB, has more than 500 operations, or refers to another file or address with a `$ref`. Convert a Swagger 2.0 file to OpenAPI 3 first, for example with the [Swagger Editor](https://editor.swagger.io).

A file fetched from an address follows the same [internal-address rules](workspaces.md#workspace-settings) as an HTTP call, so an address on your own network is refused. Upload the file instead.

## Using the nodes

Each offered operation is an action in the editor's palette, under the API's name. Its fields come from the operation:

| In the file | In the node |
|---|---|
| A path parameter, such as `{id}` | A required field |
| A query or header parameter | A field, required when the file says so |
| A parameter with a list of allowed values | A list to pick from |
| A true-or-false parameter | A switch |
| A JSON body whose properties are plain values | A field for each property |
| Any other body | One field for the whole body, as JSON or text |

Fields take [placeholders](data-and-placeholders.md) like any other node's.

Every imported node outputs `status`, `headers`, and `body`. When the file describes the successful response, the data picker offers its properties, such as `{{ nodes.get_ticket.output.body.subject }}`.

An answer with an error status fails the step. Only server errors, rate limits, and request timeouts are retried, following the node's retry setting.

### Credentials

wag.run reads how the API signs in from the file and asks for a credential of the matching kind:

| The file says | The node takes |
|---|---|
| An API key in a header, or a bearer token | An **API token** credential. Set its header name and prefix to what the API expects, such as `X-Api-Key` with no prefix, or `Authorization` with `Bearer`. |
| HTTP Basic | An **HTTP Basic** credential |
| OAuth 2.0 with an authorization code | An **OAuth 2.0** credential, with the authorization and token URLs from the API's docs |

Add the credential under each workspace's [Credentials](workspaces.md#credentials). Any other way of signing in, such as an API key in the query string, isn't supported yet, and the nodes send no credentials.

## Changing an imported API

On **Third-party nodes**, each imported API lists the operations it offers and the workflows that use them.

- **Edit** changes the name, the base URL, and which operations are offered. A workflow that uses an operation you stop offering can't be published, and its step fails, until you offer it again.
- **Update from a newer file**, in the Edit dialog, loads a newer version of the API's OpenAPI file. Review the changes, then save:
    - An operation still in the file takes its new definition, such as a new path or fields, and stays offered or not as before.
    - A new operation is marked **New** and isn't offered until you check it.
    - An operation the file no longer has is marked **Not in the file**. It's kept, so workflows that use it keep their settings, but the API may no longer answer it.
    - The name and base URL stay as you set them.

  Operations are matched by their `operationId`, or by method and path when the file gives none, so keep those the same between versions. A field whose parameter was renamed loses the value saved in workflows.
- **Delete** removes the API and its nodes. Workflows that use them stop working. You're asked to confirm first, with how many workflows use them.

Each import, edit, and deletion is recorded in the audit log.

An operation's node type is saved in workflows and is fixed when the API is imported, so editing never breaks a workflow that uses an operation you still offer.
