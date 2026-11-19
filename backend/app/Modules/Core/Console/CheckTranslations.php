<?php

namespace App\Modules\Core\Console;

use App\Modules\Core\Support\TranslationChecker;
use Illuminate\Console\Command;

/**
 * Vérifie que chaque clé de traduction existe en français ET en anglais,
 * avec les mêmes paramètres (:name). Lancé en CI : un écart fait échouer le build.
 */
class CheckTranslations extends Command
{
    protected $signature = 'sigls:i18n-check';

    protected $description = 'Vérifie la parité des traductions fr/en / Checks fr/en translation parity';

    public function handle(TranslationChecker $checker): int
    {
        $problems = $checker->problems(lang_path());

        if ($problems === []) {
            $this->info(__('app.console.i18n_ok', ['count' => $checker->keyCount(lang_path())]));

            return self::SUCCESS;
        }

        foreach ($problems as $problem) {
            $this->error($problem);
        }

        return self::FAILURE;
    }
}
