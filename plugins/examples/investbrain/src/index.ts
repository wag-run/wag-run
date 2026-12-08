// Investbrain as a TypeScript plugin: a port of the investbrainapp/investbrain-wag-nodes
// PHP package, to try the plugin contract on a real integration.
//
// Not ported: Export backup, whose output is a file (plugins can't return
// files yet), and self-hosted Investbrain, whose address lives in the
// credential (a plugin may only reach the hosts it was approved for, and
// never sees a credential's values).
import { auth, credentialField, defineCredential, defineNode, definePlugin, defineTrigger, field, output, type Context, type HttpResponse, type Json, type StepResult } from '@wag-run/sdk';

const API = 'https://investbra.in/api';

/** The most items Investbrain lists on one page. */
const PAGE_SIZE = 100;

/** A failure the step reports as is, retried only when it says so. */
class Problem extends Error {
    constructor(message: string, readonly retryable = false) {
        super(message);
    }
}

type Row = Record<string, Json>;
type WithCredential = { credential: string };

const credentialInput = field.credential('credential', 'API token', {
    required: true,
    credentialTypes: ['token'],
    description: 'An "Investbrain API token" setting. Add one under Credentials.',
});

const portfolioInput = (required: boolean, templated = true) => field.text('portfolio', 'Portfolio', {
    required,
    templated,
    description: required
        ? 'The portfolio\'s ID or its address in Investbrain, such as {{ trigger.portfolio_id }}.'
        : 'A portfolio\'s ID or its address in Investbrain. Leave empty for every portfolio.',
});

const symbolInput = (required: boolean, templated = true) => field.text('symbol', 'Symbol', {
    required,
    templated,
    description: required ? 'A ticker symbol, such as AAPL.' : 'A ticker symbol, such as AAPL. Leave empty for every symbol.',
});

const transactionTypeInput = field.select('transaction_type', 'Type', {
    default: '',
    options: { '': 'Buys and sales', BUY: 'Buys', SELL: 'Sales' },
});

const transactionOutputs = [
    output.string('id', 'ID'),
    output.string('symbol', 'Symbol'),
    output.string('transaction_type', 'Type'),
    output.number('quantity', 'Shares'),
    output.number('cost_basis', 'Cost per share'),
    output.number('sale_price', 'Sale price per share'),
    output.string('currency', 'Currency'),
    output.string('date', 'Date'),
    output.string('portfolio_id', 'Portfolio ID'),
];

/** A portfolio's id from the id or the portfolio's page in Investbrain, or null when empty. */
function portfolio(value: unknown): string | null {
    const text = String(value ?? '').trim();

    if (text === '') {
        return null;
    }

    const match = text.match(/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/i);

    if (!match) {
        throw new Problem(`"${text}" is not a portfolio ID or a portfolio's address.`);
    }

    return match[0].toLowerCase();
}

/** A ticker symbol as Investbrain stores it, or null when empty. */
function symbol(value: unknown): string | null {
    const text = String(value ?? '').trim().toUpperCase();

    return text === '' ? null : text;
}

const required = <T>(value: T | null, problem: string): T => value ?? (() => { throw new Problem(problem); })();

/** Filters for a list, leaving out empty ones, as Investbrain's filter[name] query keys. */
function filters(values: Record<string, string | null>): Record<string, string> {
    return Object.fromEntries(Object.entries(values)
        .filter(([, value]) => value !== null && value !== '')
        .map(([name, value]) => [`filter[${name}]`, value as string]));
}

function failure(response: HttpResponse): Problem {
    const body = response.body as { message?: string } | string | null;
    const message = typeof body === 'object' && body?.message ? body.message : String(body ?? '').trim().slice(0, 300);

    return new Problem(`Investbrain answered ${response.status}: ${message}`, response.status >= 500 || response.status === 408 || response.status === 429);
}

