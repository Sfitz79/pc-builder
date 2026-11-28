$lines = Get-Content 'C:\Users\simon\WebstormProjects\pc-builder\database\scraped\godaddy-premium-systems.csv'
for ($i = 1; $i -lt $lines.Length; $i++) {
    $lines[$i] = $lines[$i] -replace '\. Inside:.*?$', ''
}
$lines | Set-Content -Encoding UTF8 'C:\Users\simon\WebstormProjects\pc-builder\database\scraped\godaddy-premium-systems.csv'
Write-Host "Done: removed 'Inside: ...' from GoDaddy CSV descriptions"