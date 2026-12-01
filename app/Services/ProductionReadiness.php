<?php

namespace App\Services;

use App\Services\Supabase\Client;
use Illuminate\Encryption\Encrypter;
use Symfony\Component\HttpKernel\Exception\HttpException;

class ProductionReadiness
{
    public function issues(bool $withSchema): array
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
        if (! config('campusspace.realtime_enabled')) {
            $issues[] = 'Enable the reviewed Realtime signal before production cutover.';
        }
        if (! config('session.secure') || ! config('session.encrypt')) {
            $issues[] = 'Enable secure cookies and session encryption.';
        }
        foreach ([storage_path('app'), storage_path('framework/sessions'), storage_path('framework/views'), storage_path('logs'), base_path('bootstrap/cache')] as $path) {
            if (! is_dir($path) || ! is_writable($path)) {
                $issues[] = 'Application storage directories must be writable by the site user.';
            }
        }
        try {
            $settings = app(Client::class)->request('GET', 'auth/v1/settings');
            if (($settings['mailer_autoconfirm'] ?? true) || ($settings['disable_signup'] ?? true)) {
                $issues[] = 'Verify email confirmation and public signup settings before deployment.';
            }
        } catch (HttpException $e) {
            $issues[] = 'Supabase HTTPS readiness failed.';
        }
        if ($withSchema) {
            try {
                app(Client::class)->request('GET', 'rest/v1/campusspace_status_signal', [
                    'select' => 'singleton', 'limit' => 0,
                ]);
            } catch (HttpException $error) {
                // Auth settings separately verifies URL/key reachability.
                // Anon access denial occurs after PostgREST query planning.
                if (! in_array($error->getStatusCode(), [401, 403], true)) {
                    $issues[] = 'Realtime signal schema is unavailable; ask the database owner to review the approved SQL.';
                }
            }
        }
        if ($withSchema && ! $this->applicationReady()) {
            $issues[] = 'Vite assets are missing.';
        }

        return array_unique($issues);
    }

    public function applicationReady(): bool
    {
        try {
            app(Client::class)->request('GET', 'auth/v1/settings');
        } catch (\Throwable) {
            return false;
        }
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
