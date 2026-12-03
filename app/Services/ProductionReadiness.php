<?php

namespace App\Services;

use App\Services\Supabase\Client;
use Illuminate\Encryption\Encrypter;
use Symfony\Component\HttpKernel\Exception\HttpException;

class ProductionReadiness
{
    public function issues(bool $withSchema): array
    {
        return array_values(array_unique(array_merge(...array_values($this->checks($withSchema)))));
    }

    /** Core and authentication are mandatory; Realtime is independently optional. */
    public function checks(bool $withSchema): array
    {
        $checks = ['core' => $this->coreIssues($withSchema), 'authentication' => [], 'realtime' => []];
        $settings = null;
        try {
            $settings = app(Client::class)->request('GET', 'auth/v1/settings');
        } catch (HttpException) {
            $checks['core'][] = 'Supabase HTTPS readiness failed.';
        }
        $checks['authentication'] = $this->authenticationIssues($settings);
        // Disabled Realtime must not request its retired/missing signal endpoint.
        if (config('campusspace.realtime_enabled')) {
            $checks['realtime'] = $this->realtimeIssues($withSchema);
        }

        return $checks;
    }

    private function coreIssues(bool $withAssets): array
    {
        $issues = [];
        if (! app()->environment('production') || config('app.debug') || rtrim(config('app.url'), '/') !== 'https://rkky.my.id') {
            $issues[] = 'Set production app environment, URL and disable debug.';
        }
        $key = (string) config('app.key');
        if (str_starts_with($key, 'base64:')) {
            $key = base64_decode(substr($key, 7), true);
        }
        if (! is_string($key) || ! Encrypter::supported($key, config('app.cipher'))) {
            $issues[] = 'Preserve a valid production APP_KEY.';
        }
        if (config('session.driver') !== 'file' || config('cache.default') !== 'file' || config('queue.default') !== 'sync') {
            $issues[] = 'Use file sessions/cache and synchronous jobs.';
        }
        foreach ([storage_path('app'), storage_path('framework/sessions'), storage_path('framework/views'), storage_path('logs'), base_path('bootstrap/cache')] as $path) {
            if (! is_dir($path) || ! is_writable($path)) {
                $issues[] = 'Application storage directories must be writable by the site user.';
            }
        }
        if ($withAssets && ! $this->assetsReady()) {
            $issues[] = 'Vite assets are missing.';
        }

        return array_unique($issues);
    }

    private function authenticationIssues(mixed $settings): array
    {
        $issues = [];
        if (config('auth.guards.web.driver') !== 'supabase' || config('campusspace.verify_email') !== true) {
            $issues[] = 'Use Supabase Auth and keep email verification required.';
        }
        if (! config('session.secure') || ! config('session.encrypt') || ! config('session.http_only')) {
            $issues[] = 'Enable secure HttpOnly cookies and session encryption.';
        }
        if (! is_array($settings) || ($settings['mailer_autoconfirm'] ?? null) !== false || ($settings['disable_signup'] ?? null) !== false) {
            $issues[] = 'Verify email confirmation and public signup settings before deployment.';
        }

        return $issues;
    }

    private function realtimeIssues(bool $withSchema): array
    {
        // Phase 2's unexpected anonymous callback is unresolved. A schema probe cannot
        // certify publication, trigger integrity, JWT delivery or cross-user isolation.
        // Keep activation fail-closed until those production checks have a reviewed verifier.
        $issues = ['Realtime activation is blocked until schema, publication, triggers and authenticated WebSocket security verification have passed.'];
        if ($withSchema) {
            try {
                app(Client::class)->request('GET', 'rest/v1/campusspace_status_signal', [
                    'select' => 'singleton', 'limit' => 0,
                ]);
            } catch (HttpException $error) {
                // This checks endpoint existence only; 401/403 is not security approval.
                if (! in_array($error->getStatusCode(), [401, 403], true)) {
                    $issues[] = 'Realtime signal schema is unavailable; ask the database owner to review the approved SQL.';
                }
            }
        }
        return $issues;
    }

    public function applicationReady(): bool
    {
        try {
            app(Client::class)->request('GET', 'auth/v1/settings');
        } catch (\Throwable) {
            return false;
        }

        return $this->assetsReady();
    }

    private function assetsReady(): bool
    {
        $manifest = public_path('build/manifest.json');
        if (is_file(public_path('hot')) || ! is_readable($manifest)) {
            return false;
        }
        $data = json_decode(file_get_contents($manifest), true);
        foreach (['resources/css/app.css', 'resources/js/app.js'] as $key) {
            if (! isset($data[$key]['file']) || ! is_file(public_path('build/'.$data[$key]['file']))) {
                return false;
            }
        }

        return true;
    }
}
