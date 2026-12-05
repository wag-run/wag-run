// ../../sdk/src/index.js
var SDK_VERSION = "1";
var KEY = /^[a-z][a-z0-9_]*$/;
function assertKey(kind, key) {
  if (typeof key !== "string" || !KEY.test(key)) {
    throw new Error(`A ${kind} key must be lowercase letters, digits, and underscores, starting with a letter; got "${key}".`);
  }
}
function byKey(kind, list) {
  const out = {};
  for (const item of list) {
    assertKey(kind, item.key);
    if (out[item.key]) {
      throw new Error(`Two ${kind}s share the key "${item.key}".`);
    }
    out[item.key] = item;
  }
  return out;
}
function definePlugin(definition) {
  return {
    $wag: "plugin",
    sdk: SDK_VERSION,
    label: definition.label,
    description: definition.description ?? "",
    hosts: [...definition.hosts ?? []],
    credentialTypes: [...definition.credentialTypes ?? []],
    credentials: byKey("credential", definition.credentials ?? []),
    nodes: byKey("node", definition.nodes ?? []),
    triggers: byKey("trigger", definition.triggers ?? [])
  };
}
function defineNode(definition) {
  assertKey("node", definition.key);
  if (typeof definition.execute !== "function") {
    throw new Error(`Node "${definition.key}" needs an execute(ctx) function.`);
  }
  return { $wag: "node", icon: "cube", description: "", inputs: [], outputs: [], ...definition };
}
function defineTrigger(definition) {
  assertKey("trigger", definition.key);
  const polls = typeof definition.poll === "function";
  const webhooks = typeof definition.receive === "function";
  if (polls === webhooks) {
    throw new Error(`Trigger "${definition.key}" needs either poll(ctx, cursor) or receive(ctx), not both.`);
  }
  if (webhooks && (typeof definition.subscribe !== "function" || typeof definition.unsubscribe !== "function")) {
    throw new Error(`Webhook trigger "${definition.key}" needs subscribe(ctx) and unsubscribe(ctx).`);
  }
  return { $wag: "trigger", icon: "bolt", description: "", inputs: [], outputs: [], pollEvery: 300, ...definition };
}
function makeField(type, defaults = {}) {
  return (name, label, options = {}) => ({
    name,
    label,
    type,
    required: options.required ?? false,
    default: options.default ?? null,
    description: options.description ?? null,
    templated: options.templated ?? defaults.templated ?? false,
    options: options.options ?? {},
    credential_types: options.credentialTypes ?? [],
    fields: options.fields ?? [],
    visible_when: options.visibleWhen ?? {},
    json_when: options.jsonWhen ?? {},
    options_when: options.optionsWhen ?? {},
    fold_rows: options.foldRows ?? false,
    add_label: options.addLabel ?? null
  });
}
var field = {
  text: makeField("text", { templated: true }),
  textarea: makeField("textarea", { templated: true }),
  number: makeField("number"),
  boolean: makeField("boolean"),
  select: makeField("select"),
  json: makeField("json", { templated: true }),
  list: makeField("list"),
  keyValue: makeField("key_value", { templated: true }),
  credential: makeField("credential"),
  duration: makeField("duration"),
  cron: makeField("cron"),
  timezone: makeField("timezone")
};
function makeOutput(type) {
  return (name, label, options = {}) => ({
    name,
    label,
    type,
    description: options.description ?? null,
    children: options.children ?? []
  });
}
var output = {
  string: makeOutput("string"),
  number: makeOutput("number"),
  boolean: makeOutput("boolean"),
  object: makeOutput("object"),
  array: makeOutput("array"),
  file: makeOutput("file"),
  any: makeOutput("any")
};
var auth = {
  header: (name, value) => ({ type: "header", name, value }),
  bearer: (field2 = "token") => ({ type: "header", name: "Authorization", value: `Bearer {{${field2}}}` }),
  query: (name, value) => ({ type: "query", name, value }),
  basic: (username = "username", password = "password") => ({ type: "basic", username: `{{${username}}}`, password: `{{${password}}}` }),
  /** A request-signing scheme built into the host, such as "aws_sigv4". */
  scheme: (name, settings = {}) => ({ type: "scheme", name, settings })
};
var credentialField = {
  text: (name, label, options = {}) => ({ name, label, type: "text", secret: false, required: options.required ?? true, default: options.default ?? null, help: options.help ?? null }),
  secret: (name, label, options = {}) => ({ name, label, type: "text", secret: true, required: options.required ?? true, default: null, help: options.help ?? null }),
  url: (name, label, options = {}) => ({ name, label, type: "url", secret: false, required: options.required ?? false, default: options.default ?? null, help: options.help ?? null })
};
function defineCredential(definition) {
  assertKey("credential", definition.key);
  return { kind: "fields", description: "", ...definition };
}

