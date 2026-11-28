@props([
    'buildTotal' => null,
    'href' => '/builder/checkout',
    'live' => false,
])

<footer
    class="
        sticky
        bottom-0
        z-40
        border-t
        border-slate-800
        bg-[#0b0d12]/90
        backdrop-blur-xl
    "
>
    <div
        class="
            flex
            flex-wrap
            items-center
            justify-between
            gap-4
            px-4
            py-4
            lg:px-6
        "
    >
        <div>
            <p class="text-xs text-slate-500">Estimated Total</p>
            @if ($live)
                <p class="text-2xl font-bold" x-text="$store.checkout.totalLabel"></p>
            @else
                {{-- Literal em dash character, not the '&mdash;' entity. Rendered
                     through {{ }}, an entity becomes '&amp;mdash;' and the
                     customer sees the raw text. Same bug as metrics-bar. --}}
                <p class="text-2xl font-bold" x-text="livePrice ? Number(livePrice.total).toLocaleString('en-GB', {style: 'currency', currency: 'GBP'}) : '—'"></p>
            @endif
        </div>

        <div class="hidden text-xs text-slate-500 md:block">
@if ($live)
                Built &amp; tested in the UK &middot; UK delivery included &middot; Two-year warranty
            @else
                <span x-text="checkoutReady ? 'Ready to review at checkout' : 'Select your parts to get a complete quote'"></span>
            @endif
        </div>

        @if ($live)
            <x-pctg.button :href="$href">Checkout</x-pctg.button>
        @else
            <x-pctg.button type="button" @click="checkout()" x-bind:disabled="!checkoutReady" class="disabled:opacity-50 disabled:cursor-not-allowed">Checkout</x-pctg.button>
        @endif
    </div>
</footer>
