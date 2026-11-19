<?php

namespace Tests\Feature\Core;

use App\Modules\Core\Support\TranslationChecker;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * US-006 : chaque clé existe en français et en anglais, avec les mêmes paramètres.
 */
class TranslationParityTest extends TestCase
{
    public function test_backend_translations_are_complete_in_french_and_english(): void
    {
        $this->artisan('sigls:i18n-check')->assertSuccessful();
    }

    public function test_checker_reports_missing_keys_and_placeholder_mismatches(): void
    {
        $dir = sys_get_temp_dir().'/sigls-i18n-'.uniqid();
        File::ensureDirectoryExists("$dir/fr");
        File::ensureDirectoryExists("$dir/en");
        File::put("$dir/fr/demo.php", "<?php return ['a' => 'Bonjour :name', 'b' => 'Seulement en français'];");
        File::put("$dir/en/demo.php", "<?php return ['a' => 'Hello :user'];");

        $problems = (new TranslationChecker)->problems($dir);
        File::deleteDirectory($dir);

        $this->assertContains('[en] clé manquante / missing key: demo.b', $problems);
        $this->assertContains('paramètres différents / placeholder mismatch: demo.a', $problems);
    }
}
