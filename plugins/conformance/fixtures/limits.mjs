// The step's time and memory caps.
export default {
    nodes: {
        spin: { execute() { for (;;) { /* never ends */ } } },
        spinLater: { async execute() { await Promise.resolve(); for (;;) { /* never ends */ } } },
        hang: { execute: () => new Promise(() => {}) },
        // ArrayBuffers live outside some engines' heap accounting.
        buffers: {
            execute() {
                const hoard = [];
                for (;;) hoard.push(new ArrayBuffer(1024 * 1024));
            },
        },
        hog: {
            execute() {
                const hoard = [];
                for (;;) hoard.push(new Array(1e6).fill(Math.random()));
            },
        },
    },
};
