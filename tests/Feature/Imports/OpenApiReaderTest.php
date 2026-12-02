<?php

namespace Tests\Feature\Imports;

use App\Support\OpenApi\OpenApiReader;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class OpenApiReaderTest extends TestCase
{
    private function read(string $fixture): array
    {
        return app(OpenApiReader::class)->read((string) file_get_contents(base_path("tests/Fixtures/OpenApi/{$fixture}")));
    }

    /**
     * @param  list<array<string, mixed>>  $operations
     * @return array<string, mixed>
     */
    private function operation(array $operations, string $key): array
    {
        return collect($operations)->firstWhere('key', $key) ?? $this->fail("No operation [{$key}].");
    }

    public function test_it_reads_an_openapi_3_0_yaml_file(): void
    {
        $api = $this->read('helpdesk.yaml');

        $this->assertSame('Acme Helpdesk', $api['name']);
        $this->assertSame('https://eu.helpdesk.example.com/api', $api['base_url']);
        $this->assertSame(['credential_type' => 'api_token', 'header' => 'Authorization', 'prefix' => 'Bearer'], $api['auth']);
        $this->assertSame(['list_tickets', 'create_ticket', 'get_ticket'], array_column($api['operations'], 'key'));
        $this->assertSame(['GET', 'POST', 'GET'], array_column($api['operations'], 'method'));
        $this->assertSame(['List tickets', 'Create a ticket', 'Get ticket'], array_column($api['operations'], 'label'));
    }

    public function test_parameters_become_inputs_and_a_flat_json_body_one_input_per_property(): void
    {
        $operations = $this->read('helpdesk.yaml')['operations'];

        $list = $this->operation($operations, 'list_tickets');
        $this->assertSame([
            ['name' => 'status', 'label' => 'Status', 'in' => 'query', 'param' => 'status', 'type' => 'select', 'required' => false, 'options' => ['open' => 'open', 'closed' => 'closed']],
            ['name' => 'x_request_id', 'label' => 'X-Request-Id', 'in' => 'header', 'param' => 'X-Request-Id', 'type' => 'text', 'required' => false],
        ], $list['inputs']);
        $this->assertNull($list['body']);

        $create = $this->operation($operations, 'create_ticket');
        $this->assertSame(['content_type' => 'application/json', 'mode' => 'fields'], $create['body']);
        $this->assertSame([['subject', 'text', true], ['priority', 'text', false], ['urgent', 'boolean', false]], array_map(fn (array $input) => [$input['param'], $input['type'], $input['required']], $create['inputs']));
        $this->assertSame('What the ticket is about', $create['inputs'][0]['description']);

        $get = $this->operation($operations, 'get_ticket');
        $this->assertSame([['id', 'path', true]], array_map(fn (array $input) => [$input['param'], $input['in'], $input['required']], $get['inputs']));
    }

    public function test_the_response_schema_becomes_outputs_with_references_followed(): void
    {
        $outputs = $this->operation($this->read('helpdesk.yaml')['operations'], 'get_ticket')['outputs'];

        $this->assertSame(['status', 'headers', 'body'], array_column($outputs, 'name'));
        $body = $outputs[2];
        $this->assertSame('object', $body['type']);
        $this->assertSame(['id', 'subject', 'requester'], array_column($body['children'], 'name'));
        $this->assertSame(['email'], array_column($body['children'][2]['children'], 'name'));

        $list = $this->operation($this->read('helpdesk.yaml')['operations'], 'list_tickets')['outputs'][2];
        $this->assertSame('array', $list['type']);
        $this->assertSame(['id', 'subject', 'requester'], array_column($list['children'], 'name'));
    }

    public function test_a_get_operation_that_lists_items_says_where_its_list_and_item_ids_are(): void
    {
        $operations = $this->read('shop.yaml')['operations'];
        $triggers = array_column($operations, 'trigger', 'key');

        $this->assertSame(['list_path' => 'data', 'id_path' => 'id'], $triggers['list_orders'], 'a list wrapped in an object');
        $this->assertSame(['list_path' => 'results.page', 'id_path' => 'attributes.number'], $triggers['list_customers'], 'the file says, with x-wag-trigger');
        $this->assertSame(['list_path' => '', 'id_path' => ''], $triggers['list_refunds'], 'a list whose items have no ID-like field');
        $this->assertNull($triggers['get_order'], 'a single item, though it holds a list of lines');
        $this->assertNull($triggers['create_refund'], 'not a GET');
        $this->assertSame(['list_path' => '', 'id_path' => 'id'], $this->operation($this->read('helpdesk.yaml')['operations'], 'list_tickets')['trigger'], 'the answer is the list');
    }

    public function test_it_reads_an_openapi_3_1_json_file(): void
    {
        $api = $this->read('inventory-3.1.json');

        $this->assertSame(['credential_type' => 'api_token', 'header' => 'X-Api-Key', 'prefix' => ''], $api['auth']);
        $this->assertSame(['put_items_sku', 'delete_items_sku'], array_column($api['operations'], 'key'));

        $replace = $this->operation($api['operations'], 'put_items_sku');
        $this->assertSame(['content_type' => 'application/json', 'mode' => 'raw'], $replace['body'], 'an array property makes the body one JSON field');
        $this->assertSame([['sku', 'path', 'text'], ['body', 'body', 'json']], array_map(fn (array $input) => [$input['name'], $input['in'], $input['type']], $replace['inputs']));
    }

    public function test_what_it_leaves_out_is_reported(): void
    {
        $this->assertSame([__('imports.parameter_skipped', ['parameter' => 'session', 'path' => '/tickets'])], $this->read('helpdesk.yaml')['warnings']);

        $api = app(OpenApiReader::class)->read((string) json_encode([
            'openapi' => '3.0.0', 'info' => ['title' => 'x', 'version' => '1'], 'paths' => [],
            'components' => ['securitySchemes' => ['q' => ['type' => 'apiKey', 'in' => 'query', 'name' => 'key']]],
        ]));

        $this->assertSame('', $api['base_url']);
        $this->assertNull($api['auth']);
        $this->assertSame([__('imports.no_server'), __('imports.auth_not_supported')], $api['warnings']);
    }

    #[DataProvider('refusedFiles')]
    public function test_a_file_it_cannot_import_is_refused_with_the_reason(string $document, string $reason): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($reason);

        app(OpenApiReader::class)->read(str_starts_with($document, 'fixture:') ? (string) file_get_contents(base_path('tests/Fixtures/OpenApi/'.substr($document, 8))) : $document);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function refusedFiles(): array
    {
        return [
            'Swagger 2.0' => ['fixture:swagger-2.json', 'Swagger 2.0'],
            'a reference outside the file' => ['fixture:outside-reference.json', 'https://evil.example.com/schema.json'],
            'a reference to another file' => ['{"openapi": "3.0.0", "info": {"title": "x", "version": "1"}, "paths": {"/a": {"$ref": "./other.yaml"}}}', './other.yaml'],
            'not OpenAPI' => ['{"name": "package.json"}', 'OpenAPI 3.0 or 3.1'],
            'a list' => ['[1, 2]', 'OpenAPI 3.0 or 3.1'],
            'broken JSON' => ['{"openapi": ', 'couldn\'t be read'],
            'too large' => [str_repeat(' ', OpenApiReader::MAX_BYTES + 1), 'larger than'],
        ];
    }

    public function test_a_file_with_too_many_operations_is_refused(): void
    {
        $paths = [];
        foreach (range(1, OpenApiReader::MAX_OPERATIONS + 1) as $n) {
            $paths["/things/{$n}"] = ['get' => ['responses' => ['200' => ['description' => 'ok']]]];
        }

        $this->expectExceptionMessage((string) OpenApiReader::MAX_OPERATIONS);

        app(OpenApiReader::class)->read((string) json_encode(['openapi' => '3.0.0', 'info' => ['title' => 'x', 'version' => '1'], 'paths' => $paths]));
    }
}
