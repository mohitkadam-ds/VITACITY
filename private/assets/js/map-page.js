window.vitacityOnReady(() => {
    const mapElement = document.getElementById('cityMap');
    const chip = document.getElementById('mapLiveChip');

    if (!mapElement || typeof window.L === 'undefined') {
        console.error('Map page initialization failed: map container or Leaflet is missing.');
        return;
    }

    const map = L.map('cityMap', { zoomControl: true }).setView([12.9716, 77.5946], 13);
    L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
        maxZoom: 19,
        attribution: '&copy; OpenStreetMap contributors'
    }).addTo(map);

    const zoneLayer = L.layerGroup().addTo(map);
    const slotLayer = L.layerGroup().addTo(map);
    const deviceLayer = L.layerGroup().addTo(map);
    const violationLayer = L.layerGroup().addTo(map);
    let heatLayer = null;
    let mapBootstrapped = false;
    let stream = null;
    let reconnectTimer = null;
    let retryTimer = null;
    let inFlightLoad = null;
    let queuedRefresh = false;
    let queuedForceRefresh = false;
    let hasRendered = false;
    let lastPayload = null;

    function setChip(text) {
        if (chip) {
            chip.innerHTML = `<span class="status-dot"></span><span>${text}</span>`;
        }
    }

    function safeNumber(value, fallback = 0) {
        const parsed = Number(value);
        return Number.isFinite(parsed) ? parsed : fallback;
    }

    function isChecked(id, defaultValue = true) {
        const element = document.getElementById(id);
        return element ? Boolean(element.checked) : defaultValue;
    }

    function emptyMapPayload() {
        return {
            summary: {
                zones: 0,
                slots: 0,
                devices: 0,
                offline_devices: 0,
                violations: 0,
            },
            zones: [],
            slots: [],
            devices: [],
            violations: [],
            heatmap: [],
            meta: {},
        };
    }

    function normalizeHeatmap(heatmap) {
        if (!Array.isArray(heatmap)) {
            return [];
        }
        return heatmap
            .filter((point) => Array.isArray(point) && point.length >= 2)
            .map((point) => [Number(point[0]), Number(point[1]), safeNumber(point[2], 0.4)])
            .filter((point) => Number.isFinite(point[0]) && Number.isFinite(point[1]));
    }

    function normalizeMapPayload(payload) {
        const basePayload = emptyMapPayload();
        const safePayload = payload && typeof payload === 'object' ? payload : {};
        const safeSummary = safePayload.summary && typeof safePayload.summary === 'object' ? safePayload.summary : {};
        return {
            ...basePayload,
            ...safePayload,
            summary: {
                ...basePayload.summary,
                ...safeSummary,
            },
            zones: Array.isArray(safePayload?.zones) ? safePayload.zones : [],
            slots: Array.isArray(safePayload?.slots) ? safePayload.slots : [],
            devices: Array.isArray(safePayload?.devices) ? safePayload.devices : [],
            violations: Array.isArray(safePayload?.violations) ? safePayload.violations : [],
            heatmap: normalizeHeatmap(safePayload?.heatmap),
            meta: safePayload.meta && typeof safePayload.meta === 'object' ? safePayload.meta : {},
        };
    }

    function buildSummaryRow(label, value) {
        const row = document.createElement('div');
        row.className = 'detail-row';
        row.innerHTML = `<span>${label}</span><strong>${value}</strong>`;
        return row;
    }

    function setDetail(title, subtitle, rows) {
        const detailTitle = document.getElementById('detailTitle');
        const detailSubtitle = document.getElementById('detailSubtitle');
        const detailRows = document.getElementById('mapDetailRows');
        if (!detailTitle || !detailSubtitle || !detailRows) {
            return;
        }

        detailTitle.textContent = title;
        detailSubtitle.textContent = subtitle;
        detailRows.innerHTML = '';
        (Array.isArray(rows) ? rows : []).forEach((row) => {
            if (!row || typeof row !== 'object') {
                return;
            }
            detailRows.appendChild(buildSummaryRow(row.label || '-', row.value || '-'));
        });
    }

    function colorForState(state) {
        if (state === 'occupied' || state === 'red' || state === 'offline') return '#ff6b6b';
        if (state === 'reserved' || state === 'limited' || state === 'yellow') return '#ffc857';
        return '#4cd18f';
    }

    function deviceIcon(device) {
        const tone = device?.connection_status === 'offline' ? '#ff6b6b' : '#4db3ff';
        return L.divIcon({
            className: '',
            html: `<div style="width:16px;height:16px;border-radius:50%;background:${tone};box-shadow:0 0 0 4px rgba(77,179,255,0.16);"></div>`,
            iconSize: [16, 16],
            iconAnchor: [8, 8]
        });
    }

    function violationIcon() {
        return L.divIcon({
            className: '',
            html: '<div class="violation-pulse"></div>',
            iconSize: [18, 18],
            iconAnchor: [9, 9]
        });
    }

    function activeFilters() {
        return {
            zones: isChecked('toggleZones', true),
            slots: isChecked('toggleSlots', true),
            available: isChecked('toggleAvailable', true),
            devices: isChecked('toggleDevices', true),
            violations: isChecked('toggleViolations', true),
            heatmap: isChecked('toggleHeatmap', true),
        };
    }

    function renderOverview(payload) {
        const summary = document.getElementById('mapSummary');
        if (!summary) {
            return;
        }

        const safePayload = normalizeMapPayload(payload);
        summary.innerHTML = '';
        summary.appendChild(buildSummaryRow('Zones in map', safeNumber(safePayload.summary.zones)));
        summary.appendChild(buildSummaryRow('Tracked slots', safeNumber(safePayload.summary.slots)));
        summary.appendChild(buildSummaryRow('Connected devices', Math.max(0, safeNumber(safePayload.summary.devices) - safeNumber(safePayload.summary.offline_devices))));
        summary.appendChild(buildSummaryRow('Offline devices', safeNumber(safePayload.summary.offline_devices)));
        summary.appendChild(buildSummaryRow('Recent violations', safeNumber(safePayload.summary.violations)));
        if (safePayload.meta?.slots_truncated || safePayload.meta?.devices_truncated || safePayload.meta?.violations_truncated) {
            summary.appendChild(buildSummaryRow('Payload mode', 'Optimized live payload'));
        }
    }

    function clearLayers() {
        zoneLayer.clearLayers();
        slotLayer.clearLayers();
        deviceLayer.clearLayers();
        violationLayer.clearLayers();
        if (heatLayer) {
            map.removeLayer(heatLayer);
            heatLayer = null;
        }
    }

    function showFallback(message) {
        clearLayers();
        renderOverview(emptyMapPayload());
        setDetail('No data available', message || 'The map data is unavailable.', []);
    }

    function renderMapData(payload) {
        const safePayload = normalizeMapPayload(payload);
        const filters = activeFilters();
        renderOverview(safePayload);
        clearLayers();

        if (!Array.isArray(safePayload?.zones) || !safePayload.zones.length) {
            setDetail('No data available', 'The map API returned no zones to display.', []);
            return;
        }

        if (filters.zones) {
            safePayload.zones.forEach((zone) => {
                const safeZone = zone && typeof zone === 'object' ? zone : {};
                const latitude = Number(safeZone.latitude);
                const longitude = Number(safeZone.longitude);
                if (!Number.isFinite(latitude) || !Number.isFinite(longitude)) {
                    return;
                }

                const totalSlots = safeNumber(safeZone.total_slots);
                const occupied = safeNumber(safeZone.occupied);
                const available = safeNumber(safeZone.available);
                const maintenance = safeNumber(safeZone.maintenance);
                const deviceCount = safeNumber(safeZone.device_count);
                const offlineDevices = safeNumber(safeZone.offline_devices);
                const activeViolations = safeNumber(safeZone.active_violations);
                const occupancy = safeNumber(safeZone.occupancy);
                const zoneName = safeZone.name || 'Unknown zone';
                const tone = colorForState(safeZone.status_color);

                const circle = L.circle([latitude, longitude], {
                    radius: Math.max(120, totalSlots * 4),
                    color: tone,
                    fillColor: tone,
                    fillOpacity: 0.2,
                    weight: 2
                });
                circle.on('click', () => {
                    setDetail(zoneName, 'Zone-level operational summary', [
                        { label: 'Occupancy', value: `${occupancy}%` },
                        { label: 'Occupied slots', value: `${occupied}/${totalSlots}` },
                        { label: 'Available slots', value: available },
                        { label: 'Maintenance slots', value: maintenance },
                        { label: 'Devices', value: `${deviceCount} total / ${offlineDevices} offline` },
                        { label: 'Open violations', value: activeViolations },
                        { label: 'Last activity', value: safeZone.last_activity || 'No recent update' }
                    ]);
                });
                circle.bindPopup(`<strong>${zoneName}</strong><br>${occupied}/${totalSlots} occupied<br>${available} available<br>${activeViolations} active violations`);
                circle.addTo(zoneLayer);
            });
        }

        if (filters.slots) {
            safePayload.slots.forEach((slot) => {
                const safeSlot = slot && typeof slot === 'object' ? slot : {};
                const latitude = Number(safeSlot.latitude);
                const longitude = Number(safeSlot.longitude);
                if (!Number.isFinite(latitude) || !Number.isFinite(longitude)) {
                    return;
                }

                const slotState = typeof safeSlot.state === 'string' ? safeSlot.state : 'unknown';
                if (!filters.available && slotState === 'available') {
                    return;
                }

                const marker = L.circleMarker([latitude, longitude], {
                    radius: slotState === 'occupied' ? 5 : 4,
                    color: colorForState(slotState),
                    fillColor: colorForState(slotState),
                    fillOpacity: 0.9,
                    weight: 1
                });
                marker.on('click', () => {
                    setDetail(`${safeSlot.zone_name || 'Unknown zone'} / Slot ${safeSlot.slot_number || safeSlot.slot_id || '-'}`, 'Slot telemetry and enforcement context', [
                        { label: 'Status', value: slotState },
                        { label: 'Slot type', value: safeSlot.slot_type || 'Standard' },
                        { label: 'Sensor', value: safeSlot.sensor_status ? 'Healthy' : 'Offline' },
                        { label: 'Device', value: safeSlot.device_id || 'No mapped device' },
                        { label: 'Connection', value: safeSlot.connection_status || 'Unknown' },
                        { label: 'Last activity', value: safeSlot.last_activity || safeSlot.last_seen || 'No recent activity' }
                    ]);
                });
                marker.bindTooltip(`${safeSlot.zone_name || 'Unknown zone'} / Slot ${safeSlot.slot_number || safeSlot.slot_id || '-'} / ${slotState}`);
                marker.addTo(slotLayer);
            });
        }

        if (filters.devices) {
            safePayload.devices.forEach((device) => {
                const safeDevice = device && typeof device === 'object' ? device : {};
                const latitude = Number(safeDevice.latitude);
                const longitude = Number(safeDevice.longitude);
                if (!Number.isFinite(latitude) || !Number.isFinite(longitude)) {
                    return;
                }

                const marker = L.marker([latitude, longitude], {
                    icon: deviceIcon(safeDevice),
                    title: safeDevice.device_id || 'Unknown device'
                });
                marker.on('click', () => {
                    setDetail(safeDevice.device_id || 'Unknown device', 'Device telemetry and field status', [
                        { label: 'Zone', value: safeDevice.zone_name || safeDevice.zone_id || 'Unknown' },
                        { label: 'Slot', value: safeDevice.slot_number || safeDevice.slot_id || 'Unmapped' },
                        { label: 'Connection', value: safeDevice.connection_status || 'Unknown' },
                        { label: 'Last heartbeat', value: safeDevice.last_seen || 'No heartbeat yet' },
                        { label: 'Last offline', value: safeDevice.last_offline_at || 'No outage logged' },
                        { label: 'Type', value: safeDevice.device_type || 'parking_sensor' }
                    ]);
                });
                marker.bindPopup(`<strong>${safeDevice.device_id || 'Unknown device'}</strong><br>${safeDevice.zone_name || safeDevice.zone_id || 'Unknown zone'}<br>${safeDevice.connection_status || 'Unknown'}<br>${safeDevice.last_seen || 'No heartbeat yet'}`);
                marker.addTo(deviceLayer);
            });
        }

        if (filters.violations) {
            safePayload.violations.forEach((violation) => {
                const safeViolation = violation && typeof violation === 'object' ? violation : {};
                const latitude = Number(safeViolation.latitude);
                const longitude = Number(safeViolation.longitude);
                if (!Number.isFinite(latitude) || !Number.isFinite(longitude)) {
                    return;
                }

                const marker = L.marker([latitude, longitude], { icon: violationIcon() });
                marker.on('click', () => {
                    setDetail(safeViolation.violation_type || 'Unknown violation', 'Live enforcement incident', [
                        { label: 'Zone', value: safeViolation.zone_name || safeViolation.zone_id || 'Unknown' },
                        { label: 'Slot', value: safeViolation.slot_number || safeViolation.slot_id || 'Unknown' },
                        { label: 'Vehicle', value: safeViolation.vehicle_number || 'Unknown vehicle' },
                        { label: 'Status', value: safeViolation.status || 'Unknown' },
                        { label: 'Fine amount', value: `Rs ${safeNumber(safeViolation.fine_amount).toLocaleString('en-IN')}` },
                        { label: 'Detected', value: safeViolation.detected_at || 'Unknown' }
                    ]);
                });
                marker.bindPopup(`<strong>${safeViolation.violation_type || 'Unknown violation'}</strong><br>${safeViolation.zone_name || safeViolation.zone_id || 'Unknown zone'}<br>Slot ${safeViolation.slot_number || safeViolation.slot_id || 'Unknown'}<br>${safeViolation.detected_at || 'Unknown'}`);
                marker.addTo(violationLayer);
            });
        }

        if (filters.heatmap && safePayload.heatmap.length && typeof L.heatLayer === 'function') {
            heatLayer = L.heatLayer(safePayload.heatmap, {
                radius: 30,
                blur: 20,
                maxZoom: 17,
                gradient: { 0.2: '#4cd18f', 0.5: '#ffc857', 0.9: '#ff6b6b' }
            }).addTo(map);
        }

        if (!mapBootstrapped && safePayload.zones.length) {
            const points = safePayload.zones
                .map((zone) => [Number(zone?.latitude), Number(zone?.longitude)])
                .filter((point) => Number.isFinite(point[0]) && Number.isFinite(point[1]));
            if (points.length) {
                const bounds = L.latLngBounds(points);
                if (bounds.isValid()) {
                    map.fitBounds(bounds.pad(0.2));
                }
                mapBootstrapped = true;
            }
        }
    }

    async function loadMapData(forceRefresh = false, background = false) {
        if (inFlightLoad) {
            queuedRefresh = true;
            queuedForceRefresh = queuedForceRefresh || forceRefresh;
            return inFlightLoad;
        }

        const url = new URL('/VITACITY/api/admin/map_data.php', window.location.origin);
        url.searchParams.set('slot_limit', '300');
        url.searchParams.set('device_limit', '160');
        url.searchParams.set('violation_limit', '60');
        if (forceRefresh) {
            url.searchParams.set('refresh', '1');
        }
        if (!background) {
            setChip('Loading map data');
        }

        inFlightLoad = window.vitacityFetchJsonTimed(url.toString(), {
            timeoutMessage: 'Map API took more than 3 seconds. Retrying with optimized payload.',
        });

        try {
            const payload = normalizeMapPayload(await inFlightLoad);
            console.log('API FINAL DATA:', payload);
            lastPayload = payload;
            try {
                renderMapData(payload);
            } catch (renderError) {
                console.error('Render failed:', renderError);
                showFallback('Rendering error');
            }
            hasRendered = true;
            setChip(background ? 'Map live stream active' : 'Map ready');
            return payload;
        } catch (error) {
            if (!hasRendered) {
                showFallback(error?.message || 'Map API is temporarily unavailable.');
                hasRendered = true;
            }
            setChip('Map unavailable');
            throw error;
        } finally {
            inFlightLoad = null;
            if (queuedRefresh) {
                const rerunForceRefresh = queuedForceRefresh;
                queuedRefresh = false;
                queuedForceRefresh = false;
                loadMapData(rerunForceRefresh, true).catch(() => {});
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
        stream = new EventSource('/VITACITY/api/admin/map_stream.php');
        stream.addEventListener('open', () => setChip('Map live stream active'));
        stream.addEventListener('map_update', () => {
            loadMapData(false, true).catch(() => {});
        });
        stream.addEventListener('error', () => {
            setChip('Reconnecting map stream');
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

    document.querySelectorAll('#mapControls input').forEach((input) => {
        input.addEventListener('change', () => {
            if (lastPayload) {
                try {
                    renderMapData(lastPayload);
                } catch (renderError) {
                    console.error('Render failed:', renderError);
                    showFallback('Rendering error');
                }
                return;
            }
            loadMapData(true).catch(() => {});
        });
    });

    setDetail('Citywide Snapshot', 'Click a zone, slot, device, or violation marker for operational details.', [
        { label: 'Mode', value: 'Live map' },
        { label: 'Updates', value: 'Fast API first, stream after render' },
        { label: 'Payload', value: 'Optimized for command-room refresh' }
    ]);

    async function initializePage(forceRefresh = false) {
        closeStream();
        window.clearTimeout(reconnectTimer);
        window.clearTimeout(retryTimer);
        queuedRefresh = false;
        queuedForceRefresh = false;
        try {
            await loadMapData(forceRefresh);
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