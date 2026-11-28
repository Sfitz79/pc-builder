$lines = Get-Content 'C:\Users\simon\Downloads\products_sample_file.csv'
# Keep header
$newLines = @()
$newLines += $lines[0]
# Fix each data row: remove . Inside: ... only within the quoted Description field
for ($i = 1; $i -lt $lines.Length; $i++) {
    $line = $lines[$i]
    # Match . Inside: followed by non-quote characters, stop at the closing " of Description field
    $fixed = $line -replace '\. Inside:[^"]*', ''
    $newLines += $fixed
}
$newLines | Set-Content -Encoding UTF8 'C:\Users\simon\Downloads\products_sample_file.csv'
Write-Host "Done: fixed GoDaddy CSV - removed '. Inside: ...' only, preserved CSV structure"