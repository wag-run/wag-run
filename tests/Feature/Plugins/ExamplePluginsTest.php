<?php

namespace Tests\Feature\Plugins;

use App\Enums\ExecutionStatus;
use App\Jobs\PollTrigger;
use App\Models\Credential;
use App\Models\Execution;
use App\Models\Workflow;
use App\Models\WorkflowTrigger;
use App\Models\Workspace;
use App\Services\Workflows;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\InstallsPlugins;
use Tests\Concerns\RunsWorkflows;
use Tests\TestCase;

/**
 * The Investbrain and Google Sheets example plugins, ports of real node
 * packages, installed and run through the engine and the plugin host, with
 * PHP answering their HTTP calls.
 */
class ExamplePluginsTest extends TestCase
{
    use InstallsPlugins, RefreshDatabase, RunsWorkflows;

    private const PORTFOLIO = '9d6b8f0e-1c2a-4b3c-8d4e-5f6a7b8c9d0e';

    private Workspace $workspace;

    protected function setUp(): void
    {
        parent::setUp();

        $this->requirePluginHost();
        $this->setUpPlugins();
        Http::preventStrayRequests();

        $this->workspace = Workspace::factory()->create();
        $this->installPlugin($this->workspace->organization, $this->exampleInvestbrainPlugin());
        $this->installPlugin($this->workspace->organization, $this->exampleGoogleSheetsPlugin());
    }

    private function investbrainToken(): Credential
    {
        return Credential::factory()->for($this->workspace)->create([
            'type' => '@wag-run/example-investbrain:token',
            'description' => 'Investbrain',
            'config' => ['token' => 'ib_secret'],
        ]);
    }

    private function googleConnection(): Credential
    {
        $app = Credential::factory()->for($this->workspace)->create(['type' => 'oauth_app', 'description' => 'Google app', 'config' => ['client_id' => 'client', 'client_secret' => 'secret']]);

        return Credential::factory()->for($this->workspace)->create([
            'type' => '@wag-run/example-google-sheets:google',
            'description' => 'Google',
            'config' => ['app' => $app->id, 'access_token' => 'ya29.secret'],
        ]);
    }