async function api(ctx: Context<WithCredential>, method: 'GET' | 'POST', path: string, options: { query?: Record<string, string | number>; body?: Json } = {}): Promise<Row> {
    let response: HttpResponse;

    try {
        response = await ctx.http.request({ method, url: `${API}${path}`, credential: ctx.inputs.credential, headers: { accept: 'application/json' }, timeout: 30, ...options });
    } catch (error: any) {
        if (error?.code === 'connection_failed') {
            throw new Problem(`Could not reach Investbrain: ${error.message}`, true);
        }

        throw error;
    }

    if (!response.ok) {
        throw failure(response);
    }

    if (!response.body || typeof response.body !== 'object' || Array.isArray(response.body)) {
        throw new Problem('Investbrain did not answer with JSON. Check the address in the Investbrain API token setting.');
    }

    return response.body as Row;
}

/** Up to limit items of a list, read a page at a time. */
async function list(ctx: Context<WithCredential>, path: string, query: Record<string, string>, limit: number): Promise<Row[]> {
    const items: Row[] = [];

    for (let page = 1; items.length < limit; page++) {
        const body = await api(ctx, 'GET', path, { query: { ...query, page, itemsPerPage: Math.min(PAGE_SIZE, limit) } });

        if (!Array.isArray(body.data)) {
            throw new Problem('Investbrain did not answer with JSON. Check the address in the Investbrain API token setting.');
        }

        items.push(...(body.data as Row[]));

        if (body.data.length === 0 || page >= Number((body.meta as Row | undefined)?.last_page ?? 1)) {
            break;
        }
    }

    return items.slice(0, limit);
}

/** Run an action, turning a Problem into the step's failure. */
const action = <Inputs extends WithCredential>(run: (ctx: Context<Inputs>) => Promise<Json>) => async (ctx: Context<Inputs>): Promise<StepResult> => {
    try {
        return ctx.complete(await run(ctx));
    } catch (error) {
        if (error instanceof Problem) {
            return ctx.fail(error.message, { retryable: error.retryable });
        }

        throw error;
    }
};

const common = { category: 'Investbrain (plugin)' };

