// The step's time and memory caps.
export default {
    nodes: {
        spin: { execute() { for (;;) { /* never ends */ } } },
        spinLater: { async execute() { await Promise.resolve(); for (;;) { /* never ends */ } } },
        hang: { execute: () => new Promise(() => {}) },
        hog: {
            execute() {
                const hoard = [];
                for (;;) hoard.push(new Array(1e6).fill(Math.random()));
            },
        },
    },
};
