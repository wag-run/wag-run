<?php

namespace Tests\Feature;

use Tests\TestCase;

class TabsComponentTest extends TestCase
{
    private const TABS = <<<'BLADE'
        <x-tabs :tabs="['overview' => 'Overview', 'members' => 'Members']" :selected="$selected" label="Organization">
            <x-tabs.panel name="overview">Usage numbers</x-tabs.panel>
            <x-tabs.panel name="members">Member list</x-tabs.panel>
        </x-tabs>
        BLADE;

    public function test_it_renders_a_tab_for_each_name_and_shows_only_the_selected_panel(): void
    {
        $view = $this->blade(self::TABS, ['selected' => 'members']);

        $view->assertSeeInOrder(['role="tablist"', 'aria-label="Organization"', 'Overview', 'Members'], escape: false)
            ->assertSee('data-tab="members"', escape: false)
            ->assertSee('Usage numbers')
            ->assertSee('Member list');

        $this->assertMatchesRegularExpression('/data-tab-panel="overview"[^>]*style="display: none"/', (string) $view);
        $this->assertDoesNotMatchRegularExpression('/data-tab-panel="members"[^>]*style="display: none"/', (string) $view);
        $this->assertMatchesRegularExpression('/data-tab="members"[^>]*aria-selected="true"/s', (string) $view);
    }

    public function test_the_first_tab_is_selected_when_none_or_an_unknown_one_is_given(): void
    {
        foreach ([null, 'nonsense'] as $selected) {
            $view = (string) $this->blade(self::TABS, ['selected' => $selected]);

            $this->assertDoesNotMatchRegularExpression('/data-tab-panel="overview"[^>]*style="display: none"/', $view);
            $this->assertMatchesRegularExpression('/data-tab-panel="members"[^>]*style="display: none"/', $view);
        }
    }

    public function test_a_tab_with_a_problem_is_marked_and_opens_over_the_selected_one(): void
    {
        $view = (string) $this->blade(<<<'BLADE'
            <x-tabs :tabs="['overview' => 'Overview', 'members' => 'Members']" selected="overview" :invalid="['members', 'unknown']">
                <x-tabs.panel name="overview">Usage numbers</x-tabs.panel>
                <x-tabs.panel name="members">Member list</x-tabs.panel>
            </x-tabs>
            BLADE);

        $this->assertMatchesRegularExpression('/data-tab="members".*?Members\s*<svg[^>]*text-red-500/s', $view);
        $this->assertDoesNotMatchRegularExpression('/data-tab="overview".*?Overview\s*<svg/s', $view);
        $this->assertStringContainsString('data-tabs-opens="members"', $view);
        $this->assertMatchesRegularExpression('/data-tab-panel="overview"[^>]*style="display: none"/', $view);
        $this->assertDoesNotMatchRegularExpression('/data-tab-panel="members"[^>]*style="display: none"/', $view);
    }

    public function test_a_single_tab_shows_its_panel_without_a_tab_list(): void
    {
        $view = $this->blade(<<<'BLADE'
            <x-tabs :tabs="['overview' => 'Overview']">
                <x-tabs.panel name="overview">Usage numbers</x-tabs.panel>
            </x-tabs>
            BLADE);

        $view->assertDontSee('role="tablist"', escape: false)->assertSee('Usage numbers');
    }
}
