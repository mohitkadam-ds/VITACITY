<?php
$activePage = $activePage ?? 'dashboard';
$role = adminCurrentRole();
$allMenu = [
    'dashboard' => ['label' => 'Dashboard', 'icon' => 'fa-gauge-high', 'href' => '/VITACITY/private/dashboard.php', 'roles' => adminAllRoles()],
    'alerts' => ['label' => 'Alerts', 'icon' => 'fa-bell', 'href' => '/VITACITY/private/alerts.php', 'roles' => adminAllRoles()],
    'live-status' => ['label' => 'Live Status', 'icon' => 'fa-satellite-dish', 'href' => '/VITACITY/private/live-status.php', 'roles' => ['super_admin', 'traffic_officer']],
    'executive-analytics' => ['label' => 'Executive Analytics', 'icon' => 'fa-chart-line', 'href' => '/VITACITY/private/executive-analytics.php', 'roles' => ['super_admin', 'traffic_officer']],
    'uns-admin' => ['label' => 'UNS AI Panel', 'icon' => 'fa-brain', 'href' => '/VITACITY/private/uns-admin.php', 'roles' => ['super_admin', 'traffic_officer']],
    'map' => ['label' => 'City Map', 'icon' => 'fa-map-location-dot', 'href' => '/VITACITY/private/map.php', 'roles' => ['super_admin', 'traffic_officer']],
    'vehicle-tracking' => ['label' => 'Vehicle Tracking', 'icon' => 'fa-car-side', 'href' => '/VITACITY/private/vehicle-tracking.php', 'roles' => ['super_admin', 'traffic_officer']],
    'devices' => ['label' => 'Devices', 'icon' => 'fa-microchip', 'href' => '/VITACITY/private/devices.php', 'roles' => ['super_admin', 'traffic_officer']],
    'users' => ['label' => 'Users', 'icon' => 'fa-users', 'href' => '/VITACITY/private/users.php', 'roles' => ['super_admin']],
    'parking' => ['label' => 'Parking', 'icon' => 'fa-square-parking', 'href' => '/VITACITY/private/parking.php', 'roles' => ['super_admin', 'traffic_officer']],
    'complaints' => ['label' => 'Complaints', 'icon' => 'fa-triangle-exclamation', 'href' => '/VITACITY/private/complaints.php', 'roles' => ['super_admin', 'support_staff']],
    'payments' => ['label' => 'Payments', 'icon' => 'fa-credit-card', 'href' => '/VITACITY/private/payments.php', 'roles' => ['super_admin']],
    'memberships' => ['label' => 'Memberships', 'icon' => 'fa-crown', 'href' => '/VITACITY/private/memberships.php', 'roles' => ['super_admin']],
    'logs' => ['label' => 'Audit Logs', 'icon' => 'fa-clipboard-list', 'href' => '/VITACITY/private/logs.php', 'roles' => ['super_admin']],
    'logout' => ['label' => 'Logout', 'icon' => 'fa-right-from-bracket', 'href' => '/VITACITY/private/logout.php', 'roles' => adminAllRoles()],
];
?>
<aside class="sidebar">
    <div class="sidebar-brand">
        <div class="brand-icon">
            <i class="fa-solid fa-city"></i>
        </div>
        <div class="brand-text">
            <span>VITACITY</span>
            <small>Smart City Control</small>
        </div>
    </div>
    <nav class="sidebar-menu">
        <?php foreach ($allMenu as $key => $item): ?>
            <?php if (!in_array($role, $item['roles'], true)) { continue; } ?>
            <a class="menu-item <?php echo $activePage === $key ? 'active' : ''; ?>" href="<?php echo htmlspecialchars($item['href'], ENT_QUOTES, 'UTF-8'); ?>">
                <i class="fa-solid <?php echo htmlspecialchars($item['icon'], ENT_QUOTES, 'UTF-8'); ?>"></i>
                <span><?php echo htmlspecialchars($item['label'], ENT_QUOTES, 'UTF-8'); ?></span>
            </a>
        <?php endforeach; ?>
    </nav>
    <div class="sidebar-footer">
        <span class="badge badge-success"><?php echo htmlspecialchars(adminRoleLabel($role), ENT_QUOTES, 'UTF-8'); ?></span>
        <small>Control room access is role scoped and session protected.</small>
    </div>
</aside>

