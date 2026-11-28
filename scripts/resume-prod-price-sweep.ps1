[CmdletBinding()]
param(
    [Parameter(Mandatory = $true)]
    [int] $WaitForProcessId,

    [Parameter(Mandatory = $true)]
    [string] $CompletedBatchLog
)

$ErrorActionPreference = 'Stop'
$root = Split-Path -Parent $PSScriptRoot
$batchDirectory = Join-Path $root 'database\scraped\prod-batches'
$statusLog = Join-Path $root 'storage\logs\prod-price-sweep-resume.log'

try {
    Wait-Process -Id $WaitForProcessId -ErrorAction SilentlyContinue
    $completedLog = Join-Path $root $CompletedBatchLog
    if (-not (Test-Path -LiteralPath $completedLog) -or
        -not (Select-String -LiteralPath $completedLog -Pattern 'written through PriceIntegrityService::markChecked\(\)' -Quiet)) {
        throw 'The active first batch did not finish with a successful write summary; stopping before later batches.'
    }

    Add-Content -LiteralPath $statusLog -Value "$(Get-Date -Format o) first batch verified; continuing remaining batches."
    $batches = Get-ChildItem -LiteralPath $batchDirectory -File -Filter 'batch-*.json' |
        Where-Object { [int]($_.BaseName -replace '^batch-', '') -gt 1 } |
        Sort-Object Name

    foreach ($batch in $batches) {
        Add-Content -LiteralPath $statusLog -Value "$(Get-Date -Format o) starting $($batch.Name)."
        $runnerOutput = Join-Path $batchDirectory "logs\$($batch.BaseName)-runner.log"
        $runnerError = "$runnerOutput.err"
        $powershell = Join-Path $env:SystemRoot 'System32\WindowsPowerShell\v1.0\powershell.exe'
        $runner = Start-Process -FilePath $powershell `
            -ArgumentList @('-NoProfile', '-ExecutionPolicy', 'Bypass', '-File', (Join-Path $PSScriptRoot 'run-prod-price-sweep.ps1'), '-BatchFile', (Join-Path 'database\scraped\prod-batches' $batch.Name), '-CooldownSeconds', '60') `
            -RedirectStandardOutput $runnerOutput `
            -RedirectStandardError $runnerError `
            -WindowStyle Hidden `
            -Wait `
            -PassThru
        if ($runner.ExitCode -ne 0) {
            throw "Batch $($batch.Name) failed with exit code $($runner.ExitCode); see $runnerOutput."
        }
        Add-Content -LiteralPath $statusLog -Value "$(Get-Date -Format o) completed $($batch.Name)."
    }

    Add-Content -LiteralPath $statusLog -Value "$(Get-Date -Format o) all remaining batches completed."
}
catch {
    Add-Content -LiteralPath $statusLog -Value "$(Get-Date -Format o) STOPPED: $($_.Exception.Message)"
    exit 1
}
