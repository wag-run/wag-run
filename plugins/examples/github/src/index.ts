import { auth, credentialField, defineCredential, defineNode, definePlugin, defineTrigger, field, output, type Json } from '@wag-run/sdk';

const API = 'https://api.github.com';

const headers = {
    accept: 'application/vnd.github+json',
    'x-github-api-version': '2022-11-28',
};

type Repository = { credential: string; owner: string; repo: string };

const repositoryInputs = [
    field.credential('credential', 'GitHub token', { required: true, credentialTypes: ['token'] }),
    field.text('owner', 'Owner', { required: true, description: 'The user or organization, such as "laravel".' }),
    field.text('repo', 'Repository', { required: true, description: 'The repository\'s name, such as "framework".' }),
];

const issueOutputs = [
    output.string('id', 'ID', { description: 'GitHub\'s id for the issue, as text.' }),
    output.number('number', 'Number'),
    output.string('title', 'Title'),
    output.string('url', 'Link'),
    output.string('state', 'State'),
    output.string('author', 'Author'),
    output.string('created_at', 'Created at'),
];

function issue(raw: any): Json {
    return {
        id: String(raw.id),
        number: raw.number,
        title: raw.title,
        url: raw.html_url,
        state: raw.state,
        author: raw.user?.login ?? null,
        created_at: raw.created_at,
    };
}

const path = (inputs: Repository) => `${API}/repos/${encodeURIComponent(inputs.owner.trim())}/${encodeURIComponent(inputs.repo.trim())}`;

const createIssue = defineNode<Repository & { title: string; body?: string; labels?: string }>({
    key: 'create_issue',
    label: 'Create issue',
    description: 'Open an issue in a GitHub repository.',
    icon: 'exclamation-circle',
    category: 'GitHub (example)',
    inputs: [
        ...repositoryInputs,
        field.text('title', 'Title', { required: true }),
        field.textarea('body', 'Description'),
        field.text('labels', 'Labels', { description: 'Separate labels with commas.' }),
    ],
    outputs: issueOutputs,
    async execute(ctx) {
        const { title, body, labels } = ctx.inputs;
        const response = await ctx.http.request({
            method: 'POST',
            url: `${path(ctx.inputs)}/issues`,
            credential: ctx.inputs.credential,
            headers,
            body: {
                title,
                body: body || null,
                labels: (labels ?? '').split(',').map((label) => label.trim()).filter(Boolean),
            },
        });

        if (!response.ok) {
            const message = (response.body as any)?.message ?? `GitHub answered ${response.status}.`;

            return ctx.fail(`GitHub answered ${response.status}: ${message}`, {
                retryable: response.status === 429 || response.status >= 500,
                output: response.body,
            });
        }

        return ctx.complete(issue(response.body));
    },
});

const newIssue = defineTrigger<Repository>({
    key: 'new_issue',
    label: 'New issue',
    description: 'Start a run for each issue opened in a GitHub repository.',
    icon: 'exclamation-circle',
    category: 'GitHub (example)',
    inputs: repositoryInputs,
    outputs: issueOutputs,
    pollEvery: 300,
    async poll(ctx, cursor) {
        const response = await ctx.http.request({
            url: `${path(ctx.inputs)}/issues`,
            query: { state: 'all', sort: 'created', direction: 'desc', per_page: 50 },
            credential: ctx.inputs.credential,
            headers,
        });

        if (!response.ok) {
            throw new Error(`GitHub answered ${response.status}.`);
        }

        // Pull requests are issues to GitHub's API; leave them out.
        const issues = (response.body as any[]).filter((raw) => !raw.pull_request);
        const newest = issues.reduce((max, raw) => Math.max(max, raw.number), Number(cursor ?? 0));

        // The first check only notes where the list is, so a new workflow
        // doesn't start a run for every issue the repository already has.
        if (cursor === null) {
            return { items: [], cursor: newest };
        }

        return {
            items: issues.filter((raw) => raw.number > Number(cursor)).reverse().map(issue),
            cursor: newest,
        };
    },
});

export default definePlugin({
    label: 'GitHub (example)',
    description: 'Create GitHub issues and start workflows on new ones, with a personal access token.',
    hosts: ['api.github.com'],
    credentials: [
        defineCredential({
            key: 'token',
            label: 'GitHub personal access token',
            description: 'A fine-grained token with read and write access to issues.',
            fields: [credentialField.secret('token', 'Token')],
            authenticate: auth.bearer('token'),
        }),
    ],
    nodes: [createIssue],
    triggers: [newIssue],
});
