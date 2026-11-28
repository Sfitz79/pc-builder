<aside class="pctg-builder-sidebar hidden w-64 shrink-0 self-start border-r border-slate-800 bg-[#171a21]/90 md:block" aria-label="Choose a component category">
    <div class="space-y-2 p-4">
        <h2 class="mb-4 text-lg font-semibold">Components</h2>
        @foreach (['cpu' => 'CPU', 'motherboard' => 'Motherboard', 'gpu' => 'GPU', 'ram' => 'RAM', 'storage' => 'Storage', 'cooler' => 'CPU Cooler', 'case' => 'Case', 'psu' => 'PSU'] as $category => $label)
            <button type="button" class="pctg-sidebar-item flex w-full items-center justify-between gap-3 text-left"
                    @click="openSelector(@js($category))" :aria-label="'Choose ' + @js($label)">
                <span>{{ $label }}</span>
                <span class="text-xs text-slate-400" x-text="selected[@js($category)] ? 'Selected' : 'Choose'"></span>
            </button>
        @endforeach
    </div>
</aside>
