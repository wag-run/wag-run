<?php

return [
    'not_allowed_to_use_this_server' => 'This server is for members of its workflow\'s workspace, and your account isn\'t one.',
    'only_for_members_who_sign_in_with' => 'This server is for members who sign in with :name, and your wag.run account doesn\'t use :name.',
    'run_ended_as' => 'The run ended as :status.',
    'run_is_queued' => 'The workflow is at its limit of runs per minute, so this run is queued and starts within a few minutes. Nothing more will be sent here.',
    'run_is_still_going' => 'The run is still going, for example waiting on a person. It carries on in the background, and nothing more will be sent here.',
    'sign_in_provider_is_gone' => 'The OIDC token exchange credential this server is for is gone, or its sign-in provider is turned off. Ask the workflow\'s owner to choose who can connect again.',
    'sign_in_to_connect' => 'Sign in to connect to this server.',
    'token_missing_or_wrong' => 'This server needs its token, sent as a bearer token.',
    'too_many_calls_waiting' => 'Too many calls are waiting for workflows right now. Try again in a moment.',
];
