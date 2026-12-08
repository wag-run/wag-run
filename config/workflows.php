<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Workflow files
    |--------------------------------------------------------------------------
    |
    | Where files that runs make or receive are kept, and how large one may
    | be. They are deleted with their run's logs. text_max_bytes caps what the
    | text() and base64() placeholder helpers read into a run's data.
    |
    */
    'files' => [
        'disk' => env('WORKFLOW_FILES_DISK', 'workflow_files'),
        'max_bytes' => (int) env('WORKFLOW_FILES_MAX_MB', 50) * 1024 * 1024,
        'text_max_bytes' => 1024 * 1024,
    ],

    /*
    |--------------------------------------------------------------------------
    | Data store
    |--------------------------------------------------------------------------
    |
    | Limits on the workspace data store: the size of one value or collection
    | item once saved as JSON, and how many values a workspace may hold,
    | collection items included.
    |
    */
    'store' => [
        'max_value_bytes' => 64 * 1024,
        'max_values' => 100000,
    ],

    /*
    |--------------------------------------------------------------------------
    | Workflow variables
    |--------------------------------------------------------------------------
    |
    | Limits on the variables a workflow declares for its runs: the size of
    | one value once saved as JSON, and how many a workflow may declare.
    |
    */
    'variables' => [
        'max_value_bytes' => 64 * 1024,
        'max_count' => 50,
    ],

    /*
    |--------------------------------------------------------------------------
    | Queued runs
    |--------------------------------------------------------------------------
    |
    | Runs past a workflow's runs per minute wait as Queued and start, oldest
    | first, as the limit frees up. max_queued caps how many one workflow
    | may have waiting; past it, new runs are cancelled.
    |
    */
    'runs' => [
        'max_queued' => 1000,
    ],

    /*
    |--------------------------------------------------------------------------
    | Webhook responses
    |--------------------------------------------------------------------------
    |
    | A Webhook trigger set to wait for the workflow's response holds its
    | caller's request, and the web worker answering it, for up to 30
    | seconds. max_waiting caps how many can be held at once, so the rest
    | of the app keeps workers free; past it, callers get the 202 at once.
    |
    */
    'webhooks' => [
        'max_waiting' => (int) env('WEBHOOK_MAX_WAITING', 8),
    ],

    /*
    |--------------------------------------------------------------------------
    | TypeScript plugins
    |--------------------------------------------------------------------------
    |
    | Plugin steps run in a child process, one per step. driver picks it:
    | "node" runs plugin-host.mjs in Node (24 or newer) with an isolated-vm
    | isolate; "go" runs the static Go host (plugins/host-go) with QuickJS
    | in WebAssembly, for machines that can't install isolated-vm. node is
    | the Node binary; host is the folder with plugin-host.mjs and its
    | node_modules; go_binary is the Go host, built by plugins/host-go/build.sh;
    | go_cache keeps QuickJS compiled for this machine. bundled holds the
    | plugins every install has; storage is where installed plugins' files
    | are kept. timeout (seconds) and memory (MB) cap each step. Plugin steps
    | go to their own queue, so a busy plugin can't hold up the engine.
    |
    */
    'plugins' => [
        'driver' => (string) env('WAG_PLUGINS_HOST', 'node'),
        'node' => (string) env('WAG_PLUGINS_NODE', 'node'),
        'host' => base_path('plugins/host'),
        'go_binary' => (string) env('WAG_PLUGINS_GO_BINARY', base_path('plugins/host-go/bin/wag-plugin-host')),
        'go_cache' => storage_path('framework/plugin-host-cache'),
        'bundled' => base_path('plugins/bundled'),
        'storage' => storage_path('app/plugins'),
        'timeout' => (int) env('WAG_PLUGINS_STEP_TIMEOUT', 60),
        'memory' => (int) env('WAG_PLUGINS_STEP_MEMORY_MB', 64),
        'queue' => (string) env('WAG_PLUGINS_QUEUE', 'plugins'),
        'npm_registry' => rtrim((string) env('WAG_PLUGINS_NPM_REGISTRY', 'https://registry.npmjs.org'), '/'),
        'max_archive_bytes' => 20 * 1024 * 1024,
    ],
];
