$ErrorActionPreference = 'Stop'
$base = Split-Path -Parent $PSScriptRoot
$logDirectory = Join-Path $base 'storage\logs'
$logFile = Join-Path $logDirectory 'retailer-price-feeds.log'
New-Item -ItemType Directory -Force -Path $logDirectory | Out-Null

function Write-RunLog([string]$Message) {
    $line = "$(Get-Date -Format o) $Message"
    Add-Content -LiteralPath $logFile -Value $line
}

try {
    $listener = Get-NetTCPConnection -LocalPort 8191 -State Listen -ErrorAction SilentlyContinue
    if (-not $listener) {
        Start-ScheduledTask -TaskName 'PCTG Byparr Price Proxy'
        $ready = $false
        for ($i = 0; $i -lt 30; $i++) {
            Start-Sleep -Seconds 2
            $listener = Get-NetTCPConnection -LocalPort 8191 -State Listen -ErrorAction SilentlyContinue
            if ($listener) { $ready = $true; break }
        }
        if (-not $ready) { throw 'Byparr did not start listening on port 8191.' }
    }

    $envFile = Join-Path $base '.env.production.neon'
    if (-not (Test-Path -LiteralPath $envFile)) { throw 'Production Neon environment file is missing.' }
    foreach ($line in Get-Content -LiteralPath $envFile) {
        $trim = $line.Trim()
        if ($trim -eq '' -or $trim.StartsWith('#')) { continue }
        $eq = $trim.IndexOf('=')
        if ($eq -lt 1) { continue }
        $key = $trim.Substring(0, $eq).Trim()
        $value = $trim.Substring($eq + 1).Trim().Trim('"')
        Set-Item -Path "env:$key" -Value $value
    }
    $env:DB_CONNECTION = 'pgsql'
    $env:BYPARR_URL = 'http://localhost:8191/v1'

    $checkpoint = Join-Path $base 'storage\app\private\retailer-feed-scrape\checkpoint.json'
    $resumeArgs = @()
    if (Test-Path -LiteralPath $checkpoint) { $resumeArgs += '--resume' }

    Push-Location $base
    try {
        php artisan --env=production.neon prices:scrape-retailer-feeds --byparr=http://localhost:8191/v1 --max-requests=300 @resumeArgs --no-interaction
        if ($LASTEXITCODE -ne 0) { throw "Retailer feed scrape failed with exit code $LASTEXITCODE." }
    } finally {
        Pop-Location
    }
    Write-RunLog 'Retailer price feed scrape chunk completed.'
} catch {
    Write-RunLog "ERROR $($_.Exception.Message)"
    throw
}
