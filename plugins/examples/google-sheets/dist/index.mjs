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
function defineOAuthCredential(definition) {
  assertKey("credential", definition.key);
  return { kind: "oauth2", description: "", fields: [], scopes: [], authenticate: auth.bearer("access_token"), ...definition };
}

// src/index.ts
var API = "https://sheets.googleapis.com/v4/spreadsheets";
var MAX_ROWS = 1e4;
var MAX_EVENTS = 100;
var Problem = class extends Error {
  constructor(message, retryable = false) {
    super(message);
    this.retryable = retryable;
  }
  retryable;
};
var sheetInputs = (templated = true) => [
  field.credential("credential", "Google account", {
    required: true,
    credentialTypes: ["google"],
    description: "The Google account the node acts as."
  }),
  field.text("spreadsheet", "Spreadsheet", { required: true, templated, description: "Its URL or ID." }),
  field.text("sheet", "Sheet", { required: true, default: "Sheet1", templated })
];
var encode = (value) => encodeURIComponent(value).replace(/[!'()*]/g, (c) => `%${c.charCodeAt(0).toString(16).toUpperCase()}`);
function spreadsheetId(value) {
  const text2 = String(value ?? "").trim();
  const id = text2.match(/\/spreadsheets\/d\/([A-Za-z0-9_-]+)/)?.[1] ?? text2;
  if (id === "") {
    throw new Problem("Give the spreadsheet's URL or ID.");
  }
  return encode(id);
}
function a1(sheet, cells = "") {
  const name = String(sheet ?? "").trim();
  if (name === "") {
    throw new Problem("Give the sheet's name, such as Sheet1.");
  }
  return `'${name.replaceAll("'", "''")}'${cells.trim() === "" ? "" : `!${cells.trim()}`}`;
}
function columnLetter(index) {
  let letter = "";
  for (index++; index > 0; index = Math.floor((index - 1) / 26)) {
    letter = String.fromCharCode(65 + (index - 1) % 26) + letter;
  }
  return letter;
}
function columnIndex(letter) {
  return [...letter.toUpperCase()].reduce((index, character) => index * 26 + character.charCodeAt(0) - 64, 0) - 1;
}
var text = (value) => (typeof value === "boolean" ? value ? "TRUE" : "FALSE" : value === null || value === void 0 ? "" : typeof value === "object" ? JSON.stringify(value) : String(value)).trim();
var numeric = (value) => /^[+-]?(\d+\.?\d*|\.\d+)([eE][+-]?\d+)?$/.test(value);
function matches(cell, value) {
  const [a, b] = [text(cell), text(value)];
  return numeric(a) && numeric(b) ? Number(a) === Number(b) : a === b;
}
var cellValue = (value) => value !== null && typeof value === "object" ? JSON.stringify(value) : value;
function keys(values, headers, firstColumn = 0) {
  const width = Math.max(0, ...values.map((row2) => row2.length));
  const result = [];
  for (let index = 0; index < width; index++) {
    const letter = columnLetter(firstColumn + index);
    const header = headers ? values[0]?.[index] ?? "" : "";
    const name = typeof header === "object" ? "" : String(header).trim();
    const key = name === "" ? letter : name;
    result.push(result.includes(key) ? `${key} (${letter})` : key);
  }
  return result;
}
function row(names, cells, number) {
  if (cells.every((cell) => cell === "" || cell === null)) {
    return null;
  }
  return { row: number, value: Object.fromEntries(names.map((name, index) => [name, cells[index] ?? ""])) };
}
function rows(values, names, headers, firstRow = 1, keep) {
  return values.flatMap((cells, index) => {
    if (headers && index === 0) {
      return [];
    }
    const found = row(names, cells, firstRow + index);
    return found && (!keep || keep(cells)) ? [found] : [];
  });
}
function column(name, names, firstColumn = 0) {
  const wanted = name.trim();
  let index = names.indexOf(wanted);
  if (index === -1) {
    index = names.map((key) => key.toLowerCase()).indexOf(wanted.toLowerCase());
  }
  if (index !== -1) {
    return firstColumn + index;
  }
  return /^[A-Za-z]{1,3}$/.test(wanted) ? columnIndex(wanted) : null;
}
var noSuchColumn = (name) => new Problem(`The sheet has no column "${name}". Use a header from its first row, or a column letter such as C.`);
function failure(response) {
  const body = response.body;
  const message = typeof body === "object" && body?.error?.message ? body.error.message : String(body ?? "").trim().slice(0, 300);
  return new Problem(`Google answered ${response.status}: ${message}`, response.status >= 500 || response.status === 408 || response.status === 429);
}
async function api(ctx, method, path, options = {}) {
  let response;
  try {
    response = await ctx.http.request({ method, url: `${API}/${path}`, credential: ctx.inputs.credential, headers: { accept: "application/json" }, timeout: 30, ...options });
  } catch (error) {
    if (error?.code === "connection_failed") {
      throw new Problem(`Couldn't reach Google: ${error.message}`, true);
    }
    throw error;
  }
  if (!response.ok) {
    throw failure(response);
  }
  return response.body ?? {};
}
async function read(ctx, spreadsheet, range) {
  const body = await api(ctx, "GET", `${spreadsheet}/values/${encode(range)}`, {
    query: { majorDimension: "ROWS", valueRenderOption: "UNFORMATTED_VALUE", dateTimeRenderOption: "FORMATTED_STRING" }
  });
  const answered = String(body.range ?? "");
  const start = (answered.includes("!") ? answered.slice(answered.lastIndexOf("!") + 1) : "").match(/^([A-Za-z]*)(\d*)/);
  return {
    row: start?.[2] ? Number(start[2]) : 1,
    column: start?.[1] ? columnIndex(start[1]) : 0,
    values: (body.values ?? []).map((cells) => [...cells])
  };
}
var action = (run) => async (ctx) => {
  try {
    const result = await run(ctx, spreadsheetId(ctx.inputs.spreadsheet));
    return result?.$wag === "result" ? result : ctx.complete(result);
  } catch (error) {
    if (error instanceof Problem) {
      return ctx.fail(error.message, { retryable: error.retryable });
    }
    throw error;
  }
};
var common = { category: "Google Sheets (plugin)", icon: "table-cells" };
var readRows = defineNode({
  ...common,
  key: "read_sheet_rows",
  label: "Read rows from sheet",
  description: "Reads the rows of a Google Sheets spreadsheet as a list.",
  inputs: [
    ...sheetInputs(),
    field.text("cells", "Cells", { description: "Such as A:D or A1:D100. Leave empty for the whole sheet." }),
    field.boolean("headers", "First row is headers", { default: true, description: "Names each value by its column's header. Turned off, values are named by column letter, such as A." }),
    field.text("match_column", "Only rows where column", { description: "A header, or a column letter such as C. Leave it empty to read every row." }),
    field.text("match_value", "Equals", { description: "Keeps the rows whose value in that column is exactly this. Leave it empty to keep the rows where that column is empty." })
  ],
  outputs: [
    output.array("rows", "Rows", { description: "Each row's number as row, and its values by header as value." }),
    output.number("count", "Row count"),
    output.array("headers", "Headers", { description: "The name each column's values are under." })
  ],
  execute: action(async (ctx, spreadsheet) => {
    const range = await read(ctx, spreadsheet, a1(ctx.inputs.sheet, ctx.inputs.cells ?? ""));
    const headers = ctx.inputs.headers ?? true;
    const names = keys(range.values, headers, range.column);
    const wanted = String(ctx.inputs.match_column ?? "").trim();
    let keep;
    if (wanted !== "") {
      const index = column(wanted, names, range.column);
      if (index === null) {
        throw noSuchColumn(wanted);
      }
      keep = (cells) => matches(cells[index - range.column] ?? "", ctx.inputs.match_value ?? "");
    }
    const found = rows(range.values, names, headers, range.row, keep);
    if (found.length > MAX_ROWS) {
      throw new Problem(`The sheet has ${found.length} rows, more than the ${MAX_ROWS} one node reads. Narrow it with Cells or Only rows where column.`);
    }
    return { rows: found, count: found.length, headers: names };
  })
});
var addRow = defineNode({
  ...common,
  key: "append_sheet_row",
  label: "Add row to sheet",
  description: "Adds a row to a Google Sheets spreadsheet.",
  inputs: [
    ...sheetInputs(),
    field.list("values", "Values", {
      required: true,
      default: [{ value: "" }],
      description: "One per column, from the first column.",
      fields: [field.text("value", "Value")]
    })
  ],
  outputs: [output.string("range", "Updated range"), output.number("rows", "Rows added")],
  execute: action(async (ctx, spreadsheet) => {
    const values = (ctx.inputs.values ?? []).map((item) => cellValue(item !== null && typeof item === "object" && "value" in item ? item.value : item));
    const body = await api(ctx, "POST", `${spreadsheet}/values/${encode(a1(ctx.inputs.sheet))}:append`, {
      query: { valueInputOption: "USER_ENTERED", insertDataOption: "INSERT_ROWS" },
      body: { majorDimension: "ROWS", values: [values] }
    });
    const updates = body.updates ?? {};
    return { range: updates.updatedRange ?? null, rows: Number(updates.updatedRows ?? 1) };
  })
});
var updateRow = defineNode({
  ...common,
  key: "update_sheet_row",
  label: "Update row in sheet",
  description: "Changes cells in a row of a Google Sheets spreadsheet.",
  inputs: [
    ...sheetInputs(),
    field.select("find_by", "Find the row by", { required: true, default: "number", options: { number: "Its row number", value: "A value in a column" } }),
    field.number("row", "Row number", { templated: true, description: "Such as {{ item.row }} from Read rows from sheet, or {{ trigger.row }} from New row in sheet.", visibleWhen: { find_by: "number" } }),
    field.text("match_column", "Where column", { description: "A header, or a column letter such as C.", visibleWhen: { find_by: "value" } }),
    field.text("match_value", "Equals", { description: "Every row whose value in that column is exactly this is changed.", visibleWhen: { find_by: "value" } }),
    field.keyValue("values", "New values", { required: true, description: "A column's header, or its letter, and the value to put in it. Columns left out keep their values." })
  ],
  outputs: [output.number("rows", "Rows updated"), output.array("row_numbers", "Row numbers")],
  execute: action(async (ctx, spreadsheet) => {
    const values = Object.entries(ctx.inputs.values ?? {}).filter(([name]) => name.trim() !== "");
    if (values.length === 0) {
      throw new Problem("Add at least one column to change.");
    }
    const byValue = ctx.inputs.find_by === "value";
    const matchColumn = String(ctx.inputs.match_column ?? "").trim();
    const number = Number(text(ctx.inputs.row ?? ""));
    if (byValue && matchColumn === "") {
      throw new Problem("Choose the column whose value finds the row.");
    }
    if (!byValue && !(Number.isInteger(number) && number >= 1 && text(ctx.inputs.row ?? "") !== "")) {
      throw new Problem(`The row number must be a whole number of 1 or more, not "${text(ctx.inputs.row ?? "")}".`);
    }
    const range = await read(ctx, spreadsheet, a1(ctx.inputs.sheet, byValue ? "" : "1:1"));
    const names = keys(range.values.slice(0, 1), true);
    const columns = new Map(values.map(([name]) => [name, column(name, names) ?? (() => {
      throw noSuchColumn(name);
    })()]));
    let numbers = [number];
    if (byValue) {
      const index = column(matchColumn, names) ?? (() => {
        throw noSuchColumn(matchColumn);
      })();
      numbers = rows(range.values, names, true, 1, (cells) => matches(cells[index] ?? "", ctx.inputs.match_value ?? "")).map((found) => found.row);
    }
    if (numbers.length === 0) {
      return { rows: 0, row_numbers: [] };
    }
    await api(ctx, "POST", `${spreadsheet}/values:batchUpdate`, {
      body: {
        valueInputOption: "USER_ENTERED",
        data: numbers.flatMap((target) => values.map(([name, value]) => ({
          range: a1(ctx.inputs.sheet, `${columnLetter(columns.get(name))}${target}`),
          values: [[cellValue(value)]]
        })))
      }
    });
    return { rows: numbers.length, row_numbers: numbers };
  })
});
var newRow = defineTrigger({
  ...common,
  key: "new_sheet_row",
  label: "New row in sheet",
  description: "Starts the workflow when a row is added to a Google Sheets spreadsheet.",
  inputs: sheetInputs(false),
  outputs: [
    output.number("row", "Row number"),
    output.object("value", "Values", { description: "The row's values by its column's header, such as trigger.value.Email." })
  ],
  pollEvery: 300,
  async poll(ctx, cursor) {
    const { values } = await read(ctx, spreadsheetId(ctx.inputs.spreadsheet), a1(ctx.inputs.sheet));
    const last = values.length;
    const seen = cursor === null ? last : Number(cursor.rows ?? last);
    if (last <= seen) {
      return { items: [], cursor: { rows: last } };
    }
    const names = keys(values, true);
    const items = [];
    let through = Math.max(seen, 1);
    for (let index = Math.max(seen, 1); index < last && items.length < MAX_EVENTS; index++) {
      through = index + 1;
      const found = row(names, values[index], index + 1);
      if (found) {
        items.push(found);
      }
    }
    return { items, cursor: { rows: through } };
  }
});
var index_default = definePlugin({
  label: "Google Sheets (plugin)",
  description: "Watch a Google Sheet for new rows, and read, add, and update rows.",
  // Google's consent page and token endpoint, as well as the API: an
  // OAuth credential's URLs must be on hosts the plugin may reach.
  hosts: ["sheets.googleapis.com", "accounts.google.com", "oauth2.googleapis.com"],
  credentials: [
    defineOAuthCredential({
      key: "google",
      label: "Google account",
      description: "A Google account, connected through an OAuth app registered in Google Cloud with the Google Sheets API enabled.",
      authorizeUrl: "https://accounts.google.com/o/oauth2/v2/auth",
      tokenUrl: "https://oauth2.googleapis.com/token",
      scopes: ["https://www.googleapis.com/auth/spreadsheets"],
      // A refresh token, so the connection keeps working after an hour.
      authorizeParameters: { access_type: "offline", prompt: "consent" }
    })
  ],
  nodes: [readRows, addRow, updateRow],
  triggers: [newRow]
});
export {
  index_default as default
};
