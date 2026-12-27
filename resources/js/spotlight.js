/**
 * Spotlight palette Alpine component.
 *
 * Owns: keyboard navigation, focus management, body-scroll lock, ARIA live
 * announcements, focus trap, and the `spotlight:dispatch` browser-event consumer
 * that turns server-validated directives into actual navigation / event emission.
 *
 * - Parses `mod+shift+k` style bindings (mirrors PHP KeyBindingParser)
 * - Cycles Tab focus inside the modal (no library)
 * - Acts only on rows that belong to the typed query; an earlier Enter waits
 */
const SHORTCUT_INPUT_TARGETS = ['INPUT', 'TEXTAREA'];
const FOCUSABLE_SELECTOR = [
    'a[href]',
    'button:not([disabled])',
    'input:not([disabled]):not([type="hidden"])',
    'select:not([disabled])',
    'textarea:not([disabled])',
    '[tabindex]:not([tabindex="-1"])',
].join(',');

const MOD_TOKENS = ['mod', 'cmd', 'meta', 'ctrl', 'control'];
const ALT_TOKENS = ['alt', 'option', 'opt'];

// Filament prints the script data of every plugin into `window.filamentData`.
function spotlightConfig() {
    return window.filamentData?.spotlightConfig;
}

function parseShortcut(raw) {
    const value = (typeof raw === 'string' ? raw : 'mod+k').toLowerCase().trim();
    if (!value) return defaultBinding();

    const parts = value.split('+').map((p) => p.trim()).filter(Boolean);
    if (!parts.length) return defaultBinding();

    const key = parts.pop();
    if (!key || MOD_TOKENS.includes(key) || ALT_TOKENS.includes(key) || key === 'shift') {
        return defaultBinding();
    }

    return {
        mod: parts.some((p) => MOD_TOKENS.includes(p)),
        shift: parts.includes('shift'),
        alt: parts.some((p) => ALT_TOKENS.includes(p)),
        key,
    };
}

function defaultBinding() {
    return { mod: true, shift: false, alt: false, key: 'k' };
}

function matchesShortcut(event, binding) {
    const modPressed = event.metaKey || event.ctrlKey;
    if (binding.mod && !modPressed) return false;
    if (!binding.mod && modPressed) return false;
    if (binding.shift !== event.shiftKey) return false;
    if (binding.alt !== event.altKey) return false;
    return event.key.toLowerCase() === binding.key;
}

// Write a binding the way the platform does: `⇧⌘K` on Apple, `Ctrl Shift K` elsewhere.
function shortcutLabel(binding, isApple) {
    const key = binding.key.length === 1
        ? binding.key.toUpperCase()
        : binding.key.charAt(0).toUpperCase() + binding.key.slice(1);

    if (isApple) {
        return (binding.alt ? '⌥' : '') + (binding.shift ? '⇧' : '') + (binding.mod ? '⌘' : '') + key;
    }

    return [binding.mod && 'Ctrl', binding.alt && 'Alt', binding.shift && 'Shift', key].filter(Boolean).join(' ');
}

function isApplePlatform() {
    const platform = navigator.userAgentData?.platform || navigator.platform || '';

    return /mac|iphone|ipad|ipod/i.test(platform);
}

function spotlightTrigger() {
    return {
        shortcutLabel: shortcutLabel(
            parseShortcut(spotlightConfig()?.shortcut?.keys ?? 'mod+k'),
            isApplePlatform(),
        ),
    };
}

