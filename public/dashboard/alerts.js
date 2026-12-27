(function () {
    function formatDateTime(value) {
        if (!value) return 'Unknown time';
        const date = new Date(String(value).replace(' ', 'T'));
        return Number.isNaN(date.getTime())
            ? value
            : date.toLocaleString('en-IN', {
                day: '2-digit',
                month: 'short',
                hour: '2-digit',
                minute: '2-digit'
            });
    }

    function severityClass(severity) {
        const normalized = String(severity || '').toLowerCase();
        if (normalized === 'high') return 'high';
        if (normalized === 'medium') return 'medium';
        return 'info';
    }

    function severityIcon(severity) {
        const normalized = String(severity || '').toLowerCase();
        if (normalized === 'high') return '!';
        if (normalized === 'medium') return '^';
        return 'i';
    }

    function actionIcon(actionType) {
        const normalized = String(actionType || '').toLowerCase();
        if (normalized.includes('pricing')) return 'Rs';
        if (normalized.includes('route') || normalized.includes('redirect')) return '->';
        if (normalized.includes('maintenance')) return '[M]';
        if (normalized.includes('alert')) return '[!]';
        if (normalized.includes('dispatch')) return '[P]';
        return 'o';
    }

    function emptyState(message) {
        return `<div class="empty-state">${message}</div>`;
    }

    function renderIncidents(items, zonesById, newIncidentIds) {
        if (!items.length) return emptyState('No active incidents are currently reported by the UNS.');
        return items.map((item) => {
            const zoneName = zonesById.get(item.zone_id)?.name || item.zone_id || 'Citywide';
            const severity = severityClass(item.severity);
            const isNew = newIncidentIds.has(item.id) ? ' is-new' : '';
            return `
                <article class="feed-item${isNew}">
                    <div class="feed-header">
                        <div class="feed-icon-row">
                            <span class="severity-icon ${severity}">${severityIcon(item.severity)}</span>
                            <div>
                                <div class="feed-title">${item.incident_type.replace(/_/g, ' ')}</div>
                                <div class="feed-meta">${zoneName}</div>
                            </div>
                        </div>
                        <span class="severity-pill severity-${severity}">${item.severity}</span>
                    </div>
                    <div class="feed-body">${item.description}</div>
                    <div class="feed-grid">
                        <span><strong>Zone:</strong> ${zoneName}</span>
                        <span><strong>Timestamp:</strong> ${formatDateTime(item.timestamp)}</span>
                    </div>
                </article>
            `;
        }).join('');
    }

    function renderAlerts(items, zonesById) {
        if (!items.length) return emptyState('No active alerts are currently being broadcast.');
        return items.map((item) => {
            const zoneName = zonesById.get(item.zone_id)?.name || item.zone_id || 'Citywide';
            const severity = severityClass(item.severity);
            return `
                <article class="feed-item alert-card">
                    <div class="feed-header">
                        <div class="feed-icon-row">
                            <span class="severity-icon ${severity}">${severityIcon(item.severity)}</span>
                            <div>
                                <div class="feed-title">${item.title}</div>
                                <div class="feed-meta">${zoneName}</div>
                            </div>
                        </div>
                        <span class="severity-pill severity-${severity}">${item.severity}</span>
                    </div>
                    <div class="feed-body">${item.message}</div>
                    <div class="feed-grid">
                        <span><strong>Type:</strong> ${item.alert_type}</span>
                        <span><strong>Raised:</strong> ${formatDateTime(item.created_at)}</span>
                    </div>
                </article>
            `;
        }).join('');
    }

    function renderActions(items, zonesById, newActionIds) {
        if (!items.length) return emptyState('The AI decision engine has not logged actions yet.');
        return items.map((item) => {
            const zoneName = item.zone_name || zonesById.get(item.zone_id)?.name || item.zone_id || 'Citywide';
            const isNew = newActionIds.has(item.id) ? ' is-new' : '';
            return `
                <article class="timeline-row${isNew}">
                    <div class="timeline-cell">${formatDateTime(item.created_at || item.executed_at)}</div>
                    <div class="timeline-cell">${zoneName}</div>
                    <div class="timeline-cell timeline-action">
                        <span class="action-icon">${actionIcon(item.action_type)}</span>
                        <div>
                            <div class="timeline-title">${item.action_type.replace(/_/g, ' ')}</div>
                            <div class="timeline-meta">${item.priority || item.status}</div>
                        </div>
                    </div>
                    <div class="timeline-cell description">${item.broadcast_message || item.action_description}</div>
                </article>
            `;
        }).join('');
    }

    window.VITACITYAlerts = {
        render(state) {
            const zonesById = new Map(state.zones.map((zone) => [zone.id, zone]));
            document.getElementById('incidentList').innerHTML = renderIncidents(state.incidents.incidents || [], zonesById, state.newIncidentIds || new Set());
            document.getElementById('alertList').innerHTML = renderAlerts(state.incidents.alerts || [], zonesById);
            document.getElementById('actionTimeline').innerHTML = renderActions(state.actions.actions || [], zonesById, state.newActionIds || new Set());
        }
    };
})();