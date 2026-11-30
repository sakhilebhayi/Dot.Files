<?php

namespace Tests\Feature;

use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * EA-5: the settings pages sit on the ledger's tokens in both themes (no hard-coded light colours, no tokens from an
 * earlier theme), an InfoDot company's people come from InfoDot, and the legal pages are set as documents.
 */
class SettingsExperienceTest extends TestCase
{
    use RefreshDatabase;

    public function test_settings_views_use_only_the_ledger_tokens(): void
    {
        $views = array_merge(
            glob(resource_path('views/profile/*.blade.php')),
            glob(resource_path('views/teams/*.blade.php')),
            glob(resource_path('views/api/*.blade.php')),
            array_map(fn ($c) => resource_path("views/vendor/jetstream/components/$c.blade.php"), ['action-section', 'form-section', 'section-title', 'section-border', 'button', 'secondary-button', 'input', 'label', 'action-message', 'dialog-modal', 'confirmation-modal']),
        );

        foreach ($views as $view) {
            $html = (string) file_get_contents($view);
            $this->assertDoesNotMatchRegularExpression('/\b(text-gray-(5|6|7|8|9)00|bg-white|bg-gray-(50|100)|border-gray-(200|300)|text-green-(400|500)|text-red-500|text-amber-600)\b/', $html, basename($view).' uses a light-only colour');
            $this->assertStringNotContainsString('--gold', $html, basename($view).' uses a token from an earlier theme');
            $this->assertStringNotContainsString('uppercase tracking-widest', $html, basename($view).' sets tracked capitals');
        }
    }

    public function test_an_infodot_company_adds_people_through_infodot_only(): void
    {
        $owner = User::factory()->withPersonalTeam()->create();
        $linked = Team::forceCreate(['user_id' => $owner->id, 'name' => 'Linked', 'personal_team' => false, 'infodot_team_uuid' => (string) Str::uuid()]);
        $local = Team::forceCreate(['user_id' => $owner->id, 'name' => 'Local', 'personal_team' => false]);

        $this->assertFalse(Gate::forUser($owner)->check('addTeamMember', $linked));
        $this->assertTrue(Gate::forUser($owner)->check('addTeamMember', $local));

        $owner->switchTeam($linked);
        $this->actingAs($owner)->get(route('teams.show', $linked))->assertOk()
            ->assertSee('This company is managed in InfoDot.')
            ->assertDontSee('Add Team Member');

        $owner->switchTeam($local);
        $this->actingAs($owner)->get(route('teams.show', $local))->assertOk()->assertSee('Add Team Member');
    }

    public function test_the_legal_pages_are_set_as_documents(): void
    {
        foreach (['/privacy-policy', '/terms-of-service', '/cookies'] as $path) {
            $html = $this->get($path)->assertOk()->getContent();
            $this->assertStringContainsString('fx-legal', $html);
            // The typography plugin is not installed, so `prose` styled nothing.
            $this->assertStringNotContainsString('prose prose-headings', $html);
        }
    }
}
