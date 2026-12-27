window.vitacityOnReady(() => {
    const listEl = document.getElementById('alertList');
    const emptyEl = document.getElementById('alertEmpty');
    const severityEl = document.getElementById('alertSeverity');
    const statusEl = document.getElementById('alertStatus');
    const typeEl = document.getElementById('alertType');
    const refreshBtn = document.getElementById('refreshAlerts');
    const chip = document.getElementById('alertsLiveChip');

    if (!listEl || !emptyEl || !severityEl || !statusEl || !typeEl || !refreshBtn) {
        console.error('Alerts page initialization failed: required elements are missing.');
        return;
    }

    let lastUnreadCount = 0;
    let stream = null;
    let reconnectTimer = null;
    let retryTimer = null;
    let inFlightLoad = null;
    let queuedRefresh = false;
    let queuedForceRefresh = false;
    let hasRendered = false;

    function setChip(text) {
        if (chip) {
            chip.innerHTML = `<span class="status-dot"></span><span>${text}</span>`;
        }
    }

    function showFallback(message) {
        listEl.innerHTML = '';
        emptyEl.textContent = message || 'No data available.';
        emptyEl.style.display = 'block';
    }

    function safeAlertList(data) {
        return Array.isArray(data?.alerts) ? data.alerts : [];
    }

    function renderAlerts(alerts) {
        const safeAlerts = Array.isArray(alerts) ? alerts : [];
        listEl.innerHTML = '';
        if (!safeAlerts.length) {
            showFallback('No data available.');
            return;
        }

        emptyEl.style.display = 'none';
        safeAlerts.forEach((alert) => {
            const safeAlert = alert && typeof alert === 'object' ? alert : {};
            const alertType = typeof safeAlert.type === 'string' && safeAlert.type.trim() ? safeAlert.type : 'alert';
            const alertTitle = typeof safeAlert.title === 'string' && safeAlert.title.trim() ? safeAlert.title : alertType.replaceAll('_', ' ');
            const alertMessage = typeof safeAlert.message === 'string' && safeAlert.message.trim() ? safeAlert.message : 'No data available.';
            const alertDate = safeAlert.created_at ? new Date(safeAlert.created_at) : null;
            const alertTime = alertDate && !Number.isNaN(alertDate.getTime()) ? alertDate.toLocaleString() : 'Unknown time';
            const alertSeverity = typeof safeAlert.severity === 'string' && safeAlert.severity.trim() ? safeAlert.severity : 'info';
            const alertStatus = typeof safeAlert.status === 'string' ? safeAlert.status : 'unknown';

            const item = document.createElement('div');
            item.className = 'alert-item';
            if (alertStatus === 'read') {
                item.classList.add('alert-read');
            }

            const meta = document.createElement('div');
            meta.className = 'alert-meta';
            meta.innerHTML = `
                <div class="alert-type">${alertTitle}</div>
                <div>${alertMessage}</div>
                <div class="alert-time">${alertTime}${safeAlert.zone_id ? ' / Zone ' + safeAlert.zone_id : ''}${safeAlert.source_table ? ' / Source ' + safeAlert.source_table : ''}</div>
            `;

            const actions = document.createElement('div');
            actions.className = 'alert-actions';
            actions.innerHTML = `<span class="alert-severity ${alertSeverity}">${alertSeverity}</span>`;

            if (alertStatus === 'unread') {
                const button = document.createElement('button');
                button.type = 'button';
                button.className = 'ghost';
                button.textContent = 'Mark Read';
                button.addEventListener('click', async () => {
                    try {
                        await window.vitacityFetchJsonTimed('/VITACITY/api/admin/alerts.php', {
                            method: 'POST',
                            headers: { 'Content-Type': 'application/json' },
                            body: JSON.stringify({ action: 'mark_read', id: safeAlert.id }),
                            timeoutMessage: 'Mark read request timed out. Please try again.',
                        });
                        initializePage(true);
                    } catch (error) {
                        console.error('Mark read failed:', error);
                        showFallback(error?.message || 'No data available.');
                    }
                });
                actions.appendChild(button);
            }

            item.append(meta, actions);
            listEl.appendChild(item);
        });

        lastUnreadCount = safeAlerts.filter((alert) => alert?.status === 'unread').length;
    }

    async function fetchAlerts(forceRefresh = false, background = false) {
        if (inFlightLoad) {
            queuedRefresh = true;
            queuedForceRefresh = queuedForceRefresh || forceRefresh;
            return inFlightLoad;
        }

        const url = new URL('/VITACITY/api/admin/alerts.php', window.location.origin);
        url.searchParams.set('action', 'fetch');
        url.searchParams.set('severity', severityEl.value);
        url.searchParams.set('status', statusEl.value);
        url.searchParams.set('type', typeEl.value);
        if (forceRefresh) {
            url.searchParams.set('refresh', '1');
        }

        if (!background) {
            setChip('Loading alerts feed');
        }

        inFlightLoad = window.vitacityFetchJsonTimed(url.toString(), {
            timeoutMessage: 'Alerts API took more than 3 seconds. Please retry.',
        });

        try {
            const data = await inFlightLoad;
            const alerts = safeAlertList(data);
            console.log('API FINAL DATA:', data);
            try {
                renderAlerts(alerts);
            } catch (renderError) {
                console.error('Render failed:', renderError);
                showFallback('Rendering error');
            }
            hasRendered = true;
            setChip(background ? 'Alerts live stream active' : 'Alerts ready');
            return data;
        } catch (error) {
            if (!hasRendered) {
                showFallback(error?.message || 'No data available.');
                hasRendered = true;
            }
            setChip('Alerts unavailable');
            throw error;
        } finally {
            inFlightLoad = null;
            if (queuedRefresh) {
                const rerunForceRefresh = queuedForceRefresh;
                queuedRefresh = false;
                queuedForceRefresh = false;
                fetchAlerts(rerunForceRefresh, true).catch(() => {});
            }
        }
    }

    function scheduleReconnect() {
        window.clearTimeout(reconnectTimer);
        reconnectTimer = window.setTimeout(() => {
            openStream();
        }, 3000);
    }

    function shouldRetry(error) {
        const status = Number(error?.status || error?.payload?.status || 0);
        return error?.message !== 'Session expired or invalid response' && error?.message !== 'Session expired. Please sign in again.' && ![401, 403, 419].includes(status);
    }

    function scheduleRetry() {
        window.clearTimeout(retryTimer);
        retryTimer = window.setTimeout(() => {
            initializePage();
        }, 5000);
    }

    function openStream() {
        if (stream) {
            stream.close();
        }
        stream = new EventSource('/VITACITY/api/admin/alerts_stream.php');
        stream.addEventListener('open', () => setChip('Alerts live stream active'));
        stream.addEventListener('alerts_update', (event) => {
            let payload = {};
            try {
                payload = JSON.parse(event.data || '{}');
            } catch (parseError) {
                console.error('Alerts stream payload parse failed:', parseError);
            }
            if (Number(payload?.unread_count || 0) > lastUnreadCount) {
                window.vitacityToast('New alert received in the operations queue.', 'warn');
            }
            fetchAlerts(false, true).catch(() => {});
        });
        stream.addEventListener('error', () => {
            setChip('Reconnecting alerts stream');
            stream.close();
            stream = null;
            scheduleReconnect();
        });
    }

    function closeStream() {
        if (stream) {
            stream.close();
            stream = null;
        }
    }

    async function initializePage(forceRefresh = false) {
        closeStream();
        window.clearTimeout(reconnectTimer);
        window.clearTimeout(retryTimer);
        queuedRefresh = false;
        queuedForceRefresh = false;
        try {
            await fetchAlerts(forceRefresh);
            openStream();
        } catch (error) {
            closeStream();
            if (shouldRetry(error)) {
                scheduleRetry();
            }
        }
    }

    [severityEl, statusEl, typeEl].forEach((el) => el.addEventListener('change', () => initializePage(true)));
    refreshBtn.addEventListener('click', () => initializePage(true));

    window.addEventListener('pagehide', () => {
        closeStream();
        window.clearTimeout(reconnectTimer);
        window.clearTimeout(retryTimer);
    });

    initializePage();
});