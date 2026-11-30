param([string]$PgBin = '')
$ErrorActionPreference = 'Stop'
$taskRepo = (Resolve-Path (Join-Path $PSScriptRoot '../..')).Path
if (!$PgBin) { $PgBin = Join-Path $taskRepo 'work/pg-isolated/runtime/pgsql/bin' }
$PgBin = (Resolve-Path -LiteralPath $PgBin).Path
foreach ($taskTool in @('initdb.exe','pg_ctl.exe','psql.exe')) {
    if (!(Test-Path -LiteralPath (Join-Path $PgBin $taskTool))) { throw "Missing PostgreSQL tool: $taskTool" }
}
if (Get-NetTCPConnection -LocalPort 55439 -State Listen -ErrorAction SilentlyContinue) {
    throw 'Port 55439 is in use. This script will not touch an existing PostgreSQL server.'
}
$taskWork = [IO.Path]::GetFullPath((Join-Path $taskRepo 'work/pg-isolated'))
New-Item -ItemType Directory -Force -Path $taskWork | Out-Null
$taskCluster = [IO.Path]::GetFullPath((Join-Path $taskWork ('run-' + [guid]::NewGuid().ToString('N'))))
if (!$taskCluster.StartsWith($taskWork + [IO.Path]::DirectorySeparatorChar, [StringComparison]::OrdinalIgnoreCase)) { throw 'Invalid test cluster path' }
New-Item -ItemType Directory -Force -Path $taskCluster | Out-Null
& (Join-Path $PgBin 'initdb.exe') -D $taskCluster -U campusspace_local -A trust --encoding=UTF8 --locale=C > (Join-Path $taskWork 'initdb-last.log') 2>&1
if ($LASTEXITCODE -ne 0) { throw 'Isolated cluster initialization failed; inspect the local init log.' }
Add-Content -LiteralPath (Join-Path $taskCluster 'postgresql.conf') -Value "listen_addresses='127.0.0.1'`nport=55439`nlog_statement='none'"
$taskStarted = $false
Push-Location -LiteralPath $taskRepo
try {
    & (Join-Path $PgBin 'pg_ctl.exe') -D $taskCluster -l (Join-Path $taskWork 'server-last.log') -w start
    if ($LASTEXITCODE -ne 0) { throw 'Test server failed to start' }
    $taskStarted = $true
    python tests/Sql/run_isolated.py --pg-bin $PgBin
    if ($LASTEXITCODE -ne 0) { throw 'SQL integration tests failed' }
} finally {
    if ($taskStarted) { & (Join-Path $PgBin 'pg_ctl.exe') -D $taskCluster -m fast -w stop }
    Pop-Location
}
# Test data is retained inside ignored work/ for inspection. No files/databases are deleted.
