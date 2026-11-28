$lines = Get-Content 'C:\Users\simon\WebstormProjects\pc-builder\database\scraped\godaddy-premium-systems.csv'
$newLines = @()
$newLines += $lines[0] # header
for ($i = 1; $i -lt $lines.Length; $i++) {
    $line = $lines[$i]
    # Determine Category from product name pattern
    # PCTG-GAMING-* → Premium Systems/Gaming/...
    # PCTG-EGAMING-* → Premium Systems/E-Gamer/...
    # PCTG-STREAMING-* → Premium Systems/Streaming/...
    # PCTG-CREATOR-* → Premium Systems/Creator/...
    $category = ''
    if ($line -match 'PCTG-GAMING') {
        if ($line -match '1080p') { $category = 'Premium Systems/Gaming/1080p' }
        elseif ($line -match '1440p') { $category = 'Premium Systems/Gaming/1440p' }
        elseif ($line -match '4K') { $category = 'Premium Systems/Gaming/4K' }
    }
    elseif ($line -match 'PCTG-EGAMING') {
        if ($line -match '1080p') { $category = 'Premium Systems/E-Gamer/1080p' }
        elseif ($line -match '1440p') { $category = 'Premium Systems/E-Gamer/1440p' }
        elseif ($line -match '4K') { $category = 'Premium Systems/E-Gamer/4K' }
    }
    elseif ($line -match 'PCTG-STREAMING') {
        if ($line -match '1080p') { $category = 'Premium Systems/Streaming/1080p' }
        elseif ($line -match '1440p') { $category = 'Premium Systems/Streaming/1440p' }
        elseif ($line -match '4K') { $category = 'Premium Systems/Streaming/4K' }
    }
    elseif ($line -match 'PCTG-CREATOR') {
        if ($line -match '1080p') { $category = 'Premium Systems/Creator/1080p' }
        elseif ($line -match '1440p') { $category = 'Premium Systems/Creator/1440p' }
        elseif ($line -match '4K') { $category = 'Premium Systems/Creator/4K' }
    }
    # Add missing trailing fields: ,Category,,TRUE
    if (-not $line.EndsWith($category)) {
        $fixed = $line + ',' + $category + ',,TRUE'
    } else {
        $fixed = $line
    }
    $newLines += $fixed
}
$newLines | Set-Content -Encoding UTF8 'C:\Users\simon\WebstormProjects\pc-builder\database\scraped\godaddy-premium-systems.csv'
Write-Host "Fixed: restored Category, Image URL (empty), Hidden=TRUE to GoDaddy CSV original"