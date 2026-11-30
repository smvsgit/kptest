<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\MediaFile;
use App\Models\ScheduledReport;
use App\Models\ScheduledReportRun;
use App\Models\SystemSetting;
use App\Models\User;
use App\Services\SearchFallbackService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The 18 November 2026 recheck raised six issues (N01–N06) and left three of
 * the October defects part-done. The 24 November consolidated review did not
 * carry them forward, so they sat open until a user walked into one of them
 * on 28 November. These are the ones that were still real on 30 November:
 *
 *   N03  the upload tray covers Apply and Publish
 *   N04  "Showing 1–24 of 24tal files"
 *   N05  Disabled and Inactive read the same
 *   B01  a 0-byte asset from before the upload guard is still "active"
 *   B05  a Hindi spelling returns nothing, because nobody had listed it
 *   B06  old failed report runs print raw SQL on screen
 *   B09  the header clips on a phone
 *
 * (N01, N02 and N06 were closed in v19.13 and v19.24; B08 in v19.16.)
 */
class RecheckFollowUpTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $role = 'super-admin'): User
    {
        $department = Department::firstOrCreate(['name' => 'Audio Video'], ['is_active' => true, 'is_system' => false]);

        return User::factory()->create(['role' => $role, 'department_id' => $department->id, 'status' => 'active']);
    }

    // ----------------------------------------------- N04: the eaten placeholder

    /**
     * ":to" was being substituted before ":total", so the longer name was
     * half-eaten and the footer read "of 24tal files". Laravel's own
     * translator sorts by length for exactly this reason; the frontend copy of
     * it did not.
     */
    public function test_the_frontend_fills_the_longest_placeholder_first(): void
    {
        $i18n = (string) file_get_contents(base_path('resources/js/i18n.ts'));

        $this->assertStringContainsString('.sort(([a], [b]) => b.length - a.length)', $i18n,
            'Placeholders must be filled longest-name-first, or one eats another.');
    }

    /** The string that exposed it is still built from both names. */
    public function test_the_pagination_line_still_uses_both_names(): void
    {
        $ui = require base_path('lang/en/ui.php');
        $line = $ui['browse']['showing_range'];

        $this->assertStringContainsString(':to', $line);
        $this->assertStringContainsString(':total', $line);
        $this->assertStringNotContainsString(':total files', str_replace(':total', 'X', $line),
            'Sanity: :total must still be a placeholder, not literal text.');
    }

    // --------------------------------------------- N05: two statuses, two words

    public function test_disabled_and_inactive_do_not_read_the_same(): void
    {
        foreach (['en', 'gu'] as $locale) {
            $ui = require base_path("lang/{$locale}/ui.php");
            $this->assertArrayHasKey('disabled', $ui['status'], "status.disabled missing in {$locale}");
            $this->assertNotSame($ui['status']['disabled'], $ui['status']['inactive'],
                "Disabled and Inactive read identically in {$locale}.");
        }
    }

    public function test_the_access_panel_asks_for_the_disabled_label(): void
    {
        $panel = (string) file_get_contents(base_path('resources/js/Components/panels/AccessPanel.tsx'));

        $this->assertStringContainsString('value="disabled">{t(\'status.disabled\')}', $panel,
            'The Disabled option was wired to the Inactive label.');
    }

    // ------------------------------------------- N03: the tray reserves its room

    public function test_the_upload_tray_reserves_the_space_it_covers(): void
    {
        $tray = (string) file_get_contents(base_path('resources/js/Components/media/FolderUploadTray.tsx'));
        $css = (string) file_get_contents(base_path('resources/css/app.css'));

        $this->assertStringContainsString('--tray-reserve', $tray, 'The tray must measure itself.');
        $this->assertStringContainsString('has-upload-tray', $css, 'The page must keep room for it.');
        $this->assertStringContainsString('var(--tray-reserve', $css);
    }

    // ------------------------------------------------ B09: the header on a phone

    public function test_the_header_wraps_instead_of_clipping_on_a_phone(): void
    {
        $css = (string) file_get_contents(base_path('resources/css/app.css'));

        // There is more than one 760px block in this stylesheet, so find the
        // one that actually styles the header.
        $at = strpos($css, '.header{flex-wrap:wrap');
        $this->assertNotFalse($at, 'At phone width the header must wrap.');

        $opens = strrpos(substr($css, 0, $at), '@media(');
        $this->assertNotFalse($opens, 'That rule must sit inside a media query.');
        $block = substr($css, $opens, ($at - $opens) + 1200);

        $this->assertStringContainsString('max-width:760px', substr($block, 0, 40),
            'The header rule belongs to the phone-width block.');
        $this->assertStringContainsString('flex-wrap:wrap', $block,
            'At phone width the header must wrap, not push its controls off screen.');
        $this->assertStringContainsString('grid-template-rows:auto 1fr', $block,
            'And its grid row must grow with it, or the second line lands on top of the page.');
    }

    // --------------------------------------- B06: a failed run says what it may

    public function test_an_old_failed_run_does_not_print_raw_sql(): void
    {
        $admin = $this->user();
        $report = ScheduledReport::create([
            'name' => 'Access review', 'report_type' => 'access', 'frequency' => 'weekly',
            'format' => 'csv', 'recipient_user_id' => $admin->id, 'is_active' => true,
            'created_by' => $admin->id,
        ]);
        $run = ScheduledReportRun::create([
            'scheduled_report_id' => $report->id, 'status' => 'failed', 'row_count' => 0,
            'error' => 'SQLSTATE[42S22]: Column not found: 1054 Unknown column '
                .'"media_files.owner" in (select * from `media_access_requests` where ...)',
            'started_at' => now()->subMinute(), 'finished_at' => now(),
        ]);

        $response = $this->actingAs($admin)->getJson('/scheduled-reports')->assertOk();
        $shown = (string) $response->json('reports.0.runs.0.error');

        $this->assertStringNotContainsString('SQLSTATE', $shown);
        $this->assertStringNotContainsString('media_access_requests', $shown);
        $this->assertStringContainsString('run-'.$run->id, $shown, 'It should still be traceable.');
        // The evidence itself is untouched in the database.
        $this->assertStringContainsString('SQLSTATE', (string) $run->fresh()->error);
    }

    public function test_a_plain_failure_message_is_left_alone(): void
    {
        $admin = $this->user();
        $report = ScheduledReport::create([
            'name' => 'Access review', 'report_type' => 'access', 'frequency' => 'weekly',
            'format' => 'csv', 'recipient_user_id' => $admin->id, 'is_active' => true,
            'created_by' => $admin->id,
        ]);
        ScheduledReportRun::create([
            'scheduled_report_id' => $report->id, 'status' => 'failed', 'row_count' => 0,
            'error' => 'The recipient has no email address.',
            'started_at' => now()->subMinute(), 'finished_at' => now(),
        ]);

        $shown = (string) $this->actingAs($admin)->getJson('/scheduled-reports')
            ->assertOk()->json('reports.0.runs.0.error');

        $this->assertSame('The recipient has no email address.', $shown);
    }

    // ------------------------------------------- B01: an asset with no bytes

    public function test_a_zero_byte_asset_is_no_longer_called_ready(): void
    {
        $department = Department::firstOrCreate(['name' => 'Audio Video'], ['is_active' => true, 'is_system' => false]);
        $empty = MediaFile::create([
            'name' => 'legacy-empty.png', 'type' => 'image', 'size' => 0,
            'department_id' => $department->id, 'access_policy' => 'public',
            'processing_status' => 'ready',
        ]);
        $real = MediaFile::create([
            'name' => 'real.png', 'type' => 'image', 'size' => 2048,
            'department_id' => $department->id, 'access_policy' => 'public',
            'processing_status' => 'ready',
        ]);

        $this->runZeroByteMigration();

        $this->assertSame('failed', $empty->fresh()->processing_status);
        $this->assertSame('ready', $real->fresh()->processing_status, 'A real asset must not be touched.');
        $this->assertNotNull($empty->fresh(), 'Nothing is deleted - the row and its history stay.');
    }

    private function runZeroByteMigration(): void
    {
        $path = base_path('database/migrations/2026_11_30_000100_flag_zero_byte_assets.php');
        (require $path)->up();
    }

    // ------------------------------- B05: the spelling nobody had written down

    /**
     * The alias mechanism worked; the list was empty. A Hindi spelling of
     * Ahmedabad returned nothing because nobody had listed it.
     */
    public function test_a_hindi_spelling_reaches_the_gujarati_and_english_ones(): void
    {
        SystemSetting::put('search.settings', ['synonyms' => true, 'aliases' => true]);
        $this->runVocabularyMigration();

        $terms = app(SearchFallbackService::class)->expandTerms('अहमदाबाद');

        $this->assertContains('અમદાવાદ', $terms);
        $this->assertContains('Ahmedabad', $terms);
    }

    public function test_the_vocabulary_widens_a_configured_group_instead_of_competing_with_it(): void
    {
        SystemSetting::put('search.settings', [
            'synonyms' => true, 'aliases' => true,
            'alias_groups' => [['અમદાવાદ', 'Ahmedabad', 'Amdavad']],
            'synonym_groups' => [],
        ]);

        $this->runVocabularyMigration();

        $groups = SystemSetting::valueFor('search.settings', [])['alias_groups'];
        $forAhmedabad = array_values(array_filter($groups, fn ($g) => in_array('Ahmedabad', $g, true)));

        $this->assertCount(1, $forAhmedabad, 'One word must not end up in two competing groups.');
        $this->assertContains('Amdavad', $forAhmedabad[0], 'What was configured by hand is kept.');
        $this->assertContains('अहमदाबाद', $forAhmedabad[0], 'And what was missing is added.');
    }

    public function test_the_vocabulary_respects_the_limits_the_screen_enforces(): void
    {
        SystemSetting::put('search.settings', ['synonyms' => true, 'aliases' => true]);
        $this->runVocabularyMigration();

        $settings = SystemSetting::valueFor('search.settings', []);
        foreach (['alias_groups', 'synonym_groups'] as $key) {
            $this->assertLessThanOrEqual(50, count($settings[$key]), "{$key}: at most 50 groups");
            foreach ($settings[$key] as $group) {
                $this->assertLessThanOrEqual(10, count($group), "{$key}: at most 10 words in a group");
                foreach ($group as $word) {
                    $this->assertLessThanOrEqual(120, mb_strlen($word));
                }
            }
        }
    }

    /** Nothing is written when search has never been configured at all. */
    public function test_an_unconfigured_portal_is_left_alone(): void
    {
        SystemSetting::where('key', 'search.settings')->delete();
        SystemSetting::flush();

        $this->runVocabularyMigration();

        $this->assertSame([], SystemSetting::valueFor('search.settings', []));
    }

    /**
     * And the list has to be readable where it is edited. Fifty-six groups in
     * a 150px textarea, one pipe-separated line each, is not something anyone
     * can proof-read - and a stray keystroke drops a word silently when the
     * text is parsed back. Each word is a chip now, with a search box over it.
     */
    public function test_the_vocabulary_is_edited_as_groups_and_not_as_raw_text(): void
    {
        $panel = (string) file_get_contents(base_path('resources/js/Components/panels/SettingsPanel.tsx'));

        $this->assertStringContainsString('SearchVocabularyEditor', $panel);
        $this->assertStringNotContainsString('value={synonymText}', $panel,
            'The groups must not go back to being a block of text to re-parse.');
        $this->assertFileExists(base_path('resources/js/Components/panels/SearchVocabularyEditor.tsx'));
    }

    /** Saving the whole list must bring the whole list back. */
    public function test_saving_the_vocabulary_loses_nothing(): void
    {
        SystemSetting::put('search.settings', ['synonyms' => true, 'aliases' => true]);
        $this->runVocabularyMigration();
        $before = SystemSetting::valueFor('search.settings', []);

        $this->actingAs($this->user())->patch('/settings/search', array_replace($before, [
            'enabled' => true, 'mode' => 'meilisearch', 'fuzzy' => true,
            'search_as_you_type' => true, 'search_ui_enabled' => true, 'best_match_sort' => true,
            'department_filter' => true, 'engine_pipeline_enabled' => true,
            'synonyms' => true, 'aliases' => true, 'transliteration' => true, 'filters' => true,
            'exact_fields_enabled' => false, 'exact_fields' => [],
        ]))->assertRedirect();

        $after = SystemSetting::valueFor('search.settings', []);
        $this->assertCount(count($before['alias_groups']), $after['alias_groups']);
        $this->assertCount(count($before['synonym_groups']), $after['synonym_groups']);
        $this->assertContains('अहमदाबाद', array_merge(...$after['alias_groups']));
    }

    private function runVocabularyMigration(): void
    {
        $path = base_path('database/migrations/2026_11_30_000200_seed_satsang_search_vocabulary.php');
        (require $path)->up();
    }
}
