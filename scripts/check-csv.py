import csv

path = r'C:\Users\simon\WebstormProjects\pc-builder\database\scraped\godaddy-premium-systems.csv'
with open(path, 'r', encoding='utf8', newline='') as f:
    reader = csv.reader(f)
    rows = list(reader)

print('Header:', rows[0])
print('Header length:', len(rows[0]))
print('Total rows:', len(rows))
print()

# Show first data row in detail
if len(rows) > 1:
    row = rows[1]
    print('First data row length:', len(row))
    for i, cell in enumerate(row):
        print(f'  [{i}]: {cell[:60] if cell else ""}')