<?php

namespace Tests\Feature\Platform;

use App\Models\User;
use App\Security\Roles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\SeedsReference;
use Tests\TestCase;

/**
 * S5 1.5 and 1.8 (goods received and the packing list on the phone) and the 2026-11-23 meeting
 * (computer, Android, iOS): the system installs on a phone's home screen as a web app.
 */
class InstallableAppTest extends TestCase
{
    use RefreshDatabase, SeedsReference;

    public function test_the_manifest_names_the_app_and_its_icons_exist(): void
    {
        $manifest = json_decode((string) file_get_contents(public_path('manifest.webmanifest')), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(['MASDAR', 'standalone', '/'], [$manifest['name'], $manifest['display'], $manifest['start_url']]);
        $sizes = [];
        foreach ($manifest['icons'] as $icon) {
            $this->assertFileExists(public_path(ltrim($icon['src'], '/')));
            [$w, $h] = getimagesize(public_path(ltrim($icon['src'], '/')));
            $this->assertSame($icon['sizes'], "{$w}x{$h}");
            $sizes[] = $icon['sizes'].($icon['purpose'] ?? '');
        }
        $this->assertContains('192x192', $sizes, 'Android needs a 192 icon');
        $this->assertContains('512x512maskable', $sizes);
        $this->assertFileExists(public_path('images/icons/apple-touch-icon.png'), 'iOS takes its own icon');
    }

    public function test_every_shell_links_the_manifest_and_registers_the_service_worker(): void
    {
        $manager = User::factory()->create(['locale' => 'en'])->assignRole(Roles::MANAGER);
        foreach ([$this->get(route('login')), $this->actingAs($manager)->get(route('dashboard'))] as $page) {
            $page->assertOk()->assertSee('<link rel="manifest" href="/manifest.webmanifest">', false)
                ->assertSee('apple-touch-icon', false)->assertSee("navigator.serviceWorker.register('/sw.js')", false);
        }
    }

    public function test_the_service_worker_keeps_only_the_offline_page(): void
    {
        $sw = (string) file_get_contents(public_path('sw.js'));
        $this->assertStringContainsString("const OFFLINE = '/offline.html';", $sw);
        $this->assertSame(1, substr_count($sw, 'cache.add('), 'nothing but the offline page is cached: no stale or private pages on a phone');
        $this->assertStringNotContainsString('cache.put(', $sw);
        $offline = (string) file_get_contents(public_path('offline.html'));
        $this->assertStringContainsString('You are offline.', $offline);
        $this->assertStringContainsString('أنت غير متصل بالإنترنت.', $offline);
        $this->assertStringContainsString('您已离线。', $offline);
    }
}
