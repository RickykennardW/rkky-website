<?php

use App\Services\ProductionReadiness;
use Illuminate\Support\Facades\Artisan;

Artisan::command('campusspace:check-production {--schema : Check built assets} {--mode=normal}', function (ProductionReadiness $readiness): int {
    $issues = $readiness->issues((bool) $this->option('schema'));
    foreach ($issues as $issue) {
        $this->error($issue);
    }
    if ($issues) {
        return 1;
    }
    $this->info('CampusSpace HTTPS checks passed; database migration approval is separate.');

    return 0;
});
