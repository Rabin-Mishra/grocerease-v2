<?php

return [

    /*
    | Public demo mode: a banner on every page, no admin area, a shared demo
    | customer and payment sandboxes only (App\Support\DemoMode enforces them).
    */
    'enabled' => filter_var(env('APP_DEMO', false), FILTER_VALIDATE_BOOL),

    'repository_url' => 'https://github.com/Rabin-Mishra/grocerease-v2',

    // Shown to every visitor on the login page, so never reuse a real password.
    'customer' => [
        'email' => env('DEMO_CUSTOMER_EMAIL'),
        'password' => env('DEMO_CUSTOMER_PASSWORD'),
    ],

    // TODO(verify): eSewa's sandbox login. Their documentation was unreachable when
    // this was written, and search results show two different sets of test IDs. Copy
    // the current values from the page below into the DEMO_ESEWA_* variables. Until
    // then the payment page links to eSewa's own list instead.
    'esewa' => [
        'docs_url' => 'https://developer.esewa.com.np/pages/Test-credentials',
        'id' => env('DEMO_ESEWA_ID'),
        'password' => env('DEMO_ESEWA_PASSWORD'),
        'mpin' => env('DEMO_ESEWA_MPIN'),
        'token' => env('DEMO_ESEWA_TOKEN'),
    ],

    // Public sandbox values: https://docs.khalti.com/khalti-epayment/
    'khalti' => [
        'id' => '9800000000',
        'mpin' => '1111',
        'otp' => '987654',
    ],

];
