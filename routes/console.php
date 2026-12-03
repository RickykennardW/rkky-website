<?php

use App\Services\ProductionReadiness;
use Illuminate\Support\Facades\Artisan;

Artisan::command('campusspace:check-production {--schema : Check built assets and enabled optional schema} {--mode=normal}', function (ProductionReadiness $readiness): int {
    $checks = $readiness->checks((bool) $this->option('schema'));
    $blocked = false;
    foreach ($checks as $gate => $issues) {
        if ($gate === 'realtime' && ! config('campusspace.realtime_enabled')) {
            $this->info('[campusspace] SKIP phase=production-readiness gate=realtime reason=disabled');
            continue;
        }
        foreach ($issues as $issue) {
            $blocked = true;
            // Fixed readiness messages only; no environment values or upstream payloads.
            $this->error('[campusspace] BLOCKED phase=production-readiness gate='.$gate.' reason='.$issue);
        }
        if (! $issues) {
            $this->info('[campusspace] PASS phase=production-readiness gate='.$gate);
        }
    }
    if ($blocked) {
        return 1;
    }
    $this->info('CampusSpace HTTPS checks passed; database migration approval is separate.');

    return 0;
});
