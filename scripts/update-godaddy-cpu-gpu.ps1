# Update GoDaddy CSV to add Cpu and Gpu columns extracted from the "Inside: ..." description
$path = "C:\Users\simon\WebstormProjects\pc-builder\database\scraped\godaddy-premium-systems.csv"
$lines = Get-Content $path

# New header - add Cpu and Gpu after Hidden
$newLines = @()
$imageURLHeader = "ImageURL"
$newLines += "SKU,Name,Price,Description,Category,$imageURLHeader,Hidden,Cpu,Gpu"

for ($i = 1; $i -lt $lines.Length; $i++) {
    $line = $lines[$i]
    # Skip empty lines
    if ($line -match '^\s*$') { continue }
    
    # Parse CSV line properly
    # Fields: SKU,Name,Price,Description,Category,ImageURL,Hidden
    # Name and Description are quoted, may contain commas
    
    # Use a regex that handles quoted fields
    # Pattern: ^([^,]+),"(.*?)",(.+?),(.+?),(.+?),([^"]*),(\w+)$
    # But Description can contain commas inside quotes, so let's be more careful
    
    # Extract SKU (first field, no quotes)
    $firstComma = $line.IndexOf(',')
    if ($firstComma -lt 1) { continue }
    $sku = $line.Substring(0, $firstComma)
    
    # Extract Name (quoted field)
    $rest = $line.Substring($firstComma + 1)
    if ($rest[0] -ne '"') { continue }
    $nameEnd = $rest.IndexOf('"', 1)
    if ($nameEnd -lt 0) { continue }
    $name = $rest.Substring(1, $nameEnd - 1)
    $rest = $rest.Substring($nameEnd + 1)
    
    # Skip comma after Name
    if ($rest.StartsWith(',')) { $rest = $rest.Substring(1) }
    
    # Extract Price (next field, until comma)
    $priceEnd = $rest.IndexOf(',')
    if ($priceEnd -lt 0) { continue }
    $price = $rest.Substring(0, $priceEnd)
    $rest = $rest.Substring($priceEnd + 1)
    
    # Extract Description (until "Category,")
    # Find ",Category," pattern
    $catMarker = ',Category,'
    $catIndex = $rest.IndexOf($catMarker)
    if ($catIndex -lt 0) { continue }
    $description = $rest.Substring(0, $catIndex)
    $rest = $rest.Substring($catIndex + $catMarker.Length)
    
    # Extract Category
    $catEnd = $rest.IndexOf(',')
    if ($catEnd -lt 0) { continue }
    $category = $rest.Substring(0, $catEnd)
    $rest = $rest.Substring($catEnd + 1)
    
    # Extract Image URL
    $imgEnd = $rest.IndexOf(',')
    if ($imgEnd -lt 0) { continue }
    $imageUrl = $rest.Substring(0, $imgEnd)
    $rest = $rest.Substring($imgEnd + 1)
    
    # Hidden is last field
    $hidden = $rest.Trim()
    
    # Extract Cpu and GPU from Description "Inside: ..." field
    $cpu = ""
    $gpu = ""
    
    # Look for "Inside: " prefix
    $insideMatch = $description -match 'Inside:\\s*(.+?)$'
    if ($insideMatch) {
        $insideText = $Matches[1]
        # Extract Cpu: from "Cpu: AMD Ryzen 5 8500G (GBP 114.99)"
        if ($insideText -match 'Cpu:\\s*(.+?)\s*\(') {
            $cpu = $Matches[1].Trim()
        }
        # Extract Gpu: from "Gpu: Acer Nitro OC Arc B570 10GB (GBP 199.99)"
        if ($insideText -match 'Gpu:\\s*(.+?)\s*\(') {
            $gpu = $Matches[1].Trim()
        }
    }
    
    # Build output line
    # Quote fields that may contain commas
    $nameQuoted = """$name"""
    $descQuoted = """$description"""
    $catQuoted = """$category"""
    $imgQuoted = """$imageUrl"""
    $cpuQuoted = """$cpu"""
    $gpuQuoted = """$gpu"""
    
    $row = "$sku,$nameQuoted,$price,$descQuoted,$catQuoted,$imgQuoted,$hidden,$cpuQuoted,$gpuQuoted"
    $newLines += $row
}

$newLines | Set-Content -Encoding UTF8 $path
Write-Host "Updated GoDaddy CSV with Cpu and Gpu columns: $($newLines.Count - 1) rows"