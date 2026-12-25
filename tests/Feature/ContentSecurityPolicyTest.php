<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * docker/nginx-security-headers.conf forbids inline scripts, so a view that
 * contains one would silently stop working in production.
 */
class ContentSecurityPolicyTest extends TestCase
{
    public function test_views_have_no_inline_scripts_and_cdn_assets_have_sri_hashes(): void
    {
        foreach (File::allFiles(resource_path('views')) as $file) {
            // Laravel's default page: no route uses it.
            if ($file->getFilename() === 'welcome.blade.php') {
                continue;
            }

            $html = $file->getContents();
            $name = $file->getRelativePathname();

            $this->assertDoesNotMatchRegularExpression('/<script(?![^>]*\ssrc=)/i', $html, "Inline <script> in {$name}");
            $this->assertDoesNotMatchRegularExpression('/\son[a-z]+\s*=\s*["\']/i', $html, "Inline event handler in {$name}");
            $this->assertStringNotContainsString('javascript:', $html, $name);

            preg_match_all('#<(?:link|script)[^>]*https://(?:cdn\.jsdelivr\.net|cdnjs\.cloudflare\.com)[^>]*>#', $html, $tags);
            foreach ($tags[0] as $tag) {
                $this->assertMatchesRegularExpression('/integrity="sha(384|512)-[^"]+" crossorigin="anonymous"/', $tag, $name);
            }
        }
    }

    public function test_policy_does_not_allow_inline_scripts(): void
    {
        $config = File::get(base_path('docker/nginx-security-headers.conf'));

        $this->assertSame(1, preg_match('/^add_header Content-Security-Policy ".*?script-src ([^;]+);/m', $config, $match));
        $this->assertStringNotContainsString('unsafe', $match[1]);
    }
}
