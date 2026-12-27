(function () {
    const API_ROOT = `${window.location.origin}/VITACITY/api`;
    const PUBLIC_ROOT = `${window.location.origin}/VITACITY/public`;
    if (typeof window.safeFetch !== 'function') {
        window.safeFetch = function safeFetch(url, options = {}) {
            const controller = new AbortController();
            const timeout = window.setTimeout(() => controller.abort(), 5000);
            const requestOptions = { ...options };
            const originalSignal = requestOptions.signal;
            if (originalSignal && typeof originalSignal.addEventListener === 'function') {
                originalSignal.addEventListener('abort', () => controller.abort(), { once: true });
            }
            return fetch(url, { ...requestOptions, signal: controller.signal })
                .finally(() => window.clearTimeout(timeout));
        };
    }
    const safeFetch = (...args) => window.safeFetch(...args);

    const STORAGE_KEYS = [
        'vitacity_user_name',
        'vitacity_user_email',
        'vitacity_user_phone',
        'vitacity_user_role',
        'vitacity_membership',
        'vitacity_reward_points',
        'vitacity_vehicle_id',
        'vitacity_emergency_contact',
        'vitacity_emergency_contacts'
    ];

    function safeJsonParse(value, fallback) {
        try {
            return JSON.parse(value);
        } catch (_) {
            return fallback;
        }
    }

    function profileFromStorage() {
        return {
            full_name: localStorage.getItem('vitacity_user_name') || '',
            email: localStorage.getItem('vitacity_user_email') || '',
            phone: localStorage.getItem('vitacity_user_phone') || '',
            role: localStorage.getItem('vitacity_user_role') || 'user',
            tier: localStorage.getItem('vitacity_membership') || 'Bronze',
            reward_points: parseInt(localStorage.getItem('vitacity_reward_points') || '0', 10),
            vehicle_id: localStorage.getItem('vitacity_vehicle_id') || null,
            emergency_contact: safeJsonParse(localStorage.getItem('vitacity_emergency_contact') || '{}', {})
        };
    }

    function saveSessionProfile(user) {
        if (!user) {
            return;
        }

        localStorage.setItem('vitacity_user_name', user.full_name || user.user_name || '');
        localStorage.setItem('vitacity_user_email', user.email || '');
        localStorage.setItem('vitacity_user_phone', user.phone || '');
        localStorage.setItem('vitacity_user_role', user.role || 'user');
        localStorage.setItem('vitacity_membership', user.tier || user.membership_tier || 'Bronze');
        localStorage.setItem('vitacity_reward_points', String(user.reward_points || 0));

        if (user.vehicle_id) {
            localStorage.setItem('vitacity_vehicle_id', user.vehicle_id);
        } else {
            localStorage.removeItem('vitacity_vehicle_id');
        }

        const emergencyContact = {
            name: user.emergency_contact_name || '',
            phone: user.emergency_contact_phone || ''
        };
        localStorage.setItem('vitacity_emergency_contact', JSON.stringify(emergencyContact));
    }

    function clearSessionProfile() {
        STORAGE_KEYS.forEach((key) => localStorage.removeItem(key));
    }

    async function parseResponse(response) {
        const text = await response.text();
        let payload = null;

        if (text) {
            try {
                payload = JSON.parse(text);
            } catch (_) {
                payload = null;
            }
        }

        if (!response.ok) {
            const message = payload && (payload.message || payload.error)
                ? (payload.message || payload.error)
                : (text && text.trim() ? text.trim() : `Request failed with status ${response.status}`);
            const error = new Error(message);
            error.response = response;
            error.payload = payload;
            throw error;
        }

        if (!payload) {
            const error = new Error(text && text.trim() ? 'Invalid JSON response from server.' : 'Empty response from server.');
            error.response = response;
            error.payload = null;
            throw error;
        }

        return payload;
    }

    async function api(path, options) {
        const requestOptions = Object.assign({
            credentials: 'same-origin',
            headers: {
                'Accept': 'application/json'
            }
        }, options || {});

        if (requestOptions.body && !requestOptions.headers['Content-Type']) {
            requestOptions.headers['Content-Type'] = 'application/json';
        }

        return parseResponse(await safeFetch(`${API_ROOT}${path}`, requestOptions));
    }

    async function loadSessionProfile() {
        const payload = await api('/auth/me.php');
        if (payload.success && payload.data && payload.data.user) {
            saveSessionProfile(payload.data.user);
            return payload.data.user;
        }

        clearSessionProfile();
        return null;
    }

    async function requireSession(options) {
        const config = Object.assign({ redirectTo: 'login.html' }, options || {});

        try {
            const user = await loadSessionProfile();
            if (!user) {
                throw new Error('Authentication required');
            }
            return user;
        } catch (_) {
            clearSessionProfile();
            if (config.redirectTo) {
                window.location.href = config.redirectTo;
            }
            return null;
        }
    }

    async function logout(redirectTo) {
        try {
            await api('/auth/logout.php', { method: 'POST' });
        } catch (_) {
            // Clear the local state even if the session already expired.
        }

        clearSessionProfile();
        localStorage.removeItem('pending_booking');
        window.location.href = redirectTo || `${PUBLIC_ROOT}/index.html`;
    }

    window.VitacityApp = {
        api,
        clearSessionProfile,
        currentProfile: profileFromStorage,
        loadSessionProfile,
        logout,
        publicRoot: PUBLIC_ROOT,
        requireSession,
        saveSessionProfile
    };
})();
