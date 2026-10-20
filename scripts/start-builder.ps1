# Start the AI Builder (pctechguy.app) from this machine.
#
# WHY IT RUNS HERE (Boss decision, 2026-10-18): the app needs a database, the
# hosted provider's free tier ran out of quota and took every data route on the
# storefront to HTTP 500, and a hosted database is a monthly cost. The app and its
# data now both live on this machine, so the site has no external dependency and no
# bill. Everything else already runs here - the Studio, ComfyUI, the image models.
#
# A CORRECTION, made because it was measured rather than assumed: this script used
# to set PHP_CLI_SERVER_WORKERS=6, on the strength of it being the documented way
# to make the built-in server multi-threaded. On Windows it does not work - PHP logs
# "forking is not supported on this platform" and serves SINGLE-THREADED anyway. The
# flag is removed rather than left in pretending to help.
#
# What that means honestly: one request is served at a time, so a slow page holds
# up every other visitor. That is acceptable for a storefront with ordinary
# traffic and it is what runs now. It is NOT acceptable if the site gets busy or a
# slow third-party call enters a page - the fix then is PHP-FPM behind a real web
# server, or moving the app into the Docker stack that already exists here.

$ErrorActionPreference = 'Continue'
$root = Split-Path -Parent $PSScriptRoot
$port = 8080
$logDir = Join-Path $root 'storage/logs'
New-Item -ItemType Directory -Force -Path $logDir | Out-Null

# Refuse to start a SECOND copy. Two servers on 8080 means the second silently
# fails to bind and the Boss is left talking to the old process.
$existing = Get-NetTCPConnection -LocalPort $port -State Listen -ErrorAction SilentlyContinue
if ($existing) {
    Write-Output "Builder already listening on $port (pid $($existing[0].OwningProcess)). Nothing to do."
    exit 0
}

# The database first: a storefront answering 500s is worse than one not answering.
$db = Get-NetTCPConnection -LocalPort 5433 -State Listen -ErrorAction SilentlyContinue
if (-not $db) {
    Write-Output 'WARNING: the local Postgres is not listening on 5433. Starting it.'
    try {
        docker start pctg-db | Out-Null
        Start-Sleep -Seconds 8
    } catch {
        Write-Output "Could not start pctg-db: $_"
    }
}

$env:APP_ENV = 'production'
$env:APP_DEBUG = 'false'

Write-Output "Starting the builder on 0.0.0.0:$port from $root"
Start-Process -FilePath 'php' `
    -ArgumentList '-S', "0.0.0.0:$port", '-t', 'public', 'server.php' `
    -WorkingDirectory $root `
    -WindowStyle Hidden `
    -RedirectStandardOutput (Join-Path $logDir 'builder-server.out.log') `
    -RedirectStandardError (Join-Path $logDir 'builder-server.err.log')

Start-Sleep -Seconds 5
$check = Get-NetTCPConnection -LocalPort $port -State Listen -ErrorAction SilentlyContinue
if ($check) {
    Write-Output "Builder is up on $port (pid $($check[0].OwningProcess))."
    exit 0
}
Write-Output "FAILED: nothing is listening on $port. See $logDir\builder-server.err.log"
exit 1