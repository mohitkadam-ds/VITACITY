<?php
require_once __DIR__ . '/includes/auth.php';

$requiredRoles = ['super_admin', 'traffic_officer'];
$activePage = 'executive-analytics';
include __DIR__ . '/includes/header.php';
?>

<div class="page-title">
    <div>
        <div class="eyebrow">Commissioner Briefing View</div>
        <h1>Executive Analytics</h1>
        <p>Decision-ready intelligence spanning revenue, enforcement, citizen support, uptime, and field-device health.</p>
    </div>
    <div class="page-actions">
        <div class="live-chip"><span class="status-dot"></span><span>Live updates enabled</span></div>
    </div>
</div>

<div class="executive-grid" id="executiveSummary">
    <div class="metric-card skeleton"></div>
    <div class="metric-card skeleton"></div>
    <div class="metric-card skeleton"></div>
    <div class="metric-card skeleton"></div>
    <div class="metric-card skeleton"></div>
</div>

<div class="grid grid-2">
    <div class="chart-card">
        <div class="table-header">
            <div>
                <h3>Revenue Trend</h3>
                <small class="stat-label">Collections across the last 14 operational days</small>
            </div>
        </div>
        <canvas id="executiveRevenueChart"></canvas>
    </div>
    <div class="chart-card">
        <div class="table-header">
            <div>
                <h3>Violations Trend</h3>
                <small class="stat-label">Recent enforcement load and escalation pattern</small>
            </div>
        </div>
        <canvas id="executiveViolationChart"></canvas>
    </div>
</div>

<div class="grid grid-2">
    <div class="chart-card">
        <div class="table-header">
            <div>
                <h3>Complaint Resolution Rate</h3>
                <small class="stat-label">Daily percentage of issues resolved by the service team</small>
            </div>
        </div>
        <canvas id="executiveResolutionChart"></canvas>
    </div>
    <div class="hero-card">
        <div class="eyebrow">Operational Health</div>
        <h3 class="section-title">Commissioner Snapshot</h3>
        <div class="detail-list" id="executiveNarrative"></div>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
<script>
let executiveRevenueChart;
let executiveViolationChart;
let executiveResolutionChart;

function executiveMetric(label, value, note, icon) {
    return `
        <div class="metric-card">
            <div class="kpi-icon"><i class="fa-solid ${icon}"></i></div>
            <div class="metric-label">${label}</div>
            <div class="metric-value">${value}</div>
            <div class="metric-trend">${note}</div>
        </div>
    `;
}

function executiveDetailRow(label, value) {
    const row = document.createElement('div');
    row.className = 'detail-row';
    row.innerHTML = `<span>${label}</span><strong>${value}</strong>`;
    return row;
}

function executiveCurrency(value) {
    return `Rs ${Number(value || 0).toLocaleString('en-IN', { maximumFractionDigits: 2 })}`;
}

function executiveLineOptions(maxValue = null) {
    return {
        responsive: true,
        plugins: { legend: { display: false } },
        scales: {
            y: {
                beginAtZero: true,
                max: maxValue,
                ticks: { color: '#9db0c3' },
                grid: { color: 'rgba(157,176,195,0.12)' }
            },
            x: {
                ticks: { color: '#9db0c3' },
                grid: { display: false }
            }
        }
    };
}

function buildExecutiveCharts(data) {
    const labels = data.trend.days.map((day) => new Date(day).toLocaleDateString('en-IN', { day: '2-digit', month: 'short' }));

    if (executiveRevenueChart) executiveRevenueChart.destroy();
    executiveRevenueChart = new Chart(document.getElementById('executiveRevenueChart'), {
        type: 'line',
        data: {
            labels,
            datasets: [{
                data: data.trend.revenue,
                borderColor: '#4db3ff',
                backgroundColor: 'rgba(77,179,255,0.16)',
                fill: true,
                tension: 0.34
            }]
        },
        options: executiveLineOptions()
    });

    if (executiveViolationChart) executiveViolationChart.destroy();
    executiveViolationChart = new Chart(document.getElementById('executiveViolationChart'), {
        type: 'bar',
        data: {
            labels,
            datasets: [{
                data: data.trend.violations,
                borderRadius: 12,
                backgroundColor: 'rgba(255,107,107,0.72)'
            }]
        },
        options: executiveLineOptions()
    });

    if (executiveResolutionChart) executiveResolutionChart.destroy();
    executiveResolutionChart = new Chart(document.getElementById('executiveResolutionChart'), {
        type: 'line',
        data: {
            labels,
            datasets: [{
                data: data.trend.resolution_rate,
                borderColor: '#00c9a7',
                backgroundColor: 'rgba(0,201,167,0.16)',
                fill: true,
                tension: 0.34
            }]
        },
        options: executiveLineOptions(100)
    });
}

function renderExecutiveSummary(data) {
    const summary = data.summary || {};
    document.getElementById('executiveSummary').innerHTML = [
        executiveMetric('Total Revenue', executiveCurrency(summary.total_revenue), 'Paid collections across all sessions', 'fa-indian-rupee-sign'),
        executiveMetric('Violations Logged', Number(summary.violations_total || 0).toLocaleString('en-IN'), 'Parking enforcement volume', 'fa-triangle-exclamation'),
        executiveMetric('Resolution Rate', `${Number(summary.complaint_resolution_rate || 0).toFixed(1)}%`, 'Citizen issue closure performance', 'fa-headset'),
        executiveMetric('System Uptime', `${Number(summary.system_uptime || 0).toFixed(1)}%`, 'Field telemetry service availability', 'fa-satellite-dish'),
        executiveMetric('Device Health', `${Number(summary.device_health || 0).toFixed(1)}%`, 'Healthy devices across network', 'fa-microchip')
    ].join('');

    const narrative = document.getElementById('executiveNarrative');
    narrative.innerHTML = '';
    narrative.appendChild(executiveDetailRow('Revenue posture', summary.total_revenue > 0 ? 'Collections active across paid bookings' : 'Collections not yet active'));
    narrative.appendChild(executiveDetailRow('Revenue growth', `${Number(data.comparison?.revenue_growth || 0).toFixed(1)}% vs previous 7-day window`));
    narrative.appendChild(executiveDetailRow('Enforcement posture', summary.violations_total > 0 ? 'Active violations require monitoring' : 'No violations pending escalation'));
    narrative.appendChild(executiveDetailRow('Violation trend', `${Number(data.comparison?.violation_growth || 0).toFixed(1)}% vs previous 7-day window`));
    narrative.appendChild(executiveDetailRow('Citizen service', `${Number(summary.complaint_resolution_rate || 0).toFixed(1)}% of complaint load resolved`));
    narrative.appendChild(executiveDetailRow('System uptime', `${Number(summary.system_uptime || 0).toFixed(1)}% network uptime`));
    narrative.appendChild(executiveDetailRow('Device health', `${Number(summary.device_health || 0).toFixed(1)}% device health index`));
}

async function loadExecutiveAnalytics() {
    const payload = await window.vitacityFetchJson('/VITACITY/api/admin/executive_analytics.php');
    renderExecutiveSummary(payload);
    buildExecutiveCharts(payload);
}

window.vitacitySubscribeLive(() => {
    loadExecutiveAnalytics().catch(() => {});
});

loadExecutiveAnalytics().catch((error) => console.error(error));
</script>

<?php include __DIR__ . '/includes/footer.php'; ?>
