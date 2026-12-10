import assert from 'node:assert/strict';
import test from 'node:test';

globalThis.window = {};
await import('../../resources/js/builder.js');

const board = { socket: 'AM4', memory_slot_format: 'DIMM', specs: { memory_type: 'DDR4-SDRAM' } };
const short = { ram_type: 'DDR4', memory_module_format: 'SO-DIMM' };
const desktop = { ram_type: 'DDR4', memory_module_format: 'DIMM' };

test('selectors filter physical memory fit in either selection order', () => {
    const state = window.builderState();
    state.selected.motherboard = board;
    state.currentCategory = 'ram';
    assert.equal(state.matchesSelectedCompatibility(short), false);
    assert.equal(state.matchesSelectedCompatibility(desktop), true);

    state.selected.motherboard = null;
    state.selected.ram = short;
    state.currentCategory = 'motherboard';
    assert.equal(state.matchesSelectedCompatibility(board), false);
    assert.equal(state.matchesSelectedCompatibility({ ...board, memory_slot_format: 'SO-DIMM' }), true);
});

test('an existing mismatched selection fails the immediate compatibility check', () => {
    const state = window.builderState();
    state.selected.motherboard = board;
    state.selected.ram = short;
    state.validateServerSide = () => {};
    state.validateBuild();
    assert.equal(state.compatibility.ramSupported, false);

    state.selected.ram = desktop;
    state.validateBuild();
    assert.equal(state.compatibility.ramSupported, true);
});
