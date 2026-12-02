<?php

namespace Tests\Feature\Support;

use App\Support\HostResolver;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class NetworkGuardTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();

        $this->app->instance(HostResolver::class, new class extends HostResolver
        {
            public function resolve(string $host): array
            {
                return match ($host) {
                    'api.example.com' => ['93.184.215.14'],
                    'v6.example.com' => ['2606:2800:220:1::14'],
                    default => [],
                };
            }
        });
    }

    public function test_a_guarded_request_connects_to_the_address_it_checked(): void
    {
        $pins = [];

        Http::fake(function (Request $request, array $options) use (&$pins) {
            $pins[] = $options['curl'][CURLOPT_RESOLVE];

            return Http::response('ok');
        });

        Http::guarded()->get('https://api.example.com/items');
        Http::guarded()->get('http://v6.example.com:8080/items');

        $this->assertSame([
            ['api.example.com:443:93.184.215.14'],
            ['v6.example.com:8080:[2606:2800:220:1::14]'],
        ], $pins);
    }
}
