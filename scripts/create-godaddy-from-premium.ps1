# Duplicate premium catalogue for GoDaddy format
# Reads premium-catalogue.csv and outputs GoDaddy-ready CSV with full parts details

$premiumPath = 'C:\Users\simon\WebstormProjects\pc-builder\database\scraped\premium-catalogue.csv'
$goDaddyPath = 'C:\Users\simon\WebstormProjects\pc-builder\database\scraped\godaddy-premium-systems.csv'

$lines = Get-Content $premiumPath
# Skip header
$newLines = @()
$newLines += "SKU,Name,Price,Description,Category,`"Image URL`",Hidden,Cpu,Gpu,Ram,Storage,Psu,Case,Motherboard,Cooler"

# Category mapping based on ref prefix
function Get-Category($ref) {
    if ($ref -match 'gaming-1080p') { return 'Premium Systems/Gaming/1080p' }
    if ($ref -match 'gaming-1440p') { return 'Premium Systems/Gaming/1440p' }
    if ($ref -match 'gaming-4k') { return 'Premium Systems/Gaming/4K' }
    if ($ref -match 'egaming-1080p') { return 'Premium Systems/E-Gamer/1080p' }
    if ($ref -match 'egaming-1440p') { return 'Premium Systems/E-Gamer/1440p' }
    if ($ref -match 'egaming-4k') { return 'Premium Systems/E-Gamer/4K' }
    if ($ref -match 'streaming-1080p') { return 'Premium Systems/Streaming/1080p' }
    if ($ref -match 'streaming-1440p') { return 'Premium Systems/Streaming/1440p' }
    if ($ref -match 'streaming-4k') { return 'Premium Systems/Streaming/4K' }
    if ($ref -match 'creation-1080p') { return 'Premium Systems/Content Creation/1080p' }
    if ($ref -match 'creation-1440p') { return 'Premium Systems/Content Creation/1440p' }
    if ($ref -match 'creation-4k') { return 'Premium Systems/Content Creation/4K' }
    return 'Premium Systems/Unknown'
}

# Part name extraction: take the model name from the full part line
# e.g. "Cpu: AMD Ryzen 5 8500G (GBP 114.99)" -> "AMD Ryzen 5 8500G"
function Get-PartName($partLine) {
    $match = $partLine -match '^(.+?) \(GBP'
    if ($match) { return $Matches[1].trim() }
    return ''
}

for ($i = 1; $i -lt $lines.Length; $i++) {
    $line = $lines[$i]
    # Parse CSV fields - handle quoted fields with commas
    # Fields: ref,usage_type,usage_label,tier,tier_label,product_name,complete_price_gbp,parts_cost_gbp,cpu,gpu,gpu_tier,ram,storage,psu,case,motherboard,cooler,parts_full,component_ids,image_url,image_alt,gallery_images,shopify_handle,publish_to_shopify,featured_in_builder,notes
    
# Extract key fields using regex to handle quoted commas
    $ref = ($line -split '`,', 25)[0] -replace '^"|"$'
    $productName = ($line -split '`,', 6)[5] -replace '^"|"$'
    $completePrice = ($line -split '`,', 7)[6] -replace '^"|"$'
    
    # Determine category
    $category = Get-Category $ref
    
    # Build Description: just the complete price inc fees
    $description = "Custom PC built and tested by PCTechGuy. Complete system price GBP $completePrice including build, testing and delivery"
    
    # Extract component fields from the premium catalogue line
    # Fields after index 8: cpu,gpu,gpu_tier,ram,storage,psu,case,motherboard,cooler,parts_full,component_ids,...
    $allFields = @()
    $current = ''
    $inQuotes = $false
    for ($j = 0; $j -lt $line.Length; $j++) {
        $char = $line[$j]
        if ($char -eq '"') { $inQuotes = !$inQuotes }
        if ($char -eq ',' -and -not $inQuotes) {
            $allFields += $current
            $current = ''
        } else {
            $current += $char
        }
    }
    $allFields += $current

    # Field indices (0-based):
    # 0: ref
    # 1: usage_type
    # 2: usage_label
    # 3: tier
    # 4: tier_label
    # 5: product_name
    # 6: complete_price_gbp
    # 7: parts_cost_gbp
    # 8: cpu
    # 9: gpu
    # 10: gpu_tier
    # 11: ram
    # 12: storage
    # 13: psu
    # 14: case
    # 15: motherboard
    # 16: cooler
    # 17: parts_full
    # 18: component_ids
    # 19: image_url
    # 20: image_alt
    # 21: gallery_images
    # 22: shopify_handle
    # 23: publish_to_shopify
    # 24: featured_in_builder
    # 25: notes
    
    $cpu = if ($allFields.Count -gt 8) { $allFields[8] -replace '^"|"$' } else { '' }
    $gpu = if ($allFields.Count -gt 9) { $allFields[9] -replace '^"|"$' } else { '' }
    $ram = if ($allFields.Count -gt 11) { $allFields[11] -replace '^"|"$' } else { '' }
    $storage = if ($allFields.Count -gt 12) { $allFields[12] -replace '^"|"$' } else { '' }
    $psu = if ($allFields.Count -gt 13) { $allFields[13] -replace '^"|"$' } else { '' }
    $case = if ($allFields.Count -gt 14) { $allFields[14] -replace '^"|"$' } else { '' }
    $motherboard = if ($allFields.Count -gt 15) { $allFields[15] -replace '^"|"$' } else { '' }
    $cooler = if ($allFields.Count -gt 16) { $allFields[16] -replace '^"|"$' } else { '' }
    
    # Clean up the component names (remove GBP price suffix if present)
    $cpuName = if ($cpu -match '^(.+?) \(GBP') { $Matches[1].trim() } else { $cpu }
    $gpuName = if ($gpu -match '^(.+?) \(GBP') { $Matches[1].trim() } else { $gpu }
    $ramName = if ($ram -match '^(.+?) \(GBP') { $Matches[1].trim() } else { $ram }
    $storageName = if ($storage -match '^(.+?) \(GBP') { $Matches[1].trim() } else { $storage }
    $psuName = if ($psu -match '^(.+?) \(GBP') { $Matches[1].trim() } else { $psu }
    $caseName = if ($case -match '^(.+?) \(GBP') { $Matches[1].trim() } else { $case }
    $motherboardName = if ($motherboard -match '^(.+?) \(GBP') { $Matches[1].trim() } else { $motherboard }
    $coolerName = if ($cooler -match '^(.+?) \(GBP') { $Matches[1].trim() } else { $cooler }
    
    # Determine category
    $category = Get-Category $ref
    
    # SKU: use ref as SKU, uppercased
    $sku = $ref.toUpper()
    
    # Image URL: empty
    $imageUrl = ''
    
    # Hidden: TRUE
    $hidden = 'TRUE'
    
    # Build GoDaddy row with full parts details
    $nameQuoted = `"$productName`"
    $descQuoted = `"$description`"
    $cpuQuoted = `"$cpuName`"
    $gpuQuoted = `"$gpuName`"
    $ramQuoted = `"$ramName`"
    $storageQuoted = `"$storageName`"
    $psuQuoted = `"$psuName`"
    $caseQuoted = `"$caseName`"
    $motherboardQuoted = `"$motherboardName`"
    $coolerQuoted = `"$coolerName`"
    
    $row = "$sku,$nameQuoted,$completePrice,$descQuoted,$category,$imageUrl,$hidden,$cpuQuoted,$gpuQuoted,$ramQuoted,$storageQuoted,$psuQuoted,$caseQuoted,$motherboardQuoted,$coolerQuoted"
    $newLines += $row
}

$newLines | Set-Content -Encoding UTF8 $goDaddyPath
Write-Host "Created GoDaddy duplicate from premium catalogue: $goDaddyPath"
Write-Host "Rows: $($newLines.Count - 1) (excluding header)"