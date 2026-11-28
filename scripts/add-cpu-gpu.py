import csv
import re

path = r'C:\Users\simon\WebstormProjects\pc-builder\database\scraped\godaddy-premium-systems.csv'

# Read the CSV
with open(path, 'r', encoding='utf8', newline='') as f:
    reader = csv.reader(f)
    rows = list(reader)

# The original header has 7 columns: SKU, Name, Price, Description, Category, Image URL, Hidden
# We want to add Cpu and Gpu as columns 8 and 9 (after Hidden)

# New header
new_header = list(rows[0]) + ['Cpu', 'Gpu']
rows[0] = new_header

# Process each data row
for row in rows[1:]:
    # Row has 7 columns originally
    # Extract CPU and GPU from the Name field (row[1])
    name = row[1] if len(row) > 1 else ''
    cpu = ''
    gpu = ''
    
    # Name format: "PCTechGuy Apex 1080p #1 – AMD Ryzen 5 8500G / Acer Nitro OC Arc B570 10GB (32GB / 512GB)"
    # Extract the part after "– " (en dash)
    if '–' in name:
        # Split on "– " and take the second part
        parts = name.split('–', 1)
        if len(parts) == 2:
            after_dash = parts[1].strip()
            # CPU is before " / ", GPU is after
            if ' / ' in after_dash:
                cpu_gpu = after_dash.split(' / ', 1)
                cpu = cpu_gpu[0].strip()  # e.g., "AMD Ryzen 5 8500G"
                gpu_raw = cpu_gpu[1].strip()  # e.g., "Acer Nitro OC Arc B570 10GB (32GB / 512GB)"
                # Remove the (32GB / XGB) suffix from GPU
                if ' (' in gpu_raw:
                    gpu = gpu_raw.split(' (')[0].strip()
                else:
                    gpu = gpu_raw
    
    # Append Cpu and Gpu to the row
    row.append(cpu)
    row.append(gpu)

# Write the new CSV
with open(path, 'w', encoding='utf8', newline='') as f:
    writer = csv.writer(f)
    writer.writerow(new_header)
    for row in rows[1:]:
        writer.writerow(row)

print('CSV updated successfully')
print('New header:', new_header)
print()
# Show first 3 rows
for i, row in enumerate(rows[:3]):
    print(f'Row {i}: SKU={row[0]}, CPU={row[8] if len(row) > 8 else "N/A"}, GPU={row[9] if len(row) > 9 else "N/A"}')