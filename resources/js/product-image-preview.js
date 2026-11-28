// Teleport the preview outside scrolling cards and transformed ancestors.
window.productImagePreview = () => ({
    visible: false,
    image: '',
    title: '',
    failed: false,
    position: '',
    timer: null,
    open(image, title, trigger) {
        if (!image) return;
        window.dispatchEvent(new CustomEvent('pctg:close-product-preview'));
        this.cancelClose();
        this.failed = false;
        this.image = image;
        this.title = title || 'Product';
        const rect = trigger.getBoundingClientRect();
        const width = Math.min(360, window.innerWidth - 24);
        let height = Math.min(440, window.innerHeight - 24);
        let left = rect.right + 12;
        if (left + width > window.innerWidth - 12) left = rect.left - width - 12;
        left = Math.max(12, Math.min(left, window.innerWidth - width - 12));
        let top = Math.max(12, Math.min(rect.top, window.innerHeight - height - 12));
        if (rect.right + width + 24 > window.innerWidth && rect.left < width + 24) {
            const below = window.innerHeight - rect.bottom - 24;
            const above = rect.top - 24;
            height = Math.min(height, Math.max(below, above));
            top = below >= above ? rect.bottom + 12 : Math.max(12, rect.top - height - 12);
        }
        this.position = `left:${left}px;top:${top}px;width:${width}px;max-height:${height}px`;
        this.visible = true;
    },
    init() {
        this.onClose = () => this.close();
        window.addEventListener('pctg:close-product-preview', this.onClose);
    },
    destroy() {
        this.cancelClose();
        window.removeEventListener('pctg:close-product-preview', this.onClose);
    },
    cancelClose() { clearTimeout(this.timer); },
    scheduleClose() { this.cancelClose(); this.timer = setTimeout(() => this.close(), 180); },
    close() { this.cancelClose(); this.visible = false; },
});

// Render stored catalogue details as text, including specs absent from the model name.
window.componentDetails = (item, category) => {
    if (!item) return '';
    const labels = { memory: 'VRAM', chipset: 'Chipset', length: 'Length',
        speed: 'Speed', capacity: 'Capacity', cas_latency: 'CL', cas: 'CL', cl: 'CL',
        latency: 'Latency', timings: 'Timings', casLatency: 'CL' };
    const specs = item.specs || {};
    const details = Object.entries(specs)
        .filter(([key]) => !/^(range_|import_|availability_|price_|supplier|source|cost|margin|feed|evidence)|(?:_source|_evidence)$/i.test(key))
        .filter(([, value]) => ['string', 'number'].includes(typeof value) && String(value).trim())
        .map(([key, value]) => `${labels[key] || key.replaceAll('_', ' ')}: ${value}`);
    if (category === 'ram' && !Object.keys(specs).some(key => /cas|latency|timings|^cl$/i.test(key))
        && !/\bCL\s*\d+/i.test(`${item.name} ${item.tags || ''}`)) details.push('CL not listed');
    if (item.tags && !Object.values(specs).some(value => String(value) === item.tags)) details.unshift(item.tags);
    return details.join(' · ');
};
