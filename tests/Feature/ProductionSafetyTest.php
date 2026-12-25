<?php

namespace Tests\Feature;

use App\Providers\AppServiceProvider;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use RuntimeException;
use Tests\TestCase;

class ProductionSafetyTest extends TestCase
{
    public function test_production_refuses_to_boot_with_debug_enabled(): void
    {
        $this->app['env'] = 'production';
        config(['app.debug' => true]);

        try {
            $this->bootProvider();
            $this->fail('The application booted with APP_DEBUG=true in production.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('APP_DEBUG', $e->getMessage());
            $this->assertFalse(config('app.debug'), 'The error itself must not be rendered as a debug page.');
        }
    }

    public function test_production_boots_without_debug_and_uses_the_https_app_url(): void
    {
        $this->app['env'] = 'production';
        config(['app.debug' => false, 'app.url' => 'https://shop.example']);

        $this->bootProvider();
        Route::get('/_url', fn () => route('payment.khalti.success'));

        $this->get('http://attacker.example/_url', ['X-Forwarded-Host' => 'attacker.example'])
            ->assertSee('https://shop.example/payment/khalti/success');
    }

    public function test_forwarded_client_ip_is_used_only_when_the_proxy_is_trusted(): void
    {
        Route::get('/_ip', fn (Request $request) => [$request->ip(), $request->isSecure(), $request->getHost()]);
        $headers = [
            'X-Forwarded-For' => '1.1.1.1, 203.0.113.7',
            'X-Forwarded-Proto' => 'https',
            'X-Forwarded-Host' => 'attacker.example',
        ];

        config(['trustedproxy.proxies' => []]);
        $this->get('http://localhost/_ip', $headers)->assertExactJson(['127.0.0.1', false, 'localhost']);
        $this->get('http://x.on-forge.com/_ip', $headers)->assertExactJson(['127.0.0.1', false, 'x.on-forge.com']);

        // The last entry was added by the proxy; earlier ones can be forged.
        config(['trustedproxy.proxies' => '*']);
        $this->get('http://localhost/_ip', $headers)->assertExactJson(['203.0.113.7', true, 'localhost']);
    }

    public function test_session_cookie_is_secure_by_default_in_production(): void
    {
        $original = $_SERVER['APP_ENV'] ?? null;

        try {
            foreach (['production' => true, 'local' => false] as $name => $secure) {
                $_SERVER['APP_ENV'] = $name; // env() looks here first
                $this->assertSame($secure, (require config_path('session.php'))['secure']);
            }
        } finally {
            if ($original === null) {
                unset($_SERVER['APP_ENV']);
            } else {
                $_SERVER['APP_ENV'] = $original;
            }
        }
    }

    private function bootProvider(): void
    {
        (new AppServiceProvider($this->app))->boot();
    }
}
