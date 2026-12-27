window.vitacityOnReady(() => {
    const grid = document.getElementById('statusGrid');
    const fallback = document.getElementById('statusFallback');
    const chip = document.getElementById('liveStatusChip');

    if (!grid || !fallback) {
        console.error('Live status page initialization failed: required elements are missing.');
        return;
    }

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
        grid.innerHTML = '';
        fallback.style.display = 'block';
        fallback.textContent = message || 'No data available.';
    }

    function safeZones(data) {
        return Array.isArray(data?.zones) ? data.zones : [];
    }

    function statusClass(occupancy) {
        const safeOccupancy = Number(occupancy || 0);
        if (safeOccupancy >= 90) return 'full';
        if (safeOccupancy >= 70) return 'limited';
        return 'available';
    }

    function renderStatus(zones) {
        const safeZoneList = Array.isArray(zones) ? zones : [];
        grid.innerHTML = '';
        if (!safeZoneList.length) {
            showFallback('No data available.');
            return;
        }

        fallback.style.display = 'none';
        safeZoneList.forEach((zone) => {
            const safeZone = zone && typeof zone === 'object' ? zone : {};
            const occupancy = Number(safeZone.occupancy || 0);
            const occupied = Number(safeZone.occupied || 0);
            const totalSlots = Number(safeZone.total_slots || 0);
            const available = Number(safeZone.available || 0);
            const maintenance = Number(safeZone.maintenance || 0);

            const card = document.createElement('div');
            card.className = 'status-card';
            card.innerHTML = `
                <div class="metric-label">${safeZone.name || safeZone.id || 'Unknown zone'}</div>
                <div class="stat-value">${occupancy}%</div>
                <div class="stat-label">${occupied}/${totalSlots} occupied / ${available} available / ${maintenance} maintenance</div>
                <span class="status-chip ${statusClass(occupancy)}">${occupancy >= 90 ? 'Full' : occupancy >= 70 ? 'Limited' : 'Available'}</span>
            `;
            grid.appendChild(card);
        });
    }

    async function loadStatus(forceRefresh = false, background = false) {
        if (inFlightLoad) {
            queuedRefresh = true;
            queuedForceRefresh = queuedForceRefresh || forceRefresh;
            return inFlightLoad;
        }

        const url = new URL('/VITACITY/api/admin/live_status.php', window.location.origin);
        if (forceRefresh) {
            url.searchParams.set('refresh', '1');
        }
        if (!background) {
            setChip('Loading live status');
        }

        inFlightLoad = window.vitacityFetchJsonTimed(url.toString(), {
            timeoutMessage: 'Live status API took more than 3 seconds. Please retry.',
        });

        try {
            const data = await inFlightLoad;
            const zones = safeZones(data);
            console.log('API FINAL DATA:', data);
            try {
                renderStatus(zones);
            } catch (renderError) {
                console.error('Render failed:', renderError);
                showFallback('Rendering error');
            }
            hasRendered = true;
            setChip(background ? 'Live status live stream active' : 'Live status ready');
            return data;
        } catch (error) {
            if (!hasRendered) {
                showFallback(error?.message || 'No data available.');
                hasRendered = true;
            }
            setChip('Live status unavailable');
            throw error;
        } finally {
            inFlightLoad = null;
            if (queuedRefresh) {
                const rerunForceRefresh = queuedForceRefresh;
                queuedRefresh = false;
                queuedForceRefresh = false;
                loadStatus(rerunForceRefresh, true).catch(() => {});
            }
        }
    }

    function scheduleReconnect() {
        window.clearTimeout(reconnectTimer);
        reconnectTimer = window.setTimeout(() => openStream(), 3000);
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
        stream = new EventSource('/VITACITY/api/admin/live_status_stream.php');
        stream.addEventListener('open', () => setChip('Live status live stream active'));
        stream.addEventListener('status_update', () => {
            loadStatus(false, true).catch(() => {});
        });
        stream.addEventListener('error', () => {
            setChip('Reconnecting live status stream');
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
            await loadStatus(forceRefresh);
            openStream();
        } catch (error) {
            closeStream();
            if (shouldRetry(error)) {
                scheduleRetry();
            }
        }
    }

    window.addEventListener('pagehide', () => {
        closeStream();
        window.clearTimeout(reconnectTimer);
        window.clearTimeout(retryTimer);
    });

    initializePage();
});