// src/index.ts
var API = "https://api.github.com";
var headers = {
  accept: "application/vnd.github+json",
  "x-github-api-version": "2022-11-28"
};
var repositoryInputs = [
  field.credential("credential", "GitHub token", { required: true, credentialTypes: ["token"] }),
  field.text("owner", "Owner", { required: true, description: 'The user or organization, such as "laravel".' }),
  field.text("repo", "Repository", { required: true, description: `The repository's name, such as "framework".` })
];
var issueOutputs = [
  output.string("id", "ID", { description: "GitHub's id for the issue, as text." }),
  output.number("number", "Number"),
  output.string("title", "Title"),
  output.string("url", "Link"),
  output.string("state", "State"),
  output.string("author", "Author"),
  output.string("created_at", "Created at")
];
function issue(raw) {
  return {
    id: String(raw.id),
    number: raw.number,
    title: raw.title,
    url: raw.html_url,
    state: raw.state,
    author: raw.user?.login ?? null,
    created_at: raw.created_at
  };
}
var path = (inputs) => `${API}/repos/${encodeURIComponent(inputs.owner.trim())}/${encodeURIComponent(inputs.repo.trim())}`;
var createIssue = defineNode({
  key: "create_issue",
  label: "Create issue",
  description: "Open an issue in a GitHub repository.",
  icon: "exclamation-circle",
  category: "GitHub (example)",
  inputs: [
    ...repositoryInputs,
    field.text("title", "Title", { required: true }),
    field.textarea("body", "Description"),
    field.text("labels", "Labels", { description: "Separate labels with commas." })
  ],
  outputs: issueOutputs,
  async execute(ctx) {
    const { title, body, labels } = ctx.inputs;
    const response = await ctx.http.request({
      method: "POST",
      url: `${path(ctx.inputs)}/issues`,
      credential: ctx.inputs.credential,
      headers,
      body: {
        title,
        body: body || null,
        labels: (labels ?? "").split(",").map((label) => label.trim()).filter(Boolean)
      }
    });
    if (!response.ok) {
      const message = response.body?.message ?? `GitHub answered ${response.status}.`;
      return ctx.fail(`GitHub answered ${response.status}: ${message}`, {
        retryable: response.status === 429 || response.status >= 500,
        output: response.body
      });
    }
    return ctx.complete(issue(response.body));
  }
});
var newIssue = defineTrigger({
  key: "new_issue",
  label: "New issue",
  description: "Start a run for each issue opened in a GitHub repository.",
  icon: "exclamation-circle",
  category: "GitHub (example)",
  inputs: repositoryInputs,
  outputs: issueOutputs,
  pollEvery: 300,
  async poll(ctx, cursor) {
    const response = await ctx.http.request({
      url: `${path(ctx.inputs)}/issues`,
      query: { state: "all", sort: "created", direction: "desc", per_page: 50 },
      credential: ctx.inputs.credential,
      headers
    });
    if (!response.ok) {
      throw new Error(`GitHub answered ${response.status}.`);
    }
    const issues = response.body.filter((raw) => !raw.pull_request);
    const newest = issues.reduce((max, raw) => Math.max(max, raw.number), Number(cursor ?? 0));
    if (cursor === null) {
      return { items: [], cursor: newest };
    }
    return {
      items: issues.filter((raw) => raw.number > Number(cursor)).reverse().map(issue),
      cursor: newest
    };
  }
});
var index_default = definePlugin({
  label: "GitHub (example)",
  description: "Create GitHub issues and start workflows on new ones, with a personal access token.",
  hosts: ["api.github.com"],
  credentials: [
    defineCredential({
      key: "token",
      label: "GitHub personal access token",
      description: "A fine-grained token with read and write access to issues.",
      fields: [credentialField.secret("token", "Token")],
      authenticate: auth.bearer("token")
    })
  ],
  nodes: [createIssue],
  triggers: [newIssue]
});
export {
  index_default as default
};
