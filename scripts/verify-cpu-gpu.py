import csv

path = r'C:\Users\simon\WebstormProjects\pc-builder\database\scraped\godaddy-premium-systems.csv'
with open(path, 'r', encoding='utf8', newline='') as f:
    reader = csv.reader(f)
    rows = list(reader)

print('Header:', rows[0])
print('Total rows:', len(rows))
print()

# Check rows at various positions - creator systems are at the end
for i in [40, 50, 55]:
    if i < len(rows):
        row = rows[i]
        print(f'Row {i}:')
        print(f'  CPU: {row[7]}')
        print(f'  GPU: {row[8]}')
        print(f'  Name: {row[1][:80]}')
        print()