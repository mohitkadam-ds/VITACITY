(function () {
    if (typeof window.vitacityEscapeHtml !== 'function') {
        const replacements = { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' };
        window.vitacityEscapeHtml = (value) => String(value ?? '').replace(/[&<>"']/g, (character) => replacements[character]);
    }
    const body = document.body;
    const csrfToken = window.ADMIN_CONFIG?.csrfToken || '';
    const liveState = {
        source: 'idle',
        connected: false,
        lastEventAt: 0,
        reconnectTimer: null,
        heartbeatTimer: null,
        pollTimer: null,
        pollInFlight: false,
        failureCount: 0,
    };
    let liveSource = null;

        function setLiveStatus(source, connected) {
        liveState.source = source;
        liveState.connected = connected;
        window.dispatchEvent(new CustomEvent('vitacity:live-state', { detail: { ...liveState } }));
    }

    function dispatchLiveUpdate(detail = {}) {
        const payload = {
            timestamp: new Date().toISOString(),
            source: liveState.source,
            ...detail,
        };
        window.dispatchEvent(new CustomEvent('vitacity:live-update', { detail: payload }));
    }

    function stopFallbackPolling() {
        if (liveState.pollTimer) {
            clearInterval(liveState.pollTimer);
            liveState.pollTimer = null;
        }
        liveState.pollInFlight = false;
    }

    async function fetchFallbackSnapshot() {
        if (liveState.pollInFlight || document.body.dataset.liveStream === 'off') {
            return;
        }

        liveState.pollInFlight = true;
        try {
            const payload = await window.vitacityFetchJson('/VITACITY/api/admin/live_snapshot.php');
            const snapshot = payload.snapshot || payload;
            liveState.lastEventAt = Date.now();
            liveState.failureCount = 0;
            setLiveStatus('poll', true);
            dispatchLiveUpdate({
                ...snapshot,
                source: 'poll',
                via: 'poll',
            });
        } catch (error) {
            console.debug('Polling fallback missed a beat', error);
            setLiveStatus('poll', false);
        } finally {
            liveState.pollInFlight = false;
        }
    }

    function startFallbackPolling(immediate = false) {
        if (liveState.pollTimer) {
            if (immediate) {
                fetchFallbackSnapshot().catch(() => {});
            }
            return;
        }

        liveState.source = 'poll';
        setLiveStatus('poll', false);
        if (immediate) {
            fetchFallbackSnapshot().catch(() => {});
        }
        liveState.pollTimer = setInterval(() => {
            fetchFallbackSnapshot().catch(() => {});
        }, 5000);
    }

    function clearReconnectTimer() {
        if (liveState.reconnectTimer) {
            clearTimeout(liveState.reconnectTimer);
            liveState.reconnectTimer = null;
        }
    }

    function scheduleReconnect() {
        clearReconnectTimer();
        const delay = Math.min(30000, 3000 * Math.max(1, liveState.failureCount));
        liveState.reconnectTimer = setTimeout(() => {
            ensureLiveStream(true);
        }, delay);
    }

    function markLiveEvent(source = 'sse', { keepPolling = false } = {}) {
        liveState.lastEventAt = Date.now();
        liveState.failureCount = 0;
        clearReconnectTimer();
        if (!keepPolling) {
            stopFallbackPolling();
        }
        setLiveStatus(source, true);
    }

    function closeLiveStream() {
        if (liveSource) {
            liveSource.close();
            liveSource = null;
        }
    }

    function safeFetch(url, options = {}) {
        const finalOptions = { ...options };
        const timeoutMs = Number(finalOptions.timeoutMs || 5000);
        delete finalOptions.timeoutMs;

        const controller = new AbortController();
        const originalSignal = finalOptions.signal;
        if (originalSignal && typeof originalSignal.addEventListener === 'function') {
            originalSignal.addEventListener('abort', () => controller.abort(), { once: true });
        }

        const timer = window.setTimeout(() => controller.abort(), timeoutMs);
        return fetch(url, { ...finalOptions, signal: controller.signal }).finally(() => window.clearTimeout(timer));
    }
    window.vitacityFetchJson = async function vitacityFetchJson(url, options = {}) {
        const finalOptions = { credentials: 'include', cache: 'no-store', ...options };
        const method = (finalOptions.method || 'GET').toUpperCase();
        finalOptions.headers = { ...(finalOptions.headers || {}) };

        if (method !== 'GET' && csrfToken && !finalOptions.headers['X-CSRF-Token']) {
            finalOptions.headers['X-CSRF-Token'] = csrfToken;
        }

        console.log('Calling API:', url);
        const response = await safeFetch(url, finalOptions);
        console.log('Response status:', response.status, response.url);
        const contentType = (response.headers.get('content-type') || '').toLowerCase();
        const rawText = await response.text();

        if (!contentType.includes('application/json')) {
            console.warn('Non-JSON API response:', {
                url,
                status: response.status,
                contentType,
                preview: rawText.slice(0, 300),
            });
            const error = new Error('Session expired or invalid response');
            error.status = response.status;
            error.contentType = contentType;
            error.responseText = rawText;
            throw error;
        }

        let payload = {};
        try {
            payload = rawText ? JSON.parse(rawText) : {};
        } catch (error) {
            console.error('Invalid JSON response:', { url, rawText });
            const parseError = new Error('Invalid JSON response');
            parseError.status = response.status;
            parseError.contentType = contentType;
            parseError.responseText = rawText;
            throw parseError;
        }

        console.log('Response data:', payload);
        if (!response.ok) {
            const error = new Error(payload.message || payload.error || 'Request failed');
            error.payload = payload;
            error.status = response.status;
            throw error;
        }
        return payload;
    };

    window.vitacityFetchJsonTimed = async function vitacityFetchJsonTimed(url, options = {}) {
        const {
            timeoutMs = 3000,
            retries = 1,
            timeoutMessage = 'The admin API took too long to respond. Retrying...',
            ...fetchOptions
        } = options;

        for (let attempt = 0; attempt <= retries; attempt += 1) {
            const controller = new AbortController();
            const timer = window.setTimeout(() => controller.abort(), timeoutMs);
            try {
                const payload = await window.vitacityFetchJson(url, { ...fetchOptions, signal: controller.signal });
                console.log('API response:', payload);
                return payload;
            } catch (error) {
                const isTimeout = error?.name === 'AbortError';
                if (attempt >= retries) {
                    if (isTimeout) {
                        throw new Error(timeoutMessage);
                    }
                    throw error;
                }
            } finally {
                window.clearTimeout(timer);
            }
        }

        throw new Error(timeoutMessage);
    };

    window.vitacityFetchTextDebug = async function vitacityFetchTextDebug(url, options = {}) {
        const finalOptions = { credentials: 'include', cache: 'no-store', ...options };
        console.log('Calling API:', url);
        const response = await safeFetch(url, finalOptions);
        const text = await response.text();
        console.log('Response status:', response.status, response.url);
        console.log('Response data:', text);
        return { status: response.status, text, contentType: response.headers.get('content-type') || '' };
    };

    window.vitacityDebounce = function vitacityDebounce(fn, delay = 300) {
        let timer = null;
        return (...args) => {
            clearTimeout(timer);
            timer = setTimeout(() => fn(...args), delay);
        };
    };

    async function refreshAlertCount() {
        const countEl = document.querySelector('[data-alerts-count]');
        if (!countEl) {
            return;
        }

        try {
            const data = await window.vitacityFetchJson('/VITACITY/api/admin/alerts.php?action=count');
            const count = Number(data.count || 0);
            countEl.textContent = count;
            countEl.classList.toggle('hidden', count <= 0);
        } catch (err) {
            countEl.classList.add('hidden');
        }
    }

    function showToast(message, tone = 'info') {
        let host = document.querySelector('[data-toast-host]');
        if (!host) {
            host = document.createElement('div');
            host.className = 'toast-host';
            host.setAttribute('data-toast-host', 'true');
            document.body.appendChild(host);
        }

        const toast = document.createElement('div');
        toast.className = `toast-item ${tone}`;
        toast.textContent = message;
        host.appendChild(toast);
        setTimeout(() => toast.classList.add('visible'), 10);
        setTimeout(() => {
            toast.classList.remove('visible');
            setTimeout(() => toast.remove(), 240);
        }, 3600);
    }

    function ensureHeartbeatMonitor() {
        if (liveState.heartbeatTimer) {
            return;
        }
        liveState.heartbeatTimer = setInterval(() => {
            if (document.body.dataset.liveStream === 'off') {
                return;
            }
            const staleFor = Date.now() - (liveState.lastEventAt || 0);
            if (!liveState.lastEventAt || staleFor > 20000) {
                setLiveStatus(liveState.source === 'idle' ? 'sse' : liveState.source, false);
                startFallbackPolling(true);
                ensureLiveStream(true);
            }
        }, 20000);
    }

    function ensureLiveStream(forceReconnect = false) {
        if (document.body.dataset.liveStream === 'off') {
            return;
        }
        if (typeof EventSource === 'undefined') {
            startFallbackPolling(true);
            setLiveStatus('poll', false);
            return;
        }
        if (forceReconnect) {
            closeLiveStream();
        }
        if (liveSource) {
            return;
        }

        try {
            liveSource = new EventSource('/VITACITY/api/admin/live_stream.php', { withCredentials: true });
            setLiveStatus('sse', false);

            liveSource.addEventListener('open', () => {
                markLiveEvent('sse');
            });

            liveSource.addEventListener('city_update', (event) => {
                try {
                    const payload = JSON.parse(event.data);
                    markLiveEvent('sse');
                    dispatchLiveUpdate(payload);
                } catch (error) {
                    console.error('Failed to parse live payload', error);
                }
            });

            liveSource.addEventListener('heartbeat', (event) => {
                markLiveEvent('sse');
                let payload = { timestamp: new Date().toISOString(), source: 'sse', heartbeat: true };
                try {
                    payload = { ...payload, ...(JSON.parse(event.data) || {}) };
                } catch (error) {
                    console.debug('Heartbeat parse skipped', error);
                }
                window.dispatchEvent(new CustomEvent('vitacity:live-heartbeat', { detail: payload }));
            });

            liveSource.addEventListener('error', () => {
                liveState.failureCount += 1;
                setLiveStatus('poll', false);
                closeLiveStream();
                startFallbackPolling(true);
                scheduleReconnect();
            });
        } catch (error) {
            console.error('Live stream connection failed', error);
            liveState.failureCount += 1;
            setLiveStatus('poll', false);
            startFallbackPolling(true);
            scheduleReconnect();
        }
    }

    window.vitacitySubscribeLive = function vitacitySubscribeLive(handler) {
        ensureHeartbeatMonitor();
        ensureLiveStream();
        window.addEventListener('vitacity:live-update', handler);
        return () => window.removeEventListener('vitacity:live-update', handler);
    };

    window.vitacityGetLiveState = function vitacityGetLiveState() {
        return { ...liveState };
    };
    refreshAlertCount();
    setInterval(refreshAlertCount, 15000);
    ensureHeartbeatMonitor();
    ensureLiveStream();

    window.addEventListener('vitacity:live-update', (event) => {
        const payload = event.detail || {};
        if (payload.alerts?.unread_count > 0 || payload.source === 'poll') {
            refreshAlertCount();
        }
    });

    function setupTable(table) {
        const tableId = table.getAttribute('id');
        const pageSize = parseInt(table.dataset.pageSize || '10', 10);
        const searchInput = document.querySelector(`[data-table-search="${tableId}"]`);
        const pagination = document.querySelector(`[data-table-pagination="${tableId}"]`);
        const rows = Array.from(table.querySelectorAll('tbody tr'));
        let currentPage = 1;
        let filteredRows = rows.slice();

        function getVisibleRows() {
            return filteredRows.filter((row) => row.dataset.externalHidden !== '1');
        }

        function renderPagination() {
            if (!pagination) {
                return;
            }
            const visibleRows = getVisibleRows();
            const totalPages = Math.max(1, Math.ceil(visibleRows.length / pageSize));
            pagination.innerHTML = '';
            for (let i = 1; i <= totalPages; i += 1) {
                const btn = document.createElement('button');
                btn.type = 'button';
                btn.textContent = i;
                btn.className = i === currentPage ? 'active' : '';
                btn.addEventListener('click', () => renderPage(i));
                pagination.appendChild(btn);
            }
        }

        function renderPage(page) {
            const visibleRows = getVisibleRows();
            const totalPages = Math.max(1, Math.ceil(visibleRows.length / pageSize));
            currentPage = Math.min(page, totalPages);
            const start = (currentPage - 1) * pageSize;
            const end = start + pageSize;
            rows.forEach((row) => {
                row.style.display = 'none';
            });
            visibleRows.forEach((row, index) => {
                row.style.display = index >= start && index < end ? '' : 'none';
            });
            renderPagination();
        }

        function applyFilter() {
            const query = (searchInput?.value || '').trim().toLowerCase();
            filteredRows = rows.filter((row) => row.textContent.toLowerCase().includes(query));
            renderPage(1);
        }

        if (searchInput) {
            searchInput.addEventListener('input', applyFilter);
        }

        table.addEventListener('table:refresh', () => renderPage(1));
        renderPage(1);
    }

    document.querySelectorAll('table[data-table]').forEach(setupTable);

    document.querySelectorAll('form[data-auto-csrf="true"]').forEach((form) => {
        if (!form.querySelector('input[name="_csrf"]') && csrfToken) {
            const input = document.createElement('input');
            input.type = 'hidden';
            input.name = '_csrf';
            input.value = csrfToken;
            form.prepend(input);
        }
    });

    window.vitacityToast = showToast;
    if (typeof window.vitacityFlushReadyQueue === 'function') {
        window.vitacityFlushReadyQueue();
    }
})();
