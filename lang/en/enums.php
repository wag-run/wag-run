<?php

return [
    'assignment_status' => [
        'approved' => 'Approved',
        'expired' => 'Expired',
        'rejected' => 'Rejected',
        'submitted' => 'Submitted',
        'withdrawn' => 'Withdrawn',
    ],
    'concurrency_policy' => [
        'allow_concurrent_runs' => 'Allow concurrent runs',
        'one_at_a_time_new' => 'One at a time, new run cancels the previous',
        'one_at_a_time_skip' => 'One at a time, skip new runs',
    ],
    'delegated_access_method' => [
        'google_scopes' => 'Google scopes',
        'google_scopes_help' => 'Google has no token exchange, so the scopes are asked for when members sign in, and their sign-in is redeemed for them.',
        'on_behalf_of' => 'On-behalf-of (Microsoft Entra ID)',
        'on_behalf_of_help' => 'Swaps a token for wag.run for one to your own API, which then sees both wag.run and the member.',
        'refresh_token' => 'Refresh token',
        'refresh_token_help' => 'Redeems the member\'s sign-in for the service\'s scopes. Works with most providers, such as Microsoft Entra ID, Keycloak, and Authelia.',
        'token_exchange' => 'Token exchange (Okta, Keycloak)',
        'token_exchange_help' => 'OAuth 2.0 Token Exchange (RFC 8693) for an audience. Okta needs a custom authorization server.',
    ],
    'execution_status' => [
        'queued' => 'Queued',
        'skipped' => 'Skipped',
    ],
    'org_role' => [
        'member' => 'Member',
        'organization_admin' => 'Organization admin',
    ],
    'two_factor_policy' => [
        'disabled' => 'Disabled',
        'optional' => 'Optional',
        'required' => 'Required',
    ],
    'step_status' => [
        'pending' => 'Pending',
    ],
    'value_operation' => [
        'append' => 'Append',
        'increment' => 'Increment',
        'set' => 'Set',
    ],
    'value_type' => [
        'array' => 'Array',
        'boolean' => 'Boolean',
        'datetime' => 'Date & time',
        'number' => 'Number',
        'object' => 'Object',
        'string' => 'String',
    ],
    'workspace_role' => [
        'admin' => 'Admin',
        'builds_publishes_and_runs_workflows' => 'Builds, publishes, and runs workflows.',
        'editor' => 'Editor',
        'guest' => 'Guest',
        'manages_members_secrets_credentials_and' => 'Manages members, secrets, credentials, and workspace settings.',
        'sees_only_the_approvals_and' => 'Sees only the approvals and tasks assigned to them.',
        'sees_workflows_and_run_logs' => 'Sees workflows and run logs.',
        'viewer' => 'Viewer',
    ],
];
