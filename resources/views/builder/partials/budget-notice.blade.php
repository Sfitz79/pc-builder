{{--
     SHARED TAIL OF THE AI WIZARD — generation error, budget floor notice and the
     generated-build confirmation.

     Extracted from ai-wizard.blade.php because that file now branches on
     segment, and the three blocks below are identical for both product lines.
     Duplicating them would have meant fixing a wording bug in one branch only,
     which is how the two halves drift apart.

     Deliberately NOT themed to the segment: red here means the request FAILED
     and amber means the budget was corrected. Those are semantic colours, not
     brand colours, so they stay red and amber in PCTG Business too. Re-painting
     an error red as blue would remove the one signal the customer needs.
--}}

{{--
     THE PRICE BANDS ARE THE BUILT-IN FIGURES, NOT A FRESH MEASUREMENT.

     /builder/bands could not be reached, so the slider is running on numbers
     compiled into the bundle. Those were measured on a past date against the
     live catalogue, and they can be wrong in the direction that costs us a
     sale: too high a floor refuses a budget we can actually build.

     Announced rather than swallowed (Rule 5 - a silent fallback that changes
     what the customer sees is a failure, not a pass). Amber, not red, because
     the build still works; this says the FLOOR is unverified, not that
     anything is broken.
--}}
<div
    x-show="bandsStale"
    x-cloak
    role="status"
    aria-live="polite"
    class="mt-4 rounded-xl border border-amber-500/40 bg-amber-500/10 p-3 text-sm text-amber-100"
>
    We could not reach our live price checker just now, so the minimum budget
    shown here is the last figure we measured rather than a fresh one. It may be
    slightly too high. Your quote at checkout is always priced from the live
    catalogue.
</div>

<p
    x-show="generationError"
    x-cloak
    role="alert"
    aria-live="assertive"
    class="mt-3 rounded-lg border border-red-500/40 bg-red-500/10 p-3 text-sm text-red-300"
    x-text="generationError"
></p>

{{-- Below the honest minimum: say why, in plain English, and offer the
     part-new/part-used route on WhatsApp rather than leaving the customer
     at a dead end. --}}
<div
    x-show="budgetNotice"
    x-cloak
    x-transition
    class="mt-4 rounded-xl border border-amber-500/50 bg-amber-500/10 p-4"
    role="status"
    aria-live="polite"
>
    <div class="flex items-start gap-3">
        <span class="mt-0.5 text-lg" aria-hidden="true">⚠️</span>

        <div class="flex-1">
            <p
                class="font-semibold text-amber-200"
                x-text="budgetNotice
                    ? 'We have moved your budget to ' + money(budgetNotice.min)
                    : ''"
            ></p>

            <p
                class="mt-1 text-sm text-amber-100/90"
                x-text="budgetNotice ? budgetNotice.message : ''"
            ></p>

            <div
                x-show="budgetNotice && budgetNotice.hybrid"
                class="mt-3 rounded-lg border border-amber-500/30 bg-black/20 p-3"
            >
                <p
                    class="text-sm font-semibold text-white"
                    x-text="budgetNotice && budgetNotice.hybrid
                        ? budgetNotice.hybrid.headline
                        : ''"
                ></p>

                <p
                    class="mt-1 text-sm text-slate-300"
                    x-text="budgetNotice && budgetNotice.hybrid
                        ? budgetNotice.hybrid.message
                        : ''"
                ></p>

                <a
                    class="mt-3 inline-flex items-center gap-2 rounded-lg bg-emerald-500 px-4 py-2 text-sm font-bold text-white hover:bg-emerald-400"
                    :href="budgetNotice && budgetNotice.hybrid
                        ? budgetNotice.hybrid.whatsapp_url
                        : '#'"
                    target="_blank"
                    rel="noopener"
                >
                    <span aria-hidden="true">💬</span>
                    Message us on WhatsApp
                </a>
            </div>

            <button
                type="button"
                class="mt-3 text-sm text-slate-400 underline hover:text-slate-200"
                @click="dismissBudgetNotice()"
            >
                Got it
            </button>
        </div>
    </div>
</div>

<p
    class="mt-4 text-sm font-medium text-emerald-400"
    x-show="aiRecommendation && aiRecommendation.complete === true && aiRecommendation.total && !loading"
    x-cloak
>
    ✓ Build generated — £<span x-text="aiRecommendation ? aiRecommendation.total.toLocaleString() : ''"></span> total · review your parts below
</p>
