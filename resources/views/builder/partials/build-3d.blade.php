<x-pctg.card>

    <div class="flex items-center justify-between">

        <x-pctg.section-heading
            :title="config('builder.enable_3d_viewport') ? '3D Build View' : 'Build Preview'"
        />

        <div class="flex gap-2">

            @if (config('builder.enable_3d_viewport'))
            {{-- Only offered when the server says the render studio can actually
                 be reached. Previously this button was always shown and could
                 only fail for a real customer, after a 150 second wait. --}}
            <x-pctg.button
                variant="secondary"
                size="sm"
                @click.prevent="renderStorefront()"
                x-show="storefrontRenderAvailable"
                x-cloak
                x-bind:disabled="rendering3d"
            >
                <span x-text="rendering3d ? 'Rendering…' : 'Storefront Render'"></span>
            </x-pctg.button>
            @else
            <x-pctg.button
                variant="secondary"
                size="sm"
                @click.prevent="generateBuildPreview()"
                x-show="hasSelectedParts()"
                x-cloak
                x-bind:disabled="generatingBuildPreview"
            >
                <span x-text="generatingBuildPreview ? 'Generating…' : 'Generate Preview'"></span>
            </x-pctg.button>
            @endif

            @if (config('builder.enable_3d_viewport'))

            <x-pctg.button
                variant="secondary"
                size="sm"
                @click.prevent="snapshotViewport()"
                x-show="viewportOpen"
                x-cloak
            >
                Save PNG
            </x-pctg.button>

            <x-pctg.button
                variant="secondary"
                size="sm"
                @click="toggleViewport()"
                x-text="viewportOpen ? 'Hide' : 'Show'"
            ></x-pctg.button>

            @endif

        </div>

    </div>

    <p class="mt-2 text-sm text-slate-400">
        @if (config('builder.enable_3d_viewport'))
            Interactive 3D illustration of your selected parts.
            <span class="text-amber-300/80">Illustrative geometry is not a fit guarantee.</span>
            <span class="text-slate-400/60">Updates as you change parts.</span>
        @else
            Generate a visual from the exact parts listed below. It is an
            illustrative render, not a photograph of your finished machine.
        @endif
    </p>

    @if (! config('builder.enable_3d_viewport'))
        <div class="mt-4" x-show="buildPreviewUrl" x-cloak>
            <img
                :src="buildPreviewUrl"
                alt="Generated visual of your selected PC build"
                class="w-full rounded-xl border border-slate-800"
            >
            <p class="mt-2 text-xs text-slate-500">
                Generated visual of your selected specification; not a photograph of your actual machine.
            </p>
        </div>

        <div
            class="mt-4 rounded-xl bg-amber-500/10 p-3 text-sm text-amber-300"
            x-show="buildPreviewError"
            x-cloak
            role="status"
        >
            <p x-text="buildPreviewError"></p>
        </div>
    @endif

    @if (config('builder.enable_3d_viewport'))
    <div
        x-show="viewportOpen"
        x-cloak
        class="mt-4"
        x-init="initViewport()"
    >
        <p
            class="mb-2 text-xs text-slate-500"
            x-text="viewportHint()"
        ></p>

        <div class="mb-3 flex flex-wrap items-center gap-2" role="toolbar" aria-label="3D preview controls">
            <span class="mr-1 text-[10px] font-semibold uppercase tracking-widest text-slate-500">View</span>
            <button type="button" @click="setViewportView('showcase')" class="rounded-md border border-slate-700 px-2.5 py-1.5 text-xs text-slate-300 hover:border-cyan-400 hover:text-white">Showcase</button>
            <button type="button" @click="setViewportView('front')" class="rounded-md border border-slate-700 px-2.5 py-1.5 text-xs text-slate-300 hover:border-cyan-400 hover:text-white">Front</button>
            <button type="button" @click="setViewportView('side')" class="rounded-md border border-slate-700 px-2.5 py-1.5 text-xs text-slate-300 hover:border-cyan-400 hover:text-white">Side</button>
            <button type="button" @click="setViewportView('top')" class="rounded-md border border-slate-700 px-2.5 py-1.5 text-xs text-slate-300 hover:border-cyan-400 hover:text-white">Top</button>
            <button type="button" @click="setViewportView('interior')" class="rounded-md border border-slate-700 px-2.5 py-1.5 text-xs text-slate-300 hover:border-cyan-400 hover:text-white">Interior</button>
            <span class="mx-1 hidden h-5 border-l border-slate-700 sm:block"></span>
            <button type="button" @click="toggleViewportExploded()" class="rounded-md border px-2.5 py-1.5 text-xs" :class="viewportExploded ? 'border-cyan-400 bg-cyan-400/10 text-cyan-200' : 'border-slate-700 text-slate-300 hover:border-cyan-400 hover:text-white'" x-text="viewportExploded ? 'Assembled' : 'Explode view'"></button>
            <button type="button" @click="toggleViewportCase()" class="rounded-md border px-2.5 py-1.5 text-xs" :class="viewportCaseVisible ? 'border-slate-700 text-slate-300 hover:border-cyan-400 hover:text-white' : 'border-cyan-400 bg-cyan-400/10 text-cyan-200'" x-text="viewportCaseVisible ? 'Hide case' : 'Show case'"></button>
            <button type="button" @click="toggleViewportRgb()" class="rounded-md border px-2.5 py-1.5 text-xs" :class="viewportRgbEnabled ? 'border-fuchsia-400/60 bg-fuchsia-400/10 text-fuchsia-200' : 'border-slate-700 text-slate-300 hover:border-fuchsia-400 hover:text-white'" x-text="viewportRgbEnabled ? 'RGB on' : 'RGB off'"></button>
        </div>

        {{-- WebGL can be unavailable (old GPU, VM, locked-down browser). The
             old code threw out of the mount and left this black rectangle with
             no explanation, so the failure is stated in words instead. --}}
        <div
            class="rounded-xl border border-amber-500/30 bg-amber-500/10 p-4 text-sm text-amber-200"
            x-show="viewportUnavailableReason"
            x-cloak
        >
            <p x-text="viewportUnavailableReason"></p>
        </div>

        {{-- three.js is fetched on first open, so the panel is briefly empty
             by design. A visible "loading" state is better than a black
             rectangle that looks like a broken renderer. --}}
        <div
            class="flex h-[380px] w-full items-center justify-center rounded-xl border border-slate-800 bg-[#0b0d12]"
            x-show="viewportLoading"
            x-cloak
        >
            <p class="text-sm text-slate-500">Loading the 3D view…</p>
        </div>

        <div
            id="pc-viewport"
            class="h-[380px] w-full overflow-hidden rounded-xl border border-slate-800 bg-[#0b0d12]"
            x-show="!viewportUnavailableReason && !viewportLoading"
        ></div>

        <p class="mt-2 text-xs text-slate-500" x-show="!viewportUnavailableReason && !viewportLoading">
            Drag to orbit · scroll to zoom · right-drag to pan
        </p>

        {{-- Parts whose real millimetre dimensions are unknown are labelled as
             unknown rather than omitted. A silent gap in a spec list reads as
             "we have this covered" when it means the opposite. --}}
        <div
            class="mt-3 grid grid-cols-2 gap-2 text-xs"
            x-show="viewportParts && viewportParts.length"
            x-cloak
        >
            <template x-for="part in viewportParts" :key="part.category">
                <div class="rounded-lg bg-slate-900/70 px-3 py-2">
                    <p class="text-slate-500 uppercase tracking-wide" x-text="categoryLabel(part.category)"></p>
                    <p class="font-semibold text-white" x-text="part.name"></p>
                    <p
                        class="text-slate-400"
                        x-text="part.dims
                            ? part.dims.x + ' × ' + part.dims.y + ' × ' + part.dims.z + ' mm'
                            : 'dimensions not published for this part'"
                    ></p>
                </div>
            </template>
        </div>

    @endif

        <div
            class="mt-4"
            x-show="render3dUrl"
            x-cloak
        >
            <p class="mb-2 text-xs font-semibold uppercase tracking-wide text-emerald-400">
                Storefront Render
            </p>

            {{-- x-show guards the empty-src case.

                 render3dUrl is empty whenever /builder/render-capability reports
                 available:false, which it does in production because the render
                 studio is not configured for this site. An <img> with an empty
                 bound src renders as a BROKEN FRAME - measured live as the only
                 broken image on /builder - which looks like a fault in the
                 product rather than a feature that is switched off.

                 Hiding the element when there is no URL is the honest
                 presentation: no render available, so no render claimed. --}}
            <img
                x-show="render3dUrl"
                x-cloak
                :src="render3dUrl"
                alt="Storefront render of the build"
                class="w-full rounded-xl border border-slate-800"
            >

            <div class="mt-2 flex gap-3 text-sm">
                <a
                    :href="render3dUrl"
                    @click.prevent="downloadUrl(render3dUrl)"
                    class="text-emerald-400 hover:text-white"
                >
                    Download
                </a>
                <a
                    :href="render3dUrl"
                    target="_blank"
                    class="text-slate-400 hover:text-white"
                >
                    Open full-size
                </a>
            </div>
        </div>

        <div
            class="mt-4 rounded-xl bg-amber-500/10 p-3 text-sm text-amber-300"
            x-show="render3dError"
            x-cloak
        >
            <p x-text="render3dError"></p>
        </div>

        {{-- Any customer-facing image built from a third-party 3D asset carries
             its credit. Renders nothing when no asset is registered. --}}
        <div x-show="render3dUrl" x-cloak>
            @include('builder.partials.asset-credits')
        </div>

        {{-- THE </div> THAT WAS HERE IS GONE, AND IT WAS BREAKING THE PAGE.

             Measured on the live site at 1280px with Playwright: Build Summary,
             Compatibility, Upgrade Path, Build Health and Expected FPS each rendered
             57px wide and ~1471px tall, stepping sideways by ~81px, while the 3D card
             directly above them was a correct 299px.

             57px x 12 + 11 gaps x 24 = 944px, which is exactly #build-results, and
             ~81px is exactly one 56.67px grid track plus one gap. So those five cards
             were not mis-sized - they had been ejected from their
             `<div class="lg:col-span-4 space-y-6">` column and become DIRECT children
             of the 12-column grid, each confined to a single track.

             The browser confirmed it without inference:

               col-span-4 children: 1  (3D Build View only)
               #build-results children: 7
                 lg:col-span-8, lg:col-span-4, then 5 bare .pctg-card

             Cause: this partial is wrapped in <x-pctg.card>, which emits its own
             <div class="pctg-card"> AND its own closing </div>. The literal </div>
             that sat here was a SECOND close for that same div. The card therefore
             ended early, the column wrapper ended with it, and the browser silently
             discarded the surplus close rather than erroring - which is why the page
             still returned 200 and looked merely "squished" rather than broken.

             Counting <div> against </div> per card in the served HTML pins it exactly:
             card 2 (3D Build View) was the only one at delta -1. --}}

    @if (config('builder.enable_3d_viewport'))
    <div
        class="mt-4 rounded-xl bg-slate-900/60 p-3 text-sm text-slate-400"
        x-show="!viewportOpen"
        x-cloak
    >
        Pick your parts and hit
        <span class="font-semibold text-white">Show</span>
        to preview the physical build at true scale — it re-renders itself every
        time you change a part.
        <template x-if="storefrontRenderAvailable">
            <span>
                Then
                <span class="font-semibold text-white">Storefront Render</span>
                turns the 3D geometry into a photoreal shot.
            </span>
        </template>
    </div>
    @endif

</x-pctg.card>
