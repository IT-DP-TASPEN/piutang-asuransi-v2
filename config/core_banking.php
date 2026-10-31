<?php

return [
    'base_url' => env('CORE_BANKING_BASE_URL', 'http://172.22.80.18:17000'),
    'signature_secret' => env('CORE_BANKING_SIGNATURE_SECRET', ''),
    // Feature gate: receivable repayment debited from Giro Mandiri 02 (RPG01). Off until enabled.
    'mandiri_02_payment_enabled' => (bool) env('CORE_BANKING_MANDIRI_02_PAYMENT_ENABLED', false),
];
