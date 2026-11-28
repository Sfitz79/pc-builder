$path = "C:\Users\simon\WebstormProjects\pc-builder\database\scraped\godaddy-premium-systems.csv"
$lines = Get-Content $path

# Process just the first data line
$line = $lines[1]
Write-Host "Full line: $line"
Write-Host "Line length: $($line.Length)"

$firstComma = $line.IndexOf(',')
Write-Host "First comma index: $firstComma"
$sku = $line.Substring(0, $firstComma)
Write-Host "SKU: $sku"

$rest = $line.Substring($firstComma + 1)
Write-Host "Rest after SKU: $rest"

$nameStart = $rest.IndexOf('"')
Write-Host "nameStart: $nameStart"
$nameEnd = $rest.IndexOf('"', $nameStart + 1)
Write-Host "nameEnd: $nameEnd"
$name = $rest.Substring($nameStart + 1, $nameEnd - $nameStart - 1)
Write-Host "Extracted Name: $name"

$rest2 = $rest.Substring($nameEnd + 1)
Write-Host "Rest2 after Name: $rest2"