<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ErrorPagesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();

        Route::get('/error-page/{status}', fn (int $status) => abort($status));
    }

    public function test_an_unknown_address_shows_the_page_not_found_page(): void
    {
        $this->get('/no-such-page')
            ->assertNotFound()
            ->assertSee(__('errors.not_found.title'))
            ->assertSee(__('errors.go_to_the_dashboard'));
    }

    /**
     * @return array<string, array{int, string}>
     */
    public static function statuses(): array
    {
        return [
            'unauthorized' => [401, 'errors.unauthorized.title'],
            'payment required' => [402, 'errors.request_failed.title'],
            'forbidden' => [403, 'errors.forbidden.title'],
            'page expired' => [419, 'errors.page_expired.title'],
            'too many requests' => [429, 'errors.too_many_requests.title'],
            'another client error' => [418, 'errors.request_failed.title'],
            'server error' => [500, 'errors.server_error.title'],
            'maintenance' => [503, 'errors.maintenance.title'],
            'another server error' => [502, 'errors.server_error.title'],
        ];
    }

    #[DataProvider('statuses')]
    public function test_each_error_status_shows_the_app_styled_page(int $status, string $titleKey): void
    {
        $this->get("/error-page/{$status}")
            ->assertStatus($status)
            ->assertSee(__($titleKey))
            ->assertSee(__('errors.error_code', ['code' => $status]));
    }

    public function test_the_maintenance_page_does_not_link_to_the_dashboard(): void
    {
        $this->get('/error-page/503')
            ->assertSee(__('errors.try_again'))
            ->assertDontSee(__('errors.go_to_the_dashboard'));
    }
}
