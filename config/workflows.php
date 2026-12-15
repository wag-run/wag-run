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
    | Without WORKFLOW_FILES_DISK, files go on the default disk
    | (FILESYSTEM_DISK), such as a bucket, so every server and worker sees
    | them. When the default disk is on this server's own filesystem, they
    | go on the private workflow_files disk instead.
    |
    */
    'files' => [
        'disk' => env('WORKFLOW_FILES_DISK'),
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
    | Browser
    |--------------------------------------------------------------------------
    |
    | The Chrome the Browse node drives, through Puppeteer in Node. Set
    | endpoint to reach a browser over the DevTools protocol, such as
    | http://browser:9222 for the Compose file's browser service, and
    | proxy_host to the name that browser reaches this app at. Otherwise
    | Chrome is started from executable, or from PUPPETEER_EXECUTABLE_PATH,
    | or from a Chrome or Chromium found on the PATH. Turn sandbox off only
    | where Chrome can't use it, such as in some containers.
    |
    */
    'browser' => [
        'node' => env('BROWSER_NODE_BINARY', 'node'),
        'endpoint' => env('BROWSER_ENDPOINT'),
        'proxy_host' => env('BROWSER_PROXY_HOST'),
        'executable' => env('BROWSER_EXECUTABLE', env('PUPPETEER_EXECUTABLE_PATH')),
        'sandbox' => (bool) env('BROWSER_SANDBOX', true),
    ],

    /*
    |--------------------------------------------------------------------------
    | Re-running failed runs
    |--------------------------------------------------------------------------
    |
    | A failed run can be re-run from the step that failed. Steps that run
    | again may read values the run masked, such as a token an earlier step
    | received, so a failed run keeps those real values, encrypted, for this
    | many hours before they are removed. After that, only a run that masked
    | nothing can be re-run. 0 removes them as soon as a run fails.
    |
    */
    'rerun' => [
        'keep_real_values_hours' => max(0, (int) env('RERUN_KEEP_VALUES_HOURS', 24)),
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
];
