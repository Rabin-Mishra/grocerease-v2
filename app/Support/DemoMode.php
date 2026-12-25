<?php

namespace App\Support;

use RuntimeException;

class DemoMode
{
    /** eSewa's public sandbox merchant, the same values as in .env.example. */
    private const ESEWA_PRODUCT_CODE = 'EPAYTEST';

    private const ESEWA_SECRET_KEY = '8gBm/:&EnhH.1/q';

    private const ESEWA_HOST = 'rc-epay.esewa.com.np';

    /** https://docs.khalti.com/khalti-epayment/ (production is khalti.com). */
    private const KHALTI_HOST = 'dev.khalti.com';

    public static function enabled(): bool
    {
        return (bool) config('demo.enabled');
    }

    /**
     * A public demo must never be able to take real money.
     *
     * Khalti's sandbox and production keys look the same, so the key itself cannot
     * be recognised. It is only ever sent to the sandbox host, which does not know
     * production keys.
     */
    public static function assertSandboxPayments(): void
    {
        $problems = array_keys(array_filter([
            'ESEWA_PAYMENT_URL' => ! self::isOn(self::ESEWA_HOST, config('services.esewa.payment_url')),
            'ESEWA_PRODUCT_CODE' => config('services.esewa.product_code') !== self::ESEWA_PRODUCT_CODE,
            'ESEWA_SECRET_KEY' => config('services.esewa.secret_key') !== self::ESEWA_SECRET_KEY,
            'KHALTI_INITIATE_URL' => ! self::isOn(self::KHALTI_HOST, config('services.khalti.initiate_url')),
            'KHALTI_VERIFY_URL' => ! self::isOn(self::KHALTI_HOST, config('services.khalti.verify_url')),
        ]));

        if ($problems !== []) {
            // Names only: the values may be secrets.
            throw new RuntimeException('Refusing to start in demo mode, not a sandbox value: '.implode(', ', $problems));
        }
    }

    private static function isOn(string $host, mixed $url): bool
    {
        return is_string($url)
            && parse_url($url, PHP_URL_SCHEME) === 'https'
            && parse_url($url, PHP_URL_HOST) === $host;
    }
}
