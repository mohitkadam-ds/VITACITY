# VITACITY architecture

## Request flow

~~~mermaid
flowchart TD
    Public[public pages and assets] --> Api[api PHP endpoints]
    Admin[private PHP admin pages] --> AdminAuth[private includes auth]
    AdminAuth --> AdminApi[api admin endpoints]
    Api --> Config[environment config]
    Api --> Db[PDO MySQL connection]
    AdminApi --> Db
    Api --> Lib[shared library workflows]
    Api --> Agents[UNS engines and agents]
    Scheduler[CLI scheduler] --> Agents
    Simulator[CLI city simulator] --> Db
    Db --> MySQL[(MySQL)]
~~~

The public and admin browser pages use the same PHP API tree. Admin pages are server-rendered PHP files; admin APIs include api/admin/bootstrap.php, which validates the administrator session and role. POST requests through that bootstrap also require a CSRF token.

private/includes/config.php reads environment variables and local .env or .env.local files. private/includes/db.php creates the PDO MySQL connection and contains local schema compatibility helpers. The database password is not meant to be placed in source files.

## Main modules

| Module | Responsibility |
| --- | --- |
| public/ | Citizen-facing registration, booking, vehicle, complaint, QR and UNS pages. |
| api/auth/ and api/require_auth.php | User session creation, lookup, logout and user authentication checks. |
| api/vehicles/, api/bookings.php, api/parking/ | Vehicle, booking, receipt and sensor-event workflows. |
| api/user/ and api/qr/ | User QR and emergency-contact workflows. |
| private/ and api/admin/ | Admin UI, role-specific APIs, vehicle lookup, alerts, monitoring and analytics. |
| lib/parking_workflow.php | Shared parking and sensor state transitions. |
| uns/engine/ and uns/agents/ | SQL-backed UNS observation, prediction, decision, action, memory and learning code. |
| scheduler/ | CLI runner for the UNS agents. |
| scripts/demo_city_simulator.php | CLI-only synthetic traffic and location event generator. |
| database/ | Base schema, upgrade scripts and synthetic local seed. |

## Data flow

1. A browser page sends a request to a PHP endpoint under /api.
2. Authentication and role checks run for protected user and admin operations.
3. The endpoint validates input and uses PDO helpers or shared library code.
4. Parking, complaint, account, device and UNS records are stored in MySQL.
5. The browser receives JSON, or a PHP admin page renders HTML.

The UNS pages read congestion, incidents, analytics, history and predictions through endpoints under api/uns/ and the legacy api/uns_*.php routes. The SQL-backed agent code computes and records its outputs. No trained model file or external ML service integration was found in the repository.

## External services

- Tailwind CSS and Font Awesome are loaded from CDNs by some HTML pages.
- QR image URLs are built for an external QR image service.
- OpenRouteService can be configured through OPENROUTESERVICE_API_KEY. The key is read on the server and is not returned by the protected settings endpoint.

These services are optional or page-specific; core PHP and MySQL routes run locally.

## Trust boundaries and deployment notes

- User-facing PHP endpoints use server sessions for authenticated account operations.
- Admin endpoints check role and session state; admin mutations require CSRF.
- api/parking/sensor_event.php now requires the shared X-Device-Token header. Device clients must be updated to send the configured token.
- The QR scan flow is a bearer-token workflow and may disclose owner/contact information to an authenticated scanner.
- Runtime schema helpers are enabled when APP_ENV is not production, unless overridden. Production setup should use reviewed migrations and disable runtime DDL.
- api/health.php is a simple status endpoint. Avoid exposing diagnostics or database errors on a public deployment.