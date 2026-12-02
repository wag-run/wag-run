<?php

namespace App\Mcp\Servers;

use App\Mcp\Tools\CancelRun;
use App\Mcp\Tools\CreateWorkflow;
use App\Mcp\Tools\GetNodeCatalog;
use App\Mcp\Tools\GetRun;
use App\Mcp\Tools\GetWorkflow;
use App\Mcp\Tools\GetWorkspaceOptions;
use App\Mcp\Tools\ListRuns;
use App\Mcp\Tools\ListWorkflows;
use App\Mcp\Tools\ListWorkspaces;
use App\Mcp\Tools\StartRun;
use App\Mcp\Tools\TestDraft;
use App\Mcp\Tools\UpdateDraft;
use Laravel\Mcp\Server;
use Laravel\Mcp\Server\Attributes\Instructions;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Version;

#[Name('wag.run')]
#[Version('1.0.0')]
#[Instructions(<<<'MARKDOWN'
    wag.run runs workflows built on a visual canvas. Workflows live in workspaces.

    Start with list-workspaces, then list-workflows to find a workflow and the inputs it takes.
    start-run starts a run of the published version; the run continues in the background, so
    follow it with get-run until its status is complete, failed, cancelled or skipped. A run can
    wait for a long time on a person's approval or task.

    To build a workflow for someone, follow the wag-run-workflow-builder skill this server
    provides (skill://wag-run-workflow-builder/SKILL.md): it is the method to use, from asking
    about their process to testing the draft. In short: get-node-catalog lists the node types
    and, given types, their settings, outputs and ports; get-workspace-options lists the people,
    authentication settings and secret keys those settings can name. create-workflow makes a
    workflow from a definition, and update-draft replaces the draft of one that exists. Both
    save a draft only and answer with the problems that stop it from being published.
    test-draft starts a run of the draft; it is a real run that sends messages and calls other
    systems, so say what it will do and ask first. You can't publish: tell the person to open
    the workflow's url and choose Publish there.
    MARKDOWN)]
class WorkflowServer extends Server
{
    protected array $skills = [
        'skills/wag-run-workflow-builder',
    ];

    protected array $tools = [
        ListWorkspaces::class,
        ListWorkflows::class,
        GetWorkflow::class,
        GetNodeCatalog::class,
        GetWorkspaceOptions::class,
        CreateWorkflow::class,
        UpdateDraft::class,
        TestDraft::class,
        StartRun::class,
        ListRuns::class,
        GetRun::class,
        CancelRun::class,
    ];
}
