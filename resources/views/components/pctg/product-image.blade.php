@props(['source', 'name'])
<div x-data="productImagePreview()" class="pctg-product-image"
     @keydown.escape.window="close()" @scroll.window="close()" @resize.window="close()">
    <button type="button" class="pctg-product-thumbnail" :disabled="!({{ $source }})"
            :aria-label="'Enlarge image of ' + ({{ $name }})" :aria-expanded="visible.toString()"
            @pointerenter="if ($event.pointerType !== 'touch') open({{ $source }}, {{ $name }}, $el)"
            @mouseleave="scheduleClose()" @focus="open({{ $source }}, {{ $name }}, $el)"
            @blur="scheduleClose()" @click.stop="open({{ $source }}, {{ $name }}, $el)">
        <template x-if="{{ $source }}">
            <img :src="{{ $source }}" alt="" loading="lazy" class="h-full w-full object-contain"
                 @@error="$el.parentElement.classList.add('img-fallback')">
        </template>
        <template x-if="!({{ $source }})">
            <span aria-hidden="true" class="text-xs text-slate-500">No image</span>
        </template>
    </button>
    <template x-teleport="body">
        <div x-show="visible" x-cloak class="pctg-product-zoom" :style="position"
             role="region" :aria-label="'Enlarged image of ' + title"
             @mouseenter="cancelClose()" @mouseleave="scheduleClose()"
             @focusin="cancelClose()" @focusout="scheduleClose()"
             @click.outside="if (!$event.target.closest('.pctg-product-thumbnail')) close()">
            <button type="button" class="pctg-product-zoom-close" aria-label="Close image preview" @click="close()">&times;</button>
            <img :src="image || null" :alt="title" x-show="!failed" @@error="failed = true" @load="failed = false">
            <p x-show="failed" class="p-6 text-center">Image preview is unavailable.</p>
            <p class="pctg-product-zoom-caption" x-text="title"></p>
        </div>
    </template>
</div>
