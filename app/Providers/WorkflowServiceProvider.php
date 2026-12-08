<?php

namespace App\Providers;

use App\Engine\Events\ExecutionFinished;
use App\Engine\ImportedApis;
use App\Engine\Node;
use App\Engine\NodePackages;
use App\Engine\NodeRegistry;
use App\Engine\Nodes\Actions;
use App\Engine\Nodes\Note;
use App\Engine\Nodes\Store;
use App\Engine\Nodes\Triggers;
use App\Engine\Nodes\Variables;
use App\Engine\Nodes\WagRun;
use App\Engine\Plugins\GoProcessHost;
use App\Engine\Plugins\NodeProcessHost;
use App\Engine\Plugins\PluginHost;
use App\Engine\Plugins\Plugins;
use App\Engine\Templates\ExpressionTemplateEngine;
use App\Engine\Templates\TemplateEngine;
use App\Models\ApiAction;
use App\Services\Assignments;
use App\Services\RunNotifications;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

/**
 * Registers the engine and the nodes that ship with the app. Custom
 * integrations (self-hosted only) register their nodes the same way from
 * their own service provider.
 */
class WorkflowServiceProvider extends ServiceProvider
{
    /**
     * @var list<class-string<Node>>
     */
    public const BUILT_IN_NODES = [
        Triggers\ManualTrigger::class,
        Triggers\WebhookTrigger::class,
        Triggers\ScheduleTrigger::class,
        Triggers\FormTrigger::class,
        Triggers\FeedTrigger::class,
        Triggers\McpServerTrigger::class,
        Actions\HttpRequest::class,
        Actions\Conditional::class,
        Actions\SwitchNode::class,
        Actions\ForLoop::class,
        Actions\WhileLoop::class,
        Actions\RunWorkflow::class,
        Actions\Wait::class,
        Actions\Compose::class,
        Actions\Filter::class,
        Store\UpdateDataStore::class,
        Variables\UpdateVariable::class,
        Actions\CreateFile::class,
        Actions\LlmCall::class,
        Actions\McpToolCall::class,
        Actions\Merge::class,
        Actions\Approval::class,
        Actions\Task::class,
        Actions\Terminate::class,
        Actions\RespondToWebhook::class,
        Actions\RespondToMcpCall::class,
        Actions\SendEmail::class,
        Actions\SendNotification::class,
        Actions\ChatMessage::class,
        Actions\UploadToS3::class,
        WagRun\ListWorkspaces::class,
        WagRun\ListWorkflows::class,
        WagRun\GetWorkflow::class,
        Note::class,
    ];

    public function register(): void
    {
        $this->app->singleton(NodeRegistry::class, function ($app) {
            $registry = new NodeRegistry($app);

            foreach (self::BUILT_IN_NODES as $node) {
                $registry->register($node);
            }

            $registry->resolveWith(ApiAction::TYPE_PREFIX, fn (string $type) => $app->make(ImportedApis::class)->node($type));
            $registry->resolveWith('', fn (string $type) => Plugins::isPluginType($type) ? $app->make(Plugins::class)->anyNode($type) : null);

            return $registry;
        });

        $this->app->singleton(NodePackages::class);
        $this->app->singleton(Plugins::class);
        $this->app->bind(PluginHost::class, fn ($app) => $app->make(config('workflows.plugins.driver') === 'go' ? GoProcessHost::class : NodeProcessHost::class));

        $this->app->bind(TemplateEngine::class, ExpressionTemplateEngine::class);
    }

    public function boot(): void
    {
        Event::listen(ExecutionFinished::class, fn (ExecutionFinished $event) => $this->app->make(Assignments::class)->cancelFor($event->execution));
        Event::listen(ExecutionFinished::class, fn (ExecutionFinished $event) => $this->app->make(RunNotifications::class)->notifyOwnerIfFailed($event->execution));
    }
}
