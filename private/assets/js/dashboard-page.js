window.vitacityOnReady(() => {
    const dashboardState = {
        data: null,
        chartLibraryPromise: null,
        chartsVisible: false,
        chartObserver: null,
        chartInstances: {},
        pendingChartData: null,
        liveStarted: false,
        refreshTimer: null,
        lastFullRefreshAt: 0,
        scheduledRefresh: null,
        lastLiveSnapshot: null,
    };

    const demoState = {
        running: false,
        paused: false,
        currentIndex: 0,
        completed: [],
    };

    const demoSteps = [
        { step: 'vehicle_entry', label: 'Vehicle enters smart parking', tone: 'success', title: 'Vehicle entry recorded', text: 'The command center writes a new session into the real parking flow and syncs the dashboard immediately.' },
        { step: 'parking_fill', label: 'Zone occupancy surges', tone: 'info', title: 'Occupancy surge detected', text: 'Zone occupancy is intentionally driven higher so the control room can see congestion pressure in real time.' },
        { step: 'violation', label: 'Violation and alert cascade', tone: 'danger', title: 'Enforcement event triggered', text: 'A violation and a related alert are created to prove the live queue reacts without a page reload.' },
        { step: 'resolve', label: 'Admin resolves field issue', tone: 'success', title: 'Incident resolved', text: 'Recovery actions clear the event state and return the system to healthy operating conditions.' }
    ];

    const inrFormatter = new Intl.NumberFormat('en-IN', { style: 'currency', currency: 'INR', maximumFractionDigits: 2 });

    function currency(value) {
        return inrFormatter.format(Number(value || 0));
    }

    function scheduleFrame(callback) {
        window.requestAnimationFrame(callback);
    }

    function buildDetailRow(label, value) {
        const row = document.createElement('div');
        row.className = 'detail-row';
        const labelEl = document.createElement('span');
        labelEl.textContent = label;
        const valueEl = document.createElement('strong');
        valueEl.textContent = value;
        row.append(labelEl, valueEl);
        return row;
    }

    function setMetric(name, value, trendText, trendClass = '') {
        const valueEl = document.querySelector(`[data-metric="${name}"]`);
        const trendEl = document.querySelector(`[data-trend="${name}"]`);
        scheduleFrame(() => {
            if (valueEl) {
                valueEl.textContent = value;
                valueEl.classList.remove('skeleton-block');
            }
            if (trendEl) {
                trendEl.textContent = trendText;
                trendEl.className = `metric-trend ${trendClass}`.trim();
                trendEl.classList.remove('skeleton-block');
            }
        });
    }

    function metricTrendFor(name, value) {
        if (name === 'revenue_today') {
            return { text: 'Live collections', tone: 'up' };
        }
        if (name === 'violations') {
            return { text: Number(value) > 0 ? 'Enforcement queue active' : 'No active violations', tone: Number(value) > 0 ? 'warn' : 'up' };
        }
        if (name === 'offline_devices') {
            return { text: Number(value) > 0 ? 'Maintenance required' : 'All devices online', tone: Number(value) > 0 ? 'warn' : 'up' };
        }
        const labels = {
            users: 'Citizen registry',
            vehicles: 'Mobility inventory',
            active_parking: 'Reserved and occupied sessions',
        };
        return { text: labels[name] || 'Live metric', tone: '' };
    }

    function renderMetricSummary(data) {
        setMetric('users', Number(data.metrics.users || 0).toLocaleString('en-IN'), 'Citizen registry');
        setMetric('vehicles', Number(data.metrics.vehicles || 0).toLocaleString('en-IN'), 'Active in mobility network');
        setMetric('active_parking', Number(data.metrics.active_parking || 0).toLocaleString('en-IN'), 'Reserved and occupied sessions');
        const revenueUp = Number(data.comparison.today_revenue || 0) >= Number(data.comparison.yesterday_revenue || 0);
        setMetric('revenue_today', currency(data.metrics.revenue_today), `${revenueUp ? 'Up' : 'Down'} vs yesterday`, revenueUp ? 'up' : 'warn');
        setMetric('violations', Number(data.metrics.violations || 0).toLocaleString('en-IN'), Number(data.metrics.violations || 0) > 0 ? 'Combined reports and violations' : 'No active violations', Number(data.metrics.violations || 0) > 0 ? 'warn' : 'up');
        setMetric('offline_devices', Number(data.metrics.offline_devices || 0).toLocaleString('en-IN'), Number(data.metrics.offline_devices || 0) > 0 ? 'Maintenance required' : 'All devices online', Number(data.metrics.offline_devices || 0) > 0 ? 'warn' : 'up');
    }

    function renderInsights(data) {
        const hotspot = data.insights?.complaint_hotspot || {};
        document.getElementById('peakWindow').textContent = data.insights?.peak_hours?.[0] || '--';
        document.getElementById('peakWindowMeta').textContent = data.insights?.peak_hours?.length ? `Top windows: ${data.insights.peak_hours.join(', ')}` : 'No peak window detected yet';
        document.getElementById('hotspotName').textContent = hotspot.name || '--';
        document.getElementById('hotspotMeta').textContent = hotspot.total ? `${hotspot.total} complaints in last 30 days` : 'No anomaly detected';

        const actionList = document.getElementById('actionList');
        actionList.innerHTML = '';
        (data.insights?.actions || []).forEach((action) => actionList.appendChild(buildDetailRow('Action', action)));

        const comparisonList = document.getElementById('comparisonList');
        comparisonList.innerHTML = '';
        const revenueDelta = Number(data.comparison?.today_revenue || 0) - Number(data.comparison?.yesterday_revenue || 0);
        const bookingDelta = Number(data.comparison?.today_bookings || 0) - Number(data.comparison?.yesterday_bookings || 0);
        comparisonList.appendChild(buildDetailRow('Revenue today', currency(data.comparison?.today_revenue || 0)));
        comparisonList.appendChild(buildDetailRow('Revenue yesterday', currency(data.comparison?.yesterday_revenue || 0)));
        comparisonList.appendChild(buildDetailRow('Revenue delta', `${revenueDelta >= 0 ? '+' : ''}${currency(revenueDelta)}`));
        comparisonList.appendChild(buildDetailRow('Bookings delta', `${bookingDelta >= 0 ? '+' : ''}${bookingDelta}`));

        const zoneSnapshot = document.getElementById('zoneSnapshot');
        zoneSnapshot.innerHTML = '';
        (data.occupancy || []).slice(0, 6).forEach((row) => {
            zoneSnapshot.appendChild(buildDetailRow(row.name, `${row.occupied}/${row.total_slots} occupied / ${row.occupancy}% occupancy`));
        });
    }

    function renderTables(data) {
        const bookingBody = document.getElementById('bookingTableBody');
        const complaintBody = document.getElementById('complaintTableBody');
        bookingBody.innerHTML = '';
        complaintBody.innerHTML = '';

        (data.latest?.bookings || []).forEach((row) => {
            const tr = document.createElement('tr');
            const bookingLabel = row.booking_code || row.booking_id || '';
            const vehicleLabel = row.vehicle_number ? `<div class="stat-label">${row.vehicle_number}</div>` : '';
            const statusLabel = row.parking_status || row.status || '';
            tr.innerHTML = `<td>${bookingLabel}</td><td>${row.full_name || ''}${vehicleLabel}</td><td>${row.zone_name || ''}</td><td><span class="badge-pill info">${statusLabel}</span></td><td>${currency(row.total_cost)}</td>`;
            bookingBody.appendChild(tr);
        });
        if (!bookingBody.children.length) {
            const tr = document.createElement('tr');
            tr.innerHTML = '<td colspan="5">No recent bookings yet.</td>';
            bookingBody.appendChild(tr);
        }

        (data.latest?.complaints || []).forEach((row) => {
            const tr = document.createElement('tr');
            tr.innerHTML = `<td>${row.complaint_code}</td><td>${row.title}</td><td>${row.zone_name || ''}</td><td><span class="badge-pill info">${row.status}</span></td><td><span class="badge-pill warn">${row.priority}</span></td>`;
            complaintBody.appendChild(tr);
        });
        if (!complaintBody.children.length) {
            const tr = document.createElement('tr');
            tr.innerHTML = '<td colspan="5">No active complaints in queue.</td>';
            complaintBody.appendChild(tr);
        }
    }

    function loadChartLibrary() {
        if (window.Chart) {
            return Promise.resolve(window.Chart);
        }
        if (dashboardState.chartLibraryPromise) {
            return dashboardState.chartLibraryPromise;
        }

        dashboardState.chartLibraryPromise = new Promise((resolve, reject) => {
            const script = document.createElement('script');
            script.src = 'https://cdn.jsdelivr.net/npm/chart.js';
            script.async = true;
            script.onload = () => resolve(window.Chart);
            script.onerror = () => reject(new Error('Chart library failed to load.'));
            document.body.appendChild(script);
        });

        return dashboardState.chartLibraryPromise;
    }

    function upsertChart(key, canvasId, config) {
        const canvas = document.getElementById(canvasId);
        if (!canvas || !window.Chart) {
            return;
        }

        const existing = dashboardState.chartInstances[key];
        if (existing) {
            existing.data = config.data;
            existing.options = config.options;
            existing.update('none');
        } else {
            dashboardState.chartInstances[key] = new window.Chart(canvas, config);
        }
        canvas.closest('.chart-shell')?.classList.add('is-ready');
    }

    function renderCharts(data) {
        dashboardState.pendingChartData = data;
        if (!dashboardState.chartsVisible) {
            return;
        }

        loadChartLibrary().then(() => {
            const occupancyLabels = (data.occupancy || []).map((item) => item.name);
            const occupancyValues = (data.occupancy || []).map((item) => item.occupancy);
            const lineCommon = {
                responsive: true,
                maintainAspectRatio: false,
                plugins: { legend: { display: false } },
                scales: {
                    y: { ticks: { color: '#9db0c3' }, grid: { color: 'rgba(157,176,195,0.12)' } },
                    x: { ticks: { color: '#9db0c3' }, grid: { display: false } }
                }
            };

            upsertChart('occupancy', 'occupancyChart', {
                type: 'bar',
                data: {
                    labels: occupancyLabels,
                    datasets: [{
                        label: 'Occupancy %',
                        data: occupancyValues,
                        borderRadius: 12,
                        backgroundColor: ['rgba(77,179,255,0.75)', 'rgba(0,201,167,0.75)', 'rgba(255,177,87,0.72)', 'rgba(255,107,107,0.72)']
                    }]
                },
                options: {
                    ...lineCommon,
                    scales: {
                        ...lineCommon.scales,
                        y: { beginAtZero: true, max: 100, ticks: { color: '#9db0c3' }, grid: { color: 'rgba(157,176,195,0.12)' } }
                    }
                }
            });

            upsertChart('revenue', 'revenueChart', {
                type: 'line',
                data: {
                    labels: data.trend?.days || [],
                    datasets: [{ data: data.trend?.revenue || [], borderColor: '#4db3ff', backgroundColor: 'rgba(77,179,255,0.18)', fill: true, tension: 0.36 }]
                },
                options: lineCommon
            });

            upsertChart('users', 'userChart', {
                type: 'line',
                data: {
                    labels: data.trend?.days || [],
                    datasets: [{ data: data.trend?.users || [], borderColor: '#00c9a7', backgroundColor: 'rgba(0,201,167,0.18)', fill: true, tension: 0.36 }]
                },
                options: lineCommon
            });
        }).catch((error) => {
            console.error(error);
        });
    }

    function ensureChartObserver() {
        if (dashboardState.chartObserver || dashboardState.chartsVisible) {
            return;
        }

        const chartGrid = document.getElementById('dashboardCharts');
        if (!chartGrid) {
            dashboardState.chartsVisible = true;
            renderCharts(dashboardState.pendingChartData || dashboardState.data);
            return;
        }

        if (!('IntersectionObserver' in window)) {
            dashboardState.chartsVisible = true;
            renderCharts(dashboardState.pendingChartData || dashboardState.data);
            return;
        }

        dashboardState.chartObserver = new IntersectionObserver((entries) => {
            if (entries.some((entry) => entry.isIntersecting)) {
                dashboardState.chartsVisible = true;
                dashboardState.chartObserver.disconnect();
                dashboardState.chartObserver = null;
                renderCharts(dashboardState.pendingChartData || dashboardState.data);
            }
        }, { rootMargin: '160px 0px' });
        dashboardState.chartObserver.observe(chartGrid);
    }

    function renderDashboard(data) {
        dashboardState.data = data;
        dashboardState.lastFullRefreshAt = Date.now();
        renderMetricSummary(data);
        renderInsights(data);
        renderTables(data);
        renderCharts(data);
        ensureChartObserver();
    }

    async function loadDashboard(options = {}) {
        const query = options.force ? '?refresh=1' : '';
        const data = await window.vitacityFetchJson(`/VITACITY/api/admin/dashboard_summary.php${query}`);
        renderDashboard(data);
        return data;
    }

    function applyLiveDelta(payload) {
        const changes = payload.changes || {};
        if (changes.metrics) {
            Object.entries(changes.metrics).forEach(([name, value]) => {
                if (dashboardState.data?.metrics) {
                    dashboardState.data.metrics[name] = value;
                }
                const trend = metricTrendFor(name, value);
                const formattedValue = name === 'revenue_today' ? currency(value) : Number(value || 0).toLocaleString('en-IN');
                setMetric(name, formattedValue, trend.text, trend.tone);
            });
        }

        const previousUnread = Number(dashboardState.lastLiveSnapshot?.alerts?.unread_count || 0);
        const nextUnread = Number(changes.alerts?.unread_count ?? previousUnread);
        if (nextUnread > previousUnread) {
            window.vitacityToast('New operational alert received in the command queue.', 'warn');
        }
        dashboardState.lastLiveSnapshot = {
            ...(dashboardState.lastLiveSnapshot || {}),
            ...changes,
            timestamp: payload.timestamp || new Date().toISOString(),
        };

        if ((changes.metrics || changes.complaints || changes.alerts) && (!dashboardState.lastFullRefreshAt || (Date.now() - dashboardState.lastFullRefreshAt) > 8000)) {
            clearTimeout(dashboardState.scheduledRefresh);
            dashboardState.scheduledRefresh = window.setTimeout(() => {
                loadDashboard().catch(() => {});
            }, 900);
        }
    }

    async function runDemoStep(step) {
        return window.vitacityFetchJson('/VITACITY/api/admin/demo_mode.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ action: 'run_step', step })
        });
    }

    function renderDemoTimeline(currentStep = null, completed = []) {
        const timeline = document.getElementById('demoTimeline');
        timeline.innerHTML = '';
        demoSteps.forEach((item) => {
            const step = document.createElement('div');
            step.className = 'demo-step';
            if (completed.includes(item.step)) step.classList.add('done');
            if (currentStep === item.step) step.classList.add('active');
            step.dataset.step = item.step;
            step.innerHTML = `<strong>${item.label}</strong><div class="stat-label">${item.step.replaceAll('_', ' ')}</div>`;
            timeline.appendChild(step);
        });
    }

    function setDemoChip(text) {
        const chip = document.getElementById('demoStatusChip');
        if (chip) {
            chip.innerHTML = `<span class="status-dot"></span><span>${text}</span>`;
        }
    }

    function setNarration(title, text, meta = []) {
        document.getElementById('demoNarrationTitle').textContent = title;
        document.getElementById('demoNarrationText').textContent = text;
        const host = document.getElementById('demoNarrationMeta');
        host.innerHTML = '';
        meta.forEach((item) => host.appendChild(buildDetailRow(item.label, item.value)));
    }

    function updateDemoControls() {
        document.getElementById('playDemoButton').disabled = demoState.running && !demoState.paused;
        document.getElementById('pauseDemoButton').disabled = !demoState.running || demoState.paused;
        document.getElementById('nextDemoButton').disabled = demoState.running && !demoState.paused;
    }

    function highlightSections(ids = []) {
        document.querySelectorAll('.demo-focus').forEach((el) => el.classList.remove('demo-focus'));
        ids.forEach((id) => document.getElementById(id)?.classList.add('demo-focus'));
        if (ids.length) {
            window.setTimeout(() => {
                ids.forEach((id) => document.getElementById(id)?.classList.remove('demo-focus'));
            }, 2200);
        }
    }

    async function executeDemoStep(stepItem) {
        renderDemoTimeline(stepItem.step, demoState.completed);
        setNarration(stepItem.title, stepItem.text, [
            { label: 'Current step', value: stepItem.label },
            { label: 'Progress', value: `${demoState.currentIndex + 1} / ${demoSteps.length}` },
            { label: 'Mode', value: demoState.paused ? 'Paused stepping' : 'Auto walkthrough' }
        ]);
        const result = await runDemoStep(stepItem.step);
        demoState.completed.push(stepItem.step);
        demoState.currentIndex += 1;
        renderDemoTimeline(null, demoState.completed);
        highlightSections(result.focus || []);
        window.vitacityToast(result.message || stepItem.label, stepItem.tone === 'danger' ? 'danger' : stepItem.tone === 'success' ? 'success' : 'warn');
        await loadDashboard({ force: true });
    }

    async function playDemoSequence() {
        if (demoState.running && !demoState.paused) {
            return;
        }
        if (demoState.currentIndex >= demoSteps.length) {
            demoState.currentIndex = 0;
            demoState.completed = [];
            renderDemoTimeline(null, []);
        }
        demoState.running = true;
        demoState.paused = false;
        setDemoChip('Demo sequence in progress');
        updateDemoControls();

        while (demoState.currentIndex < demoSteps.length && !demoState.paused) {
            const stepItem = demoSteps[demoState.currentIndex];
            try {
                await executeDemoStep(stepItem);
                await new Promise((resolve) => window.setTimeout(resolve, stepItem.step === 'resolve' ? 1200 : 1800));
            } catch (error) {
                demoState.running = false;
                demoState.paused = false;
                setDemoChip('Demo sequence interrupted');
                setNarration('Demo interrupted', error.message || 'The guided sequence could not complete.', [{ label: 'Action', value: 'Review logs and retry demo mode' }]);
                updateDemoControls();
                window.vitacityToast(error.message || 'Demo sequence failed', 'danger');
                return;
            }
        }

        demoState.running = false;
        if (demoState.currentIndex >= demoSteps.length) {
            setDemoChip('Demo run completed successfully');
            setNarration('Commissioner walkthrough complete', 'The incident lifecycle has completed successfully with alerts, map state, and analytics updated in the same control-room session.', [
                { label: 'Result', value: 'Incident resolved' },
                { label: 'Alerts', value: 'Event-driven and acknowledged' },
                { label: 'Telemetry', value: 'Recovered to healthy state' }
            ]);
        }
        updateDemoControls();
    }

    function pauseDemoSequence() {
        if (!demoState.running) {
            return;
        }
        demoState.paused = true;
        demoState.running = false;
        setDemoChip('Demo paused for narration');
        updateDemoControls();
    }

    async function nextDemoStep() {
        if (demoState.currentIndex >= demoSteps.length) {
            demoState.currentIndex = 0;
            demoState.completed = [];
        }
        demoState.running = false;
        demoState.paused = true;
        updateDemoControls();
        const stepItem = demoSteps[demoState.currentIndex];
        try {
            await executeDemoStep(stepItem);
            setDemoChip('Manual step advanced');
        } catch (error) {
            window.vitacityToast(error.message || 'Failed to advance demo step', 'danger');
        }
        updateDemoControls();
    }

    function startLiveUpdates() {
        if (dashboardState.liveStarted) {
            return;
        }
        dashboardState.liveStarted = true;
        window.vitacitySubscribeLive(window.vitacityDebounce((event) => {
            const payload = event.detail || event || {};
            applyLiveDelta(payload);
        }, 300));
    }

    renderDemoTimeline();
    setNarration('Command story ready', 'Use Play for a full guided sequence, Pause to hold the storyline, or Next to advance one step at a time during the commissioner demo.', [
        { label: 'Playback', value: 'Play / Pause / Next' },
        { label: 'Source', value: 'Real database events' },
        { label: 'Outcome', value: 'Live alerts, map, dashboard, analytics' }
    ]);
    updateDemoControls();
    document.getElementById('playDemoButton').addEventListener('click', () => playDemoSequence());
    document.getElementById('pauseDemoButton').addEventListener('click', () => pauseDemoSequence());
    document.getElementById('nextDemoButton').addEventListener('click', () => nextDemoStep());

    window.addEventListener('vitacity:live-state', (event) => {
        const state = event.detail || {};
        const chip = document.getElementById('liveModeChip');
        const text = state.connected
            ? (state.source === 'poll' ? 'Polling fallback active' : 'Live event stream active')
            : (state.source === 'poll' ? 'Reconnecting stream with polling fallback' : 'Reconnecting live stream');
        chip.innerHTML = `<span class="status-dot"></span><span>${text}</span>`;
    });

    loadDashboard()
        .then(() => {
            startLiveUpdates();
            clearInterval(dashboardState.refreshTimer);
            dashboardState.refreshTimer = window.setInterval(() => {
                loadDashboard().catch(() => {});
            }, 60000);
        })
        .catch((error) => {
            console.error(error);
            startLiveUpdates();
        });
});
