// ctx.http is answered by the parent process, and its errors reach the plugin.
export default {
    nodes: {
        get: {
            async execute(ctx) {
                const response = await ctx.http.request({ method: 'GET', url: 'https://api.example.com/items', credential: ctx.inputs.credential });
                return { status: response.status, body: response.body };
            },
        },
        refused: {
            async execute(ctx) {
                try {
                    await ctx.http.request({ url: 'https://elsewhere.example.net/' });
                    return { refused: false };
                } catch (error) {
                    return { refused: true, code: error.code, message: error.message };
                }
            },
        },
        parallel: {
            async execute(ctx) {
                const answers = await Promise.all([1, 2, 3].map((n) => ctx.http.request({ url: `https://api.example.com/${n}` })));
                return answers.map((answer) => answer.body);
            },
        },
    },
};
