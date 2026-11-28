const fs = require('fs');
const path = 'C:\\Users\\simon\\WebstormProjects\\pc-builder\\storage\\app\\private\\supplier-import\\candidates.json';
const data = JSON.parse(fs.readFileSync(path, 'utf8'));
const bySku = new Set();
let missingSpec = 0;
data.forEach((c, i)=>{ if (!c.sku) missingSpec++; if (bySku.has(c.sku)) console.warn('dup sku',c.sku); else bySku.add(c.sku); });
console.log(`Total candidates: ${data.length}`);
console.log(`Skus missing: ${missingSpec}`);
console.log(`Unique skus: ${bySku.size}`);
