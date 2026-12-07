<?php

namespace Tests\Feature\Security;

use App\Models\User;
use App\Providers\AppServiceProvider;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

/** What staging relies on in the application itself (Plan 6 Task 6, Review Focus 4). */
class StagingTest extends TestCase
{
    /** 15 minutes, like the idle timeout, instead of Laravel's 3 hours. */
    public function test_password_confirmation_lasts_15_minutes(): void
    {
        $this->assertSame(900, config('auth.password_timeout'));
    }

    #[DataProvider('httpsEnvironments')]
    public function test_links_are_https_outside_development(string $environment): void
    {
        $this->app['env'] = $environment;
        (new AppServiceProvider($this->app))->boot();

        $this->assertStringStartsWith('https://', route('login'));
    }

    public static function httpsEnvironments(): array
    {
        return [['staging'], ['production']];
    }

    /** The log and the rate limits need the real client address, but only our proxy may say what it is. */
    public function test_forwarded_address_is_believed_only_from_the_proxy(): void
    {
        config(['trustedproxy.proxies' => '192.0.2.10']);
        Route::get('/_who', fn () => request()->ip().' '.(request()->isSecure() ? 'https' : 'http'));
        $headers = ['X-Forwarded-For' => '203.0.113.7', 'X-Forwarded-Proto' => 'https'];

        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.10'])->get('/_who', $headers)->assertSee('203.0.113.7 https');
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.9'])->get('/_who', $headers)->assertSee('198.51.100.9 http');
    }

    public function test_no_proxy_is_trusted_by_default(): void
    {
        $this->assertNull(config('trustedproxy.proxies', 'missing'));
    }

    /** Own error pages: Laravel's use inline styles, which our CSP blocks, and these say nothing about the cause. */
    public function test_error_pages_are_generic_and_fit_the_csp(): void
    {
        config(['app.debug' => false, 'soc.csp_enabled' => true]);
        Route::middleware('web')->get('/_boom', fn () => throw new RuntimeException('ZQSECRET in /var/www/html'));
        foreach ([404, 419, 429, 503] as $status) {
            Route::middleware('web')->get("/_error/{$status}", fn () => abort($status, 'ZQSECRET'));
        }
        $this->actingAs(User::factory()->create());

        foreach (['/_boom' => 500, '/_error/404' => 404, '/_error/419' => 419, '/_error/429' => 429, '/_error/503' => 503] as $url => $status) {
            $html = $this->get($url)->assertStatus($status)->assertSee('Ardia Nexus SOC')->assertSee((string) $status)
                ->assertHeader('Content-Security-Policy')->getContent();
            foreach (['ZQSECRET', '/var/www', 'RuntimeException', 'Stack trace', '<style', ' style='] as $leak) {
                $this->assertStringNotContainsString($leak, $html);
            }
        }
    }
}
