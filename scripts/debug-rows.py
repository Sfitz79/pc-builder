import csv

path = r'C:\Users\simon\WebstormProjects\pc-builder\database\scraped\godaddy-premium-systems.csv'
with open(path, 'r', encoding='utf8', newline='') as f:
    reader = csv.reader(f)
    rows = list(reader)

print('Header:', rows[0])
print('Header length:', len(rows[0]))
print('Total rows:', len(rows))
for i, row in enumerate(rows[:3]):
    print('Row', i, ': length=', len(row))
    if len(row) > 1:
        name = row[1]
        print('  Name:', name[:80])
    if len(row) > 8:
        print('  CPU:', row[8])
        print('  GPU:', row[9])