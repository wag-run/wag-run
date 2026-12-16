<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use RuntimeException;
use Tests\TestCase;

class ErrorPagesTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_page_load_that_fails_shows_the_plain_error_page(): void
    {
        $this->actingAs(User::factory()->create())
            ->get('/w/no-such-workspace')
            ->assertNotFound()
            ->assertSee(__('errors.not_found.title'))
            ->assertHeaderMissing('X-Inertia');
    }

    public function test_a_visit_that_fails_shows_the_error_page_in_place_of_the_page(): void
    {
        $this->actingAs(User::factory()->create())
            ->withHeaders(['X-Inertia' => 'true'])
            ->get('/w/no-such-workspace')
            ->assertNotFound()
            ->assertHeader('X-Inertia')
            ->assertJsonPath('component', 'errors/error')
            ->assertJsonPath('props.title', __('errors.not_found.title'))
            ->assertJsonPath('props.retry', null);
    }

    public function test_a_server_error_offers_to_try_again_and_leaves_debugging_to_laravel(): void
    {
        Route::get('/_test/fails', fn () => throw new RuntimeException('Boom'))->middleware('web');

        config(['app.debug' => false]);
        $this->withHeaders(['X-Inertia' => 'true', 'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request())]);

        $this
            ->get('/_test/fails')
            ->assertServerError()
            ->assertJsonPath('component', 'errors/error')
            ->assertJsonPath('props.code', 500)
            ->assertJsonPath('props.retry', __('errors.try_again'));

        config(['app.debug' => true]);

        $this->get('/_test/fails')->assertServerError()->assertHeaderMissing('X-Inertia');
    }
}
