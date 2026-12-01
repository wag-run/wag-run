<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class UserEmailTest extends TestCase
{
    use RefreshDatabase;

    public function test_an_email_is_stored_trimmed_and_lowercase_however_it_is_set(): void
    {
        $user = User::factory()->create(['email' => ' Ada@Example.COM ']);

        $this->assertSame('ada@example.com', $user->refresh()->email);

        $user->forceFill(['email' => 'ADA.L@Example.com'])->save();

        $this->assertDatabaseHas('users', ['id' => $user->id, 'email' => 'ada.l@example.com']);
    }

    public function test_accounts_are_found_by_email_however_it_is_typed(): void
    {
        $user = User::factory()->create(['email' => 'ada@example.com']);

        $this->assertTrue($user->is(User::query()->withEmail('  ADA@example.com ')->sole()));
        $this->assertFalse(User::query()->withEmail('ada@example.org')->exists());
    }
}