    /**
     * Publish a workflow whose only node is the trigger, and return its trigger.
     *
     * @param  array<string, mixed>  $config
     */
    private function publishTrigger(string $type, array $config): WorkflowTrigger
    {
        $workflow = Workflow::factory()->for($this->workspace)->create(['draft_graph' => $this->graph(['new' => [$type, $config]])]);
        app(Workflows::class)->publish($workflow);

        return WorkflowTrigger::query()->where('workflow_id', $workflow->id)->sole();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function runInputs(WorkflowTrigger $trigger): array
    {
        return Execution::query()->where('workflow_id', $trigger->workflow_id)->orderBy('id')->pluck('input')->all();
    }

    public function test_investbrain_lists_a_portfolios_holdings_with_the_token_php_adds(): void
    {
        Http::fake(['investbra.in/api/holding*' => Http::response(['data' => [['symbol' => 'AAPL', 'quantity' => 10], ['symbol' => 'MSFT', 'quantity' => 0]], 'meta' => ['last_page' => 1]])]);
        $workflow = $this->publishedWorkflow($this->graph(
            ['start' => 'core.manual_trigger', 'holdings' => ['@wag-run/example-investbrain:list_holdings', [
                'credential' => $this->investbrainToken()->id, 'portfolio' => 'https://investbra.in/portfolio/{{ trigger.values.portfolio }}',
            ]]],
            ['start->holdings'],
        ), $this->workspace);

        $execution = $this->runWorkflow($workflow, ['values' => ['portfolio' => self::PORTFOLIO]]);

        $this->assertSame(ExecutionStatus::Complete, $execution->status);
        $this->assertSame(['holdings' => [['symbol' => 'AAPL', 'quantity' => 10]], 'count' => 1], $this->stepFor($execution, 'holdings')->output);
        Http::assertSent(fn (Request $request) => $request->url() === 'https://investbra.in/api/holding?sort=symbol&filter%5Bportfolio_id%5D='.self::PORTFOLIO.'&page=1&itemsPerPage=100'
            && $request->header('Authorization') === ['Bearer ib_secret']);
    }

    public function test_investbrain_refusing_a_transaction_fails_the_step_without_a_retry(): void
    {
        Http::fake(['investbra.in/api/transaction' => Http::response(['message' => 'The quantity must be greater than 0.'], 422)]);
        $workflow = $this->publishedWorkflow($this->graph(
            ['start' => 'core.manual_trigger', 'add' => ['@wag-run/example-investbrain:add_transaction', [
                'credential' => $this->investbrainToken()->id, 'portfolio' => self::PORTFOLIO, 'transaction_type' => 'BUY',
                'symbol' => 'aapl', 'quantity' => '0', 'price' => '190', 'currency' => 'USD', 'date' => '2026-12-01',
            ]]],
            ['start->add'],
        ), $this->workspace);

        $execution = $this->runWorkflow($workflow);

        $this->assertSame(ExecutionStatus::Failed, $execution->status);
        $this->assertSame('Investbrain answered 422: The quantity must be greater than 0.', $this->stepFor($execution, 'add')->error['message']);
        $this->assertSame(1, $execution->steps()->where('node_id', 'add')->count(), 'a 422 is not retried');
        Http::assertSent(fn (Request $request) => $request->data() === [
            'portfolio_id' => self::PORTFOLIO, 'symbol' => 'AAPL', 'transaction_type' => 'BUY', 'quantity' => 0, 'cost_basis' => 190, 'currency' => 'USD', 'date' => '2026-12-01',
        ]);
    }

    public function test_investbrains_new_transaction_trigger_starts_a_run_for_each_new_buy_or_sale(): void
    {
        $page = fn (array $ids) => ['data' => array_map(fn (string $id) => ['id' => $id, 'symbol' => 'AAPL', 'transaction_type' => 'BUY', 'reinvested_dividend' => $id === 't3'], $ids), 'meta' => ['last_page' => 1]];
        Http::fake(['investbra.in/api/transaction*' => Http::sequence()->push($page(['t1']))->push($page(['t4', 't3', 't2', 't1']))]);
        $trigger = $this->publishTrigger('@wag-run/example-investbrain:new_transaction', ['credential' => $this->investbrainToken()->id]);

        PollTrigger::dispatchSync($trigger->id);
        PollTrigger::dispatchSync($trigger->id);

        $this->assertSame(['t2', 't4'], array_column($this->runInputs($trigger), 'id'), 'the reinvested dividend t3 is left out');
        $this->assertSame(['cursor' => ['seen' => ['t4', 't3', 't2', 't1']]], $trigger->refresh()->state['memory']);
    }

    public function test_google_sheets_updates_the_rows_a_value_finds_as_the_connected_account(): void
    {
        Http::fake([
            'sheets.googleapis.com/v4/spreadsheets/abc123/values:batchUpdate' => Http::response(['totalUpdatedCells' => 1]),
            'sheets.googleapis.com/v4/spreadsheets/abc123/values/*' => Http::response(['range' => "'Orders'!A1:C3", 'values' => [['Email', 'Status'], ['ada@example.com', 'paid'], ['grace@example.com', 'paid']]]),
        ]);
        $workflow = $this->publishedWorkflow($this->graph(
            ['start' => 'core.manual_trigger', 'update' => ['@wag-run/example-google-sheets:update_sheet_row', [
                'credential' => $this->googleConnection()->id, 'spreadsheet' => 'https://docs.google.com/spreadsheets/d/abc123/edit', 'sheet' => 'Orders',
                'find_by' => 'value', 'match_column' => 'Email', 'match_value' => '{{ trigger.values.email }}', 'values' => ['Status' => 'shipped'],
            ]]],
            ['start->update'],
        ), $this->workspace);

        $execution = $this->runWorkflow($workflow, ['values' => ['email' => 'grace@example.com']]);

        $this->assertSame(ExecutionStatus::Complete, $execution->status);
        $this->assertSame(['rows' => 1, 'row_numbers' => [3]], $this->stepFor($execution, 'update')->output);
        Http::assertSent(fn (Request $request) => $request->method() === 'POST'
            && $request->header('Authorization') === ['Bearer ya29.secret']
            && $request->data() === ['valueInputOption' => 'USER_ENTERED', 'data' => [['range' => "'Orders'!B3", 'values' => [['shipped']]]]]);
    }

    public function test_google_sheets_new_row_trigger_starts_a_run_for_each_row_added_since_the_last_check(): void
    {
        $sheet = fn (array $rows) => ['range' => "'Orders'!A1:B9", 'values' => [['Email', 'Status'], ...$rows]];
        Http::fake(['sheets.googleapis.com/*' => Http::sequence()
            ->push($sheet([['ada@example.com', 'paid']]))
            ->push($sheet([['ada@example.com', 'paid'], ['grace@example.com', 'new'], ['linus@example.com', 'new']]))]);
        $trigger = $this->publishTrigger('@wag-run/example-google-sheets:new_sheet_row', ['credential' => $this->googleConnection()->id, 'spreadsheet' => 'abc123', 'sheet' => 'Orders']);

        PollTrigger::dispatchSync($trigger->id);
        PollTrigger::dispatchSync($trigger->id);

        $this->assertSame([
            ['row' => 3, 'value' => ['Email' => 'grace@example.com', 'Status' => 'new']],
            ['row' => 4, 'value' => ['Email' => 'linus@example.com', 'Status' => 'new']],
        ], $this->runInputs($trigger));
        $this->assertSame(['cursor' => ['rows' => 4]], $trigger->refresh()->state['memory']);
    }
}
