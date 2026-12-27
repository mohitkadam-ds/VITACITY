(function () {
    const API = {
        analytics: '../../api/uns/analytics.php',
        congestion: '../../api/uns/congestion.php',
        predict: '../../api/uns/predict.php?hours=3',
        incidents: '../../api/uns/incidents.php?limit=12',
        actions: '../../api/uns/actions.php?limit=12',
        zones: '../../api/zones.php',
        history: '../../api/uns_history.php',
        stream: '../../api/uns/stream.php'
    };

    const REFRESH_MS = 20000;
    const UI_STORAGE_KEY = 'vitacity_uns_dashboard_ui';
    const dashboardStore = {
        cache: {},
        lastMetrics: null,
        refreshTimer: null,
        seenAlerts: new Set(),
        seenIncidents: new Set(),
        seenActions: new Set(),
        stream: null,
        lastStreamRefreshAt: 0,
        ui: {
            commissionerMode: false,
            wallboardMode: false
        }
    };

    function normalizeLevel(level) {
        const normalized = String(level || '').toLowerCase();
        if (normalized === 'high' || normalized === 'medium') return normalized;
        return 'low';
    }

    function safeArray(value) {
        return Array.isArray(value) ? value : [];
    }

    function loadUiPreferences() {
        try {
            const stored = JSON.parse(localStorage.getItem(UI_STORAGE_KEY) || '{}');
            dashboardStore.ui.commissionerMode = !!stored.commissionerMode;
            dashboardStore.ui.wallboardMode = !!stored.wallboardMode;
        } catch (_) {
            dashboardStore.ui.commissionerMode = false;
            dashboardStore.ui.wallboardMode = false;
        }
    }

    function persistUiPreferences() {
        localStorage.setItem(UI_STORAGE_KEY, JSON.stringify(dashboardStore.ui));
    }

    function applyUiModes() {
        document.body.classList.toggle('commissioner-mode', dashboardStore.ui.commissionerMode);
        document.body.classList.toggle('wallboard-mode', dashboardStore.ui.wallboardMode);
        document.getElementById('commissionerModeToggle').classList.toggle('is-active', dashboardStore.ui.commissionerMode);
        document.getElementById('wallboardModeToggle').classList.toggle('is-active', dashboardStore.ui.wallboardMode);
    }

    function initModeControls() {
        loadUiPreferences();
        applyUiModes();
        document.getElementById('commissionerModeToggle').addEventListener('click', () => {
            dashboardStore.ui.commissionerMode = !dashboardStore.ui.commissionerMode;
            persistUiPreferences();
            applyUiModes();
        });
        document.getElementById('wallboardModeToggle').addEventListener('click', () => {
            dashboardStore.ui.wallboardMode = !dashboardStore.ui.wallboardMode;
            persistUiPreferences();
            applyUiModes();
        });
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

        const timer = setTimeout(() => controller.abort(), timeoutMs);
        return fetch(url, { ...finalOptions, signal: controller.signal }).finally(() => clearTimeout(timer));
    }

    async function fetchJson(url) {
        const response = await safeFetch(url, { cache: 'no-store' });
        const text = await response.text();
        let payload;

        try {
            payload = JSON.parse(text);
        } catch (_) {
            throw new Error(`Invalid JSON response from ${url}`);
        }

        if (!response.ok) {
            throw new Error(payload.message || `HTTP ${response.status}`);
        }

        if (payload && payload.status === 'error') {
            throw new Error(payload.message || `API error from ${url}`);
        }

        return payload;
    }

    function toSectionData(endpointResults, key) {
        if (endpointResults[key]?.status === 'fulfilled') {
            dashboardStore.cache[key] = endpointResults[key].value;
            return endpointResults[key].value;
        }
        return dashboardStore.cache[key] || null;
    }

    function buildZonesModel(analytics, congestion, zoneMeta, incidents, predictions) {
        const metadataById = new Map(safeArray(zoneMeta?.zones).map((zone) => [zone.id, zone]));
        const analyticsCongestionById = new Map(safeArray(analytics?.latest_congestion).map((row) => [row.zone_id, row]));
        const apiCongestionById = new Map(safeArray(congestion?.zones).map((zone) => [zone.zone_id, zone]));
        const incidentByZone = new Map();
        safeArray(incidents?.incidents).forEach((item) => {
            if (!incidentByZone.has(item.zone_id)) incidentByZone.set(item.zone_id, []);
            incidentByZone.get(item.zone_id).push(item);
        });
        const predictionByZone = new Map();
        safeArray(predictions?.predictions).forEach((item) => {
            if (!predictionByZone.has(item.zone_id)) predictionByZone.set(item.zone_id, []);
            predictionByZone.get(item.zone_id).push(item);
        });

        return safeArray(analytics?.zone_snapshots).map((snapshot) => {
            const meta = metadataById.get(snapshot.zone_id) || {};
            const analyticsCongestion = analyticsCongestionById.get(snapshot.zone_id) || {};
            const apiCongestionRow = apiCongestionById.get(snapshot.zone_id) || {};
            const zoneIncidents = incidentByZone.get(snapshot.zone_id) || [];
            const zonePredictions = predictionByZone.get(snapshot.zone_id) || [];
            const nextPrediction = zonePredictions[0] || null;
            const hasHighIncident = zoneIncidents.some((incident) => String(incident.severity).toLowerCase() === 'high');
            const predictedCongestion = normalizeLevel(nextPrediction?.predicted_congestion_level || 'low');
            const currentCongestion = normalizeLevel(analyticsCongestion.congestion_level || apiCongestionRow.congestion?.congestion_level || snapshot.stored_congestion_level);

            return {
                id: snapshot.zone_id,
                name: snapshot.zone_name,
                latitude: Number(meta.latitude),
                longitude: Number(meta.longitude),
                total: Number(meta.total || snapshot.total_slots || 0),
                available: Number(meta.available || snapshot.available_slots || 0),
                occupied: Number(meta.occupied || snapshot.occupied_slots || 0),
                occupancy_percent: Number(snapshot.occupancy_percent || meta.occupancy_percent || 0),
                avg_speed: snapshot.avg_speed == null ? (apiCongestionRow.avg_speed == null ? null : Number(apiCongestionRow.avg_speed)) : Number(snapshot.avg_speed),
                gps_density: Number(snapshot.gps_density || apiCongestionRow.gps_density || 0),
                current_congestion: currentCongestion,
                current_density: Number(analyticsCongestion.density || apiCongestionRow.congestion?.density || snapshot.gps_density || 0),
                predicted_congestion: predictedCongestion,
                incidents: zoneIncidents,
                predictions: zonePredictions,
                hasActiveIncident: zoneIncidents.length > 0,
                isCritical: predictedCongestion === 'high' || currentCongestion === 'high' || hasHighIncident,
                criticalScore: (predictedCongestion === 'high' ? 3 : predictedCongestion === 'medium' ? 2 : 0) + (currentCongestion === 'high' ? 2 : currentCongestion === 'medium' ? 1 : 0) + (hasHighIncident ? 3 : zoneIncidents.length > 0 ? 1 : 0)
            };
        }).sort((left, right) => right.criticalScore - left.criticalScore || left.name.localeCompare(right.name));
    }

    function computeMetrics(state) {
        const highForecastZones = state.zones.filter((zone) => zone.predicted_congestion === 'high').length;
        const avgOccupancy = state.zones.length
            ? state.zones.reduce((sum, zone) => sum + Number(zone.occupancy_percent || 0), 0) / state.zones.length
            : 0;
        const vehicleCount = state.zones.reduce((sum, zone) => sum + Number(zone.gps_density || 0), 0);
        const peakForecast = state.zones.some((zone) => zone.predicted_congestion === 'high')
            ? 'high'
            : state.zones.some((zone) => zone.predicted_congestion === 'medium')
                ? 'medium'
                : 'low';
        const referenceDate = String(state.analytics?.generated_at || '').slice(0, 10);

        return {
            activeZones: state.zones.length,
            congestionAlerts: state.zones.filter((zone) => zone.current_congestion !== 'low').length,
            activeIncidents: safeArray(state.incidents?.incidents).length,
            actionsToday: safeArray(state.actions?.actions).filter((item) => String(item.created_at || item.executed_at || '').slice(0, 10) === referenceDate).length,
            availableSlots: state.zones.reduce((sum, zone) => sum + Number(zone.available || 0), 0),
            vehicleCount,
            avgOccupancy,
            highForecastZones,
            peakForecast
        };
    }

    function updateStatus(failureKeys, total) {
        const dot = document.getElementById('systemStatusDot');
        const text = document.getElementById('systemStatusText');
        const meta = document.getElementById('systemStatusMeta');
        dot.classList.remove('online', 'degraded', 'offline');

        const failureCount = failureKeys.length;
        if (failureCount === 0) {
            dot.classList.add('online');
            text.textContent = 'ONLINE';
            meta.textContent = `${total}/${total} API feeds healthy`;
            return;
        }

        if (failureCount === 1) {
            dot.classList.add('degraded');
            text.textContent = 'DEGRADED';
            meta.textContent = `Feed issue: ${failureKeys[0]}`;
            return;
        }

        dot.classList.add('offline');
        text.textContent = 'OFFLINE';
        meta.textContent = `${failureCount}/${total} API feeds unavailable`;
    }

    function updateClock() {
        const now = new Date();
        document.getElementById('systemTime').textContent = now.toLocaleTimeString('en-IN', {
            hour: '2-digit',
            minute: '2-digit',
            second: '2-digit'
        });
        document.getElementById('systemDate').textContent = now.toLocaleDateString('en-IN', {
            weekday: 'long',
            day: '2-digit',
            month: 'short',
            year: 'numeric'
        });
    }

    function trendDescriptor(current, previous, higherIsBad) {
        if (previous == null) {
            return { text: 'Baseline established', className: '' };
        }
        if (current === previous) {
            return { text: 'No change since last refresh', className: '' };
        }

        const increased = current > previous;
        const delta = Math.abs(current - previous);
        const arrow = increased ? '^' : 'v';
        const direction = increased ? 'up' : 'down';
        const polarity = increased === higherIsBad ? 'bad' : 'good';
        return {
            text: `${arrow} ${delta.toFixed(0)} vs previous refresh`,
            className: `${direction}-${polarity}`
        };
    }

    function applyTrend(elementId, descriptor) {
        const element = document.getElementById(elementId);
        element.className = 'kpi-trend';
        if (descriptor.className) {
            element.classList.add(descriptor.className);
        }
        element.textContent = descriptor.text;
    }

    function updateKpis(metrics) {
        document.getElementById('kpiZones').textContent = String(metrics.activeZones);
        document.getElementById('kpiVehicles').textContent = String(metrics.vehicleCount);
        document.getElementById('kpiAlerts').textContent = String(metrics.congestionAlerts);
        document.getElementById('kpiIncidents').textContent = String(metrics.activeIncidents);
        document.getElementById('kpiActions').textContent = String(metrics.actionsToday);
        document.getElementById('kpiSlots').textContent = String(metrics.availableSlots);

        const previous = dashboardStore.lastMetrics;
        applyTrend('kpiZonesTrend', trendDescriptor(metrics.activeZones, previous?.activeZones, false));
        applyTrend('kpiVehiclesTrend', trendDescriptor(metrics.vehicleCount, previous?.vehicleCount, true));
        applyTrend('kpiAlertsTrend', trendDescriptor(metrics.congestionAlerts, previous?.congestionAlerts, true));
        applyTrend('kpiIncidentsTrend', trendDescriptor(metrics.activeIncidents, previous?.activeIncidents, true));
        applyTrend('kpiActionsTrend', trendDescriptor(metrics.actionsToday, previous?.actionsToday, false));
        applyTrend('kpiSlotsTrend', trendDescriptor(metrics.availableSlots, previous?.availableSlots, false));
        dashboardStore.lastMetrics = metrics;
    }

    function showNotification(title, message, severity) {
        const host = document.getElementById('notificationHost');
        const toast = document.createElement('div');
        toast.className = `notification-toast ${severity || 'info'}`;
        toast.innerHTML = `<div class="notification-title">${title}</div><div class="notification-message">${message}</div>`;
        host.prepend(toast);
        window.setTimeout(() => toast.remove(), 6000);
        while (host.children.length > 4) {
            host.lastElementChild.remove();
        }
    }

    function processNotifications(state) {
        const newActionIds = new Set();
        const newIncidentIds = new Set();

        safeArray(state.actions?.actions).forEach((action) => {
            if (!dashboardStore.seenActions.has(action.id)) {
                dashboardStore.seenActions.add(action.id);
                newActionIds.add(action.id);
                if ((action.priority || 'info') !== 'info') {
                    showNotification('AI Decision Issued', action.broadcast_message || action.action_description, action.priority || 'medium');
                }
            }
        });

        safeArray(state.incidents?.incidents).forEach((incident) => {
            if (!dashboardStore.seenIncidents.has(incident.id)) {
                dashboardStore.seenIncidents.add(incident.id);
                newIncidentIds.add(incident.id);
                if (String(incident.severity).toLowerCase() === 'high') {
                    showNotification('Critical Incident', incident.description, 'high');
                }
            }
        });

        safeArray(state.incidents?.alerts).forEach((alert) => {
            if (!dashboardStore.seenAlerts.has(alert.id)) {
                dashboardStore.seenAlerts.add(alert.id);
                if (String(alert.severity).toLowerCase() !== 'info') {
                    showNotification(alert.title, alert.message, String(alert.severity).toLowerCase());
                }
            }
        });

        state.newActionIds = newActionIds;
        state.newIncidentIds = newIncidentIds;
    }

    async function loadDashboard() {
        const entries = Object.entries(API).filter(([key]) => key !== 'stream');
        const settled = await Promise.allSettled(entries.map(([, url]) => fetchJson(url)));
        const endpointResults = {};
        const failureKeys = [];

        settled.forEach((result, index) => {
            const key = entries[index][0];
            endpointResults[key] = result.status === 'fulfilled'
                ? { status: 'fulfilled', value: result.value }
                : { status: 'rejected', reason: result.reason };
            if (result.status === 'rejected') {
                failureKeys.push(key);
            }
        });

        updateStatus(failureKeys, entries.length);

        const analytics = toSectionData(endpointResults, 'analytics');
        const congestion = toSectionData(endpointResults, 'congestion');
        const predictions = toSectionData(endpointResults, 'predict');
        const incidents = toSectionData(endpointResults, 'incidents');
        const actions = toSectionData(endpointResults, 'actions');
        const zones = toSectionData(endpointResults, 'zones');
        const history = toSectionData(endpointResults, 'history');

        if (!analytics || !zones) {
            return;
        }

        const state = {
            analytics,
            congestion: congestion || { zones: [] },
            predictions: predictions || { predictions: [] },
            incidents: incidents || { incidents: [], alerts: [] },
            actions: actions || { actions: [] },
            history: history || { history: [], incidents: [] },
            zoneMeta: zones,
            zones: [],
            ui: dashboardStore.ui,
            newActionIds: new Set(),
            newIncidentIds: new Set()
        };

        state.zones = buildZonesModel(state.analytics, state.congestion, state.zoneMeta, state.incidents, state.predictions);
        state.metrics = computeMetrics(state);
        processNotifications(state);
        updateKpis(state.metrics);
        window.VITACITYMap.render(state);
        window.VITACITYCharts.renderAll(state);
        window.VITACITYAlerts.render(state);
    }

    function connectUnsStream() {
        if (!window.EventSource) {
            return;
        }
        if (dashboardStore.stream) {
            dashboardStore.stream.close();
            dashboardStore.stream = null;
        }

        const stream = new EventSource(API.stream);
        dashboardStore.stream = stream;

        stream.addEventListener('uns_update', () => {
            const now = Date.now();
            if ((now - dashboardStore.lastStreamRefreshAt) < 5000) {
                return;
            }
            dashboardStore.lastStreamRefreshAt = now;
            loadDashboard().catch((error) => console.error('Dashboard SSE refresh failed', error));
        });

        stream.onerror = () => {
            if (dashboardStore.stream) {
                dashboardStore.stream.close();
                dashboardStore.stream = null;
            }
        };
    }

    document.addEventListener('DOMContentLoaded', function () {
        initModeControls();
        updateClock();
        window.setInterval(updateClock, 1000);
        loadDashboard().catch((error) => console.error('Dashboard boot failed', error));
        dashboardStore.refreshTimer = window.setInterval(() => {
            loadDashboard().catch((error) => console.error('Dashboard refresh failed', error));
        }, REFRESH_MS);
        connectUnsStream();
    });
})();
