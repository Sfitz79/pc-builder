<x-pctg.card>

    <x-pctg.section-heading
        title="Compare Configurations"
    />

    <template x-if="aiIdealBuild">
        <div class="mt-6 space-y-3">

            <template x-for="(ideal, category) in aiIdealBuild.components" :key="category">
                <template x-if="selected[category] && ideal && selected[category].id !== ideal.id">
                    <div class="pctg-card">
                        <div class="flex justify-between gap-3">
                            <div class="min-w-0">
                                <p class="text-xs uppercase text-slate-500" x-text="category"></p>
                                <p class="pctg-component-name text-sm">
                                    Alternative:
                                    <span class="font-semibold text-white" x-text="ideal.name"></span>
                                </p>
                            </div>
                            <x-pctg.badge variant="secondary" class="shrink-0">Compare</x-pctg.badge>
                        </div>
                    </div>
                </template>
            </template>

            <template x-if="allIdealApplied()">
                <p class="text-sm text-emerald-400">This alternative matches your current selection.</p>
            </template>

        </div>
    </template>

    <template x-if="!aiIdealBuild">
        <div class="mt-6">
            <p class="text-sm text-slate-400">
                Generate a build to compare another component selection.
            </p>
        </div>
    </template>

</x-pctg.card>
