<?php
$adminName = $_SESSION['admin_name'] ?? 'Administrator';
$adminEmail = $_SESSION['admin_email'] ?? '';
$adminRole = adminCurrentRole();
$adminRoleLabel = adminRoleLabel($adminRole);
$csrfToken = adminCsrfToken();
if (!headers_sent()) {
    header('Content-Type: text/html; charset=UTF-8');
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>VITACITY Smart City Control System</title>
    <meta name="csrf-token" content="<?php echo htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8'); ?>">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
    <link rel="stylesheet" href="<?php echo htmlspecialchars(adminAssetUrl('/VITACITY/private/assets/css/admin.css'), ENT_QUOTES, 'UTF-8'); ?>">
    <?php if (!empty($pageStyles)) { echo $pageStyles; } ?>
</head>
<body>
<script>
(function () {
    try {
        const stored = localStorage.getItem('vitacity-sidebar-collapsed');
        if (stored === '1' || stored === 'closed') {
            document.body.classList.add('sidebar-collapsed');
        }
    } catch (error) {
        // no-op: storage may be unavailable
    }
})();
</script>
<script>
window.ADMIN_CONFIG = {
    csrfToken: <?php echo json_encode($csrfToken); ?>,
    role: <?php echo json_encode($adminRole); ?>,
    roleLabel: <?php echo json_encode($adminRoleLabel); ?>
};
(function () {
    const queued = [];
    let ready = false;

    window.vitacityOnReady = function vitacityOnReady(callback) {
        if (typeof callback !== 'function') {
            return;
        }
        if (ready && typeof window.vitacityFetchJson === 'function') {
            callback();
            return;
        }
        queued.push(callback);
    };

    window.vitacityFlushReadyQueue = function vitacityFlushReadyQueue() {
        if (ready) {
            return;
        }
        ready = true;
        while (queued.length > 0) {
            const callback = queued.shift();
            try {
                callback();
            } catch (error) {
                console.error('vitacityOnReady callback failed', error);
            }
        }
        window.dispatchEvent(new CustomEvent('vitacity:admin-ready'));
    };

    window.vitacityFetchJson = function vitacityFetchJsonPlaceholder(...args) {
        return new Promise((resolve, reject) => {
            window.vitacityOnReady(() => {
                window.vitacityFetchJson(...args).then(resolve).catch(reject);
            });
        });
    };

    window.vitacitySubscribeLive = function vitacitySubscribeLivePlaceholder(handler) {
        let unsubscribe = function noop() {};
        window.vitacityOnReady(() => {
            unsubscribe = window.vitacitySubscribeLive(handler);
        });
        return () => unsubscribe();
    };

    window.vitacityDebounce = function vitacityDebouncePlaceholder(fn, delay = 300) {
        let timer = null;
        return (...args) => {
            clearTimeout(timer);
            timer = setTimeout(() => fn(...args), delay);
        };
    };

    window.vitacityToast = function vitacityToastPlaceholder(message, tone = 'info') {
        window.vitacityOnReady(() => {
            window.vitacityToast(message, tone);
        });
    };
})();
</script>
<div class="admin-app">
    <?php include __DIR__ . '/sidebar.php'; ?>
    <div class="admin-main">
        <header class="topbar">
            <div class="topbar-left">
                <button class="icon-button" data-sidebar-toggle aria-label="Toggle sidebar">
                    <i class="fa-solid fa-bars"></i>
                </button>
                <div>
                    <div class="eyebrow">Smart City Command</div>
                    <div class="system-status">
                        <span class="status-dot"></span>
                        <span>Operations Online</span>
                    </div>
                </div>
            </div>
            <div class="topbar-right">
                <a class="icon-button notification-button" href="/VITACITY/private/alerts.php" aria-label="Notifications" data-alerts-button>
                    <i class="fa-regular fa-bell"></i>
                    <span class="notif-count hidden" data-alerts-count>0</span>
                </a>
                <div class="admin-profile">
                    <div class="avatar">
                        <i class="fa-solid fa-user-shield"></i>
                    </div>
                    <div class="admin-meta">
                        <span class="admin-name"><?php echo htmlspecialchars($adminName, ENT_QUOTES, 'UTF-8'); ?></span>
                        <small><?php echo htmlspecialchars($adminRoleLabel, ENT_QUOTES, 'UTF-8'); ?><?php echo $adminEmail !== '' ? ' &middot; ' . htmlspecialchars($adminEmail, ENT_QUOTES, 'UTF-8') : ''; ?></small>
                    </div>
                </div>
            </div>
        </header>
        <main class="content">
