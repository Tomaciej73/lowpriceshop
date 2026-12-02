<?php

namespace Tests\Feature\View;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The sidebar footer shows only the version, linked to the status page.
 */
class SidebarFooterTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_links_the_version_to_the_status_page(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        $html = (string) $this->view('components.sidebar-footer', ['content' => 'v1.2.3']);

        $this->assertStringContainsString('href="'.\App\Filament\Pages\StatusPage::getUrl().'"', $html);
        $this->assertStringContainsString('v1.2.3', $html);
        $this->assertStringNotContainsString('pb-health', $html);
    }

    public function test_regular_users_see_the_version_without_an_admin_status_link(): void
    {
        $this->actingAs(User::factory()->create());
        $html = (string) $this->view('components.sidebar-footer', ['content' => 'v1.2.3']);

        $this->assertStringContainsString('v1.2.3', $html);
        $this->assertStringNotContainsString('href=', $html);
    }
}
