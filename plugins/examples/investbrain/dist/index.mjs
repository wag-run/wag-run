// ../../sdk/src/index.js
var SDK_VERSION = "1";
var KEY = /^[a-z][a-z0-9_]*$/;
function assertKey(kind, key) {
  if (typeof key !== "string" || !KEY.test(key)) {
    throw new Error(`A ${kind} key must be lowercase letters, digits, and underscores, starting with a letter; got "${key}".`);
  }
}
function byKey(kind, list2) {
  const out = {};
  for (const item of list2) {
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
var API = "https://investbra.in/api";
var PAGE_SIZE = 100;
var Problem = class extends Error {
  constructor(message, retryable = false) {
    super(message);
    this.retryable = retryable;
  }
  retryable;
};
var credentialInput = field.credential("credential", "API token", {
  required: true,
  credentialTypes: ["token"],
  description: 'An "Investbrain API token" setting. Add one under Credentials.'
});
var portfolioInput = (required2, templated = true) => field.text("portfolio", "Portfolio", {
  required: required2,
  templated,
  description: required2 ? "The portfolio's ID or its address in Investbrain, such as {{ trigger.portfolio_id }}." : "A portfolio's ID or its address in Investbrain. Leave empty for every portfolio."
});
var symbolInput = (required2, templated = true) => field.text("symbol", "Symbol", {
  required: required2,
  templated,
  description: required2 ? "A ticker symbol, such as AAPL." : "A ticker symbol, such as AAPL. Leave empty for every symbol."
});
var transactionTypeInput = field.select("transaction_type", "Type", {
  default: "",
  options: { "": "Buys and sales", BUY: "Buys", SELL: "Sales" }
});
var transactionOutputs = [
  output.string("id", "ID"),
  output.string("symbol", "Symbol"),
  output.string("transaction_type", "Type"),
  output.number("quantity", "Shares"),
  output.number("cost_basis", "Cost per share"),
  output.number("sale_price", "Sale price per share"),
  output.string("currency", "Currency"),
  output.string("date", "Date"),
  output.string("portfolio_id", "Portfolio ID")
];
function portfolio(value) {
  const text = String(value ?? "").trim();
  if (text === "") {
    return null;
  }
  const match = text.match(/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/i);
  if (!match) {
    throw new Problem(`"${text}" is not a portfolio ID or a portfolio's address.`);
  }
  return match[0].toLowerCase();
}
function symbol(value) {
  const text = String(value ?? "").trim().toUpperCase();
  return text === "" ? null : text;
}
var required = (value, problem) => value ?? (() => {
  throw new Problem(problem);
})();
function filters(values) {
  return Object.fromEntries(Object.entries(values).filter(([, value]) => value !== null && value !== "").map(([name, value]) => [`filter[${name}]`, value]));
}
function failure(response) {
  const body = response.body;
  const message = typeof body === "object" && body?.message ? body.message : String(body ?? "").trim().slice(0, 300);
  return new Problem(`Investbrain answered ${response.status}: ${message}`, response.status >= 500 || response.status === 408 || response.status === 429);
}
async function api(ctx, method, path, options = {}) {
  let response;
  try {
    response = await ctx.http.request({ method, url: `${API}${path}`, credential: ctx.inputs.credential, headers: { accept: "application/json" }, timeout: 30, ...options });
  } catch (error) {
    if (error?.code === "connection_failed") {
      throw new Problem(`Could not reach Investbrain: ${error.message}`, true);
    }
    throw error;
  }
  if (!response.ok) {
    throw failure(response);
  }
  if (!response.body || typeof response.body !== "object" || Array.isArray(response.body)) {
    throw new Problem("Investbrain did not answer with JSON. Check the address in the Investbrain API token setting.");
  }
  return response.body;
}
async function list(ctx, path, query, limit) {
  const items = [];
  for (let page = 1; items.length < limit; page++) {
    const body = await api(ctx, "GET", path, { query: { ...query, page, itemsPerPage: Math.min(PAGE_SIZE, limit) } });
    if (!Array.isArray(body.data)) {
      throw new Problem("Investbrain did not answer with JSON. Check the address in the Investbrain API token setting.");
    }
    items.push(...body.data);
    if (body.data.length === 0 || page >= Number(body.meta?.last_page ?? 1)) {
      break;
    }
  }
  return items.slice(0, limit);
}
var action = (run) => async (ctx) => {
  try {
    return ctx.complete(await run(ctx));
  } catch (error) {
    if (error instanceof Problem) {
      return ctx.fail(error.message, { retryable: error.retryable });
    }
    throw error;
  }
};
var common = { category: "Investbrain (plugin)" };
function date(value) {
  const text = String(value ?? "").trim();
  if (text === "") {
    return (/* @__PURE__ */ new Date()).toISOString().slice(0, 10);
  }
  if (/^\d{4}-\d{2}-\d{2}/.test(text)) {
    return text.slice(0, 10);
  }
  const parsed = Date.parse(text);
  if (Number.isNaN(parsed)) {
    throw new Problem(`"${text}" is not a date.`);
  }
  return new Date(parsed).toISOString().slice(0, 10);
}
function number(value) {
  const text = typeof value === "string" ? value.trim() : value;
  return text !== "" && text !== null && !Number.isNaN(Number(text)) ? Number(text) : text;
}
var addTransaction = defineNode({
  ...common,
  key: "add_transaction",
  label: "Add transaction",
  description: "Records a buy or a sale in an Investbrain portfolio.",
  icon: "plus-circle",
  inputs: [
    credentialInput,
    portfolioInput(true),
    field.select("transaction_type", "Type", { required: true, default: "BUY", options: { BUY: "Buy", SELL: "Sale" } }),
    symbolInput(true),
    field.text("quantity", "Shares", { required: true }),
    field.text("price", "Price per share", { required: true, description: "What each share cost for a buy, or fetched for a sale." }),
    field.text("currency", "Currency", { required: true, default: "USD", description: "The currency the price is in, such as USD." }),
    field.text("date", "Date", { description: "Such as 2026-11-25. Leave empty for today." })
  ],
  outputs: transactionOutputs,
  execute: action(async (ctx) => {
    const type = ctx.inputs.transaction_type === "SELL" ? "SELL" : "BUY";
    return api(ctx, "POST", "/transaction", {
      body: {
        portfolio_id: required(portfolio(ctx.inputs.portfolio), "The portfolio is empty."),
        symbol: required(symbol(ctx.inputs.symbol), "The symbol is empty."),
        transaction_type: type,
        quantity: number(ctx.inputs.quantity),
        [type === "BUY" ? "cost_basis" : "sale_price"]: number(ctx.inputs.price),
        currency: String(ctx.inputs.currency ?? "USD").trim().toUpperCase(),
        date: date(ctx.inputs.date)
      }
    });
  })
});
var getQuote = defineNode({
  ...common,
  key: "get_quote",
  label: "Get quote",
  description: "Gets a symbol's price and fundamentals from Investbrain's market data.",
  icon: "currency-dollar",
  inputs: [credentialInput, symbolInput(true)],
  outputs: [
    output.string("symbol", "Symbol"),
    output.string("name", "Name"),
    output.number("market_value", "Price"),
    output.number("fifty_two_week_low", "52-week low"),
    output.number("fifty_two_week_high", "52-week high"),
    output.number("dividend_yield", "Dividend yield"),
    output.number("market_cap", "Market cap"),
    output.number("trailing_pe", "Trailing P/E"),
    output.number("forward_pe", "Forward P/E"),
    output.string("updated_at", "When the market data was updated")
  ],
  execute: action(async (ctx) => {
    const ticker = required(symbol(ctx.inputs.symbol), "The symbol is empty.");
    return api(ctx, "GET", `/market-data/${encodeURIComponent(ticker)}`);
  })
});
var getHolding = defineNode({
  ...common,
  key: "get_holding",
  label: "Get holding",
  description: "Gets a holding in an Investbrain portfolio, with its cost, gains, and dividends.",
  icon: "chart-bar",
  inputs: [credentialInput, portfolioInput(true), symbolInput(true)],
  outputs: [
    output.string("symbol", "Symbol"),
    output.number("quantity", "Shares"),
    output.number("average_cost_basis", "Average cost per share"),
    output.number("total_market_value", "Market value"),
    output.number("market_gain_dollars", "Market gain"),
    output.number("dividends_earned", "Dividends earned"),
    output.string("portfolio_id", "Portfolio ID")
  ],
  execute: action(async (ctx) => {
    const id = required(portfolio(ctx.inputs.portfolio), "The portfolio is empty.");
    const ticker = required(symbol(ctx.inputs.symbol), "The symbol is empty.");
    return api(ctx, "GET", `/holding/${encodeURIComponent(id)}/${encodeURIComponent(ticker)}`);
  })
});
var listPortfolios = defineNode({
  ...common,
  key: "list_portfolios",
  label: "List portfolios",
  description: "Lists your Investbrain portfolios, with their holdings.",
  icon: "briefcase",
  inputs: [credentialInput],
  outputs: [output.array("portfolios", "Portfolios"), output.number("count", "How many")],
  execute: action(async (ctx) => {
    const portfolios = (await list(ctx, "/portfolio", { sort: "title" }, 1e3)).map(({ transactions, ...rest }) => rest);
    return { portfolios, count: portfolios.length };
  })
});
var listHoldings = defineNode({
  ...common,
  key: "list_holdings",
  label: "List holdings",
  description: "Lists the holdings in every Investbrain portfolio, or in one.",
  icon: "chart-pie",
  inputs: [
    credentialInput,
    portfolioInput(false),
    symbolInput(false),
    field.boolean("include_sold", "Include sold holdings", { default: false, description: "Investbrain keeps a holding after its last share is sold. Turn this on to list those too." })
  ],
  outputs: [output.array("holdings", "Holdings"), output.number("count", "How many")],
  execute: action(async (ctx) => {
    let holdings = await list(ctx, "/holding", {
      sort: "symbol",
      ...filters({ portfolio_id: portfolio(ctx.inputs.portfolio), symbol: symbol(ctx.inputs.symbol) })
    }, 1e3);
    if (!ctx.inputs.include_sold) {
      holdings = holdings.filter((holding) => Number(holding.quantity ?? 0) > 0);
    }
    return { holdings, count: holdings.length };
  })
});
var listTransactions = defineNode({
  ...common,
  key: "list_transactions",
  label: "List transactions",
  description: "Lists Investbrain transactions, newest first.",
  icon: "queue-list",
  inputs: [
    credentialInput,
    portfolioInput(false),
    symbolInput(false),
    transactionTypeInput,
    field.number("limit", "At most", { default: 100, description: "How many transactions to list, newest first, up to 1000." })
  ],
  outputs: [output.array("transactions", "Transactions"), output.number("count", "How many")],
  execute: action(async (ctx) => {
    const transactions = await list(ctx, "/transaction", {
      sort: "-date,-created_at",
      ...filters({
        portfolio_id: portfolio(ctx.inputs.portfolio),
        symbol: symbol(ctx.inputs.symbol),
        transaction_type: ctx.inputs.transaction_type ?? ""
      })
    }, Math.max(1, Math.min(1e3, Math.trunc(Number(ctx.inputs.limit ?? 100)) || 100)));
    return { transactions, count: transactions.length };
  })
});
var MEMORY = 300;
var newTransaction = defineTrigger({
  ...common,
  key: "new_transaction",
  label: "New transaction",
  description: "Starts the workflow when a buy or a sale is added in Investbrain.",
  icon: "arrows-right-left",
  inputs: [
    credentialInput,
    portfolioInput(false, false),
    symbolInput(false, false),
    transactionTypeInput,
    field.boolean("include_automatic", "Include splits and reinvested dividends", { default: false, description: "Investbrain adds transactions of its own for stock splits and reinvested dividends. Turn this on to start runs for them too." })
  ],
  outputs: [
    ...transactionOutputs,
    output.boolean("split", "Whether Investbrain added it for a stock split"),
    output.boolean("reinvested_dividend", "Whether Investbrain added it to reinvest a dividend"),
    output.string("created_at", "When it was added")
  ],
  pollEvery: 300,
  // Investbrain has no webhooks: read the newest transactions and remember
  // the ones already seen. The first check only notes what's there.
  async poll(ctx, cursor) {
    const body = await api(ctx, "GET", "/transaction", {
      query: {
        sort: "-created_at",
        itemsPerPage: PAGE_SIZE,
        ...filters({
          portfolio_id: portfolio(ctx.inputs.portfolio),
          symbol: symbol(ctx.inputs.symbol),
          transaction_type: ctx.inputs.transaction_type ?? ""
        })
      }
    });
    if (!Array.isArray(body.data)) {
      throw new Problem("Investbrain did not answer with JSON. Check the address in the Investbrain API token setting.");
    }
    const transactions = body.data.filter((transaction) => transaction?.id !== void 0);
    const ids = transactions.map((transaction) => String(transaction.id));
    const seen = cursor === null ? ids : cursor.seen ?? [];
    const automatic = (transaction) => Boolean(transaction.split) || Boolean(transaction.reinvested_dividend);
    const items = transactions.filter((transaction) => !seen.includes(String(transaction.id)) && (ctx.inputs.include_automatic || !automatic(transaction))).reverse().map((transaction) => ({
      id: transaction.id ?? null,
      symbol: transaction.symbol ?? null,
      transaction_type: transaction.transaction_type ?? null,
      quantity: transaction.quantity ?? null,
      cost_basis: transaction.cost_basis ?? null,
      sale_price: transaction.sale_price ?? null,
      currency: transaction.currency ?? null,
      date: transaction.date ?? null,
      portfolio_id: transaction.portfolio_id ?? null,
      split: Boolean(transaction.split),
      reinvested_dividend: Boolean(transaction.reinvested_dividend),
      created_at: transaction.created_at ?? null
    }));
    return { items, cursor: { seen: [.../* @__PURE__ */ new Set([...ids, ...seen])].slice(0, MEMORY) } };
  }
});
var index_default = definePlugin({
  label: "Investbrain (plugin)",
  description: "Portfolios, holdings, transactions, and quotes in Investbrain Cloud.",
  hosts: ["investbra.in"],
  credentials: [
    defineCredential({
      key: "token",
      label: "Investbrain API token",
      description: "An API token for Investbrain Cloud. Create one in Investbrain under API Tokens in the user menu.",
      fields: [credentialField.secret("token", "Token", { help: "The nodes act as you in Investbrain: they see and change every portfolio you can." })],
      authenticate: auth.bearer("token")
    })
  ],
  nodes: [addTransaction, getQuote, getHolding, listPortfolios, listHoldings, listTransactions],
  triggers: [newTransaction]
});
export {
  index_default as default
};
