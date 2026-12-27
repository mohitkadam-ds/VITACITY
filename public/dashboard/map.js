(function () {
    function congestionClass(level) {
        const normalized = String(level || '').toLowerCase();
        if (normalized === 'high') return 'high';
        if (normalized === 'medium') return 'medium';
        return 'low';
    }

    function heatIntensity(density) {
        return Math.max(0.18, Math.min(1, Number(density || 0) / 100));
    }

    class UNSMap {
        constructor() {
            this.map = null;
            this.markerLayer = null;
            this.heatLayer = null;
            this.markerIndex = new Map();
            this.lastHeatPoints = [];
            this.hasCentered = false;
            this.lastFocusKey = null;
            this.lastFocusAt = 0;
        }

        ensureMap() {
            if (this.map) {
                return;
            }

            this.map = L.map('cityMap', {
                zoomControl: false,
                attributionControl: false
            }).setView([17.6699, 75.9079], 13);

            L.tileLayer('https://{s}.basemaps.cartocdn.com/dark_all/{z}/{x}/{y}{r}.png', {
                subdomains: 'abcd',
                maxZoom: 19
            }).addTo(this.map);

            L.control.zoom({ position: 'bottomright' }).addTo(this.map);
            this.markerLayer = L.layerGroup().addTo(this.map);
            this.map.on('zoomend', () => {
                this.syncZoomLabelMode();
                this.renderHeatLayer(this.lastHeatPoints);
            });
            this.syncZoomLabelMode();
        }

        syncZoomLabelMode() {
            this.map.getContainer().classList.toggle('map-compact', this.map.getZoom() <= 12);
        }

        heatRadius() {
            const zoom = this.map.getZoom();
            if (zoom <= 11) return 18;
            if (zoom <= 13) return 24;
            if (zoom <= 15) return 32;
            return 38;
        }

        renderHeatLayer(points) {
            this.lastHeatPoints = points;
            if (this.heatLayer) {
                this.map.removeLayer(this.heatLayer);
            }

            this.heatLayer = L.heatLayer(points, {
                radius: this.heatRadius(),
                blur: 20,
                maxZoom: 18,
                gradient: {
                    0.18: '#22c55e',
                    0.45: '#fde047',
                    0.72: '#f59e0b',
                    1.0: '#ef4444'
                }
            }).addTo(this.map);
        }

        markerIcon(zone) {
            const classes = [
                'zone-marker',
                congestionClass(zone.current_congestion)
            ];
            if (zone.predicted_congestion === 'high') {
                classes.push('predicted-high');
            }
            if (zone.hasActiveIncident) {
                classes.push('incident-hot');
            }

            return L.divIcon({
                className: 'zone-icon-wrapper',
                html: `
                    <div class="zone-icon-shell">
                        <div class="zone-label">${zone.name}</div>
                        <span class="${classes.join(' ')}"></span>
                    </div>
                `,
                iconSize: [124, 56],
                iconAnchor: [62, 46],
                popupAnchor: [0, -34]
            });
        }

        buildPopup(zone) {
            const incidents = zone.incidents.slice(0, 3);
            const incidentList = incidents.length
                ? `<ul>${incidents.map((item) => `<li>${item.incident_type.replace(/_/g, ' ')}: ${item.description}</li>`).join('')}</ul>`
                : '<p>No recent incidents reported in this zone.</p>';

            return `
                <div class="map-popup">
                    <div class="map-popup-header">
                        <h3>${zone.name}</h3>
                    </div>
                    <div class="map-popup-grid">
                        <div class="map-popup-stat">
                            <span>Occupancy</span>
                            <strong>${Number(zone.occupancy_percent || 0).toFixed(1)}%</strong>
                        </div>
                        <div class="map-popup-stat">
                            <span>Average Speed</span>
                            <strong>${zone.avg_speed ? `${zone.avg_speed} km/h` : 'No feed'}</strong>
                        </div>
                        <div class="map-popup-stat">
                            <span>Available Slots</span>
                            <strong>${zone.available}</strong>
                        </div>
                        <div class="map-popup-stat">
                            <span>Current Congestion</span>
                            <strong>${String(zone.current_congestion || 'low').toUpperCase()}</strong>
                        </div>
                        <div class="map-popup-stat">
                            <span>Predicted Congestion</span>
                            <strong>${String(zone.predicted_congestion || 'low').toUpperCase()}</strong>
                        </div>
                        <div class="map-popup-stat">
                            <span>Recent Incidents</span>
                            <strong>${zone.incidents.length}</strong>
                        </div>
                    </div>
                    <div class="map-popup-incidents">
                        <span class="map-popup-incidents-title">Recent Incidents</span>
                        ${incidentList}
                    </div>
                </div>
            `;
        }

        focusCriticalZones(state) {
            const criticalZones = state.zones.filter((zone) => zone.isCritical);
            if (!criticalZones.length) {
                return;
            }

            const now = Date.now();
            const focusKey = criticalZones.map((zone) => zone.id).join('|');
            const aggressiveFocus = state.ui.commissionerMode || state.ui.wallboardMode;
            if (!aggressiveFocus && now - this.lastFocusAt < 45000 && focusKey === this.lastFocusKey) {
                return;
            }
            if (aggressiveFocus || focusKey !== this.lastFocusKey || now - this.lastFocusAt > 45000) {
                const coordinates = criticalZones.map((zone) => [zone.latitude, zone.longitude]);
                if (coordinates.length === 1) {
                    this.map.flyTo(coordinates[0], Math.max(this.map.getZoom(), 14), { duration: 1.1 });
                    this.markerIndex.get(criticalZones[0].id)?.openPopup();
                } else {
                    this.map.flyToBounds(coordinates, { padding: [36, 36], maxZoom: 14, duration: 1.1 });
                }
                this.lastFocusAt = now;
                this.lastFocusKey = focusKey;
            }
        }

        render(state) {
            this.ensureMap();
            this.markerLayer.clearLayers();
            this.markerIndex.clear();

            const bounds = [];
            const heatPoints = [];
            state.zones.forEach((zone) => {
                if (!Number.isFinite(zone.latitude) || !Number.isFinite(zone.longitude)) {
                    return;
                }

                const marker = L.marker([zone.latitude, zone.longitude], {
                    icon: this.markerIcon(zone)
                }).bindPopup(this.buildPopup(zone), { maxWidth: 320 });
                marker.addTo(this.markerLayer);
                this.markerIndex.set(zone.id, marker);
                bounds.push([zone.latitude, zone.longitude]);
                heatPoints.push([zone.latitude, zone.longitude, heatIntensity(zone.current_density || zone.gps_density)]);
            });

            this.renderHeatLayer(heatPoints);

            if (bounds.length && !this.hasCentered) {
                this.map.fitBounds(bounds, { padding: [30, 30], maxZoom: 14 });
                this.hasCentered = true;
            }

            this.focusCriticalZones(state);
            document.getElementById('mapZoneCount').textContent = String(state.zones.length);
            document.getElementById('mapAvgOccupancy').textContent = `${state.metrics.avgOccupancy.toFixed(1)}%`;
            document.getElementById('mapPeakForecast').textContent = state.metrics.peakForecast.toUpperCase();
            document.getElementById('mapHighRiskCount').textContent = String(state.metrics.highForecastZones);
            document.getElementById('mapSummary').innerHTML = `<span class="refresh-badge">${state.metrics.highForecastZones} high-risk zone(s), ${state.metrics.activeIncidents} live incident(s)</span>`;
        }
    }

    window.VITACITYMap = new UNSMap();
})();