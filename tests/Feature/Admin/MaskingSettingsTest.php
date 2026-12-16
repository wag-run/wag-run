<?php

namespace Tests\Feature\Admin;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class MaskingSettingsTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_masking_tab_shows_the_built_in_names_to_org_admins_only(): void
    {
        $this->actingAs(User::factory()->orgAdmin()->create())->get(route('admin.masking'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('admin/masking')
                ->where('builtIn.names', fn ($names) => collect($names)->contains('Proxy-Authorization')
                    && collect($names)->contains('client_secret') && collect($names)->contains('*_token'))
                ->where('builtIn.value_patterns', fn ($patterns) => collect($patterns)->contains(fn ($pattern) => str_contains($pattern, 'X-Amz-Signature')))
                ->has('sensitiveKeys', 0));

        $this->actingAs(User::factory()->orgMember()->create())->get(route('admin.masking'))->assertForbidden();
    }

    public function test_org_admin_adds_and_removes_names_which_save_right_away(): void
    {
        $admin = User::factory()->orgAdmin()->create();

        $this->actingAs($admin)->post(route('admin.masking.store'), ['newSensitiveKey' => 'X-Tenant-Key'])->assertSessionHasNoErrors();
        $this->actingAs($admin)->post(route('admin.masking.store'), ['newSensitiveKey' => '*_license'])->assertSessionHasNoErrors();

        $this->assertSame(['X-Tenant-Key', '*_license'], $this->organization()->sensitive_keys);
        $this->assertDatabaseHas('audit_logs', ['action' => 'organization.settings_updated']);

        $this->actingAs($admin)->post(route('admin.masking.store'), ['newSensitiveKey' => 'x_tenant_key'])
            ->assertSessionHasErrors(['newSensitiveKey' => __('admin.masking.name_already_listed')]);
        $this->actingAs($admin)->post(route('admin.masking.store'), ['newSensitiveKey' => 'no spaces/or (regex)'])
            ->assertSessionHasErrors(['newSensitiveKey' => __('admin.masking.name_invalid')]);
        $this->actingAs($admin)->delete(route('admin.masking.destroy', 0))->assertSessionHasNoErrors();

        $this->assertSame(['*_license'], $this->organization()->sensitive_keys);
        $this->actingAs($admin)->get(route('admin.masking'))->assertInertia(fn (Assert $page) => $page
            ->where('sensitiveKeys.0.name', '*_license')
            ->has('sensitiveKeys', 1));
    }

    public function test_members_cannot_change_the_names(): void
    {
        User::factory()->orgAdmin()->create();
        $member = User::factory()->orgMember()->create();

        $this->actingAs($member)->post(route('admin.masking.store'), ['newSensitiveKey' => 'X-Tenant-Key'])->assertForbidden();

        $this->assertSame([], $this->organization()->sensitive_keys);
    }
}
