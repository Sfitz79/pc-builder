# Start everything the storefront depends on, in the right order.
#
# The order is the point. A storefront answering HTTP 500 is worse than one that is
# briefly not answering at all, so the DATABASE comes up first, then the app, then
# the voiceover service. The Cloudflare tunnel that publishes all of this is started
# by its own existing scheduled task (aigen-tunnel-services).
#
# Everything here is idempotent: each step checks whether it is already running and
# says so instead of starting a second copy. That matters because this runs at every
# logon, and a second web server on 8080 would fail to bind and leave the Boss
# talking to a stale process with no obvious symptom.
#
# WHY IT EXISTS (2026-10-18): the storefront moved off a hosted deployment whose
# database ran out of quota, so the app, its data and its voiceover now all live on
# this machine. A reboot that brought back the database but not the app would look
# exactly like the outage we just had, so all three start together.

$ErrorActionPreference = 'Continue'
$root = Split-Path -Parent $PSScriptRoot
$logDir = Join-Path $root 'storage/logs'
New-Item -ItemType Directory -Force -Path $logDir | Out-Null

function Say($message) {
    Write-Output ((Get-Date).ToString('yyyy-MM-dd HH:mm:ss') + ' ' + $message)
}

# ---------------------------------------------------------------- database
if (Get-NetTCPConnection -LocalPort 5433 -State Listen -ErrorAction SilentlyContinue) {
    Say 'Postgres already listening on 5433.'
} else {
    Say 'Postgres is down. Starting the container.'
    try {
        docker start pctg-db | Out-Null
        Start-Sleep -Seconds 10
    } catch {
        Say "FAILED to start pctg-db: $_"
    }
    if (Get-NetTCPConnection -LocalPort 5433 -State Listen -ErrorAction SilentlyContinue) {
        Say 'Postgres is up.'
    } else {
        Say 'Postgres did NOT come up. The storefront will answer 500 until it does.'
    }
}

# ---------------------------------------------------------------- storefront
& (Join-Path $PSScriptRoot 'start-builder.ps1') | ForEach-Object { Say $_ }

# ---------------------------------------------------------------- voiceover
$ttsTokenFile = Join-Path $env:USERPROFILE '.aigen\tts-bridge-token.txt'
if (Get-NetTCPConnection -LocalPort 8187 -State Listen -ErrorAction SilentlyContinue) {
    Say 'Voiceover service already listening on 8187.'
} elseif (Test-Path $ttsTokenFile) {
    $env:TTS_BRIDGE_TOKEN = (Get-Content $ttsTokenFile -Raw).Trim()
    Say 'Starting the voiceover service.'
    Start-Process -FilePath 'node' `
        -ArgumentList (Join-Path $root '..\aigen\scripts\host-tts-service.cjs') `
        -WindowStyle Hidden `
        -RedirectStandardOutput "$env:USERPROFILE\.aigen\host-tts.out.log" `
        -RedirectStandardError "$env:USERPROFILE\.aigen\host-tts.err.log"
    Start-Sleep -Seconds 4
    if (Get-NetTCPConnection -LocalPort 8187 -State Listen -ErrorAction SilentlyContinue) {
        Say 'Voiceover service is up.'
    } else {
        Say 'Voiceover service did NOT start. Check ~/.aigen/host-tts.err.log'
    }
} else {
    Say 'No voiceover token on disk yet - skipping the voiceover service (see ~/.aigen/tts-bridge-token.txt).'
}

Say 'Local stack start sequence finished.'