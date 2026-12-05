# Self-hosting

wag.run ships as a Docker image, `ghcr.io/wag-run/wag-run`, built for both x86 (amd64) and ARM (arm64) servers. The same image is on Docker Hub as `wagrun/wag-run`. One container runs the web server, the queue workers that run workflow steps, the scheduler, and the WebSocket server that keeps open pages up to date. A second container runs PostgreSQL, and a third runs [Valkey](#valkey), which holds the queue of steps waiting to run, the cache, and sign-in sessions. All three are locked down by default: they run as unprivileged users, with read-only filesystems and no Linux capabilities.

## Requirements

- Docker with the Compose plugin. Rootless Docker and Podman work too.
- About 1 GB of memory each for the app and the database, and 256 MB for Valkey. You can change the limits in the settings.
- A domain name and a reverse proxy for HTTPS if people will reach the install over the internet. The proxy must pass WebSocket connections through (see [WebSockets](#websockets)).

## Install

1. Make a folder for the install, then download the Compose file and the settings file into it:

   ```bash
   mkdir wag.run && cd wag.run
   ```

   ```bash
   curl -fsSLO https://raw.githubusercontent.com/wag-run/wag-run/main/docker-compose.yml
   ```

   ```bash
   curl -fsSL https://raw.githubusercontent.com/wag-run/wag-run/main/.env.docker.example -o .env
   ```

2. Generate a database password:

   ```bash
   echo "DB_PASSWORD=$(openssl rand -hex 24)"
   ```

   Copy the line it prints into `.env`, replacing the empty `DB_PASSWORD=`. This is the only setting you must fill in: until it is set, `docker compose up` stops with "Set DB_PASSWORD in .env".

3. Start the containers:

   ```bash
   docker compose up -d
   ```

   On first start, the app generates an encryption key (`APP_KEY`), saves it in its storage volume, and creates the database tables.

4. Open <http://localhost:8080> and **register**, naming your organization. The first account becomes the organization admin, so do this before anyone else can reach the install. You can rename the organization later under **Org settings → General**.

5. As the admin, set up [email](../04-administration/02-administration.md#email) so invitations and approval requests reach people, then create a [workspace](../04-administration/02-administration.md#workspaces) and [invite your team](../04-administration/02-administration.md#users).

## Settings

All settings live in `.env`, next to `docker-compose.yml`. After changing one, apply it with:

```bash
docker compose up -d
```

| Setting | Default | What it does |
|---|---|---|
| `DB_PASSWORD` | required | Password for the bundled PostgreSQL database. Compose won't start without it. |
| `WAG_VERSION` | `latest` | The release to run. `latest` follows every release, a minor version such as `1.2` gets only its patch updates, and an exact version such as `1.2.3` stays on it. See [Upgrading](#upgrading). |
| `APP_KEY` | generated | Encrypts sessions and stored secrets. Left empty, one is generated on first run and kept in the storage volume as `app.key`. See [The encryption key](#the-encryption-key). |
| `APP_URL` | `http://localhost:8080` | The address people use to reach wag.run. Webhook and form trigger links are built from it, so set it to your real address. If you change it later, [publish workflows with GitHub webhooks again](#polling-or-webhooks). |
| `APP_BIND` | `127.0.0.1` | The host address the port is published on. Keep it when a reverse proxy on the same machine forwards to the app. Use `0.0.0.0` to expose the port directly. |
| `APP_PORT` | `8080` | The host port |
| `TRUSTED_PROXIES` | empty | Your reverse proxy's IP addresses or CIDR ranges, comma-separated, or `*` if the app can only be reached through the proxy |
| `SESSION_SECURE_COOKIE` | `false` | Set to `true` once the site is served over HTTPS |
| `MCP_SERVER_ENABLED` | `true` | Set to `false` to turn off the [MCP server](../06-integrating-and-extending/01-api.md) for AI assistants, the MCP servers that workflows publish with an [MCP server trigger](../02-building-workflows/02-triggers.md#mcp-server), and the OAuth routes clients use to connect. The REST API keeps working. |
| `GITHUB_CLIENT_ID`, `GITHUB_CLIENT_SECRET` | empty | Optional. Your GitHub OAuth app, so people can connect GitHub accounts in one click. See [Connecting GitHub and Google](#connecting-github-and-google). |
| `GOOGLE_CLIENT_ID`, `GOOGLE_CLIENT_SECRET` | empty | Your Google OAuth client, so workspaces can connect Google accounts |
| `APP_NAME` | `wag.run` | The name shown in the app and in emails |
| `WAG_CUSTOM_NODES` | empty | Node packages to install when the app starts. See [Installing node packages](#installing-node-packages). |
| `QUEUE_WORKERS` | `2` | How many workers run workflow steps at once |
| `WEB_WORKERS` | `20` | How many PHP processes answer web requests at once. Each busy one holds a database connection and some memory: a few MB for a webhook waiting on its workflow, more for a large upload. |
| `WEBHOOK_MAX_WAITING` | `8` | How many webhook requests and [MCP server](../02-building-workflows/02-triggers.md#mcp-server) calls can be held at once waiting for their [workflow's response](../02-building-workflows/02-triggers.md#waiting-for-the-workflows-response). Each one keeps a web worker busy for up to 30 seconds. Keep it well below `WEB_WORKERS`, so the editor and other webhooks always have workers free. |
| `LOG_LEVEL` | `info` | How much the app logs. Set it to `debug` to see outgoing mail in the log until email is set up. |
| `WORKFLOW_FILES_MAX_MB` | `50` | The largest file, in MB, that a run can receive, download, or have uploaded to it. The image accepts requests up to 55 MB, so you can lower this but not raise it. |
| `APP_MEMORY_LIMIT`, `DB_MEMORY_LIMIT` | `1g` | Memory limit for the app and database containers |
| `VALKEY_MEMORY_LIMIT` | `256m` | Memory limit for the Valkey container |
| `REDIS_HOST` | `valkey` | Where the queue, cache, and sessions are kept. Set it to empty to keep them in the database instead. See [Valkey](#valkey). |
| `REDIS_PORT` | `6379` | The Valkey port |
| `REDIS_PASSWORD` | empty | Optional. A password for Valkey. The bundled Valkey is reachable only from the app, so it doesn't need one, but if you set it, both containers use it. |

The app also reads `SELF_HOSTED`, which isn't in the table because there's nothing to set. It's `true` on every self-hosted install, and only the hosted version of wag.run turns it off.

Until email is set up, outgoing mail isn't sent, and at the default `LOG_LEVEL` it isn't logged either. To read a message before email works, such as an invitation link, set `LOG_LEVEL=debug`, apply it with `docker compose up -d`, and find the message in `docker compose logs app`. Set it back to `info` afterwards, because debug logs include the full text of every email.

## Connecting GitHub and Google

Workspaces connect GitHub and Google accounts through OAuth, for the [GitHub and Google nodes](https://github.com/wag-run/managed-nodes), which ship with wag.run and are enabled under [Available nodes](../04-administration/02-administration.md#available-nodes). An OAuth app is tied to one install, because the provider sends people back to that install's address. Google needs one before anyone can connect: until it's set up, the **Add credential** form and the Google nodes say which settings are missing instead of showing a **Connect** button. For GitHub, it's optional (see below).

The provider only sends people's browsers back to wag.run, so connecting works even when the install isn't reachable from the internet, such as on a private network.

### GitHub

Setting up an install-wide GitHub **OAuth App** lets anyone in a workspace connect their GitHub account in one click, without any GitHub details of their own. It's optional: workspaces can also use a personal access token, a GitHub App, or a GitHub setting with its own OAuth app. See [Other ways to connect GitHub](https://github.com/wag-run/managed-nodes#other-ways-to-connect-github).

1. Open the form for a new OAuth App. Create it under your GitHub organization, so it doesn't depend on one person's account: the organization's **Settings → Developer settings → OAuth Apps → New OAuth App**. Or, under your own account, your avatar → **Settings → Developer settings → OAuth Apps → New OAuth App**.
2. Fill it in:

   | Field | Value |
   |---|---|
   | **Application name** | Something people will recognize on GitHub's consent page, such as `wag.run` |
   | **Homepage URL** | Your `APP_URL`, such as `https://wag.example.com` |
   | **Authorization callback URL** | `APP_URL/integrations/oauth/github/callback`, such as `https://wag.example.com/integrations/oauth/github/callback` |
   | **Enable Device Flow** | Leave it off |

   The callback URL must match the address people use, including `https`.
3. Choose **Register application**. Copy the **Client ID**, then choose **Generate a new client secret** and copy the secret right away: GitHub shows it only once.
4. Set them in `.env`:

   ```bash
   GITHUB_CLIENT_ID=your-client-id
   GITHUB_CLIENT_SECRET=your-client-secret
   ```

5. Apply the settings with `docker compose up -d`.
6. In a workspace, open **Credentials → Add credential**, choose **GitHub**, then **Connect GitHub**. Or select a GitHub node in the editor and choose **Connect GitHub** under its **GitHub connection** field. GitHub asks you to approve access to your repositories and their webhooks. Choose **Authorize**, and you're sent back to where you started. See [Connecting an account](../04-administration/01-workspaces.md#connecting-an-account).

If your organization restricts which OAuth Apps can see its repositories, GitHub's consent page lists it under **Organization access**. Choose **Grant**, or **Request** to ask an organization owner. Otherwise the connection can't see the organization's repositories, and the GitHub nodes fail with `404`.

The connection acts as the account that approved it, with access to every repository that account can see. Consider connecting a bot account instead of your own.

Without this app, the **GitHub** form asks for the client ID and secret of an app of the workspace's own, and a GitHub node with no setting chosen points to the **Credentials** page.

#### Polling or webhooks

GitHub triggers can check for new events every few minutes, or register a webhook on the repository. Polling works anywhere. A webhook only works if GitHub can reach your `APP_URL`, so it doesn't work for an install on a private network, or for one on your own computer without a tunnel such as Cloudflare Tunnel or ngrok.

The webhook is added to the repository, so you'll find it under the repository's **Settings → Webhooks**, not the organization's. Its **Recent Deliveries** show whether GitHub reached wag.run.

If you change `APP_URL`, publish each workflow that has a GitHub trigger set to a webhook again, once wag.run is running with the new address. Publishing registers the webhook at the new address and removes the old one once the new one is in place. If GitHub refuses, the old webhook stays and the editor shows the error. Publishing also makes any unpublished changes in the draft live, so discard or finish those first.

### Google

1. In the [Google Cloud console](https://console.cloud.google.com), create or pick a project, then under **APIs & Services → Library** enable the **Google Sheets API**.
2. Set up the **OAuth consent screen**. Choose **Internal** if everyone who'll connect an account is in your Google Workspace organization, otherwise **External**. Add the `.../auth/spreadsheets` scope.
3. Under **APIs & Services → Credentials**, choose **Create credentials → OAuth client ID**, of type **Web application**. Add `APP_URL/integrations/oauth/google/callback`, such as `https://wag.example.com/integrations/oauth/google/callback`, as an **Authorized redirect URI**.
4. Copy the client ID and secret into `.env`, then apply them with `docker compose up -d`:

   ```bash
   GOOGLE_CLIENT_ID=your-client-id
   GOOGLE_CLIENT_SECRET=your-client-secret
   ```

5. Connect a Google account the same way as for GitHub, with **Connect Google**.

An **External** app in the **Testing** publishing status only lets the test users you list connect, and Google expires their connections after 7 days. To keep connections working, publish the app or use an **Internal** one.

## HTTPS

The app container serves plain HTTP. Put a reverse proxy that handles TLS, such as Caddy, Traefik, or nginx, in front of it, forwarding to `127.0.0.1:8080`. Then set these in `.env`:

```dotenv
APP_URL=https://wag.example.com
TRUSTED_PROXIES=127.0.0.1
SESSION_SECURE_COOKIE=true
```

Set `TRUSTED_PROXIES` to the address your proxy connects from. Without it, the app doesn't trust the proxy's forwarded headers and builds `http://` links.

A webhook set to [wait for its workflow's response](../02-building-workflows/02-triggers.md#waiting-for-the-workflows-response) can hold its request for up to 30 seconds. If your proxy times out reading from the app sooner, raise its timeout above 30 seconds, such as `proxy_read_timeout 60s;` in nginx, or callers will see the proxy's error instead of the answer.

Requests to the app, such as webhook calls and form uploads, can be up to 55 MB, and each file in them up to 50 MB (see `WORKFLOW_FILES_MAX_MB`). If your proxy limits request size, as nginx does at 1 MB by default, raise its limit to match, such as `client_max_body_size 55m;`.

### WebSockets

Open pages stay up to date over a WebSocket connection: the unread count on the account menu changes as items arrive, and people editing the same workflow see each other's changes. The browser connects to the same address as the app, under `/app/`, so there is no extra port to publish.

Your reverse proxy must pass WebSocket upgrades through to the app. Caddy and Traefik do this without any settings. nginx needs these lines in the `location` that forwards to the app:

```nginx
proxy_http_version 1.1;
proxy_set_header Upgrade $http_upgrade;
proxy_set_header Connection "upgrade";
```

If the proxy blocks WebSockets, the app still works, but pages only show changes after a reload.

The WebSocket server handles one app container. To run more than one, set `REVERB_SCALING_ENABLED=true`, so the containers share messages through [Valkey](#valkey).

## The encryption key

`APP_KEY` encrypts sessions and everything stored as secret: workspace secrets, credentials, and the organization's SMTP password.

- If you leave it empty, the generated key is kept in the storage volume, so a backup of that volume includes it.
- If you'd rather keep the key out of the volume, generate one and put it in `.env` before the first start:

  ```bash
  echo "APP_KEY=base64:$(openssl rand -base64 32)"
  ```

**Never change the key on an install that is in use.** Secrets saved with the old key can't be read with a new one. For the same reason, an install restored from a backup must use the key the backup was made with (see [Restoring](#restoring)).

## Data and backups

Two Docker volumes hold everything:

| Volume | What's in it |
|---|---|
| `wag_database` | The PostgreSQL database: workflows, runs, users, and settings |
| `wag_storage` | The app's own files: the files runs receive or make, the generated `APP_KEY`, and the keys that sign API tokens (`oauth-private.key` and `oauth-public.key`) |
| `wag_valkey` | The queue, the cache, and sign-in sessions. It doesn't need backing up: see [Valkey](#valkey). |

### Backing up

Back up the database, the storage volume, and `.env`. Run these in the install folder while the app is running:

```bash
docker compose exec -T db pg_dump -U wag wag > backup.sql
```

```bash
docker compose exec -T app tar czf - -C /var/www/html/storage . > storage.tar.gz
```

Take both at the same time, so the files match the runs that refer to them. Keep a copy of `.env` with them: it holds `DB_PASSWORD`, your OAuth app secrets, and `APP_KEY` if you set it yourself. Together, these hold the encryption key and every secret it unlocks, so store them as carefully as the install itself.

If the API token keys are lost, new ones are generated on the next start, and everyone's API tokens and connected AI assistants stop working until they're created or connected again.

### Restoring

Restore into a fresh install, before its app has started for the first time. On first start, the app creates empty tables and a new `APP_KEY`, which would clash with the backup's. If you've already started it, remove it with `docker compose down -v`, which deletes both of its volumes, and start again from step 2.

1. Make a folder and download `docker-compose.yml` into it, as in [Install](#install), but don't download the settings file. Copy your backed-up `.env`, `backup.sql`, and `storage.tar.gz` into the folder instead.

   Set `WAG_VERSION` to the release the backup came from or a newer one. Database changes are only applied forward, so an older release can't run a newer backup.

2. Start only the database:

   ```bash
   docker compose up -d --wait db
   ```

3. Load the database dump:

   ```bash
   docker compose exec -T db psql -U wag -d wag -v ON_ERROR_STOP=1 < backup.sql
   ```

4. Unpack the storage backup into the new storage volume:

   ```bash
   docker compose run --rm --no-deps -T --entrypoint tar app xzf - -C /var/www/html/storage < storage.tar.gz
   ```

   `--entrypoint tar` runs only `tar`, skipping the app's startup, so no new `APP_KEY` is generated before the backed-up one is in place.

5. Start the app:

   ```bash
   docker compose up -d
   ```

   It applies any database changes the backup doesn't have yet, then runs with the restored data and key.

#### The key must match

Secrets in the database can only be read with the `APP_KEY` they were saved with, so the restored install must use the same key as the one the backup came from.

- **If the key was generated**, it's `app.key` in `storage.tar.gz`, and step 4 restores it. Leave `APP_KEY` empty in `.env`: a key set in `.env` takes the place of `app.key`.
- **If you set the key yourself**, it's in your backed-up `.env`. Make sure the restored `.env` has that same `APP_KEY`.

With a different key, the app still starts and people can still sign in, but everything that reads a secret, such as a run step that uses a credential or the organization's SMTP settings, fails and logs `The MAC is invalid.` To fix it, stop the app, put the original key in place, and start it again. If the original key is lost, the secrets can't be recovered and have to be entered again.

## Upgrading

Download the new image and restart on it:

```bash
docker compose pull && docker compose up -d
```

This moves to the newest release that `WAG_VERSION` allows. To move to a newer minor version when you've pinned one, change `WAG_VERSION` first. Read the [release notes](https://github.com/wag-run/wag-run/releases) before a big jump.

To try changes before they're released, set `WAG_VERSION=nightly`. That image is rebuilt every night from the `main` branch, and each night's build is also kept under a dated tag such as `nightly-20261124`. Nightly builds are previews that haven't been through a release: don't run one on an install you depend on, and back up before you switch, because a database change made by a nightly can't be undone by going back to a release.

Database changes are applied automatically every time the app starts. When the container stops, workers get about a minute to finish the step they're on. Steps that were queued but not started run once the app is back. A step that was cut off mid-run is marked failed with "The worker running this step stopped responding", and is retried if its node has retries set.

## Logs and health

Everything the app logs goes to the container log:

```bash
docker compose logs -f app
```

The app answers `GET /up` with a 200 when it's healthy, and the container's built-in health check uses it. Point an uptime monitor at the same address.

To run a one-off command inside the app, such as clearing the cache:

```bash
docker compose run --rm app php artisan optimize:clear
```

## Valkey

[Valkey](https://valkey.io) is an open source, in-memory data store that works like Redis. The Compose file runs it next to the app and keeps three things in it:

- **The queue**: each workflow step waiting for a worker. Workers wait inside Valkey and pick a step up as soon as it's queued. Kept in the database, workers check for new steps once a second instead, so each run starts up to a second later, and every step adds a row to the database and removes it again.
- **The cache**, including the locks that stop two workers from refreshing the same OAuth token at once.
- **Sign-in sessions.**

On a test install, a workflow with a webhook trigger wired straight to one node finished a median of 23 ms after its webhook was accepted with Valkey, and 720 ms with the queue in PostgreSQL.

Valkey writes every change to an append-only file in the `wag_valkey` volume, so a restart keeps queued steps and sessions. When it reaches `VALKEY_MEMORY_LIMIT`, it refuses new writes rather than dropping queued steps or sessions to make room.

Nothing in Valkey needs backing up. Workflows, runs, and every step's state live in the database: if the queue is lost, the scheduler queues any step that's still waiting again within two minutes. Losing sessions only signs everyone out, and the cache fills up again by itself.

### Running without Valkey

To keep the queue, cache, and sessions in the database:
1. set `REDIS_HOST` to empty in `.env`
2. delete the `valkey` service, its entry under the app's `depends_on`, and the `valkey` volume from `docker-compose.yml`

### Using your own Valkey or Redis

To use a Valkey or Redis server you already run, point `REDIS_HOST`, `REDIS_PORT`, and `REDIS_PASSWORD` at it. The app keeps the queue and sessions in its database 0 and the cache in database 1. Don't let the server evict keys (keep its `maxmemory-policy` at `noeviction`), because an evicted key can be a queued step or a session.

## Running without PostgreSQL

For a small or trial install, the image can store its data in SQLite inside the storage volume. It does this when no `DB_*` settings are given. Without `REDIS_HOST`, the queue, cache, and sessions are kept in the same database. Put only `APP_URL` in `.env`, and start the image on its own:

```bash
docker run -d --read-only --cap-drop ALL --security-opt no-new-privileges --tmpfs /tmp --env-file .env -v wag_storage:/var/www/html/storage -p 127.0.0.1:8080:8080 ghcr.io/wag-run/wag-run:latest
```

Back up the `wag_storage` volume, which then holds the database too. Stop the container first, so the database file isn't mid-write, then run:

```bash
docker run --rm --entrypoint tar -v wag_storage:/var/www/html/storage ghcr.io/wag-run/wag-run:latest czf - -C /var/www/html/storage . > storage.tar.gz
```

To restore it into a new, empty volume, before the app's first start:

```bash
docker run --rm -i --entrypoint tar -v wag_storage:/var/www/html/storage ghcr.io/wag-run/wag-run:latest xzf - -C /var/www/html/storage < storage.tar.gz
```

The [same rules about the key](#the-key-must-match) apply.

## Installing node packages

A node package adds nodes, triggers, and credential types that don't ship with wag.run. To install some, list them in `.env`, separated by spaces, and restart:

```bash
WAG_CUSTOM_NODES="acme/wag-nodes:^1.0 https://github.com/other/nodes"
```

```bash
docker compose up -d
```

Each entry is one of two things:

| Entry | Example | With a version |
|---|---|---|
| A package name on [Packagist](https://packagist.org) | `acme/wag-nodes` | `acme/wag-nodes:^1.0` |
| The https address of a Git repository | `https://github.com/other/nodes` | `https://github.com/other/nodes#^1.0` |

Leave the version out to take the newest release. A repository with no tagged release needs its branch, such as `#dev-main`. When the app starts, it downloads the packages into the storage volume and loads them. They appear under [Available nodes](../04-administration/02-administration.md#available-nodes) in Org settings, marked **Manually installed**, and are always enabled.

- **Only install packages you trust.** A node package is PHP code that runs with the app's full access to its database, credentials, and secrets.
- **Only node packages can be installed.** Each package you list must declare the type `wag-node-package` in its `composer.json`. Anything else is refused, and the packages you had stay as they were. The check is on what you list, not on what those packages depend on.
- **A Git address must be https** and its repository must hold one Composer package. For a private repository, set Composer's own [`COMPOSER_AUTH`](https://getcomposer.org/doc/03-cli.md#composer-auth) variable.
- **An unchanged list installs nothing.** The app downloads only when the list changes or wag.run is upgraded, so an ordinary restart doesn't need the internet.
- **A failed install doesn't stop the app.** It logs the reason and starts with the packages it already had. Workflows that use a package that isn't there fail at that step. Check the log after changing the list: `docker compose logs app`.
- **To remove a package,** take it out of the list and restart. An empty list removes them all.
- **A package must fit the versions wag.run ships.** If it needs a different version of something the app already includes, the install fails and says which.

To write a package of your own, see [Custom nodes as Composer packages](../06-integrating-and-extending/03-custom-nodes.md#custom-nodes-as-composer-packages).

## Building the image yourself

To run your own changes, build the image from a checkout under a tag of your own, then point `WAG_VERSION` at that tag in `.env`:

```bash
docker build -t ghcr.io/wag-run/wag-run:local .
```

```bash
echo "WAG_VERSION=local" >> .env && docker compose up -d
```

Skip `docker compose pull` while you run it, or set `WAG_VERSION` back to a release to return to the published images.

## How the containers are locked down

- Every process runs as an unprivileged user. Nothing starts as root, and the app refuses to start if you override it to run as root.
- All Linux capabilities are dropped, and processes can't gain new privileges.
- Root filesystems are read-only. The app writes only to its storage volume and to a `/tmp` that can't run programs. The application code is owned by root and the app can't change it. The one exception is yours to make: [node packages you install](#installing-node-packages) are code kept in the storage volume, which the app can write to.
- The database and Valkey have no published ports. They sit on an internal network that only the app can reach and that has no route to the internet.
- The image contains only what runs the app, plus Composer, Git, and unzip for installing node packages: no compilers, development dependencies, tests, or `.env` files.
- Each container has memory and process limits, and the app's port is published only on the local machine unless you change `APP_BIND`.

## Running without Docker

wag.run is a standard Laravel application, so you can run it on your own PHP 8.4 server with Composer, Node.js and npm, and a PostgreSQL database. From a checkout of a release, install it with:

```bash
composer install --no-dev --optimize-autoloader
```

```bash
cp .env.example .env
```

In `.env`, set `APP_ENV=production`, `APP_DEBUG=false`, `APP_URL`, and the database settings: `DB_CONNECTION=pgsql`, `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, and `DB_PASSWORD`. Then generate the encryption key and the keys that sign API tokens, create the database tables, and build the front-end assets:

```bash
php artisan key:generate --force
```

```bash
php artisan passport:keys
```

```bash
php artisan migrate --force
```

```bash
npm ci && npm run build
```

Without `passport:keys`, the app runs, but creating an API token fails and AI assistants can't connect. Back up `storage/oauth-private.key` and `storage/oauth-public.key` with the rest of `storage/`, and keep `APP_KEY` as carefully as on a Docker install (see [The encryption key](#the-encryption-key)).

Besides the web server, which serves the `public` folder, it needs:

- **A queue worker** for the `workflows` and `default` queues, which runs workflow steps. Restart it after every upgrade.

  ```bash
  php artisan queue:work --queue=workflows,default --tries=1 --timeout=0
  ```

  Keep `--tries=1 --timeout=0`, as the Docker image does. With the queue in Valkey or Redis (`REDIS_HOST` set), add `--sleep=0` too: the worker already waits for jobs inside Valkey, so it doesn't need to sleep between checks. wag.run retries steps and times them out itself, using each node's own settings. Without `--timeout=0`, the worker stops any step that takes longer than 60 seconds, such as a slow HTTP or LLM call, and then exits.

- **The scheduler**, run every minute. It starts scheduled workflows, wakes up waiting steps, times out approvals and tasks, and removes run logs past their retention period.

  ```bash
  php artisan schedule:run
  ```

- **The WebSocket server**, kept running, with `BROADCAST_CONNECTION=reverb` in `.env`. It keeps open pages up to date.

  ```bash
  php artisan reverb:start
  ```

  It listens on `127.0.0.1:8081`. Have your web server forward `/app/` to it, passing WebSocket upgrades through, as in [WebSockets](#websockets). Restart it after every upgrade.

- **`APP_URL`** set to the public address, because webhook and form links are built from it.
