import csv

path = r'C:\Users\simon\WebstormProjects\pc-builder\database\scraped\godaddy-premium-systems.csv'

with open(path, 'r', encoding='utf8', newline='') as f:
    reader = csv.reader(f)
    rows = list(reader)

# Check the first data row name
if len(rows) > 1:
    row = rows[1]
    name = row[1] if len(row) > 1 else ''
    print('Name raw:', repr(name))
    print('Name length:', len(name))
    
    # Check for en dash
    if '–' in name:
        print('Found en dash – in name')
        parts = name.split('–', 1)
        print('Parts:', len(parts))
        if len(parts) == 2:
            after_dash = parts[1].strip()
            print('After dash:', repr(after_dash[:80]))
            if ' / ' in after_dash:
                cpu_gpu = after_dash.split(' / ', 1)
                print('CPU from split:', repr(cpu_gpu[0][:40]))
                print('GPU raw from split:', repr(cpu_gpu[1][:60]))
            else:
                print('No " / " found in after_dash')
    else:
        print('No en dash found in name')
        # Try en dash character code
        print('Checking for unicode en dash U+2013')
        if '\u2013' in name:
            print('Found U+2013 en dash')
        if '\u2014' in name:
            print('Found U+2014 em dash')