import assert from 'node:assert/strict';
import { beforeEach, test } from 'node:test';

globalThis.window = globalThis;
globalThis.document = { addEventListener() {}, body: { style: {} }, getElementById: () => null };

const { default: spotlight, parseShortcut, shortcutLabel } = await import('../../resources/js/spotlight.js');

let palette;
let opened;

function row(id, hasActions = false) {
    const attributes = {
        'data-spotlight-row': id,
        'data-spotlight-has-actions': hasActions ? '1' : '0',
        'data-spotlight-payload': '{"kind":"record"}',
    };

    return { getAttribute: (name) => attributes[name] ?? null, click: () => opened.push(id) };
}

// What Livewire does when a response arrives: new rows for the query it searched.
function render(query, ids, { group = '', hasActions = false } = {}) {
    palette.rows = ids.map((id) => row(id, hasActions));
    palette.$refs.list.dataset = { spotlightQuery: query, spotlightGroup: group };
    palette.onMorphed();
}

function type(value) {
    palette.$refs.input.value = value;
    palette.onQueryInput();
}

function press(key, extra = {}) {
    const event = { key, defaultPrevented: false, preventDefault() { this.defaultPrevented = true; }, ...extra };
    palette.handleListKey(event);
    return event;
}

beforeEach(() => {
    opened = [];
    palette = spotlight();
    Object.assign(palette, {
        rows: [],
        rowElements() { return this.rows; },
        recomputeAnnouncement() {},
        scheduleLoadActions() {},
        $nextTick: (callback) => callback(),
        $wire: { set() {} },
        $refs: { input: { value: '', focus() {} }, list: { dataset: {}, scrollTop: 0 } },
        isOpen: true,
    });
    render('', ['recent-1', 'recent-2']);
});

test('highlights the first new row after the results change', () => {
    press('ArrowDown');
    assert.equal(palette.highlightedId, 'recent-2');

    type('abc');
    // The old row is still in the list, but it is not the first one any more.
    render('abc', ['new-1', 'recent-2']);

    assert.equal(palette.highlightedId, 'new-1');
});

test('keeps the highlight when a morph does not change the results', () => {
    press('ArrowDown');
    render('', ['recent-1', 'recent-2']);

    assert.equal(palette.highlightedId, 'recent-2');
});

test('an Enter pressed before the results arrive opens the first new row once', () => {
    type('abc');
    press('Enter');
    assert.deepEqual(opened, []);

    // An older response must not trigger it.
    render('ab', ['stale-1']);
    assert.deepEqual(opened, []);

    render('abc', ['new-1', 'new-2']);
    render('abc', ['new-1', 'new-2']);
    assert.deepEqual(opened, ['new-1']);
});

test('an early Enter is dropped when the query changes again or the palette closes', () => {
    type('abc');
    press('Enter');
    type('abcd');
    render('abc', ['old-1']);
    render('abcd', ['new-1']);

    type('xyz');
    press('Enter');
    palette.close();
    palette.isOpen = true;
    render('xyz', ['new-2']);

    assert.deepEqual(opened, []);
});

test('Enter that confirms IME composition does not open a row', () => {
    press('Enter', { isComposing: true });
    assert.deepEqual(opened, []);

    press('Enter');
    assert.deepEqual(opened, ['recent-1']);
});

test('requests row actions only for a row that has them', () => {
    const requested = [];
    palette.$wire = { loadActionsForFocused: (id) => { requested.push(id); } };
    palette.usesMobileSheet = () => false;

    palette.loadActionsForCurrentRow();
    assert.deepEqual(requested, []);

    render('abc', ['new-1'], { hasActions: true });
    palette.loadActionsForCurrentRow();
    assert.deepEqual(requested, ['new-1']);

    // On the mobile sheet, actions open only from the three-dot button.
    palette.usesMobileSheet = () => true;
    render('abcd', ['new-2'], { hasActions: true });
    palette.loadActionsForCurrentRow();
    assert.deepEqual(requested, ['new-1']);
    palette.toggleActions('new-2');
    assert.deepEqual(requested, ['new-1', 'new-2']);
});

test('shows the configured shortcut the way the platform writes it', () => {
    const cases = [
        ['mod+k', true, '⌘K'],
        ['mod+k', false, 'Ctrl K'],
        ['mod+shift+k', true, '⇧⌘K'],
        ['mod+shift+k', false, 'Ctrl Shift K'],
        ['alt+/', false, 'Alt /'],
    ];

    for (const [keys, isApple, expected] of cases) {
        assert.equal(shortcutLabel(parseShortcut(keys), isApple), expected);
    }
});

test('a still pointer does not steal the highlight while an action has the focus', () => {
    palette.submenuItems = () => [{ focus: () => palette.highlightFromPointer('recent-2') }];
    palette.focusFirstSubmenuItem();
    assert.equal(palette.highlightedId, 'recent-1');

    palette.close();
    palette.highlightFromPointer('recent-2');
    assert.equal(palette.highlightedId, 'recent-2');
});

test('uses the shortcut that Filament passes to the page', () => {
    window.filamentData = { spotlightConfig: { shortcut: { keys: 'mod+shift+p' } } };
    assert.deepEqual(spotlight().binding, { mod: true, shift: true, alt: false, key: 'p' });
    delete window.filamentData;
});

test('Enter waits for the rows of the group that was just chosen', () => {
    type('abc');
    render('abc', ['shipment-1', 'contact-1']);
    palette.usesMobileSheet = () => false;

    palette.viewAll('contacts');
    press('Enter');
    assert.deepEqual(opened, []);

    render('abc', ['contact-1', 'contact-2'], { group: 'contacts' });
    assert.deepEqual(opened, ['contact-1']);
});

test('typing drops the chosen group, so Enter does not wait for it', () => {
    palette.showGroup('contacts');
    type('abc');
    render('abc', ['new-1']);
    press('Enter');

    assert.deepEqual(opened, ['new-1']);
});

test('opening the palette again shows every group', () => {
    const sent = [];
    palette.$wire = { set: (...args) => { sent.push(args); } };
    palette.showGroup('contacts');
    palette.close();
    globalThis.document.activeElement = null;
    palette.open();

    assert.deepEqual(sent.at(-1), ['activeGroup', null]);
});

test('announces a failed group next to the results of the others', () => {
    const failed = { textContent: ' Could not search Shipment. ' };
    const groups = [{ querySelector: () => failed }, { querySelector: () => null }];
    palette.$refs.modal = {
        querySelectorAll: (selector) => (selector === '.spotlight-group' ? groups : [row('a'), row('b')]),
    };
    spotlight().recomputeAnnouncement.call(palette);

    assert.equal(palette.resultsAnnouncement, '2 results in 1 groups. Could not search Shipment.');
});
