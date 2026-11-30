param([string]$PgBin = '')
$ErrorActionPreference = 'Stop'
$taskRepo = (Resolve-Path (Join-Path $PSScriptRoot '../..')).Path
if (!$PgBin) { $PgBin = Join-Path $taskRepo 'work/pg-isolated/runtime/pgsql/bin' }
$PgBin = (Resolve-Path -LiteralPath $PgBin).Path
python -B (Join-Path $PSScriptRoot 'run_cluster.py') --pg-bin $PgBin
if ($LASTEXITCODE -ne 0) { throw 'Isolated SQL tests failed; initialization and server diagnostics are shown above.' }
