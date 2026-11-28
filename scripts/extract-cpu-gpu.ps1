# Script to extract Cpu and Gpu from GoDaddy CSV and add as new columns
$path = "C:\Users\simon\WebstormProjects\pc-builder\database\scraped\godaddy-premium-systems.csv"
$lines = Get-Content $path

# New header
$newLines = @()
$newHeader = "SKU,Name,Price,Description,Category,ImageURL,Hidden,Cpu,Gpu"
$newLines += $newHeader

for ($i = 1; $i -lt $lines.Length; $i++) {
    $line = $lines[$i]
    if ([string]::IsNullOrWhiteSpace($line)) { continue }
    
    # Parse: SKU,"Name",Price,Description,Category,ImageURL,Hidden
    # Find first comma for SKU
    $fc = $line.IndexOf(",")
    if ($fc -lt 1) { continue }
    $sku = $line.Substring(0, $fc)
    
    # Find quoted Name
    if ($line[$fc+1] -ne '"') { continue }
    $ne = $line.IndexOf('"', $fc + 2)
    if ($ne -lt 0) { continue }
    $name = $line.Substring($fc + 2, $ne - $fc - 2)
    $afterName = $line.Substring($ne + 1)
    
    # Skip comma after Name
    if ($afterName[0] -eq ',') { $afterName = $afterName.Substring(1) }
    
    # Extract Price (until next comma)
    $pc = $afterName.IndexOf(",")
    if ($pc -lt 0) { continue }
    $price = $afterName.Substring(0, $pc)
    $afterPrice = $afterName.Substring($pc + 1)
    
    # Extract Description until ",Category,"
    $cm = ',Category,'
    $ci = $afterPrice.IndexOf($cm)
    if ($ci -lt 0) { continue }
    $description = $afterPrice.Substring(0, $ci)
    $afterDesc = $afterPrice.Substring($ci + $cm.Length)
    
    # Extract Category
    $cc = $afterDesc.IndexOf(",")
    if ($cc -lt 0) { continue }
    $category = $afterDesc.Substring(0, $cc)
    $afterCat = $afterDesc.Substring($cc + 1)
    
    # Extract ImageURL
    $ic = $afterCat.IndexOf(",")
    if ($ic -lt 0) { continue }
    $imageUrl = $afterCat.Substring(0, $ic)
    $hidden = $afterCat.Substring($ic + 1).Trim()
    
    # Extract Cpu and GPU from Description "Inside: ..."
    $cpu = ""
    $gpu = ""
    
    $insideMatch = $description -match 'Inside\s*:\s*(.+)$'
    if ($insideMatch) {
        $insideText = $Matches[1]
        # Cpu: AMD Ryzen 5 8500G (GBP 114.99)
        $cpuMatch = $insideText -match 'Cpu:\s*(.+?)\s*\('
        if ($cpuMatch) { $cpu = $Matches[1].Trim() }
        # Gpu: Acer Nitro OC Arc B570 10GB (GBP 199.99)
        $gpuMatch = $insideText -match 'Gpu:\s*(.+?)\s*\('
        if ($gpuMatch) { $gpu = $Matches[1].Trim() }
    }
    
    # Quote-safe output
    $nq = """$name"""
    $dq = """$description"""
    $cq = """$category"""
    $iq = """$imageUrl"""
    $cpuq = """$cpu"""
    $gpuq = """$gpu"""
    
    $row = "$sku,$nq,$price,$dq,$cq,$iq,$hidden,$cpuq,$gpuq"
    $newLines += $row
}

$newLines | Set-Content -Encoding UTF8 $path
Write-Host "Done: $($newLines.Count - 1) rows updated with Cpu and Gpu columns"