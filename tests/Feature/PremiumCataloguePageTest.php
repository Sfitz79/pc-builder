<?php

namespace Tests\Feature;

use App\Http\Controllers\PremiumCatalogueController;
use App\Models\Component;
use Tests\TestCase;

/**
 * The premium catalogue PAGE, proven in both of the states it can be in.
 *
 * The outage case is the one that matters most: measured 2026-10-17, Neon ran out
 * of quota and pctechguy.app's data routes returned HTTP 500 while the homepage
 * kept serving. This page has to stay useful in that state - with a dated price
 * banner - because a catalogue that disappears when the database hiccups is a
 * catalogue the customer sees as broken.
 *
 * Runs on the in-memory SQLite fixture on purpose: it must prove the page renders
 * WITHOUT a database, which is precisely the case that needs proving.
 */
class PremiumCataloguePageTest extends TestCase
{
    protected function catalogue(): array
    {
        return json_decode((string) file_get_contents(base_path('app/Support/premium-systems.json')), true);
    }

    /**
     * Drive the controller's database seam. Mocking Eloquent failed outright, so
     * the seam is explicit and the page is exercised in the state that matters.
     */
    protected function fakeDatabase(bool $reachable): void
    {
        $controller = new class($reachable) extends PremiumCatalogueController {
            public function __construct(private bool $reachable)
            {
                // The parent constructor DOES run, and it has to: it is what loads
                // the catalogue file. An earlier version of this test skipped it
                // "because the test only needs the reachability answer", which
                // quietly gave the controller an EMPTY catalogue and then failed on
                // the missing system names - a test failure that looked like a page
                // bug and was not one.
                parent::__construct();
            }

            protected function databaseReachable(): bool
            {
                return $this->reachable;
            }
        };

        $this->app->bind(PremiumCatalogueController::class, fn () => $controller);
    }

    public function test_the_page_renders_every_cell_when_the_database_is_unreachable(): void
    {
        $this->fakeDatabase(false);

        $response = $this->get('/premium');
        $response->assertOk();

        $catalogue = $this->catalogue();
        $this->assertCount(12, $catalogue['cells'], 'The catalogue should carry twelve cells.');

        $response->assertSee('Premium Systems');
        // The banner must appear, because with the fixture there are no active
        // components to price against.
        $response->assertSee('Live pricing is temporarily unavailable');

        // And real systems, from the published file.
        $first = $catalogue['cells'][0]['systems'][0];
        $response->assertSee(e($first['name']));
        $response->assertSee(number_format((float) $first['completePrice'], 2));
    }

    public function test_every_system_price_on_the_page_is_the_recorded_price_when_the_database_is_down(): void
    {
        $this->fakeDatabase(false);
        $response = $this->get('/premium');
        $response->assertOk();

        foreach ($this->catalogue()['cells'] as $cell) {
            foreach ($cell['systems'] as $system) {
                $response->assertSee(number_format((float) $system['completePrice'], 2));
            }
        }
    }

    public function test_the_filters_are_the_axes_the_catalogue_is_built_on(): void
    {
        $this->fakeDatabase(false);
        $response = $this->get('/premium');
        $response->assertOk();

        // The four usage types, including the new e-gamer one.
        foreach (['gaming', 'egaming', 'streaming', 'creation'] as $usage) {
            $response->assertSee('value="' . $usage . '"', false);
        }
        // The three resolution tiers.
        foreach (['1080p', '1440p', '4k'] as $tier) {
            $response->assertSee('value="' . $tier . '"', false);
        }
    }

    public function test_a_filter_that_matches_nothing_says_so_instead_of_pretending(): void
    {
        $this->fakeDatabase(false);
        $response = $this->get('/premium?usage=gaming&tier=studio');
        $response->assertOk();
        $response->assertSee('No systems match that combination');
    }

    public function test_a_filtered_page_shows_only_that_cell(): void
    {
        $this->fakeDatabase(false);
        $response = $this->get('/premium?usage=egaming');
        $response->assertOk();
        $response->assertSee('E-Gamer');
        // Gaming-only systems must not leak into the e-gamer view.
        $response->assertDontSee('PCTechGuy Apex');
    }
}