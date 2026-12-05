export default {
    nodes: {
        fetch: {
            async execute(ctx) {
                try {
                    const response = await ctx.http.request({
                        url: ctx.inputs.url,
                        credential: ctx.inputs.use_credential || ctx.inputs.credential || null,
                        headers: { 'x-probe': 'yes' },
                    });
                    return { status: response.status, body: response.body, headersType: Array.isArray(ctx.inputs.headers) ? 'list' : typeof ctx.inputs.headers };
                } catch (error) {
                    return ctx.fail(`${error.code}: ${error.message}`, { retryable: false });
                }
            },
        },
        pause: {
            execute(ctx) {
                if (ctx.resumption) {
                    return { resumed: ctx.resumption.reason, saved: ctx.state };
                }
                return ctx.wait({ until: '2020-01-01T00:00:00Z', state: { saved: 'before' } });
            },
        },
    },
};
