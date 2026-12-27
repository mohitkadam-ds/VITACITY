(function () {
    const palette = {
        accent: '#38bdf8',
        accentSoft: 'rgba(56, 189, 248, 0.2)',
        green: '#22c55e',
        orange: '#f59e0b',
        red: '#ef4444',
        yellow: '#fde047',
        grid: 'rgba(148, 163, 184, 0.16)',
        text: '#e2e8f0',
        muted: '#94a3b8'
    };

    function toForecastScore(level) {
        const normalized = String(level || '').toLowerCase();
        if (normalized === 'high') return 90;
        if (normalized === 'medium') return 65;
        return 30;
    }

    function zoneTimeLabel(value) {
        return new Date(String(value).replace(' ', 'T')).toLocaleTimeString('en-IN', {
            hour: '2-digit',
            minute: '2-digit'
        });
    }

    function baseOptions() {
        return {
            responsive: true,
            maintainAspectRatio: false,
            animation: {
                duration: 900,
                easing: 'easeOutQuart'
            },
            interaction: {
                mode: 'index',
                intersect: false
            },
            plugins: {
                legend: {
                    labels: {
                        color: palette.text,
                        usePointStyle: true,
                        pointStyle: 'circle',
                        boxWidth: 10,
                        generateLabels(chart) {
                            const labels = Chart.defaults.plugins.legend.labels.generateLabels(chart);
                            return labels.map((label) => {
                                const dataset = chart.data.datasets[label.datasetIndex] || {};
                                if (dataset.warning) {
                                    label.text = `${label.text}  WARNING`;
                                    label.pointStyle = 'triangle';
                                }
                                return label;
                            });
                        }
                    }
                },
                tooltip: {
                    backgroundColor: '#0f172a',
                    titleColor: palette.text,
                    bodyColor: palette.text,
                    borderColor: palette.grid,
                    borderWidth: 1
                }
            },
            scales: {
                x: {
                    ticks: { color: palette.muted },
                    grid: { color: palette.grid }
                },
                y: {
                    ticks: { color: palette.muted },
                    grid: { color: palette.grid }
                }
            }
        };
    }

    class DashboardCharts {
        constructor() {
            this.charts = {};
            this.speedHistory = [];
            this.maxSpeedPoints = 14;
        }

        createOrUpdate(name, elementId, config) {
            const element = document.getElementById(elementId);
            if (!element) {
                return;
            }

            if (!this.charts[name]) {
                this.charts[name] = new Chart(element, config);
                return;
            }

            const chart = this.charts[name];
            chart.config.type = config.type;
            chart.options = config.options;
            chart.data.labels = config.data.labels;
            chart.data.datasets = config.data.datasets;
            chart.update();
        }

        renderCongestionTrend(state) {
            const labels = ['Now'];
            const currentByZone = new Map((state.analytics.latest_congestion || []).map((row) => [row.zone_id, row]));
            const topZones = [...state.zones]
                .sort((a, b) => (currentByZone.get(b.id)?.density || 0) - (currentByZone.get(a.id)?.density || 0))
                .slice(0, 4);

            topZones.forEach((zone) => {
                (state.predictions.predictions || [])
                    .filter((item) => item.zone_id === zone.id)
                    .forEach((item) => {
                        const label = zoneTimeLabel(item.prediction_for);
                        if (!labels.includes(label)) {
                            labels.push(label);
                        }
                    });
            });

            const colorWheel = [palette.accent, palette.green, palette.orange, palette.yellow];
            const datasets = topZones.map((zone, index) => {
                const zonePredictions = (state.predictions.predictions || []).filter((item) => item.zone_id === zone.id);
                const currentDensity = currentByZone.get(zone.id)?.density || 0;
                const data = labels.map((label, labelIndex) => {
                    if (labelIndex === 0) return currentDensity;
                    const prediction = zonePredictions.find((item) => zoneTimeLabel(item.prediction_for) === label);
                    return prediction ? toForecastScore(prediction.predicted_congestion_level) : null;
                });

                return {
                    label: zone.name,
                    data,
                    borderColor: colorWheel[index % colorWheel.length],
                    backgroundColor: colorWheel[index % colorWheel.length],
                    tension: 0.35,
                    borderWidth: 2.2,
                    pointRadius: 3,
                    spanGaps: true
                };
            });

            const options = baseOptions();
            options.scales.y.beginAtZero = true;
            options.scales.y.max = 100;
            options.scales.y.title = { display: true, text: 'Density / Forecast Score', color: palette.muted };

            this.createOrUpdate('congestionTrend', 'congestionTrendChart', {
                type: 'line',
                data: { labels, datasets },
                options
            });
        }

        renderOccupancyChart(state) {
            const labels = state.zones.map((zone) => zone.name);
            const occupancyData = state.zones.map((zone) => zone.occupancy_percent || 0);
            const options = baseOptions();
            options.scales.y.beginAtZero = true;
            options.scales.y.max = 100;
            options.plugins.legend.display = false;

            this.createOrUpdate('occupancy', 'occupancyChart', {
                type: 'bar',
                data: {
                    labels,
                    datasets: [{
                        label: 'Occupancy %',
                        data: occupancyData,
                        borderRadius: 12,
                        backgroundColor: occupancyData.map((value) => {
                            if (value >= 80) return 'rgba(239, 68, 68, 0.82)';
                            if (value >= 55) return 'rgba(245, 158, 11, 0.82)';
                            return 'rgba(56, 189, 248, 0.82)';
                        })
                    }]
                },
                options
            });
        }

        renderPredictionChart(state) {
            const grouped = new Map();
            (state.predictions.predictions || []).forEach((prediction) => {
                if (!grouped.has(prediction.zone_id)) {
                    grouped.set(prediction.zone_id, []);
                }
                grouped.get(prediction.zone_id).push(prediction);
            });

            const labels = [...new Set((state.predictions.predictions || []).map((item) => zoneTimeLabel(item.prediction_for)))];
            const datasets = state.zones.map((zone) => {
                const items = grouped.get(zone.id) || [];
                const highRisk = items.some((item) => String(item.predicted_congestion_level).toLowerCase() === 'high');
                const data = labels.map((label) => {
                    const match = items.find((item) => zoneTimeLabel(item.prediction_for) === label);
                    return match ? toForecastScore(match.predicted_congestion_level) : null;
                });

                return {
                    label: zone.name,
                    data,
                    warning: highRisk,
                    borderColor: highRisk ? palette.red : palette.accent,
                    backgroundColor: highRisk ? 'rgba(239, 68, 68, 0.24)' : 'rgba(56, 189, 248, 0.14)',
                    borderWidth: highRisk ? 4 : 2,
                    pointRadius: data.map((value) => value >= 90 ? 6 : 3),
                    pointHoverRadius: data.map((value) => value >= 90 ? 7 : 4),
                    pointBackgroundColor: data.map((value) => value >= 90 ? palette.red : (highRisk ? palette.red : palette.accent)),
                    pointBorderColor: '#ffffff',
                    pointBorderWidth: data.map((value) => value >= 90 ? 2 : 1),
                    tension: 0.4,
                    spanGaps: true
                };
            });

            const options = baseOptions();
            options.scales.y.beginAtZero = true;
            options.scales.y.max = 100;
            options.scales.y.title = { display: true, text: 'Predicted Congestion Score', color: palette.muted };

            this.createOrUpdate('prediction', 'predictionChart', {
                type: 'line',
                data: { labels, datasets },
                options
            });
        }

        renderSpeedTrend(state) {
            const speeds = state.zones
                .map((zone) => zone.avg_speed)
                .filter((value) => Number.isFinite(value));
            const avgSpeed = speeds.length
                ? speeds.reduce((sum, value) => sum + value, 0) / speeds.length
                : 0;

            const timestamp = new Date().toLocaleTimeString('en-IN', {
                hour: '2-digit',
                minute: '2-digit',
                second: '2-digit'
            });
            this.speedHistory.push({ label: timestamp, value: Number(avgSpeed.toFixed(2)) });
            if (this.speedHistory.length > this.maxSpeedPoints) {
                this.speedHistory.shift();
            }

            const labels = this.speedHistory.map((entry) => entry.label);
            const data = this.speedHistory.map((entry) => entry.value);
            const options = baseOptions();
            options.scales.y.beginAtZero = true;
            options.scales.y.title = { display: true, text: 'km/h', color: palette.muted };

            this.createOrUpdate('speedTrend', 'speedTrendChart', {
                type: 'line',
                data: {
                    labels,
                    datasets: [{
                        label: 'Avg Speed',
                        data,
                        borderColor: palette.green,
                        backgroundColor: 'rgba(34, 197, 94, 0.18)',
                        tension: 0.35,
                        fill: true
                    }]
                },
                options
            });
        }

        renderZoneCongestion(state) {
            const labels = state.zones.map((zone) => zone.name);
            const densityData = state.zones.map((zone) => zone.current_density || zone.gps_density || 0);
            const options = baseOptions();
            options.scales.y.beginAtZero = true;
            options.plugins.legend.display = false;

            this.createOrUpdate('zoneCongestion', 'zoneCongestionChart', {
                type: 'bar',
                data: {
                    labels,
                    datasets: [{
                        label: 'Live Density',
                        data: densityData,
                        borderRadius: 10,
                        backgroundColor: densityData.map((value) => {
                            if (value >= 20) return 'rgba(239, 68, 68, 0.75)';
                            if (value >= 10) return 'rgba(245, 158, 11, 0.75)';
                            return 'rgba(56, 189, 248, 0.75)';
                        })
                    }]
                },
                options
            });
        }

        renderHistoryTrend(state) {
            const history = Array.isArray(state.history?.history) ? state.history.history : [];
            const daily = new Map();

            history.forEach((row) => {
                const dateKey = String(row.timestamp || '').slice(0, 10);
                if (!dateKey) return;
                if (!daily.has(dateKey)) {
                    daily.set(dateKey, { total: 0, count: 0 });
                }
                const entry = daily.get(dateKey);
                entry.total += Number(row.density || 0);
                entry.count += 1;
            });

            const sortedDays = Array.from(daily.keys()).sort();
            const labels = sortedDays.map((day) => day);
            const data = sortedDays.map((day) => {
                const entry = daily.get(day);
                return entry && entry.count ? Number((entry.total / entry.count).toFixed(2)) : 0;
            });

            const options = baseOptions();
            options.scales.y.beginAtZero = true;
            options.scales.y.title = { display: true, text: 'Avg Density', color: palette.muted };

            this.createOrUpdate('historyTrend', 'historyTrendChart', {
                type: 'line',
                data: {
                    labels: labels.length ? labels : ['No Data'],
                    datasets: [{
                        label: '7-Day Avg Density',
                        data: data.length ? data : [0],
                        borderColor: palette.accent,
                        backgroundColor: palette.accentSoft,
                        tension: 0.3,
                        fill: true
                    }]
                },
                options
            });
        }

        renderAll(state) {
            this.renderCongestionTrend(state);
            this.renderSpeedTrend(state);
            this.renderOccupancyChart(state);
            this.renderZoneCongestion(state);
            this.renderPredictionChart(state);
            this.renderHistoryTrend(state);
        }
    }

    window.VITACITYCharts = new DashboardCharts();
})();
