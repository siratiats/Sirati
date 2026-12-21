<?php

namespace App\Observers;

use App\Models\AppLanguage;

class AppLanguageObserver
{
    public function saved(AppLanguage $language): void
    {
        AppLanguage::forgetEnabledCache();
    }

    public function deleted(AppLanguage $language): void
    {
        AppLanguage::forgetEnabledCache();
    }
}
