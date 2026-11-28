{{--
    PREMIUM SYSTEMS CATALOGUE PAGE.

    NOTE THE LAYOUT: layouts.app is a Blade COMPONENT and renders {{ $slot }}, so
    @extends('layouts.app') throws "Undefined variable $slot". Measured 2026-10-17
    by running the page, not by reading it: every 500 in this file's first render
    was this. Public pages use layouts.seo, which is what featured/index uses too.
--}}
@extends('layouts.seo')

@section('title', 'Premium gaming systems | PCTechGuy')
@section('description', 'Premium custom gaming PCs from PCTechGuy: up to five systems in each resolution tier for gaming, e-gamer, streaming and content creation. Real parts, one complete price.')

@section('content')
<div class="mx-auto max-w-7xl px-4 py-10">

    <header class="mb-8">
        <h1 class="text-3xl font-bold text-white mb-2">Premium Systems</h1>
        <p class="text-slate-400 max-w-3xl">
            Up to five systems in every resolution tier, for every way you play. Every machine is assembled
            from parts we actually stock, priced as one complete system, and built and tested before it ships.
        </p>
    </header>

    @unless ($databaseReachable)
        <div class="mb-6 rounded-lg border border-amber-500/40 bg-amber-500/10 p-4 text-amber-200 text-sm">
            <strong>Live pricing is temporarily unavailable.</strong>
            The prices below come from the catalogue file generated
            @if ($generatedAt)
                on {{ \Carbon\Carbon::parse($generatedAt)->format('j M Y, H:i') }}
            @else
                on an earlier date
            @endif
            — they will be refreshed as soon as our systems are reachable. Nothing here is a placeholder or an
            estimate; each figure is the complete price of a real, buildable machine as at that date.
        </div>
    @endunless

    @if ($empty)
        <p class="text-slate-400">No systems match that combination. Clear the filters to see the full range.</p>
    @else

        {{-- Filters. The axes are the same ones the catalogue is built on, so a
             combination that offers nothing is never offered as a filter. --}}
        <form method="get" action="/premium" class="mb-8 flex flex-wrap gap-3 items-end">
            <div>
                <label class="block text-xs uppercase tracking-wider text-slate-400 mb-1" for="usage">Built for</label>
                <select id="usage" name="usage" class="bg-slate-800 border border-slate-700 rounded-md px-3 py-2 text-sm text-slate-200">
                    <option value="">Every use</option>
                    @foreach ($usages as $key => $label)
                        <option value="{{ $key }}" @selected($usage === $key)>{{ $label }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label class="block text-xs uppercase tracking-wider text-slate-400 mb-1" for="tier">Resolution</label>
                <select id="tier" name="tier" class="bg-slate-800 border border-slate-700 rounded-md px-3 py-2 text-sm text-slate-200">
                    <option value="">Every resolution</option>
                    @foreach ($tiers as $key => $label)
                        <option value="{{ $key }}" @selected($tier === $key)>{{ $label }}</option>
                    @endforeach
                </select>
            </div>
            <button type="submit" class="btn btn-primary">Show systems</button>
            @if ($usage || $tier)
                <a href="/premium" class="text-sm text-slate-400 hover:text-slate-200 underline">Clear</a>
            @endif
        </form>

        <p class="text-sm text-slate-500 mb-8">{{ $total }} system(s) shown.</p>

        @foreach ($cells as $cell)
            <section class="mb-12">
                <h2 class="text-xl font-semibold text-white mb-1">
                    {{ $cell['usageLabel'] }} &middot; {{ $cell['tierLabel'] }}
                </h2>
                <p class="text-xs text-slate-500 mb-4">
                    Guide range &pound;{{ number_format($cell['bandMin'], 0) }} &ndash; &pound;{{ number_format($cell['bandMax'], 0) }}.
                    Every system below is built from stocked parts.
                </p>

                <div class="grid gap-6 sm:grid-cols-2 lg:grid-cols-3">
                    @foreach ($cell['systems'] as $system)
                        <article class="rounded-xl border border-slate-800 bg-slate-900/60 overflow-hidden flex flex-col">
                            @if ($system['image'])
                                <img src="{{ $system['image'] }}" alt="{{ $system['imageAlt'] }}" loading="lazy"
                                     class="w-full h-40 object-cover bg-slate-950" />
                            @else
                                {{-- No invented product photography. An empty frame is honest; a
                                     stock image of a different machine is not. --}}
                                <div class="w-full h-40 bg-slate-950 flex items-center justify-center text-slate-600 text-xs">
                                    Image to be added
                                </div>
                            @endif

                            <div class="p-4 flex flex-col flex-1">
                                <h3 class="text-sm font-semibold text-white mb-1">{{ $system['name'] }}</h3>

                                <p class="text-2xl font-bold text-white mb-1">
                                    &pound;{{ number_format($system['price'], 2) }}
                                </p>
                                <p class="text-[11px] text-slate-500 mb-3">Complete system price, including build, testing and delivery.</p>

                                <dl class="text-[11px] text-slate-400 space-y-1 mb-3">
                                    @if ($system['gpu'])
                                        <div><dt class="inline text-slate-500">Graphics: </dt><dd class="inline">{{ $system['gpu'] }}</dd></div>
                                    @endif
                                    @if ($system['cpu'])
                                        <div><dt class="inline text-slate-500">Processor: </dt><dd class="inline">{{ $system['cpu'] }}</dd></div>
                                    @endif
                                    @if ($system['ram'])
                                        <div><dt class="inline text-slate-500">Memory: </dt><dd class="inline">{{ $system['ram'] }}</dd></div>
                                    @endif
                                </dl>

                                <details class="mb-3">
                                    <summary class="text-[11px] text-slate-400 cursor-pointer hover:text-slate-200">
                                        Everything in this machine ({{ count($system['parts']) }} parts)
                                    </summary>
                                    <ul class="mt-2 space-y-1 text-[11px] text-slate-400">
                                        @foreach ($system['parts'] as $part)
                                            <li class="flex justify-between gap-2">
                                                <span class="text-slate-500">{{ ucfirst((string) $part['category']) }}</span>
                                                <span class="text-right">{{ $part['name'] }}</span>
                                            </li>
                                        @endforeach
                                    </ul>
                                </details>

                                @if ($system['aboveBandMax'])
                                    <p class="text-[11px] text-amber-400/90 mb-3">
                                        Priced above the &pound;{{ number_format($system['bandMax'], 0) }} guide for
                                        {{ $cell['tierLabel'] }} — it is the better machine at the top of this tier,
                                        not a mislabelled cheaper one.
                                    </p>
                                @endif

                                <div class="mt-auto flex gap-2">
                                    <a href="/premium/{{ $system['ref'] }}/preset" class="btn btn-primary text-xs"
                                       data-preset="{{ $system['ref'] }}">Open in the builder</a>
                                    <a href="/contact?system={{ urlencode($system['ref']) }}" class="btn text-xs">Enquire</a>
                                </div>
                            </div>
                        </article>
                    @endforeach
                </div>
            </section>
        @endforeach
    @endif

    <p class="text-xs text-slate-500 mt-8 max-w-3xl">
        Prices are complete system prices and include our build, testing and delivery. We do not quote a
        machine we cannot source, and every system listed here has been assembled from parts in our catalogue.
    </p>
</div>
@endsection
