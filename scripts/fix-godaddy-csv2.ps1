$lines = Get-Content 'C:\Users\simon\Downloads\products_sample_file.csv'
# Keep header, fix each data row: remove . Inside: ... only within the quoted Description field
$newLines = @()
$newLines += $lines[0] # header
for ($i = 1; $i -lt $lines.Length; $i++) {
    $line = $lines[$i]
    # Match . Inside: ... up to and including the closing quote of the Description field
    # Pattern: . Inside: followed by anything up to the closing " of the description field
    $fixed = $line -replace '\. Inside:.*?"', '"'
    $newLines += $fixed
}
$newLines | Set-Content -Encoding UTF8 'C:\Users\simon\Downloads\products_sample_file.csv'
Write-Host "Done: fixed GoDaddy CSV - removed 'Inside: ...' only, preserved CSV structure"