# Organization administration

Organization admins look after the whole wag.run install: who has an account, which workspaces exist, how people sign in, and how email is sent. They also act as **Admin** in every workspace.

The first account registered on a new install becomes an organization admin. Admins can make others admins too. Their pages are under **Org settings** in the account menu at the bottom of the sidebar, which only admins see. Each page is a tab: **General**, **Workspaces**, **Users**, **Sign-in options**, **Email**, **Custom nodes**, and **Masking**. Org settings opens on **General**. The **Audit log** link beside the tabs opens the organization's audit log.

## Workspaces

**Org settings → Workspaces** lists every workspace with how many members, data store entries, secrets, and credentials it has.

- **New workspace** creates one. Add people to it from its **Settings → Members** tab. See [Members and roles](01-workspaces.md#members-and-roles).
- **Rename** changes its name, and its address with it, so links and API calls that use the old address stop working.
- **Delete** removes it with all its workflows, run logs, data store, secrets, and credentials. This can't be undone.

## Users

**Org settings → Users** lists everyone with an account. Members get their access from their workspace roles. Organization admins have access to everything.

- **Invite by email**: send someone an invitation to join, creating an account if they don't have one, and choose their **Organization role**. Invitations expire after 7 days and are listed under **Pending invitations** until then, where you can **Revoke** them. Accepting one needs an account whose email address is confirmed. To invite someone straight into a workspace, invite them from that workspace's **Settings → Members** tab instead. People who sign in with a [sign-in provider](#sign-in-providers) don't need the link: signing in with it accepts their invitations, as long as the provider has verified their email. With [password sign-in](#password-sign-in) off, you can only invite email addresses a provider accepts.
- **Promote to organization admin** or **Demote to member**: change someone's organization role. The last organization admin can't be demoted.
- **Deactivate**: sign someone out and stop them signing in, without deleting their account or history. **Reactivate** lets them back in. You can't deactivate yourself or the last organization admin.
- **Reset two-factor**: clear someone's two-factor setup, for when they've lost their authenticator and their recovery codes. They set it up again from **Preferences → Security**, and if it's required, they're sent there at their next sign-in.
- **Generate password-reset link**: create a link that lets someone set a new password, for when email isn't set up or didn't arrive. Give it to them yourself. It works once and expires after 60 minutes.

A deactivated person can't be chosen as an approver, assignee, or notification recipient, and workflows they own no longer notify them of failed runs.

## Sign-in

**Org settings → Sign-in options** controls how people sign in. It has a card for **Email and password**, and one for each [sign-in provider](#sign-in-providers) showing its email domains, whether it creates accounts, how many people have linked to it, and its [delegated access](#delegated-access). Click a provider's **Manage** to open its own page, with sections for **Settings**, **Email domains**, and **Delegated access**, a check-discovery button (the signal icon) that confirms wag.run can reach the provider, and a switch that turns it on or off.

![Org settings › Sign-in options, with the Email and password card showing the password sign-in switch and two-factor choice, and a card for one sign-in provider showing its email domains and how many people have linked to it](../images/sign-in-options.png)

Only the install's first account registers itself. After that, people join by [invitation](#users), or through a sign-in provider that creates accounts for new people.

### Password sign-in

Password sign-in is on by default. On the **Email and password** card, click **Manage**, turn **Password sign-in** off, and click **Save** to have people sign in only through a [sign-in provider](#sign-in-providers). First, you need at least one enabled provider, and to have signed in with one yourself, so you know it works.

wag.run won't turn password sign-in off, turn off or delete a provider, or add an email domain to one, while that would leave someone in the organization with no way to sign in: someone whose email address no remaining provider accepts, such as a person outside the providers' [email domains](#email-domains). It lists those people. Before you try again, add or turn on a provider that accepts their email address, or deactivate them.

With password sign-in off:

- The sign-in page offers only the providers that accept the person's email. When that's a single provider, it goes straight there.
- A correct password is refused, unless the person also belongs to another organization that uses passwords.
- Anyone signed in with a password is signed out at their next click and sent to sign in through the provider.
- **Security** in **Preferences**, and **Generate password-reset link** under **Users**, are hidden. Two-factor authentication only protects passwords, so it no longer applies.

Existing passwords are kept, so turning password sign-in back on needs no resets.

If a broken provider locks everyone out, turn password sign-in back on from the server:

```bash
php artisan sign-in:enable-password-login
```

For a Docker install, run it as `docker compose exec app php artisan sign-in:enable-password-login`.

### Two-factor authentication

**Two-factor authentication**, in the same **Manage** dialog on the **Email and password** card, decides whether password sign-ins ask for a code from an authenticator app. Choose one and click **Save**:

| Choice | What happens |
|---|---|
| **Optional** (the default) | People choose in **Preferences → Security**. Those who set it up are asked for a code each time they sign in with a password. |
| **Required** | Someone who signs in with a password and hasn't set it up is sent to **Security** to set it up, and can't open anything else until they do. Nobody can turn it off. |
| **Disabled** | Nobody is asked for a code, and setup is hidden. People who had set it up keep their setup, so they're asked again if you switch back. The page says how many people that is before you save. |

It only applies to password sign-ins. Sign-ins through a provider are never asked for a code, since the provider runs its own. The setting is also ignored while [password sign-in](#password-sign-in) is off. Someone who belongs to more than one organization is asked for a code unless every one of them has it disabled.

### Sign-in providers

**Sign-in providers** let people sign in with an OpenID Connect provider, such as Okta, Microsoft Entra ID, Google Workspace, Keycloak, or Authentik. Email-and-password sign-in stays available alongside it, unless you turn [password sign-in](#password-sign-in) off.

To add one:

1. Click **Add provider**.
2. Copy the **Redirect URI** shown in the form and register it as a redirect or callback address in the provider's app settings. Note the client ID and secret the provider gives you.
3. Fill in the form:

   | Field | What to enter |
   |---|---|
   | **Name** | Shown on the sign-in button, as **Sign in with …** |
   | **Issuer URL** | The provider's base address, the one that serves `/.well-known/openid-configuration` |
   | **Client ID** and **Client secret** | From the provider. When editing, leave the secret empty to keep the current one. |
   | **Scopes** | Defaults to `openid email profile` |
   | **Show on the sign-in page** | Whether the provider is on. Off, nobody can sign in with it and steps that use its delegated access fail. After adding it, turn it on or off with the switch beside its name on its page. |
   | **Create accounts for new people** | Also called just-in-time (JIT) provisioning. When on, someone on one of the provider's [email domains](#email-domains) who isn't in the organization yet joins it when they sign in with the provider, as an organization Member with no workspace access. They get an account if they don't have one. It needs at least one email domain (on the hosted version, a [verified](#verifying-a-domain-hosted-version) one), and removing the provider's last domain turns it off. When off, only people already in the organization, or with a pending invitation, can sign in this way. |
   | **Trust email addresses from this provider** | Link sign-ins to existing accounts by email even when the provider doesn't mark the email as verified. Turn this on only for a provider your organization controls. The wag.run account must have confirmed its email address too, whatever this is set to. |

4. Click **Add provider**. Its page opens, where the check-discovery button (the signal icon) confirms wag.run can reach the provider.

To change a provider later, click **Edit** in its **Settings** section. Changing a provider's **Issuer URL** unlinks everyone from it, because people's IDs differ from one provider to the next. Each person links again by email the next time they sign in with it, so their email at the new provider must match their account. Deleting a provider doesn't delete those accounts: people sign in with their password or another provider instead.

![The Add provider form, with the Redirect URI and its copy button at the top, and the Name, Issuer URL, Client ID, Client secret, Scopes, and switches filled in](../images/sign-in-provider-form.png)

#### Redirect URI

The redirect URI is `APP_URL/auth/oidc/<id>/callback`, where `<id>` is the provider's ID, such as `https://wag.example.com/auth/oidc/9d3f1c2a-5b7e-4c1d-8f2a-6e4b3c2d1a0f/callback`. The form shows it as soon as you click **Add provider**, before you save, so copy it from there into the provider's settings. It never changes, even if you rename the provider.

The address must match `APP_URL` exactly, including `https`. If wag.run sits behind a proxy, see [HTTPS](../05-self-hosting/01-self-hosting.md#https).

#### Authentik

1. In Authentik, go to **Applications → Applications** and create an application with a provider (**Create with provider**). Give it a name and slug, such as `wag-run`.
2. Choose **OAuth2/OpenID Provider**, with an authorization flow such as `default-provider-authorization-implicit-consent`.
3. Set **Client type** to **Confidential** and add the redirect URI under **Redirect URIs/Origins**, with **Strict** matching. Copy the **Client ID** and **Client Secret**.
4. Leave the default `openid`, `email`, and `profile` scope mappings selected, and finish the wizard.
5. Open the new provider and copy its **OpenID Configuration Issuer**, such as `https://authentik.example.com/application/o/wag-run/`. That's the **Issuer URL** in wag.run.

To limit who can sign in, bind users, groups, or policies to the application in Authentik.

#### Authelia

1. Generate a client secret and its digest:

   ```bash
   docker run --rm authelia/authelia:latest authelia crypto hash generate pbkdf2 --variant sha512 --random --random.length 72 --random.charset rfc3986
   ```

   Keep the **Random Password** for wag.run and put the **Digest** in Authelia's configuration.

2. Add a client to Authelia's `configuration.yml`, then restart Authelia:

   ```yaml
   identity_providers:
     oidc:
       clients:
         - client_id: 'wag-run'
           client_name: 'wag.run'
           client_secret: '$pbkdf2-sha512$...' # the digest from step 1
           public: false
           authorization_policy: 'two_factor'
           require_pkce: true
           pkce_challenge_method: 'S256'
           redirect_uris:
             - 'https://wag.example.com/auth/oidc/<id>/callback' # the redirect URI from wag.run
           scopes:
             - 'openid'
             - 'email'
             - 'profile'
           response_types:
             - 'code'
           grant_types:
             - 'authorization_code'
           token_endpoint_auth_method: 'client_secret_basic'
   ```

3. In wag.run, use Authelia's own address, such as `https://auth.example.com`, as the **Issuer URL**, `wag-run` as the **Client ID**, and the random password from step 1 as the **Client secret**.

`authorization_policy` decides whether people need one factor or two in Authelia before they reach wag.run.

#### Keycloak

1. In the Keycloak admin console, pick the realm your users are in and go to **Clients → Create client**.
2. Leave **Client type** as **OpenID Connect** and enter a **Client ID**, such as `wag-run`.
3. Turn **Client authentication** on and, under **Authentication flow**, keep only **Standard flow**.
4. Add the redirect URI under **Valid redirect URIs** and save.
5. On the client's **Credentials** tab, copy the **Client Secret**.
6. In wag.run, use `https://keycloak.example.com/realms/<realm>` as the **Issuer URL**. Keycloak versions before 17 add `/auth` before `/realms`.

Keycloak marks each user's email as verified or not. Until a user's **Email verified** is on, their first sign-in can't link to an existing wag.run account with the same email, unless you turn on **Trust email addresses from this provider**.

#### Microsoft Entra ID

1. In the Microsoft Entra admin center, go to **App registrations → New registration**.
2. Enter a name, choose **Accounts in this organizational directory only**, and add the redirect URI with the **Web** platform. Click **Register**.
3. From the app's **Overview**, copy the **Application (client) ID** and the **Directory (tenant) ID**.
4. Under **Certificates & secrets → Client secrets**, add a secret and copy its **Value**, not its Secret ID. Secrets expire, so note the date and replace it in wag.run before then.
5. In wag.run, use `https://login.microsoftonline.com/<tenant-id>/v2.0` as the **Issuer URL**, with the directory (tenant) ID. Don't use `common` or `organizations` in place of the tenant ID: their issuer doesn't match a single tenant, so **Check discovery** fails.

Notes for Entra ID:

- Entra ID doesn't tell wag.run whether an email address is verified. To link sign-ins to existing wag.run accounts, turn on **Trust email addresses from this provider**. Do this only for a single-tenant app in a directory you control.
- The email comes from each user's **Email** property. Users without a mailbox may not have one, and can't sign in until it's set.
- To limit who can sign in, open the app under **Enterprise applications**, turn on **Assignment required** in its **Properties**, and assign users or groups under **Users and groups**.
- People may be asked to consent the first time they sign in. To skip that, click **Grant admin consent** under the app's **API permissions**.

#### Google Workspace

1. In the [Google Cloud console](https://console.cloud.google.com/), create or pick a project in your Google Workspace organization.
2. Set up the OAuth consent screen (**Google Auth Platform**) and choose **Internal** as the audience, so that only accounts in your Workspace can sign in.
3. Under **APIs & Services → Credentials**, choose **Create credentials → OAuth client ID**, of type **Web application**. Add the redirect URI as an **Authorized redirect URI**. Copy the client ID and secret.
4. In wag.run, use `https://accounts.google.com` as the **Issuer URL**.

The **Internal** audience keeps other Google accounts out. Add your Workspace domains to the provider's [email domains](#email-domains) too, so wag.run turns them away as well. With **External** and no email domains, anyone with a Google account could sign in, and get an account if **Create accounts for new people** is on.

This is a separate OAuth client from the one in [Connecting GitHub and Google](../05-self-hosting/01-self-hosting.md#google), which lets workflows use Google APIs.

#### Other providers

Any provider that supports OpenID Connect discovery and the authorization code flow should work. Set it up as a confidential client (sometimes called a web application) that:

- sends its client secret with HTTP Basic authentication (`client_secret_basic`), which is usually the default;
- accepts PKCE with `S256`, which wag.run always sends; and
- shares the person's `email`, which wag.run reads from the ID token or the userinfo endpoint.

The issuer must use `https`. Plain `http` works only for `localhost`, on a self-hosted install.

#### Troubleshooting

| Message | What to check |
|---|---|
| **Could not reach …** or **… did not return a valid OpenID Connect discovery document** | The **Issuer URL** is wrong, or the wag.run server can't reach it. Open `<issuer>/.well-known/openid-configuration` from the server to check. |
| **The issuer in …'s discovery document does not match the configured issuer** | Copy the `issuer` value from that discovery document exactly. A trailing slash doesn't matter. |
| An error about the redirect URI on the provider's page | The redirect URI registered with the provider doesn't match the one shown in wag.run, often because of `http` and `https`, or a different `APP_URL`. |
| **… did not accept the sign-in** | The client secret is wrong, or the provider expects a different client authentication method. |
| **… did not share an email address** | The provider's response had no `email`. Check that the provider's **Scopes** include `email` and that the provider's app is allowed to share it. |
| **… has not verified this email address** | The provider doesn't mark the email as verified. Verify it in the provider, or turn on **Trust email addresses from this provider** if you control who can set email addresses there. |
| **An account already uses this email address but has not verified it** | The existing wag.run account with that email never confirmed it, so the provider's sign-in can't be linked to it. The person resets that account's password from the sign-in page, which confirms the address, then signs in with the provider again. |
| **There is no account for this sign-in** | The person isn't in the organization, and **Create accounts for new people** is off or their email isn't on one of the provider's domains. Invite them first, or turn it on. |
| **… doesn't accept this email address** | The provider has [email domains](#email-domains), and the person's email isn't on one of them. Add the domain, or have them sign in another way. |

### Email domains

Email domains limit which email addresses a provider accepts. A provider with domains accepts only email addresses on them, checked every time someone signs in with it, including people who signed in before the domains were added. A provider with no domains accepts any email address.

A provider's card shows its first domain and how many more it has, or **Any**. To change them, go to the **Email domains** section of the provider's page, then click **Add domain** and enter one, such as `acme.com`, or remove one with its delete button. Changes save straight away.

Each domain belongs to one provider, so to move a domain, remove it from its provider and add it to the other. Domains match exactly: `acme.com` doesn't cover `eu.acme.com`, which needs adding too. Deleting a provider deletes its domains.

Domains also shape the sign-in page. People enter their email first, and the page then shows the providers that accept it:

- **Someone with an account** sees their organization's providers that accept their email, with the one whose domains include it first.
- **Someone without an account, whose email is on a provider's domain,** sees that provider, and providers with no domains, the same as someone with an account on that domain would.
- **Anyone else** sees only the password field, which fails for an email with no account the same way as a wrong password.

Providers whose domains don't include the email are never offered. The email goes to the provider as a hint, so its sign-in page can fill it in. For an email on a provider's domain, the page is the same whether or not it has an account, so it can't be used to find out who has one.

#### Verifying a domain (hosted version)

On a self-hosted install, an email domain counts as soon as you add it. On the hosted version, other organizations share the install, so you also prove you control a domain with a DNS record before it counts:

1. Add the domain. It shows **Pending verification**. A pending domain already turns away other email addresses, but the provider doesn't yet send people to it from the sign-in page, and can't create or link accounts for it.
2. Click **Verify** beside the domain. Add the **Name** and **Value** it shows as a TXT record at your DNS provider, such as `_wag-run.acme.com` with a value starting `wag-run-verify=`, then click **Check now**. DNS changes can take a few minutes to show up.

Only one organization can verify a domain: adding one that another organization has verified is refused. Each day wag.run looks for the record again. If a verified domain's record is gone, the organization's admins are emailed and the domain shows **Record missing since** and the date its verification will be removed, 7 days after the record was first missing. Put the record back before then to keep it. A removed verification, or a domain you remove yourself, needs verifying again.

#### Accounts managed by the organization (hosted version)

On the hosted version, a provider only signs in people on its verified domains with the account they already use. For anyone else it lets in, such as a contractor invited at a personal address, the organization gets an account of its own for them, marked **Managed**, so a provider's sign-in never reaches an account the person uses in other organizations. Managed accounts sign in only through a provider. **Generate password-reset link** and **Reset two-factor** aren't offered for them, or for anyone whose email isn't on a verified domain of one of the organization's enabled providers. A deactivated managed account has **Delete account** in its menu on the **Users** page, which can't be undone.

### Delegated access

**Delegated access** lets a run call another service as the person who started it, instead of through a shared account. The service sees that person and applies their own access: a support agent who may refund up to $200 can't refund more through a workflow either.

It works with services that accept tokens from your sign-in provider, such as your own APIs, Microsoft Graph, or anything behind the provider's forward authentication. Apps that only use the provider to sign people in and then issue their own tokens, such as many self-hosted apps, can't be called this way.

Workflow editors choose an entry in the **Authentication** setting of an [**HTTP call**](../02-building-workflows/03-actions.md#http-call), an [**MCP tool call**](../02-building-workflows/03-actions.md#mcp-tool-call), or an [imported API](../06-integrating-and-extending/02-importing-apis.md#credentials) action that takes a bearer token or OAuth 2.0. Each sign-in provider has its own list, and editors can only choose from it. To add to it:

1. On **Sign-in options**, click the provider's **Manage**, then go to its **Delegated access** section.
2. Click **Add delegated access** and fill in the form:

   | Field | What to enter |
   |---|---|
   | **Name** | Editors see it in a node's **Authentication** setting as **<name> (as the caller)** |
   | **Description** | Optional. What runs can do with it. |
   | **How to get a token for the caller** | See the methods below |
   | **Scopes** | The service's scopes, separated by spaces |
   | **Sends tokens only to** | The service's addresses, one per line, such as `https://graph.microsoft.com`. A step can send the caller's token only to a URL under one of them, with the same scheme, host, and port, so a workflow editor can't send someone else's token to a server of their own. Use `https://*.example.com` for any subdomain of `example.com` (not `example.com` itself), or end a path with `/*`, as in `https://example.com/api/*`, for anything under it. `*` works nowhere else. |
   | **Audience** and **Resource** | For a token exchange: who the token is for, and the service's address if the provider asks for one |
   | **Workspaces that can use it** | All workspaces, or only the ones you pick |

3. Click **Try it as me** to get a token as yourself with these settings, then save. Nothing is kept when you try.

| Method | Use it for |
|---|---|
| **Refresh token** | Most providers, such as Microsoft Entra ID, Keycloak, Authentik, and Authelia. The person's sign-in is redeemed for the service's scopes. For Entra ID, write each scope with the service's application ID URI, such as `api://orders/Orders.Read`, and grant wag.run's app consent for them. |
| **On-behalf-of (Microsoft Entra ID)** | Your own API registered in Entra ID, which then sees both wag.run and the person. |
| **Token exchange (Okta, Keycloak)** | OAuth 2.0 Token Exchange (RFC 8693). Okta needs a custom authorization server. |
| **Google scopes** | Google APIs. Google has no token exchange, so the scopes are asked for when people sign in, and adding a scope asks everyone to agree again. |

While a provider has at least one entry, wag.run asks it for offline access when people sign in, and keeps each person's sign-in, encrypted, so runs can get tokens as them. People who signed in before you added the first entry need to sign in once more; the page shows how many are ready. Deleting the last entry deletes the kept sign-ins.

When a step uses an entry, the run gets a token for the person who started it and keeps it until shortly before it expires. Nothing ever falls back to another account. The step fails, saying what to do, when:

- nobody started the run, as with a schedule, a webhook, or an MCP server without sign-in;
- the person has left the workspace;
- the provider no longer accepts their sign-in, because it expired or was revoked, or their account was turned off. They need to sign in to wag.run again;
- the provider is turned off, or the entry was deleted or isn't offered to this workspace;
- the person hasn't signed in with the provider since you added the first entry; or
- the step's URL isn't under one of the entry's **Sends tokens only to** addresses. A redirect on the same host is checked against them too, and a path with `.` or `..` in it matches no address.

A sub-workflow acts as the same person as the run that started it. A test run from the editor acts as you. Each run's first use of a person's access is in the [audit log](#audit-log), and the run page shows whom each step acted as.

## Email

**Org settings → Email** sets the SMTP server wag.run sends through: for invitations, password reset links, email confirmations, approval and task emails, notification emails, and **Send email** nodes. Workspaces can add their own SMTP server for **Send email** nodes under [Credentials](01-workspaces.md#credentials). On the hosted version, invitations, password reset links, and email confirmations always come from wag.run's own mail server instead, so an admin can't read the links that sign people in.

1. Turn on **Send through my SMTP server**.
2. Enter the **Host**, **Port**, **Encryption** (**STARTTLS**, usually port 587, the default; **SSL/TLS**, usually port 465; or **None**), **Username**, **Password**, **From address**, and **From name**.
3. Click **Save settings**, then **Send test email**. The test goes to your own address, using the saved settings.

When **Send through my SMTP server** is off, email uses the server's own mail configuration. On a fresh install, that writes email to the log instead of sending it. For a Docker install, you can also set email in `.env`; see [Self-hosting](../05-self-hosting/01-self-hosting.md#settings).

## Masking

**Org settings → Masking** lists what runs mask in their logs, the API, and MCP, in every workspace. See [Secrets in logs](../02-building-workflows/04-data-and-placeholders.md#secrets-in-logs) for how masking works.

- **Built-in rules**, collapsed until you open them, are on for every workspace and can't be removed. They come in two kinds:
    - **By name**, such as **Authorization**, `token`, and `*_secret`. The value of any key with one of these names is masked wherever it appears: in headers, bodies, queries, or forms. A name can be a false alarm, such as `next_page_token`.
    - **By value**, such as a JWT, `Bearer …`, or a `ghp_` key. A value with that shape is masked whatever its key is called. A shape can be a false alarm too, such as an example token in documentation.
- **Your organization's names** are names to mask on top of the built-in ones, such as `X-Tenant-Key`, and work the same way. Type one and click **Add name**, or click × on one to remove it. Each change saves right away. A name uses letters, numbers, dashes, underscores, and dots. Matching ignores case, dashes, and underscores, and a `*` at the start or end stands for any prefix or suffix, as in `*_key`. You can add up to 100 names. Names only: patterns aren't supported.

Nothing here can be turned off for a whole workflow. To let one value through, add that value's path to **Never mask** on the node's [**Masking**](../02-building-workflows/01-editor.md#masking) tab. That works for built-in names, your organization's names, and value shapes alike, and the value then stays unmasked for the rest of that run. Workspace secrets, credentials, and values a run masked somewhere else are still masked.

## Custom nodes

**Org settings → Custom nodes** is where your organization adds nodes of its own. Under **Imported APIs**, import an API from an OpenAPI file and choose which of its actions and triggers are offered as nodes. See [Importing APIs](../06-integrating-and-extending/02-importing-apis.md).

Node packages installed with wag.run are on for every organization, with nothing to turn on: their nodes and credential types are in the editor's palette and the credential form. That includes:

- Packages that ship with wag.run, such as GitHub and Google from [wag-run/managed-nodes](https://github.com/wag-run/managed-nodes), and [Investbrain](https://github.com/investbrainapp/investbrain-wag-nodes), whose nodes read and record portfolios, holdings, and transactions.
- Packages added by whoever runs the install. See [Custom nodes as Composer packages](../06-integrating-and-extending/03-custom-nodes.md#custom-nodes-as-composer-packages).
- Packages in development.

Each package's own page documents its nodes.

## General settings

Workspaces and workflows can override the defaults set under **Org settings → General**.

| Setting | What it does |
|---|---|
| **Organization name** | Your organization's name |
| **Let people delete their own accounts** | When on, people can delete their own account from their profile settings. When off, the **Delete account** button is hidden and the action is refused. On by default. |
| **Give new people their own workspace** | When on, someone who signs in for the first time without a workspace gets one named after their first name, such as "Ada's workspace", with them as its Admin. It happens once, at their first sign-in: someone who already has a workspace gets none, and someone later removed from every workspace doesn't get another. On by default. |
| **Let people answer approvals and tasks from the email** | When on, the buttons in approval and task emails open a short form that works without signing in, for 7 days. Anyone who holds the email can answer as the person it was sent to, and sign-in rules such as two-factor authentication don't apply to those answers; each one is recorded in the audit log. When off, the email links to the request in the Inbox, which needs a sign-in, and buttons already sent stop working. On by default. See [Answering from the email](../03-running-workflows/02-people.md#answering-from-the-email). |
| **Default run log retention** | How many days run logs are kept, unless a workspace or workflow sets its own. 30 days by default. Turn on **Keep run logs forever** to never remove them. |
| **Maximum chain depth** | How many runs deep a chain of workflows starting other workflows can go. A run past it is cancelled, which stops workflows that start each other in a loop. 10 by default. |
| **Maximum runs per minute** | How many runs one workflow can start in a minute, unless the workflow sets its own limit. Runs past it are queued and start as the limit frees up, which slows down loops through other apps, such as a workflow that fires its own trigger. 60 by default. |

## Audit log

Organization admins read the whole organization's log from the **Audit log** link in **Org settings**. See [Audit log](01-workspaces.md#audit-log).
