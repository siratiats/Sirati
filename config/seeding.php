<?php

use App\Support\Env;

return [
    'premium_test_email' => Env::string('SEED_PREMIUM_EMAIL'),
    'premium_test_months' => Env::positiveInt('SEED_PREMIUM_MONTHS', 6),
];
