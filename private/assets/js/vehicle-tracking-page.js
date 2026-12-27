window.vitacityOnReady(() => {
    const form = document.getElementById('vehicleLookupForm');
    const state = document.getElementById('lookupState');

    if (!form || !state) {
        console.error('Vehicle tracking page initialization failed: required elements are missing.');
        return;
    }

    let stream = null;
    let reconnectTimer = null;
    let retryTimer = null;
    let activeLookup = { type: 'auto', query: '' };
    let inFlightLookup = null;
    let queuedLookup = false;
    let queuedForceRefresh = false;
    let hasRendered = false;

    function detailRow(label, value) {
        const row = document.createElement('div');
        row.className = 'detail-row';
        row.innerHTML = `<span>${label}</span><strong>${value}</strong>`;
        return row;
    }

    function normalizeLookupPayload(payload) {
        const safePayload = payload && typeof payload === 'object' ? payload : {};
        return {
            ...safePayload,
            vehicle: safePayload.vehicle && typeof safePayload.vehicle === 'object' ? safePayload.vehicle : null,
            bookings: Array.isArray(safePayload?.bookings) ? safePayload.bookings : [],
            violations: Array.isArray(safePayload?.violations) ? safePayload.violations : [],
            payments: Array.isArray(safePayload?.payments) ? safePayload.payments : [],
        };
    }

    function getElement(id) {
        return document.getElementById(id);
    }

    function clearLookup() {
        const vehicleIdentity = getElement('vehicleIdentity');
        const bookingHistoryBody = getElement('bookingHistoryBody');
        const violationList = getElement('violationList');
        const paymentList = getElement('paymentList');
        if (vehicleIdentity) vehicleIdentity.innerHTML = '';
        if (bookingHistoryBody) bookingHistoryBody.innerHTML = '';
        if (violationList) violationList.innerHTML = '';
        if (paymentList) paymentList.innerHTML = '';
    }

    function showFallback(message) {
        clearLookup();
        state.textContent = message || 'No data available.';
    }

    function renderLookup(payload) {
        const safePayload = normalizeLookupPayload(payload);
        clearLookup();
        if (!safePayload.vehicle) {
            state.textContent = 'No data available.';
            return;
        }

        state.textContent = 'Vehicle profile loaded successfully.';
        const identity = getElement('vehicleIdentity');
        if (identity) {
            identity.appendChild(detailRow('Owner', safePayload.vehicle.full_name || '-'));
            identity.appendChild(detailRow('Contact', safePayload.vehicle.phone || safePayload.vehicle.email || '-'));
            identity.appendChild(detailRow('Vehicle', safePayload.vehicle.license_plate || safePayload.vehicle.vehicle_number || '-'));
            identity.appendChild(detailRow('QR token', safePayload.vehicle.qr_code || safePayload.vehicle.qr_token || '-'));
            identity.appendChild(detailRow('Tier', safePayload.vehicle.tier || '-'));
            identity.appendChild(detailRow('Trips', safePayload.vehicle.total_trips || 0));
        }

        const bookingBody = getElement('bookingHistoryBody');
        if (bookingBody) {
            safePayload.bookings.forEach((booking) => {
                const safeBooking = booking && typeof booking === 'object' ? booking : {};
                const tr = document.createElement('tr');
                tr.innerHTML = `<td>${safeBooking.booking_code || '-'}</td><td>${safeBooking.zone_name || '-'}</td><td><span class="badge-pill info">${safeBooking.status || 'Unknown'}</span></td><td>${safeBooking.scheduled_start || '-'}<br><small class="stat-label">${safeBooking.scheduled_end || '-'}</small></td><td>Rs ${Number(safeBooking.total_cost || 0).toLocaleString('en-IN')}</td>`;
                bookingBody.appendChild(tr);
            });
            if (!bookingBody.children.length) {
                const tr = document.createElement('tr');
                tr.innerHTML = '<td colspan="5">No data available.</td>';
                bookingBody.appendChild(tr);
            }
        }

        const violationList = getElement('violationList');
        if (violationList) {
            if (!safePayload.violations.length) {
                violationList.appendChild(detailRow('Status', 'No data available'));
            } else {
                safePayload.violations.forEach((violation) => {
                    const safeViolation = violation && typeof violation === 'object' ? violation : {};
                    violationList.appendChild(detailRow(safeViolation.violation_type || 'Unknown violation', `${safeViolation.status || 'Unknown'} / Rs ${Number(safeViolation.fine_amount || 0).toLocaleString('en-IN')}`));
                });
            }
        }

        const paymentList = getElement('paymentList');
        if (paymentList) {
            if (!safePayload.payments.length) {
                paymentList.appendChild(detailRow('Status', 'No data available'));
            } else {
                safePayload.payments.forEach((payment) => {
                    const safePayment = payment && typeof payment === 'object' ? payment : {};
                    paymentList.appendChild(detailRow(safePayment.payment_id || 'Unknown payment', `${safePayment.payment_status || 'Unknown'} / Rs ${Number(safePayment.amount || 0).toLocaleString('en-IN')}`));
                });
            }
        }
    }

    async function performLookup(type, query, forceRefresh = false, background = false) {
        if (inFlightLookup) {
            queuedLookup = true;
            queuedForceRefresh = queuedForceRefresh || forceRefresh;
            return inFlightLookup;
        }

        const requestKey = `${type}:${query}`;
        const url = new URL('/VITACITY/api/admin/vehicle_lookup.php', window.location.origin);
        url.searchParams.set('type', type);
        url.searchParams.set('query', query);
        if (forceRefresh) {
            url.searchParams.set('refresh', '1');
        }
        if (!background) {
            state.textContent = query ? 'Searching control-room datasets...' : 'Run a search to inspect a vehicle profile.';
        }

        inFlightLookup = window.vitacityFetchJsonTimed(url.toString(), {
            timeoutMessage: 'Vehicle lookup took more than 3 seconds. Please retry.',
        });

        try {
            const payload = normalizeLookupPayload(await inFlightLookup);
            console.log('API FINAL DATA:', payload);
            if (requestKey !== `${activeLookup.type}:${activeLookup.query}`) {
                return payload;
            }
            try {
                renderLookup(payload);
            } catch (renderError) {
                console.error('Render failed:', renderError);
                showFallback('Rendering error');
            }
            hasRendered = true;
            return payload;
        } catch (error) {
            if (!hasRendered) {
                showFallback(error?.message || 'No data available.');
                hasRendered = true;
            }
            throw error;
        } finally {
            inFlightLookup = null;
            if (queuedLookup && activeLookup.query) {
                const rerunForceRefresh = queuedForceRefresh;
                queuedLookup = false;
                queuedForceRefresh = false;
                performLookup(activeLookup.type, activeLookup.query, rerunForceRefresh, true).catch(() => {});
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
            if (activeLookup.query) {
                initializeLookup(activeLookup.type, activeLookup.query);
            }
        }, 5000);
    }

    function closeStream() {
        if (stream) {
            stream.close();
            stream = null;
        }
    }

    function openStream() {
        if (!activeLookup.query) {
            return;
        }
        closeStream();
        const url = new URL('/VITACITY/api/admin/vehicle_lookup_stream.php', window.location.origin);
        url.searchParams.set('type', activeLookup.type);
        url.searchParams.set('query', activeLookup.query);
        stream = new EventSource(url.toString());
        stream.addEventListener('tracking_update', () => performLookup(activeLookup.type, activeLookup.query, false, true).catch(() => {}));
        stream.addEventListener('error', () => {
            closeStream();
            scheduleReconnect();
        });
    }

    async function initializeLookup(type, query, forceRefresh = false) {
        closeStream();
        window.clearTimeout(reconnectTimer);
        window.clearTimeout(retryTimer);
        queuedLookup = false;
        queuedForceRefresh = false;
        try {
            await performLookup(type, query, forceRefresh);
            openStream();
        } catch (error) {
            closeStream();
            if (!hasRendered) {
                showFallback(error?.message || 'No data available.');
            }
            if (shouldRetry(error)) {
                scheduleRetry();
            }
        }
    }

    form.addEventListener('submit', (event) => {
        event.preventDefault();
        const formData = new FormData(form);
        activeLookup = {
            type: String(formData.get('type') || 'auto'),
            query: String(formData.get('query') || '').trim(),
        };
        if (!activeLookup.query) {
            closeStream();
            clearLookup();
            hasRendered = false;
            state.textContent = 'Run a search to inspect a vehicle profile.';
            return;
        }
        clearLookup();
        hasRendered = false;
        initializeLookup(activeLookup.type, activeLookup.query, true);
    });

    const initialQuery = String(new URLSearchParams(window.location.search).get('query') || '').trim();
    const initialType = String(new URLSearchParams(window.location.search).get('type') || 'auto');
    const queryField = form.querySelector('[name="query"]');
    const typeField = form.querySelector('[name="type"]');
    if (queryField) queryField.value = initialQuery;
    if (typeField) typeField.value = initialType;
    activeLookup = { type: initialType, query: initialQuery };

    if (activeLookup.query) {
        initializeLookup(activeLookup.type, activeLookup.query);
    } else {
        clearLookup();
        state.textContent = 'Run a search to inspect a vehicle profile.';
    }

    window.addEventListener('pagehide', () => {
        closeStream();
        window.clearTimeout(reconnectTimer);
        window.clearTimeout(retryTimer);
    });
});