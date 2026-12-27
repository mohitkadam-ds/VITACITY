(function () {
    const API_ROOT = '/VITACITY';

    function safeFetch(url, options = {}) {
        const controller = new AbortController();
        const timeout = setTimeout(() => controller.abort(), 7000);
        return fetch(url, { ...options, signal: controller.signal })
            .finally(() => clearTimeout(timeout));
    }

    function getBookingIdFromQuery() {
        const params = new URLSearchParams(window.location.search);
        return (params.get('id') || '').trim();
    }

    function formatDateTime(value) {
        if (!value) {
            return 'N/A';
        }
        const parsed = new Date(value);
        if (Number.isNaN(parsed.getTime())) {
            return String(value);
        }
        return parsed.toLocaleString();
    }

    function resolveBooking(payload, bookingId) {
        const directBooking = payload?.data?.booking || payload?.booking || null;
        if (directBooking) {
            return directBooking;
        }

        const bookings = Array.isArray(payload?.data?.bookings) ? payload.data.bookings : [];
        return bookings.find((item) => String(item.id || item.booking_id || '') === String(bookingId)) || null;
    }

    function normalizeVehicleData(booking) {
        const vehicle =
            booking.vehicle ||
            booking.vehicle_details ||
            booking.vehicle_info ||
            {};

        console.log('VEHICLE OBJECT:', vehicle);

        const vehicleNumber =
            vehicle.vehicle_number ||
            vehicle.number ||
            booking.vehicle_number ||
            booking.vehicle ||
            'N/A';

        const vehicleType =
            vehicle.vehicle_type ||
            vehicle.type ||
            booking.vehicle_type ||
            'N/A';

        const rawModel =
            vehicle.model ||
            booking.vehicle_model ||
            booking.model ||
            '';
        const rawColor =
            vehicle.color ||
            booking.vehicle_color ||
            booking.color ||
            '';

        const vehicleModel = rawModel && rawModel !== 'Demo Vehicle' ? rawModel : 'Not Provided';
        const vehicleColor = rawColor && rawColor !== 'Silver' ? rawColor : 'Not Provided';

        return { vehicleNumber, vehicleType, vehicleModel, vehicleColor };
    }

    function renderBooking(booking) {
        const bookingId = booking.id || booking.booking_id || 'N/A';
        const bookingCode = booking.code || booking.booking_code || 'N/A';
        const zone = booking.zone_name || booking.zone || booking.zone_id || 'N/A';
        const slot = booking.slot_number ? `Slot ${booking.slot_number}` : (booking.slot || booking.slot_id || 'N/A');
        const vehicleData = normalizeVehicleData(booking);
        const vehicleNumber = vehicleData.vehicleNumber;
        const startTime = booking.start_time || booking.start || booking.booking_time || '';
        const endTime = booking.end_time || booking.end || booking.exit_time || '';
        const status = booking.parking_status || booking.status || 'N/A';

        document.getElementById('booking-id').textContent = String(bookingId);
        document.getElementById('booking-code').textContent = String(bookingCode);
        document.getElementById('booking-zone').textContent = String(zone);
        document.getElementById('booking-slot').textContent = String(slot);
        document.getElementById('booking-vehicle').textContent = String(vehicleNumber);
        document.getElementById('booking-vehicle-type').textContent = String(vehicleData.vehicleType);
        document.getElementById('booking-vehicle-model').textContent = String(vehicleData.vehicleModel);
        document.getElementById('booking-vehicle-color').textContent = String(vehicleData.vehicleColor);
        document.getElementById('booking-start').textContent = formatDateTime(startTime);
        document.getElementById('booking-end').textContent = formatDateTime(endTime);
        document.getElementById('booking-status').textContent = String(status);

        const qrTargetUrl =
            (booking.qr_scan_url && String(booking.qr_scan_url).trim()) ||
            `${window.location.origin}${API_ROOT}/api/parking/get_booking_by_qr.php?booking_id=${encodeURIComponent(String(bookingId))}`;

        const qr = new QRious({
            value: qrTargetUrl,
            size: 250,
            level: 'M'
        });

        document.getElementById('qrImage').src = qr.toDataURL();
    }

    async function loadBookingDetails() {
        const bookingId = getBookingIdFromQuery();
        if (!bookingId) {
            alert('Booking not found');
            window.location.href = 'dashboard.html';
            return;
        }

        try {
            const response = await safeFetch(`${API_ROOT}/api/bookings.php?id=${encodeURIComponent(bookingId)}`);
            const payload = await response.json();
            const booking = resolveBooking(payload, bookingId);

            if (!booking) {
                alert('Booking not found');
                window.location.href = 'dashboard.html';
                return;
            }

            console.log('FULL BOOKING DATA:', booking);
            console.log('VEHICLE OBJECT:', booking.vehicle);
            renderBooking(booking);
        } catch (error) {
            console.error('Failed to load booking details:', error);
            alert('Booking not found');
            window.location.href = 'dashboard.html';
        }
    }

    window.startBooking = function startBooking() {
        window.location.href = 'qr-scanner.html';
    };

    document.addEventListener('DOMContentLoaded', async function () {
        const user = await VitacityApp.requireSession({ redirectTo: 'login.html' });
        if (!user) {
            return;
        }

        await loadBookingDetails();
    });
}());
