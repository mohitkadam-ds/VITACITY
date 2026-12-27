# Database setup and schema notes

## Base schema

schema.sql is the starting point for a new local database. It defines the core user, vehicle, zone, slot, booking, complaint, alert and UNS data structures, including their principal foreign keys.

The live WAMP database inspected during this audit had 44 tables. The checked schema.sql has 23 CREATE TABLE statements. The additional live objects come from application schema helpers and feature migrations; a fresh setup should use the base schema plus the local schema helpers described below.

The audit inspected table names and foreign-key metadata only. It did not read user, booking, complaint, GPS or contact rows.

## Fresh local installation

1. Create an empty database.
2. Import schema.sql.
3. Set APP_ENV=local and the MySQL connection fields in an ignored .env.
4. Start the application. Local schema helpers in private/includes/db.php create missing application support tables and add compatible columns and indexes. UNS bootstrap code creates agentic support tables when those routes are used.
5. Optionally import seed.sql. It inserts only three synthetic zones and 30 slots with INSERT IGNORE. It does not delete or replace existing rows and creates no users or default passwords.
6. Register a user through the app. Promote the first local admin account by setting its role to super_admin in the local database.

For production, do not rely on runtime DDL. Set APP_ENV=production and leave ENABLE_RUNTIME_SCHEMA_MUTATION unset or false. Review the schema required by selected features and apply the appropriate upgrade scripts before deployment.

## Table groups

- **Accounts and parking:** users, vehicles, zones, parking_slots, bookings, complaints, user_qr, emergency_contacts, user_membership, membership_plans.
- **Administration and service operations:** admin_alerts, admin_logs, login_attempts, api_rate_limits, notification_logs.
- **Payments, reports and devices:** parking_payments, parking_payment_set, parking_reports, parking_violation, parking_enforcement, iot_devices, device_heartbeat, device_logs, parking_sensor_logs, device_allotment, parking_allotment, vitacity_live_state.
- **Location and traffic:** user_locations, user_live_locations, user_gps_logs, zone_congestion, traffic_incidents.
- **UNS analytics and agents:** ai_predictions, ai_actions, ai_learning_data, uns_agent_logs, uns_decisions, uns_feedback_loop, uns_logs, uns_predictions, uns_clusters, complaint_patterns, alerts.

Table availability varies with applied migrations and the application's local schema bootstrap.

## Principal relationships

~~~mermaid
erDiagram
    users ||--o{ vehicles : owns
    users ||--o{ bookings : makes
    vehicles ||--o{ bookings : used_for
    zones ||--o{ parking_slots : contains
    zones ||--o{ bookings : hosts
    users ||--o{ complaints : submits
    zones ||--o{ complaints : concerns
    uns_decisions ||--o{ uns_feedback_loop : evaluated_by
~~~

The base schema and later upgrades are the authoritative source for column definitions and additional constraints.

## Upgrade script catalogue

These scripts are incremental. Their preconditions can differ; some update or backfill existing rows. Do not run every file blindly against a populated database.

| File | Purpose visible in source |
| --- | --- |
| auth_update.sql | Authentication fields and user session storage. |
| smart_parking_upgrade.sql | QR, emergency-contact, parking-report and live-location structures. |
| admin_control_system_upgrade.sql | Admin roles, device/admin fields and notification-related structures; it changes existing admin roles to super_admin. |
| vitacity_functional_upgrade.sql | Booking/payment/violation fields and migration of existing device/payment/enforcement records. |
| uns_agentic_upgrade.sql | GPS logs, UNS decision/feedback tables and prediction input fields. |
| uns_optional_upgrade.sql | Optional prediction and analytics columns. |
| uns_performance_indexes.sql | Query indexes for UNS tables. |
| vitacity_iot_live_state_upgrade.sql | IoT live-state fields and database routines. |

Before an upgrade: back up the database, inspect the target schema and rows, read the entire SQL file, and apply it to a disposable copy first. Do not use a populated development dump as seed data.

## Privacy and credentials

Do not commit .env, database exports, populated SQL dumps, logs or runtime files. seed.sql contains no account rows. Create local users through registration rather than using shared seed credentials. Keep location and emergency-contact data out of public screenshots and issue reports.