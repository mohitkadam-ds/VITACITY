(function () {
    const body = document.body;
    const sidebar = document.querySelector('.sidebar');
    const toggle = document.querySelector('[data-sidebar-toggle]');
    const storageKey = 'vitacity-sidebar-collapsed';

    if (!body || !sidebar) {
        return;
    }

    function normalizeState(raw) {
        if (raw === '1' || raw === 'closed') return '1';
        if (raw === '0' || raw === 'open') return '0';
        return '0';
    }

    function applyState(state) {
        const collapsed = normalizeState(state) === '1';
        body.classList.toggle('sidebar-collapsed', collapsed);
    }

    function readState() {
        const stored = localStorage.getItem(storageKey);
        if (stored !== null) {
            return normalizeState(stored);
        }
        return '0';
    }

    function persistState(state) {
        const normalized = normalizeState(state);
        localStorage.setItem(storageKey, normalized);
    }

    applyState(readState());

    if (toggle) {
        toggle.addEventListener('click', () => {
            const next = body.classList.contains('sidebar-collapsed') ? '0' : '1';
            applyState(next);
            persistState(next);
        });
    }

    window.vitacitySidebar = {
        setOpen() {
            applyState('0');
            persistState('0');
        },
        setCollapsed() {
            applyState('1');
            persistState('1');
        },
    };
})();