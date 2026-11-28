# Hardware performance reference

Checked 29 October 2026. Canonical artifact: `app/Support/hardware-performance-knowledge.json`.

Source: Tom's Hardware's own measured GPU hierarchy (updated 24 June 2026) and CPU hierarchy (updated 5 October 2026). URLs and dates are stored with the data. Imported numeric table cells only; MSRP and street prices excluded. GPU arrays are 1080p / 1440p / 4K native Ultra suite-average FPS. Missing cells are null, never zero. CPU scores are relative within each independent suite. The publisher labels the multi-thread table header as single-thread; the third table is the multi-thread section and is recorded accordingly.

Coverage: 48 exact GPU variants, 41 CPUs across gaming and application tables. This is source-table coverage, not a verified live-catalogue coverage claim. Older hardware absent from these current tables remains unknown. No measured CPU/GPU pair results are manufactured from these independent suites.

GeminiService includes the reference and interpretation rules in its system prompt for both scoring and build descriptions. The reference content is part of each cache key so updates invalidate prior AI responses. Missing or malformed data logs a warning and forbids numeric performance claims.

The FPSCalculationService, benchmark database, build bands, compatibility and pricing are unchanged. This knowledge update does not recalibrate the existing FPS estimator or assert a customer performance guarantee. An Aigen reference copy is in public/content/hardware-performance-knowledge.json; the PC-builder file is canonical.

Validation: php artisan test --compact tests/Unit/GeminiServiceTest.php tests/Unit/HardwarePerformanceKnowledgeTest.php
