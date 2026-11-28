import csv
import re

path = r'C:\Users\simon\WebstormProjects\pc-builder\database\scraped\godaddy-premium-systems.csv'

# Read the CSV
with open(path, 'r', encoding='utf8', newline='') as f:
    reader = csv.reader(f)
    rows = list(reader)

# New header (already has Cpu, Gpu at end)
# Process each data row - extract CPU and GPU from Name field
for row in rows[1:]:
    # Row should have 9 columns now: SKU, Name, Price, Description, Category, ImageURL, Hidden, Cpu, Gpu
    # But Cpu and Gpu may be empty - we need to fill them
    
    name = row[1] if len(row) > 1 else ''
    cpu = ''
    gpu = ''
    
    # Name format: "PCTechGuy Apex 1080p #1 – AMD Ryzen 5 8500G / Acer Nitro OC Arc B570 10GB (32GB / 512GB)"
    # Extract part after "– " (en dash followed by space)
    if '–' in name:
        # Split on the en dash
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
    
    # Place CPU and GPU in the row at columns 8 and 9 (indices 7 and 8)
    # Ensure row has enough columns
    while len(row) < 9:
        row.append('')
    row[7] = cpu   # Cpu column (index 7, 0-based)
    row[8] = gpu   # Gpu column (index 8, 0-based)

# Write the new CSV
with open(path, 'w', encoding='utf8', newline='') as f:
    writer = csv.writer(f)
    writer.writerow(rows[0])  # header
    for row in rows[1:]:
        writer.writerow(row)

print('CSV updated successfully with Cpu and Gpu extracted from Name field')
print()

# Verify
with open(path, 'r', encoding='utf8', newline='') as f:
    reader2 = csv.reader(f)
    rows2 = list(reader2)

print('Header:', rows2[0])
print()
for i, row in enumerate(rows2[:3]):
    print(f'Row {i}:')
    print(f'  SKU: {row[0]}')
    print(f'  CPU: {row[7] if len(row) > 7 else "N/A"}')
    print(f'  GPU: {row[8] if len(row) > 8 else "N/A"}')
    print(f'  Name (first 60): {row[1][:60] if len(row) > 1 else ""}...')