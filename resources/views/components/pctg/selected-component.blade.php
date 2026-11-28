@props(['category', 'label'])

<div class="pctg-card-hover">
    <div class="grid min-w-0 grid-cols-[3.5rem_minmax(0,1fr)] gap-x-3 gap-y-2">
        <div class="contents">
            <x-pctg.product-image source="selected['{{ $category }}']?.image" name="selected['{{ $category }}']?.name || '{{ $label }}'" />

            <div class="min-w-0">
                <h3 class="font-semibold">
                    {{ $label }}
                </h3>

                <p
                    class="pctg-component-name mt-1 text-sm text-slate-400"
                    x-text="selected['{{ $category }}'] ? selected['{{ $category }}'].name : 'No {{ $label }} Selected'"
                ></p>
                <p class="pctg-component-name mt-1 text-xs text-slate-400"
                   x-text="componentDetails(selected['{{ $category }}'], '{{ $category }}')"></p>
            </div>
        </div>


    </div>

    <div class="mt-4 flex flex-wrap gap-2">
        <button
            type="button"
            class="pctg-button-secondary"
            @click="openSelector('{{ $category }}')"
            x-text="selected['{{ $category }}'] ? 'Change {{ $label }}' : 'Select {{ $label }}'"
        ></button>
    </div>
</div>
