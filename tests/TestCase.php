<?php

namespace Tests;

use App\Models\Organization;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Laravel\Fortify\Features;

abstract class TestCase extends BaseTestCase
{
    /**
     * One RSA key pair per test process, for Passport.
     *
     * @var array{private: string, public: string}|null
     */
    private static ?array $passportKeys = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->usePassportKeysInMemory();
    }

    /**
     * Gives Passport a key pair in config, so no test reads or writes
     * storage/oauth-*.key. A test writing them with passport:keys while
     * another process in a parallel run read them made API tests fail now and then.
     */
    private function usePassportKeysInMemory(): void
    {
        if (self::$passportKeys === null) {
            $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
            openssl_pkey_export($key, $private);

            self::$passportKeys = ['private' => $private, 'public' => openssl_pkey_get_details($key)['key']];
        }

        config(['passport.private_key' => self::$passportKeys['private'], 'passport.public_key' => self::$passportKeys['public']]);
    }

    /**
     * Acts as the user the way signing in does for the session check in the
     * web middleware (AuthenticateSession): signing in stores the user's
     * password in the session, so a session that began as someone else, or
     * under another guard, doesn't sign the new user out.
     *
     * @param  string|null  $guard
     */
    public function actingAs(Authenticatable $user, $guard = null): static
    {
        if ($this->app->bound('session.store')) {
            $this->app['session.store']->forget(['password_hash_web', 'password_hash_api']);
        }

        $this->app['auth']->shouldUse($guard ?? 'web');

        return parent::actingAs($user, $guard);
    }

    protected function skipUnlessFortifyHas(string $feature, ?string $message = null): void
    {
        if (! Features::enabled($feature)) {
            $this->markTestSkipped($message ?? "Fortify feature [{$feature}] is not enabled.");
        }
    }

    /**
     * The organization the factories put users and workspaces in: the first
     * one, created if there's none yet. Tests use it where there's no signed-in
     * user for {@see Organization::current()} to work from.
     */
    protected function organization(): Organization
    {
        return Organization::query()->oldest('id')->first() ?? Organization::factory()->create();
    }

    /**
     * A fixed UUID for an authentication setting a test names, so a test can
     * create the setting and refer to it from a node by the same name.
     */
    protected function settingId(string $name): string
    {
        $hash = md5('setting:'.$name);

        return sprintf('%s-%s-7%s-8%s-%s', substr($hash, 0, 8), substr($hash, 8, 4), substr($hash, 13, 3), substr($hash, 17, 3), substr($hash, 20, 12));
    }
}
