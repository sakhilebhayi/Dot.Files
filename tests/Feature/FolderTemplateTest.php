<?php

namespace Tests\Feature;

use App\Http\Livewire\FileBrowser;
use App\Models\Folder;
use App\Models\Obj;
use App\Models\Team;
use App\Models\User;
use App\Services\FolderTree;
use App\Support\FolderTemplates;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Connected template library: the business records folder tree, offered from an InfoDot process step or the first-run
 * screen, made only on the click, safe to make twice, and only ever inside one company's live folder.
 */
class FolderTemplateTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private Team $acme;

    private Obj $root;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        config(['scout.driver' => 'collection']);
        $this->owner = User::factory()->withPersonalTeam()->create(['email' => 'owner@acme.test']);
        $this->acme = Team::forceCreate(['user_id' => $this->owner->id, 'name' => 'Acme', 'personal_team' => false, 'infodot_team_uuid' => (string) Str::uuid()]);
        $this->owner->switchTeam($this->acme);
        $this->root = $this->rootOf($this->acme);
    }

    private function rootOf(Team $team): Obj
    {
        return Obj::withoutGlobalScopes()->where('team_id', $team->id)->whereNull('parent_id')->firstOrFail();
    }

    private function folder(Team $team, string $name, ?Obj $parent = null): Obj
    {
        $object = $team->objects()->make(['parent_id' => ($parent ?? $this->rootOf($team))->id]);
        $object->objectable()->associate($team->folders()->create(['name' => $name]));
        $object->save();

        return $object;
    }

    /** @return list<string> "Parent / Child" paths of the live folders under a parent, sorted */
    private function paths(Team $team, Obj $under): array
    {
        $out = [];
        $walk = function (Obj $parent, string $prefix) use (&$walk, &$out, $team): void {
            $children = Obj::withoutGlobalScopes()->where('team_id', $team->id)->where('parent_id', $parent->id)
                ->where('objectable_type', 'folder')->whereNull('trashed_at')->get();
            foreach ($children as $child) {
                $path = ltrim($prefix.' / '.Folder::withoutGlobalScopes()->findOrFail($child->objectable_id)->name, ' /');
                $out[] = $path;
                $walk($child, $path);
            }
        };
        $walk($under, '');
        sort($out);

        return $out;
    }

    private function browser(?Obj $at = null, array $query = [])
    {
        $this->actingAs($this->owner);

        return Livewire::withQueryParams($query)->test(FileBrowser::class, ['object' => $at ?? $this->root, 'ancestors' => collect()]);
    }

    public function test_the_template_carries_the_standard_and_counts_its_folders(): void
    {
        $template = FolderTemplates::find('business-records');

        $this->assertSame(FolderTemplates::STANDARD, array_keys($template['standard']));
        $this->assertSame('ZA', $template['standard']['jurisdiction']);
        $this->assertSame(['setting-up-business-records-and-a-filing-system'], $template['standard']['processes']);
        $this->assertSame(['start'], $template['standard']['stages']);
        $this->assertFalse($template['standard']['sample_data'], 'empty folders hold no example data');
        $this->assertSame(16, $template['count']);
        $this->assertNull(FolderTemplates::find('nope'));
        $this->assertNull(FolderTemplates::find(null));
    }

    public function test_a_link_offers_the_tree_and_makes_nothing_until_the_click(): void
    {
        $before = Obj::withoutGlobalScopes()->count();

        $this->browser(query: ['template' => 'business-records'])
            ->assertSet('folderTemplate', 'business-records')
            ->assertSet('isFirstRun', false)
            ->assertSee('Set up the business records folders')
            ->assertSee('Make these 16 folders')
            ->assertSee('PAYE and UIF')
            ->assertSee('A starting point, not legal advice.');

        $this->assertSame($before, Obj::withoutGlobalScopes()->count(), 'opening the link made nothing');
    }

    public function test_an_unknown_template_offers_nothing(): void
    {
        $this->browser(query: ['template' => 'nope'])->assertSet('folderTemplate', '')->assertDontSee('Make these');
    }

    public function test_the_click_makes_the_whole_tree_inside_the_open_folder(): void
    {
        $this->browser(query: ['template' => 'business-records'])
            ->call('makeFolderTemplate')
            ->assertSet('folderTemplate', '')
            ->assertSee('Added 16 folders.');

        $paths = $this->paths($this->acme, $this->root);
        $this->assertCount(16, $paths);
        $this->assertContains('Tax / PAYE and UIF', $paths);
        $this->assertContains('Company and legal / Insurance', $paths);
        $this->assertContains('Procedures and policies', $paths);
        $this->assertTrue(Obj::matching('paye')->exists(), 'the new folders are found by search');
    }

    public function test_making_it_twice_or_over_a_started_tree_adds_only_what_is_missing(): void
    {
        $tax = $this->folder($this->acme, 'tax');
        $this->folder($this->acme, 'VAT', $tax);
        $this->folder($this->acme, 'Old returns', $tax);

        $this->browser(query: ['template' => 'business-records'])->call('makeFolderTemplate')
            ->assertSee('Added 14 folders. 2 were already here and were kept as they are.');

        $paths = $this->paths($this->acme, $this->root);
        $this->assertContains('tax / Old returns', $paths, 'what the company made itself is left alone');
        $this->assertContains('tax / VAT', $paths);
        $this->assertNotContains('Tax / VAT', $paths, 'the same name in another case is the same folder');
        $this->assertCount(17, $paths);

        $this->browser()->call('offerFolderTemplate', 'business-records')->call('makeFolderTemplate')
            ->assertSee('All 16 folders were already here, so nothing was added.');
        $this->assertCount(17, $this->paths($this->acme, $this->root));
    }

    public function test_a_folder_in_the_trash_is_not_reused_or_brought_back(): void
    {
        $this->folder($this->acme, 'Money')->trash($this->owner->id);

        $this->browser(query: ['template' => 'business-records'])->call('makeFolderTemplate');

        $this->assertContains('Money / Bank statements', $this->paths($this->acme, $this->root));
        $this->assertSame(1, Obj::withoutGlobalScopes()->where('team_id', $this->acme->id)->whereNotNull('trashed_at')->count(), 'the trashed one stays in the trash');
    }

    public function test_nothing_is_made_inside_a_folder_in_the_trash(): void
    {
        $old = $this->folder($this->acme, 'Old');
        $component = $this->browser($old, ['template' => 'business-records']);
        $old->trash($this->owner->id);

        $component->call('makeFolderTemplate')->assertHasErrors('upload');
        $this->assertSame([], $this->paths($this->acme, $old));
    }

    public function test_another_company_is_untouched(): void
    {
        $other = Team::forceCreate(['user_id' => $this->owner->id, 'name' => 'Other', 'personal_team' => false, 'infodot_team_uuid' => (string) Str::uuid()]);
        $this->folder($other, 'Tax');

        $this->browser(query: ['template' => 'business-records'])->call('makeFolderTemplate');

        $this->assertSame(['Tax'], $this->paths($other, $this->rootOf($other)));
        $this->assertCount(16, $this->paths($this->acme, $this->root));
    }

    public function test_the_first_run_screen_offers_the_tree(): void
    {
        $this->browser()
            ->assertSet('isFirstRun', true)
            ->assertSee('Set up the business records folders')
            ->call('offerFolderTemplate', 'business-records')
            ->assertSet('isFirstRun', false)
            ->assertSee('Make these 16 folders')
            ->call('dismissFolderTemplate')
            ->assertSet('folderTemplate', '');

        $this->browser()->call('offerFolderTemplate', 'nope')->assertSet('folderTemplate', '');
    }

    public function test_the_link_says_when_the_folders_are_already_here(): void
    {
        $this->browser(query: ['template' => 'business-records'])->call('makeFolderTemplate');

        $this->browser(query: ['template' => 'business-records'])
            ->assertSee('All 16 folders are already here')
            ->assertDontSee('Make these 16 folders')
            ->assertSee('Close');
    }

    public function test_the_link_offers_only_the_missing_folders_over_a_started_tree(): void
    {
        $tax = $this->folder($this->acme, 'Tax');
        $this->folder($this->acme, 'VAT', $tax);
        $before = Obj::withoutGlobalScopes()->count();

        $this->browser(query: ['template' => 'business-records'])
            ->assertSee('Add the 14 missing folders')
            ->assertDontSee('Make these 16 folders');

        $this->assertSame($before, Obj::withoutGlobalScopes()->count(), 'counting what is missing makes nothing');
    }

    public function test_a_folder_row_counts_folders_and_documents_apart(): void
    {
        $money = $this->folder($this->acme, 'Money');
        $this->folder($this->acme, 'Bank statements', $money);
        $this->folder($this->acme, 'Invoices', $money);
        $object = $this->acme->objects()->make(['parent_id' => $money->id]);
        $object->objectable()->associate($this->acme->files()->create(['name' => 'March.pdf', 'size' => 10, 'path' => 'files/march.pdf']));
        $object->save();
        $this->folder($this->acme, 'Empty one');

        $this->browser()
            ->assertSee('Folder, 2 folders, 1 document')
            ->assertSee('Folder, empty')
            ->assertDontSee('3 records');
    }

    public function test_the_service_counts_what_is_missing_without_making_anything(): void
    {
        $this->folder($this->acme, 'A');
        $before = Obj::withoutGlobalScopes()->count();

        $missing = app(FolderTree::class)->missing($this->acme, $this->root, [['name' => 'a', 'children' => ['B']], ['name' => 'C', 'children' => ['D']]]);

        $this->assertSame(3, $missing);
        $this->assertSame($before, Obj::withoutGlobalScopes()->count());
    }

    public function test_the_service_runs_in_one_transaction_and_reports_counts(): void
    {
        $made = app(FolderTree::class)->make($this->acme, $this->root, [['name' => 'A', 'children' => ['B', 'b']]]);

        $this->assertSame(['created' => 2, 'reused' => 1], $made, 'a repeated child name is one folder');
        $this->assertSame(['A', 'A / B'], $this->paths($this->acme, $this->root));
    }
}
