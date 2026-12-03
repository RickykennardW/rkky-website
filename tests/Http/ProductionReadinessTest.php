<?php

namespace Tests\Http;

use App\Services\ProductionReadiness;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ProductionReadinessTest extends TestCase
{
    private string $publicDirectory;

    private array $authSettings = ['mailer_autoconfirm' => false, 'disable_signup' => false];

    private int $authStatus = 200;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance('env', 'production');
        config([
            'app.debug' => false, 'app.url' => 'https://rkky.my.id',
            'app.key' => 'base64:'.base64_encode(str_repeat('x', 32)),
            'auth.guards.web.driver' => 'supabase', 'campusspace.verify_email' => true,
            'campusspace.realtime_enabled' => false, 'session.driver' => 'file',
            'session.secure' => true, 'session.encrypt' => true, 'session.http_only' => true,
            'cache.default' => 'file', 'queue.default' => 'sync',
        ]);
        $this->publicDirectory = sys_get_temp_dir().'/campusspace-readiness-'.bin2hex(random_bytes(8));
        File::makeDirectory($this->publicDirectory.'/build/assets', 0755, true);
        File::put($this->publicDirectory.'/build/manifest.json', json_encode([
            'resources/css/app.css' => ['file' => 'assets/test.css'],
            'resources/js/app.js' => ['file' => 'assets/test.js'],
        ]));
        File::put($this->publicDirectory.'/build/assets/test.css', 'test');
        File::put($this->publicDirectory.'/build/assets/test.js', 'test');
        $this->app->usePublicPath($this->publicDirectory);
        Http::fake(['*/auth/v1/settings' => fn () => Http::response($this->authSettings, $this->authStatus)]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->publicDirectory);
        parent::tearDown();
    }

    public function test_disabled_realtime_does_not_probe_retired_schema_and_all_mandatory_gates_pass(): void
    {
        $this->assertSame(['core' => [], 'authentication' => [], 'realtime' => []], app(ProductionReadiness::class)->checks(true));
        Http::assertSentCount(1);
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'campusspace_status_signal'));
        $this->artisan('campusspace:check-production', ['--schema' => true, '--no-ansi' => true])
            ->expectsOutputToContain('PASS phase=production-readiness gate=core')
            ->expectsOutputToContain('PASS phase=production-readiness gate=authentication')
            ->expectsOutputToContain('SKIP phase=production-readiness gate=realtime reason=disabled')
            ->assertExitCode(0);
    }

    public function test_email_autoconfirm_still_blocks_deployment_when_realtime_is_disabled(): void
    {
        $this->authSettings['mailer_autoconfirm'] = true;
        $checks = app(ProductionReadiness::class)->checks(true);
        $this->assertSame([], $checks['core']);
        $this->assertSame([], $checks['realtime']);
        $this->assertNotEmpty($checks['authentication']);
        $this->artisan('campusspace:check-production', ['--schema' => true])
            ->expectsOutputToContain('gate=authentication')->assertExitCode(1);
    }

    public function test_disabled_realtime_cannot_bypass_core_environment_storage_or_key_rules(): void
    {
        config(['app.debug' => true, 'app.key' => '', 'cache.default' => 'database']);
        $this->assertCount(3, app(ProductionReadiness::class)->checks(true)['core']);
    }

    public function test_missing_assets_and_supabase_outage_remain_core_blockers(): void
    {
        File::delete($this->publicDirectory.'/build/assets/test.js');
        $this->authStatus = 503;
        $checks = app(ProductionReadiness::class)->checks(true);
        $this->assertContains('Vite assets are missing.', $checks['core']);
        $this->assertContains('Supabase HTTPS readiness failed.', $checks['core']);
        $this->assertNotEmpty($checks['authentication']);
        $this->assertFalse(app(ProductionReadiness::class)->applicationReady());
    }

    public function test_insecure_session_legacy_guard_and_disabled_email_verification_are_rejected(): void
    {
        config(['session.secure' => false, 'session.encrypt' => false, 'session.http_only' => false,
            'auth.guards.web.driver' => 'session', 'campusspace.verify_email' => false]);
        $this->assertCount(2, app(ProductionReadiness::class)->checks(true)['authentication']);
    }

    public function test_missing_signup_settings_fail_closed(): void
    {
        $this->authSettings = [];
        $this->assertNotEmpty(app(ProductionReadiness::class)->checks(true)['authentication']);
    }

    public function test_enabled_realtime_with_missing_schema_blocks_deployment(): void
    {
        config(['campusspace.realtime_enabled' => true]);
        Http::fake(['*/rest/v1/campusspace_status_signal*' => Http::response(['code' => 'PGRST205'], 404)]);
        $checks = app(ProductionReadiness::class)->checks(true);
        $this->assertSame([], $checks['core']);
        $this->assertSame([], $checks['authentication']);
        $this->assertCount(2, $checks['realtime']);
    }

    public function test_enabled_realtime_cannot_pass_on_a_401_schema_probe_or_without_schema_option(): void
    {
        config(['campusspace.realtime_enabled' => true]);
        Http::fake(['*/rest/v1/campusspace_status_signal*' => Http::response(['code' => '42501'], 401)]);
        $this->assertCount(1, app(ProductionReadiness::class)->checks(true)['realtime']);
        $this->assertNotEmpty(app(ProductionReadiness::class)->checks(false)['realtime']);
        $this->artisan('campusspace:check-production', ['--schema' => true])
            ->expectsOutputToContain('gate=realtime')->assertExitCode(1);
    }
}
