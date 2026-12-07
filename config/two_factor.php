<?php

return [
    // Every merchant dashboard sign-in (owner and team members) needs an
    // authenticator code. Set MERCHANT_2FA_REQUIRED=false only as an
    // emergency switch, or on a test server with shared logins.
    'merchant_required' => (bool) env('MERCHANT_2FA_REQUIRED', true),

    // Where "I can't get my code" requests are sent. If empty, they go to
    // every Edfundo admin account instead.
    'support_email' => env('SUPPORT_EMAIL'),
];
