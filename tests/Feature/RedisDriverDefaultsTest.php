<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The cache, queue, and sessions move to Redis or Valkey when REDIS_HOST is
 * set, and stay in the database when it's unset or empty. Docker Compose
 * passes empty strings for settings left out of .env, so empty means unset.
 */
class RedisDriverDefaultsTest extends TestCase
{
    /**
     * @var list<string>
     */
    protected const VARIABLES = ['REDIS_HOST', 'CACHE_STORE', 'QUEUE_CONNECTION', 'SESSION_DRIVER', 'REDIS_QUEUE_BLOCK_FOR'];

    /**
     * @var array<string, string|false>
     */
    protected array $original = [];

    protected function setUp(): void
    {
        parent::setUp();

        foreach (self::VARIABLES as $name) {
            $this->original[$name] = getenv($name);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->original as $name => $value) {
            $this->setVariable($name, $value === false ? null : $value);
        }

        parent::tearDown();
    }

    /**
     * @param  array<string, string|null>  $environment
     * @param  array{cache: string, queue: string, session: string}  $expected
     */
    #[DataProvider('environments')]
    public function test_picks_the_drivers_from_the_environment(array $environment, array $expected): void
    {
        foreach (self::VARIABLES as $name) {
            $this->setVariable($name, $environment[$name] ?? null);
        }

        $this->assertSame($expected, [
            'cache' => $this->config('cache')['default'],
            'queue' => $this->config('queue')['default'],
            'session' => $this->config('session')['driver'],
        ]);
    }

    /**
     * @return array<string, array{array<string, string|null>, array{cache: string, queue: string, session: string}}>
     */
    public static function environments(): array
    {
        $database = ['cache' => 'database', 'queue' => 'database', 'session' => 'database'];
        $redis = ['cache' => 'redis', 'queue' => 'redis', 'session' => 'redis'];

        return [
            'no Redis host' => [[], $database],
            'an empty Redis host' => [['REDIS_HOST' => ''], $database],
            'a Redis host' => [['REDIS_HOST' => 'valkey'], $redis],
            'a Redis host with empty overrides' => [['REDIS_HOST' => 'valkey', 'CACHE_STORE' => '', 'QUEUE_CONNECTION' => '', 'SESSION_DRIVER' => ''], $redis],
            'a Redis host with the queue kept in the database' => [['REDIS_HOST' => 'valkey', 'QUEUE_CONNECTION' => 'database'], ['cache' => 'redis', 'queue' => 'database', 'session' => 'redis']],
            'overrides without a Redis host' => [['CACHE_STORE' => 'file', 'SESSION_DRIVER' => 'file'], ['cache' => 'file', 'queue' => 'database', 'session' => 'file']],
        ];
    }

    public function test_redis_workers_block_while_waiting_for_jobs(): void
    {
        $this->setVariable('REDIS_QUEUE_BLOCK_FOR', null);
        $this->assertSame(1.0, $this->config('queue')['connections']['redis']['block_for']);

        $this->setVariable('REDIS_QUEUE_BLOCK_FOR', '0.5');
        $this->assertSame(0.5, $this->config('queue')['connections']['redis']['block_for']);
    }

    /**
     * @return array<string, mixed>
     */
    protected function config(string $file): array
    {
        return require config_path("{$file}.php");
    }

    protected function setVariable(string $name, ?string $value): void
    {
        if ($value === null) {
            putenv($name);
            unset($_ENV[$name], $_SERVER[$name]);

            return;
        }

        putenv("{$name}={$value}");
        $_ENV[$name] = $value;
        $_SERVER[$name] = $value;
    }
}