function spotlight() {
    return {
        isOpen: false,
        highlightedId: null,
        previouslyFocused: null,
        binding: parseShortcut(spotlightConfig()?.shortcut?.keys ?? 'mod+k'),
        resultsAnnouncement: '',
        openSubmenuFor: null,
        submenuLoading: false,
        // Query of an Enter pressed before its results arrived, or null.
        pendingEnterQuery: null,
        // Group key last asked from the server, or null for every group.
        requestedGroup: null,
        _renderedResultsKey: null,
        _stopMorphHook: null,
        _globalKeyHandler: null,
        _syncViewport: null,
        _ignorePointerHighlight: false,
        _ignorePointerHighlightTimer: null,

        get highlightedRowDomId() {
            if (!this.highlightedId) return null;
            return 'spotlight-result-' + this.highlightedId.replace('::', '-');
        },

        init() {
            this._globalKeyHandler = (event) => this.handleGlobalKey(event);
            window.addEventListener('keydown', this._globalKeyHandler);

            this._stopMorphHook = window.Livewire?.hook('morphed', ({ component }) => {
                if (component.id === this.$wire.$id) {
                    this.onMorphed();
                }
            });

            // Auto-load per-row actions whenever the highlight changes. Debounce
            // so arrow-key spamming doesn't fire a request per intermediate row.
            this.$watch('highlightedId', () => this.scheduleLoadActions());
        },

        destroy() {
            window.removeEventListener('keydown', this._globalKeyHandler);
            this._stopMorphHook?.();
            this.untrackViewport();
            clearTimeout(this._loadActionsTimer);
            if (this._ignorePointerHighlightTimer) {
                clearTimeout(this._ignorePointerHighlightTimer);
            }
        },

        open() {
            if (this.isOpen) return;
            this.previouslyFocused = document.activeElement;
            this.isOpen = true;
            // The query stays from the last time, but a filter would hide results.
            if (this.requestedGroup !== null) this.showGroup(null);
            document.body.style.overflow = 'hidden';
            this.trackViewport();
            this.$nextTick(() => {
                this.$refs.input?.focus();
                this._renderedResultsKey = this.resultsKey();
                this.recomputeAnnouncement(true);
                this.ensureHighlight();
            });
        },

        close() {
            if (!this.isOpen) return;
            this.isOpen = false;
            document.body.style.overflow = '';
            this.untrackViewport();
            this.pendingEnterQuery = null;
            this.highlightedId = null;
            this.resultsAnnouncement = '';
            this.openSubmenuFor = null;
            this.submenuLoading = false;
            this._ignorePointerHighlight = false;
            if (this._ignorePointerHighlightTimer) {
                clearTimeout(this._ignorePointerHighlightTimer);
                this._ignorePointerHighlightTimer = null;
            }
            if (this.previouslyFocused?.focus) {
                this.previouslyFocused.focus();
            }
        },

        // The iOS keyboard covers the page without resizing it: only the visual
        // viewport shrinks. The mobile sheet follows these variables, and falls
        // back to `100dvh` where the API is missing.
        trackViewport() {
            const viewport = window.visualViewport;
            if (!viewport || this._syncViewport) return;

            this._syncViewport = () => {
                const style = this.$refs.overlay?.style;
                style?.setProperty('--spotlight-viewport-height', `${viewport.height}px`);
                style?.setProperty('--spotlight-viewport-top', `${viewport.offsetTop}px`);
            };
            viewport.addEventListener('resize', this._syncViewport);
            viewport.addEventListener('scroll', this._syncViewport);
            this._syncViewport();
        },

        untrackViewport() {
            if (!this._syncViewport) return;
            window.visualViewport.removeEventListener('resize', this._syncViewport);
            window.visualViewport.removeEventListener('scroll', this._syncViewport);
            this._syncViewport = null;
        },

        usesMobileSheet() {
            return window.matchMedia('(max-width: 767px)').matches;
        },

        onQueryInput() {
            this.pendingEnterQuery = null;
            if (this.requestedGroup === null) return;

            // The server drops the group with the new query. Setting it here too keeps
            // a chip tapped just before from coming back in the same request.
            this.requestedGroup = null;
            this.$wire.set('activeGroup', null, false);
        },

        clearQuery() {
            this.onQueryInput();
            this.$wire.set('query', '');
            this.$refs.input?.focus();
        },

        // Show one group, or every group when the key is null.
        showGroup(key) {
            this.requestedGroup = key;
            this.$wire.set('activeGroup', key);
        },

        // "View all" is removed by the next render, so focus must move first. On the
        // mobile sheet the list takes it, because the input would open the keyboard.
        viewAll(key) {
            this.showGroup(key);
            (this.usesMobileSheet() ? this.$refs.list : this.$refs.input)?.focus();
        },

        // Whether the rows on screen belong to the text in the input and the chosen group.
        resultsAreCurrent() {
            const rendered = this.$refs.list?.dataset ?? {};
            const typed = this.$refs.input?.value ?? '';

            return (rendered.spotlightQuery ?? '').trim() === typed.trim()
                && (rendered.spotlightGroup ?? '') === (this.requestedGroup ?? '');
        },

        // Changes when the server renders another query or group.
        resultsKey() {
            const data = this.$refs.list?.dataset ?? {};

            return JSON.stringify([data.spotlightQuery, data.spotlightGroup]);
        },

        onMorphed() {
            const resultsKey = this.resultsKey();

            if (resultsKey !== this._renderedResultsKey) {
                this._renderedResultsKey = resultsKey;
                if (this.$refs.list) this.$refs.list.scrollTop = 0;
                this.openSubmenuFor = null;
                this.highlightedId = null;
                // The first row can keep its id, and then no highlight change fires.
                this.scheduleLoadActions();
            }

            this.recomputeAnnouncement();
            this.ensureHighlight();

            if (this.pendingEnterQuery !== null && this.resultsAreCurrent()) {
                this.pendingEnterQuery = null;
                this.activateHighlighted();
            }
        },

        // Esc: if focus is inside the submenu, return to input; else close palette.
        handleEscape() {
            const active = document.activeElement;
            const inSubmenu = active && active.closest('[data-spotlight-submenu]');
            if (inSubmenu) {
                this.returnFocusToInput();
                return;
            }
            this.close();
        },

        handleGlobalKey(event) {
            if (!matchesShortcut(event, this.binding)) return;

            const target = event.target;
            const inField = target && (
                SHORTCUT_INPUT_TARGETS.includes(target.tagName)
                || target.isContentEditable
            );
            // Allow opening from inside form fields only when modifier truly matches.
            if (inField && !this.isOpen && this.binding.mod && !(event.metaKey || event.ctrlKey)) {
                return;
            }

            event.preventDefault();
            this.isOpen ? this.close() : this.open();
        },

        // ArrowDown / ArrowUp / Enter / Home / End / Tab on the search input.
        handleListKey(event) {
            if (!this.isOpen) return;

            switch (event.key) {
                case 'ArrowDown':
                    event.preventDefault();
                    this.moveHighlight(1);
                    break;
                case 'ArrowUp':
                    event.preventDefault();
                    this.moveHighlight(-1);
                    break;
                case 'Home':
                    event.preventDefault();
                    this.moveHighlightTo(0);
                    break;
                case 'End':
                    event.preventDefault();
                    this.moveHighlightTo(-1);
                    break;
                case 'Enter':
                    // This Enter ends an IME composition, for example Vietnamese Telex.
                    if (event.isComposing) break;
                    event.preventDefault();
                    if (this.resultsAreCurrent()) {
                        this.activateHighlighted();
                    } else {
                        this.pendingEnterQuery = this.$refs.input.value;
                    }
                    break;
                case 'Tab':
                    if (event.shiftKey ? this.focusActiveChip() : this.focusFirstSubmenuItem()) {
                        event.preventDefault();
                    }
                    break;
            }
        },

        // Debounced request to fetch actions for the currently highlighted row.
        // Fires whenever the highlight changes (keyboard or mouse hover).
        scheduleLoadActions() {
            if (this._loadActionsTimer) {
                clearTimeout(this._loadActionsTimer);
            }
            this._loadActionsTimer = setTimeout(() => this.loadActionsForCurrentRow(), 80);
        },

        loadActionsForCurrentRow() {
            if (!this.isOpen || this.usesMobileSheet()) return;
            const row = this.highlightedRowElement();
            if (!row) return;

            if (row.getAttribute('data-spotlight-has-actions') !== '1') {
                this.openSubmenuFor = null;
                return;
            }

            this.loadActions(row);
        },

        // Three-dot button: the only way to open actions on the mobile sheet.
        toggleActions(rowKey) {
            if (this.openSubmenuFor === rowKey) {
                this.openSubmenuFor = null;
                return;
            }

            this.highlightedId = rowKey;
            const row = this.highlightedRowElement();
            if (row) this.loadActions(row);
        },

        // Each call makes the server render the palette again, search included.
        loadActions(row) {
            const rowKey = row.getAttribute('data-spotlight-row');
            if (this.openSubmenuFor === rowKey) return;

            let payload = {};
            try { payload = JSON.parse(row.getAttribute('data-spotlight-payload')) ?? {}; } catch (_) { payload = {}; }

            this.submenuLoading = true;
            this.openSubmenuFor = rowKey;
            const finish = () => {
                // A slower answer for an earlier row must not end the current loading state.
                if (this.openSubmenuFor === rowKey) this.submenuLoading = false;
            };
            Promise.resolve(this.$wire.loadActionsForFocused(rowKey, payload)).then(finish, finish);
        },

        // Esc from inside the submenu: return focus to the search input so
        // keyboard nav resumes (highlight + submenu remain visible).
        returnFocusToInput() {
            this.$nextTick(() => this.$refs.input?.focus());
        },

        submenuItems() {
            const modal = this.$refs.modal;
            if (!modal) return [];
            const container = modal.querySelector('[data-spotlight-submenu]');
            if (!container) return [];
            return Array.from(container.querySelectorAll(
                'button:not([disabled]),a[href],[role="menuitem"]'
            )).filter((el) => el.offsetParent !== null);
        },

        // Pointer highlight must not steal the row when the submenu inserts
        // under a still cursor, or when focusing an action scrolls the next
        // row under the mouse. Only real pointer movement should retarget.
        highlightFromPointer(rowKey) {
            if (this._ignorePointerHighlight) return;
            if (this.highlightedId === rowKey) return;
            this.highlightedId = rowKey;
        },

        suspendPointerHighlight(ms = 400) {
            this._ignorePointerHighlight = true;
            if (this._ignorePointerHighlightTimer) {
                clearTimeout(this._ignorePointerHighlightTimer);
            }
            this._ignorePointerHighlightTimer = setTimeout(() => {
                this._ignorePointerHighlight = false;
                this._ignorePointerHighlightTimer = null;
            }, ms);
        },

        focusFirstSubmenuItem() {
            const items = this.submenuItems();
            if (!items.length) return false;
            this.suspendPointerHighlight();
            items[0].focus();
            return true;
        },

        focusActiveChip() {
            const chip = this.$refs.modal?.querySelector('[data-spotlight-chip][aria-pressed="true"]');
            chip?.focus();

            return Boolean(chip);
        },

        moveSubmenu(delta) {
            const items = this.submenuItems();
            if (!items.length) return;
            const active = document.activeElement;
            const current = items.indexOf(active);
            const len = items.length;
            const next = current === -1
                ? (delta > 0 ? 0 : len - 1)
                : (current + delta + len) % len;
            this.suspendPointerHighlight();
            items[next].focus();
        },

        // Tab goes through the actions, then on to the rest of the palette (for
        // example "View all"). Shift+Tab returns to the input.
        moveSubmenuTab(event) {
            if (event.shiftKey) {
                this.returnFocusToInput();
                return;
            }
            const items = this.submenuItems();
            if (!items.length) {
                this.returnFocusToInput();
                return;
            }
            const active = document.activeElement;
            const current = items.indexOf(active);
            const next = current + 1;
            if (next >= items.length) {
                const focusable = this.focusableElements();
                const following = focusable[focusable.indexOf(items[items.length - 1]) + 1];
                (following ?? this.$refs.input)?.focus();
            } else {
                this.suspendPointerHighlight();
                items[next].focus();
            }
        },

        highlightedRowElement() {
            const rows = this.rowElements();
            return rows.find((el) => el.getAttribute('data-spotlight-row') === this.highlightedId) ?? null;
        },

        rowElements() {
            const modal = this.$refs.modal;
            return modal ? Array.from(modal.querySelectorAll('[data-spotlight-row]')) : [];
        },

        moveHighlight(delta) {
            const rows = this.rowElements();
            if (!rows.length) return;
            const ids = rows.map((el) => el.getAttribute('data-spotlight-row'));
            const current = ids.indexOf(this.highlightedId);
            const len = ids.length;
            const next = current === -1
                ? (delta > 0 ? 0 : len - 1)
                : (current + delta + len) % len;
            this.highlightedId = ids[next];
            this.scrollHighlightedIntoView();
        },

        moveHighlightTo(index) {
            const rows = this.rowElements();
            if (!rows.length) return;
            const ids = rows.map((el) => el.getAttribute('data-spotlight-row'));
            const target = index < 0 ? ids.length - 1 : Math.min(index, ids.length - 1);
            this.highlightedId = ids[target];
            this.scrollHighlightedIntoView();
        },

        scrollHighlightedIntoView() {
            this.$nextTick(() => {
                const id = this.highlightedRowDomId;
                if (!id) return;
                document.getElementById(id)?.scrollIntoView({ block: 'nearest' });
            });
        },

        activateHighlighted() {
            const rows = this.rowElements();
            if (!rows.length) return false;
            const target = this.highlightedId
                ? rows.find((el) => el.getAttribute('data-spotlight-row') === this.highlightedId)
                : rows[0];
            if (!target) return false;
            target.click();
            return true;
        },

        // Make sure something is always highlighted while the palette is open.
        // Drops a stale id when the row no longer exists (e.g. results changed
        // after a query update) and falls back to the first available row.
        ensureHighlight() {
            if (!this.isOpen) return;
            const rows = this.rowElements();
            if (!rows.length) {
                this.highlightedId = null;
                return;
            }
            const ids = rows.map((el) => el.getAttribute('data-spotlight-row'));
            if (!this.highlightedId || !ids.includes(this.highlightedId)) {
                this.highlightedId = ids[0];
            }
        },

        focusableElements() {
            return Array.from(this.$refs.modal?.querySelectorAll(FOCUSABLE_SELECTOR) ?? [])
                .filter((el) => el.offsetParent !== null);
        },

        // Minimal focus trap: cycle Tab/Shift+Tab at modal boundaries.
        trapTab(event) {
            // A handler closer to the target may already have moved the focus.
            if (!this.isOpen || event.defaultPrevented) return;
            const focusable = this.focusableElements();
            if (!focusable.length) return;

            const first = focusable[0];
            const last = focusable[focusable.length - 1];
            const active = document.activeElement;

            if (event.shiftKey && active === first) {
                event.preventDefault();
                last.focus();
            } else if (!event.shiftKey && active === last) {
                event.preventDefault();
                first.focus();
            }
        },

        recomputeAnnouncement(justOpened = false) {
            const modal = this.$refs.modal;
            if (!modal) {
                this.resultsAnnouncement = '';
                return;
            }
            const rows = modal.querySelectorAll('[data-spotlight-row]');
            const groups = modal.querySelectorAll('.spotlight-group');
            const count = rows.length;
            const failures = Array.from(groups)
                .map((group) => group.querySelector('[data-spotlight-failed]')?.textContent.trim())
                .filter(Boolean);
            const groupCount = groups.length - failures.length;
            const cfg = spotlightConfig()?.announcements ?? {};

            if (count === 0) {
                this.resultsAnnouncement = failures.join(' ') || cfg.empty || 'No results.';
                return;
            }
            if (count === 1) {
                this.resultsAnnouncement = [cfg.singular || '1 result.', ...failures].join(' ');
                return;
            }

            const template = cfg.summary || ':count results in :groups groups.';
            this.resultsAnnouncement = [
                template.replace(':count', String(count)).replace(':groups', String(groupCount)),
                ...failures,
            ].join(' ');

            if (justOpened && cfg.opened) {
                // Prepend opened cue so the user hears both transitions.
                this.resultsAnnouncement = cfg.opened + ' ' + this.resultsAnnouncement;
            }
        },

        dispatchResult(payload) {
            // Server owns both recents capture and directive dispatch — one round-trip.
            this.$wire.activate(payload);
        },

        /**
         * Consumes the server-validated `spotlight:dispatch` event.
         */
        dispatch(directive) {
            if (!directive || typeof directive !== 'object') return;

            switch (directive.type) {
                case 'url':
                    this.handleUrlDirective(directive);
                    break;
                case 'event':
                    window.dispatchEvent(new CustomEvent(directive.name, {
                        detail: directive.payload || {},
                    }));
                    this.close();
                    break;
                case 'modal':
                    if (window.Livewire) {
                        window.Livewire.dispatch('spotlight:open-modal', directive);
                    }
                    this.close();
                    break;
                case 'callback':
                    if (window.Livewire) {
                        window.Livewire.dispatch('spotlight:source-callback', directive);
                    }
                    this.close();
                    break;
            }
        },

        handleUrlDirective(directive) {
            const url = directive.url;
            const newTab = directive.target === '_blank';
            this.close();
            if (newTab) {
                window.open(url, '_blank', 'noopener');
                return;
            }

            // Prefer Livewire SPA navigation when Filament's `->spa()` mode is on.
            // Falls back to a full page load when navigate is unavailable.
            if (window.Livewire && typeof window.Livewire.navigate === 'function') {
                window.Livewire.navigate(url);
                return;
            }

            window.location.href = url;
        },
    };
}

if (typeof window !== 'undefined') {
    window.spotlight = spotlight;

    const registerWithAlpine = () => {
        if (!window.Alpine || typeof window.Alpine.data !== 'function') {
            return false;
        }
        window.Alpine.data('spotlight', spotlight);
        window.Alpine.data('spotlightTrigger', spotlightTrigger);
        return true;
    };

    // Alpine is loaded by Filament before our module. Listen for `alpine:init`
    // (the canonical registration hook) AND register immediately if Alpine
    // already exposed `data()` synchronously.
    document.addEventListener('alpine:init', registerWithAlpine);
    if (window.Alpine?.version) {
        registerWithAlpine();
    }
}

export default spotlight;
export { parseShortcut, matchesShortcut, shortcutLabel };
