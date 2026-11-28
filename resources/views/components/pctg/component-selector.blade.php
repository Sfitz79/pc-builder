<div
    role="dialog"
    aria-modal="true"
    aria-label="Component selector"
    @keydown.tab="const controls = [...$el.querySelectorAll('button:not([disabled]), input')].filter(el => el.offsetParent !== null); const first = controls[0]; const last = controls[controls.length - 1]; if ($event.shiftKey &amp;&amp; document.activeElement === first) { $event.preventDefault(); last?.focus(); } else if (!$event.shiftKey &amp;&amp; document.activeElement === last) { $event.preventDefault(); first?.focus(); }"
    @keydown.escape.window="componentModal = false"
    x-show="componentModal"
    x-transition
    x-cloak
    class="fixed inset-0 z-[999]"
>

    <div
        class="absolute inset-0 bg-black/70 backdrop-blur-sm"
        @click="componentModal = false"
    ></div>

    <div
        class="absolute inset-x-3 top-4 bottom-4 mx-auto flex max-w-5xl flex-col overflow-hidden rounded-3xl border border-slate-800 bg-[#171a21] p-4 shadow-2xl sm:inset-x-6 sm:p-6"
    >

        <div class="flex shrink-0 items-center justify-between">

            <h2 class="text-2xl font-bold">
                <span x-text="categoryLabel(currentCategory)"></span>
                <span class="text-red-500">Selector</span>
            </h2>

            <button
                class="rounded-full bg-slate-800 px-3 py-1 text-slate-400 hover:bg-slate-700 hover:text-white"
                type="button"
                aria-label="Close component selector"
                @click="componentModal = false"
            >
                ✕
            </button>

        </div>

        <input
            type="text"
            placeholder="Search Components"
            aria-label="Search components"
            class="pctg-input mt-5 shrink-0"
            x-model="search"
        >

        <div class="pctg-selector-scroll mt-4 min-h-0 flex-1 space-y-6">

            <template
                x-for="group in filteredComponentGroups()"
                :key="group.key"
            >
                <section class="space-y-3">
                    <h3
                        class="border-b border-slate-700 pb-2 text-sm font-semibold uppercase tracking-wide text-slate-300"
                        x-text="group.label"
                    ></h3>

                    <div class="grid min-w-0 grid-cols-1 gap-4 md:grid-cols-2">
                        <template
                            x-for="item in group.items"
                            :key="item.id || item.name"
                        >
                            <div class="pctg-card-hover pctg-selector-product">
                                <x-pctg.product-image source="item.image" name="item.name" />
                                <button type="button" class="pctg-selector-product-details"
                                        @click="selectComponent(currentCategory, item)">
                                    <span class="pctg-component-name block font-semibold" x-text="item.name"></span>
                                    <span class="pctg-component-name mt-1 block text-xs text-slate-400" x-text="componentDetails(item, currentCategory)"></span>
                                    <span class="mt-1 block text-xs text-slate-400">Select component</span>
                                </button>
                            </div>
                        </template>
                    </div>
                </section>

            </template>

        </div>

        <p
            class="mt-6 text-center text-sm text-slate-400"
            x-show="filteredComponentGroups().length === 0"
        >
            No compatible components match your search.
        </p>

    </div>

</div>
