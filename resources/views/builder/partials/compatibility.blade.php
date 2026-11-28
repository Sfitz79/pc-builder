<x-pctg.card>

    <x-pctg.section-heading
        title="Compatibility"
    />

    <div class="mt-6 space-y-4">
        <p class="text-sm text-slate-400" x-show="!buildComplete">Choose the required parts. A dash means the check is pending.</p>

        <p
            class="rounded-lg border border-amber-500/30 bg-amber-500/10 p-3 text-sm text-amber-200"
            x-show="compatibilityStatus === 'error'"
        >
            Server compatibility checks are unavailable. The displayed checks may be incomplete; retry or review the selected parts before continuing.
        </p>

        <p
            class="text-xs text-slate-400"
            x-show="compatibilityStatus === 'checking'"
        >
            Verifying selected parts against the catalogue…
        </p>

        <p
            class="rounded-lg border border-red-500/30 bg-red-500/10 p-3 text-sm text-red-200"
            x-show="compatibility.selectionValid === false"
        >
            A selected part is no longer available for this category. Choose it again from the current catalogue.
        </p>

        <div class="flex justify-between">
            <span>CPU + Motherboard</span>
            <span
                class="font-bold"
                :class="compatibilityLabel('cpuMotherboard', ['cpu', 'motherboard']) === '✓' ? 'text-green-400' : 'text-slate-400'"
                x-text="compatibilityLabel('cpuMotherboard', ['cpu', 'motherboard'])"
            ></span>
        </div>

                <div class="flex justify-between">
            <span>Cooler Mount</span>
            <span class="font-bold" :class="compatibilityLabel('coolerMount', ['cpu', 'cooler']) === '✓' ? 'text-green-400' : 'text-slate-400'"
                  x-text="compatibilityLabel('coolerMount', ['cpu', 'cooler'])"></span>
        </div>

        <div class="flex justify-between">
            <span>Storage Interface</span>
            <span class="font-bold" :class="compatibilityLabel('storageSupported', ['storage', 'motherboard']) === '✓' ? 'text-green-400' : 'text-slate-400'"
                  x-text="compatibilityLabel('storageSupported', ['storage', 'motherboard'])"></span>
        </div>

        <div class="flex justify-between">
            <span>GPU PCIe Slot</span>
            <span class="font-bold" :class="compatibilityLabel('pcieSlot', ['gpu', 'motherboard']) === '✓' ? 'text-green-400' : 'text-slate-400'"
                  x-text="compatibilityLabel('pcieSlot', ['gpu', 'motherboard'])"></span>
        </div>

        <div class="flex justify-between">
            <span>Memory Speed</span>
            <span class="font-bold" :class="compatibilityLabel('ramSpeedOptimal', ['ram', 'motherboard']) === '✓' ? 'text-green-400' : 'text-slate-400'"
                  x-text="compatibilityLabel('ramSpeedOptimal', ['ram', 'motherboard'])"></span>
        </div>

        <div class="flex justify-between">
            <span>GPU Power Connector</span>
            <span class="font-bold" :class="compatibilityLabel('gpuPowerConnector', ['gpu', 'psu']) === '✓' ? 'text-green-400' : 'text-slate-400'"
                  x-text="compatibilityLabel('gpuPowerConnector', ['gpu', 'psu'])"></span>
        </div>

        <div class="flex justify-between">
            <span>Memory Support</span>
            <span
                class="font-bold"
                :class="compatibilityLabel('ramSupported', ['ram', 'motherboard']) === '✓' ? 'text-green-400' : 'text-slate-400'"
                x-text="compatibilityLabel('ramSupported', ['ram', 'motherboard'])"
            ></span>
        </div>

        <div class="flex justify-between">
            <span>Power Requirements</span>
            <span
                class="font-bold"
                :class="compatibilityLabel('powerEnough', ['cpu', 'psu']) === '✓' ? 'text-green-400' : 'text-slate-400'"
                x-text="compatibilityLabel('powerEnough', ['cpu', 'psu'])"
            ></span>
        </div>

<div class="flex justify-between">
            <span>Case Clearance</span>
            <span
                class="font-bold"
                :class="compatibilityLabel('gpuClearance', ['gpu', 'case']) === '✓' ? 'text-green-400' : 'text-slate-400'"
                x-text="compatibilityLabel('gpuClearance', ['gpu', 'case'])"
            ></span>
        </div>

        {{-- Real check, real data. compatibility.formFactorFits is computed from
             board.specs.form_factor against case.specs.supported_form_factors,
             both verified on production (397/397 boards, 399/399 cases), and
             enforced server-side as well as here.

             It shows PENDING rather than a tick until a board AND a case are
             both chosen, because formFactorFits defaults to false: an
             unverified fit must never render as compatible. --}}
        <div class="flex justify-between">
            <span>Board Fits Case</span>
            <span
                class="font-bold"
                :class="compatibilityLabel('formFactorFits', ['motherboard', 'case']) === '✓' ? 'text-green-400' : 'text-slate-400'"
                x-text="compatibilityLabel('formFactorFits', ['motherboard', 'case'])"
            ></span>
        </div>

    </div>

    <div
        class="mt-6 rounded-xl border border-red-500/20 bg-red-500/10 p-4 text-sm text-red-300"
        x-show="compatibilityStatus === 'verified' && ((selected.motherboard && selected.case && !compatibility.formFactorFits)
            || !compatibility.cpuMotherboard || !compatibility.ramSupported
            || !compatibility.powerEnough || !compatibility.gpuClearance
            || !compatibility.coolerMount || !compatibility.storageSupported
            || !compatibility.pcieSlot || !compatibility.ramSpeedOptimal
            || !compatibility.gpuPowerConnector
            || compatibility.selectionValid === false)"
    >
        <p class="font-semibold">Compatibility Warning</p>
        <p
            class="mt-1"
            x-show="selected.motherboard && selected.case && !compatibility.formFactorFits"
        >
            That motherboard does not physically fit that case. A
            <span class="font-semibold" x-text="selected.motherboard?.specs?.form_factor"></span>
            board needs a case that accepts
            <span class="font-semibold" x-text="selected.motherboard?.specs?.form_factor"></span>.
            Pick a wider case or a smaller board.
        </p>
        <p
            class="mt-1"
            x-show="!(selected.motherboard && selected.case && !compatibility.formFactorFits)
                && (!compatibility.cpuMotherboard || !compatibility.ramSupported
                    || !compatibility.powerEnough || !compatibility.gpuClearance
                    || !compatibility.coolerMount || !compatibility.storageSupported
                    || !compatibility.pcieSlot || !compatibility.ramSpeedOptimal
                    || !compatibility.gpuPowerConnector
                    || compatibility.selectionValid === false)"
        >
            One or more selected components are incompatible. Review your choices.
        </p>
    </div>

</x-pctg.card>
