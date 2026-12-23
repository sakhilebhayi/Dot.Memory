<?php

namespace Tests\Feature\Memory;

use App\Livewire\Memory\KnowledgeBrowser;
use App\Models\OpsIncident;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Owner, 2026-12-15: every search box looks like InfoDot's header search. Memory does not carry dot-ui, so the layout
 * holds a copy of dot-ui 0.7.1's pill (.dot-search-pill); every search input in a view must use it.
 */
class SearchPillTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_layout_draws_the_pill_with_dot_ui_values(): void
    {
        $layout = (string) file_get_contents(resource_path('views/layouts/app.blade.php'));

        $this->assertMatchesRegularExpression('/\.dot-input\.dot-search-pill \{[^}]*height:44px;[^}]*border-radius:999px;[^}]*background:#f6f4ee;[^}]*color:#1b2124;/', $layout);
        $this->assertMatchesRegularExpression('/\.dot-input\.dot-search-pill:focus[^{]*\{[^}]*outline:2px solid #f0bc2e;/', $layout);
        // dot-ui 0.7.1: the 1px edge is ink at 55%, so the outline reaches 3:1 on a light page.
        $this->assertStringContainsString('0 0 0 1px rgba(27,33,36,0.55)', $layout);
    }

    public function test_the_knowledge_search_is_the_pill_and_still_searches(): void
    {
        $this->actingAs(User::factory()->withPersonalTeam()->create());
        OpsIncident::factory()->create(['component' => 'telemetry_ingestion', 'platform' => 'dot-mines', 'status' => 'resolved']);

        Livewire::test(KnowledgeBrowser::class)
            ->assertSeeHtml('class="dot-input dot-search-pill"')
            ->set('search', 'machine data')
            ->assertSee('Machine data stopped arriving on Dot.Mines');
    }

    public function test_no_view_writes_a_search_input_that_is_not_the_pill(): void
    {
        $plain = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(resource_path('views'))) as $file) {
            if (! str_ends_with($file->getPathname(), '.blade.php')) {
                continue;
            }
            preg_match_all('/<input\b[^>]*>/s', (string) file_get_contents($file->getPathname()), $inputs);
            foreach ($inputs[0] as $input) {
                if (preg_match('/type="search"/', $input) === 1 && ! str_contains($input, 'dot-search-pill')) {
                    $plain[] = $file->getFilename();
                }
            }
        }

        $this->assertSame([], $plain, 'a search box that is not the pill: add the dot-search-pill class');
    }
}