/** A date as Investbrain wants it, YYYY-MM-DD: today when empty. */
function date(value: unknown): string {
    const text = String(value ?? '').trim();

    if (text === '') {
        return new Date().toISOString().slice(0, 10);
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

/** A number as a number, and anything else as it is, for Investbrain to say what's wrong with it. */
function number(value: unknown): Json {
    const text = typeof value === 'string' ? value.trim() : value;

    return text !== '' && text !== null && !Number.isNaN(Number(text)) ? Number(text) : (text as Json);
}

const addTransaction = defineNode<WithCredential & { portfolio: string; transaction_type: string; symbol: string; quantity: string; price: string; currency?: string; date?: string }>({
    ...common,
    key: 'add_transaction',
    label: 'Add transaction',
    description: 'Records a buy or a sale in an Investbrain portfolio.',
    icon: 'plus-circle',
    inputs: [
        credentialInput,
        portfolioInput(true),
        field.select('transaction_type', 'Type', { required: true, default: 'BUY', options: { BUY: 'Buy', SELL: 'Sale' } }),
        symbolInput(true),
        field.text('quantity', 'Shares', { required: true }),
        field.text('price', 'Price per share', { required: true, description: 'What each share cost for a buy, or fetched for a sale.' }),
        field.text('currency', 'Currency', { required: true, default: 'USD', description: 'The currency the price is in, such as USD.' }),
        field.text('date', 'Date', { description: 'Such as 2026-11-25. Leave empty for today.' }),
    ],
    outputs: transactionOutputs,
    execute: action(async (ctx) => {
        const type = ctx.inputs.transaction_type === 'SELL' ? 'SELL' : 'BUY';

        return api(ctx, 'POST', '/transaction', {
            body: {
                portfolio_id: required(portfolio(ctx.inputs.portfolio), 'The portfolio is empty.'),
                symbol: required(symbol(ctx.inputs.symbol), 'The symbol is empty.'),
                transaction_type: type,
                quantity: number(ctx.inputs.quantity),
                [type === 'BUY' ? 'cost_basis' : 'sale_price']: number(ctx.inputs.price),
                currency: String(ctx.inputs.currency ?? 'USD').trim().toUpperCase(),
                date: date(ctx.inputs.date),
            },
        });
    }),
});

const getQuote = defineNode<WithCredential & { symbol: string }>({
    ...common,
    key: 'get_quote',
    label: 'Get quote',
    description: 'Gets a symbol\'s price and fundamentals from Investbrain\'s market data.',
    icon: 'currency-dollar',
    inputs: [credentialInput, symbolInput(true)],
    outputs: [
        output.string('symbol', 'Symbol'),
        output.string('name', 'Name'),
        output.number('market_value', 'Price'),
        output.number('fifty_two_week_low', '52-week low'),
        output.number('fifty_two_week_high', '52-week high'),
        output.number('dividend_yield', 'Dividend yield'),
        output.number('market_cap', 'Market cap'),
        output.number('trailing_pe', 'Trailing P/E'),
        output.number('forward_pe', 'Forward P/E'),
        output.string('updated_at', 'When the market data was updated'),
    ],
    execute: action(async (ctx) => {
        const ticker = required(symbol(ctx.inputs.symbol), 'The symbol is empty.');

        return api(ctx, 'GET', `/market-data/${encodeURIComponent(ticker)}`);
    }),
});

const getHolding = defineNode<WithCredential & { portfolio: string; symbol: string }>({
    ...common,
    key: 'get_holding',
    label: 'Get holding',
    description: 'Gets a holding in an Investbrain portfolio, with its cost, gains, and dividends.',
    icon: 'chart-bar',
    inputs: [credentialInput, portfolioInput(true), symbolInput(true)],
    outputs: [
        output.string('symbol', 'Symbol'),
        output.number('quantity', 'Shares'),
        output.number('average_cost_basis', 'Average cost per share'),
        output.number('total_market_value', 'Market value'),
        output.number('market_gain_dollars', 'Market gain'),
        output.number('dividends_earned', 'Dividends earned'),
        output.string('portfolio_id', 'Portfolio ID'),
    ],
    execute: action(async (ctx) => {
        const id = required(portfolio(ctx.inputs.portfolio), 'The portfolio is empty.');
        const ticker = required(symbol(ctx.inputs.symbol), 'The symbol is empty.');

        return api(ctx, 'GET', `/holding/${encodeURIComponent(id)}/${encodeURIComponent(ticker)}`);
    }),
});

const listPortfolios = defineNode<WithCredential>({
    ...common,
    key: 'list_portfolios',
    label: 'List portfolios',
    description: 'Lists your Investbrain portfolios, with their holdings.',
    icon: 'briefcase',
    inputs: [credentialInput],
    outputs: [output.array('portfolios', 'Portfolios'), output.number('count', 'How many')],
    execute: action(async (ctx) => {
        const portfolios = (await list(ctx, '/portfolio', { sort: 'title' }, 1000)).map(({ transactions, ...rest }) => rest);

        return { portfolios, count: portfolios.length };
    }),
});

const listHoldings = defineNode<WithCredential & { portfolio?: string; symbol?: string; include_sold?: boolean }>({
    ...common,
    key: 'list_holdings',
    label: 'List holdings',
    description: 'Lists the holdings in every Investbrain portfolio, or in one.',
    icon: 'chart-pie',
    inputs: [
        credentialInput,
        portfolioInput(false),
        symbolInput(false),
        field.boolean('include_sold', 'Include sold holdings', { default: false, description: 'Investbrain keeps a holding after its last share is sold. Turn this on to list those too.' }),
    ],
    outputs: [output.array('holdings', 'Holdings'), output.number('count', 'How many')],
    execute: action(async (ctx) => {
        let holdings = await list(ctx, '/holding', {
            sort: 'symbol',
            ...filters({ portfolio_id: portfolio(ctx.inputs.portfolio), symbol: symbol(ctx.inputs.symbol) }),
        }, 1000);

        if (!ctx.inputs.include_sold) {
            holdings = holdings.filter((holding) => Number(holding.quantity ?? 0) > 0);
        }

        return { holdings, count: holdings.length };
    }),
});

const listTransactions = defineNode<WithCredential & { portfolio?: string; symbol?: string; transaction_type?: string; limit?: number }>({
    ...common,
    key: 'list_transactions',
    label: 'List transactions',
    description: 'Lists Investbrain transactions, newest first.',
    icon: 'queue-list',
    inputs: [
        credentialInput,
        portfolioInput(false),
        symbolInput(false),
        transactionTypeInput,
        field.number('limit', 'At most', { default: 100, description: 'How many transactions to list, newest first, up to 1000.' }),
    ],
    outputs: [output.array('transactions', 'Transactions'), output.number('count', 'How many')],
    execute: action(async (ctx) => {
        const transactions = await list(ctx, '/transaction', {
            sort: '-date,-created_at',
            ...filters({
                portfolio_id: portfolio(ctx.inputs.portfolio),
                symbol: symbol(ctx.inputs.symbol),
                transaction_type: ctx.inputs.transaction_type ?? '',
            }),
        }, Math.max(1, Math.min(1000, Math.trunc(Number(ctx.inputs.limit ?? 100)) || 100)));

        return { transactions, count: transactions.length };
    }),
});

/** How many transaction ids a poll remembers. */
const MEMORY = 300;

const newTransaction = defineTrigger<WithCredential & { portfolio?: string; symbol?: string; transaction_type?: string; include_automatic?: boolean }>({
    ...common,
    key: 'new_transaction',
    label: 'New transaction',
    description: 'Starts the workflow when a buy or a sale is added in Investbrain.',
    icon: 'arrows-right-left',
    inputs: [
        credentialInput,
        portfolioInput(false, false),
        symbolInput(false, false),
        transactionTypeInput,
        field.boolean('include_automatic', 'Include splits and reinvested dividends', { default: false, description: 'Investbrain adds transactions of its own for stock splits and reinvested dividends. Turn this on to start runs for them too.' }),
    ],
    outputs: [
        ...transactionOutputs,
        output.boolean('split', 'Whether Investbrain added it for a stock split'),
        output.boolean('reinvested_dividend', 'Whether Investbrain added it to reinvest a dividend'),
        output.string('created_at', 'When it was added'),
    ],
    pollEvery: 300,
    // Investbrain has no webhooks: read the newest transactions and remember
    // the ones already seen. The first check only notes what's there.
    async poll(ctx, cursor) {
        const body = await api(ctx, 'GET', '/transaction', {
            query: {
                sort: '-created_at',
                itemsPerPage: PAGE_SIZE,
                ...filters({
                    portfolio_id: portfolio(ctx.inputs.portfolio),
                    symbol: symbol(ctx.inputs.symbol),
                    transaction_type: ctx.inputs.transaction_type ?? '',
                }),
            },
        });

        if (!Array.isArray(body.data)) {
            throw new Problem('Investbrain did not answer with JSON. Check the address in the Investbrain API token setting.');
        }

        const transactions = (body.data as Row[]).filter((transaction) => transaction?.id !== undefined);
        const ids = transactions.map((transaction) => String(transaction.id));
        const seen = cursor === null ? ids : ((cursor as { seen?: string[] }).seen ?? []);
        const automatic = (transaction: Row) => Boolean(transaction.split) || Boolean(transaction.reinvested_dividend);

        const items = transactions
            .filter((transaction) => !seen.includes(String(transaction.id)) && (ctx.inputs.include_automatic || !automatic(transaction)))
            .reverse()
            .map((transaction): Json => ({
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
                created_at: transaction.created_at ?? null,
            }));

        return { items, cursor: { seen: [...new Set([...ids, ...seen])].slice(0, MEMORY) } };
    },
});

export default definePlugin({
    label: 'Investbrain (plugin)',
    description: 'Portfolios, holdings, transactions, and quotes in Investbrain Cloud.',
    hosts: ['investbra.in'],
    credentials: [
        defineCredential({
            key: 'token',
            label: 'Investbrain API token',
            description: 'An API token for Investbrain Cloud. Create one in Investbrain under API Tokens in the user menu.',
            fields: [credentialField.secret('token', 'Token', { help: 'The nodes act as you in Investbrain: they see and change every portfolio you can.' })],
            authenticate: auth.bearer('token'),
        }),
    ],
    nodes: [addTransaction, getQuote, getHolding, listPortfolios, listHoldings, listTransactions],
    triggers: [newTransaction],
});
