<?php

return [
    'actions' => [
        'api_app' => [
            'disconnected' => 'App disconnected from the API',
        ],
        'api_token' => [
            'created' => 'API token created',
            'revoked' => 'API token revoked',
        ],
        'approval' => [
            'answered_from_email' => 'Approval answered from its email',
        ],
        'task' => [
            'answered_from_email' => 'Task answered from its email',
        ],
        'auth' => [
            'managed_account_created' => 'Managed account created',
            'managed_account_moved' => 'Membership moved to a managed account',
            'oidc_joined' => 'Joined through sign-in provider',
            'oidc_linked' => 'Sign-in provider linked',
            'oidc_registered' => 'Account created by sign-in provider',
            'signed_in' => 'Signed in',
        ],
        'credential' => [
            'connected' => 'Credential connected',
            'created' => 'Credential created',
            'updated' => 'Credential updated',
            'deleted' => 'Credential deleted',
            'revealed' => 'Credential revealed',
        ],
        'delegated_access' => [
            'created' => 'Delegated access added',
            'updated' => 'Delegated access updated',
            'deleted' => 'Delegated access deleted',
            'used' => 'Run acted as this person through delegated access',
        ],
        'data_store' => [
            'entry_created' => 'Data store entry created',
            'entry_updated' => 'Data store entry updated',
            'entry_deleted' => 'Data store entry deleted',
            'item_saved' => 'Data store item saved',
            'item_deleted' => 'Data store item deleted',
        ],
        'invitation' => [
            'sent' => 'Invitation sent',
            'accepted' => 'Invitation accepted',
            'revoked' => 'Invitation revoked',
        ],
        'member' => [
            'added' => 'Member added',
            'removed' => 'Member removed',
            'role_changed' => 'Member role changed',
        ],
        'oidc_provider' => [
            'created' => 'Sign-in provider added',
            'updated' => 'Sign-in provider updated',
            'deleted' => 'Sign-in provider deleted',
            'domain_added' => 'Email domain added',
            'domain_deleted' => 'Email domain deleted',
            'domain_verified' => 'Email domain verified',
            'domain_unverified' => 'Email domain verification removed',
        ],
        'api_import' => [
            'imported' => 'API imported',
            'updated' => 'Imported API updated',
            'deleted' => 'Imported API deleted',
        ],
        'organization' => [
            'settings_updated' => 'Organization settings updated',
            'mail_updated' => 'Email settings updated',
            'node_package_enabled' => 'Node package enabled',
            'node_package_disabled' => 'Node package disabled',
        ],
        'secret' => [
            'created' => 'Secret created',
            'updated' => 'Secret updated',
            'deleted' => 'Secret deleted',
            'revealed' => 'Secret revealed',
        ],
        'run' => [
            'rerun' => 'Run re-run from the failed step',
        ],
        'user' => [
            'promoted' => 'User promoted',
            'demoted' => 'User demoted',
            'deactivated' => 'User deactivated',
            'reactivated' => 'User reactivated',
            'deleted' => 'Account deleted',
            'password_reset_link_generated' => 'Password reset link generated',
            'two_factor_reset' => 'Two-factor authentication reset',
        ],
        'workflow' => [
            'created' => 'Workflow created',
            'imported' => 'Workflow imported',
            'published' => 'Workflow published',
            'draft_discarded' => 'Workflow draft discarded',
            'rolled_back' => 'Workflow rolled back',
            'settings_updated' => 'Workflow settings updated',
            'masking_added' => 'Masking override added',
            'masking_removed' => 'Masking override removed',
            'enabled' => 'Workflow enabled',
            'disabled' => 'Workflow disabled',
            'deleted' => 'Workflow deleted',
        ],
        'workspace' => [
            'created' => 'Workspace created',
            'renamed' => 'Workspace renamed',
            'settings_updated' => 'Workspace settings updated',
            'deleted' => 'Workspace deleted',
        ],
    ],
];
