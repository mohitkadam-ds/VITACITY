# VITACITY

**Smart Traffic, Parking and Urban Intelligence Management System**

VITACITY is a PHP and MySQL web application prototype for urban parking, citizen services and traffic monitoring. Its source includes a public citizen interface, authenticated parking APIs, an administrative console, and an Urban Nervous System (UNS) analytics module.

Developed by Team Tech Titans for SAMVED 2026; the team progressed to Round 3.

## What the project addresses

Drivers need dependable parking availability and a way to report civic or parking issues. Operations teams need one place to review parking activity, devices, complaints and congestion signals.

VITACITY brings those workflows into a browser application backed by PHP and MySQL. The current code contains rule-based and data-backed analytics modules. No trained model artifact or live ML service integration was found in the repository, so the UNS predictions should be described as application analytics and agent workflows.

## Features present in the source

- Account registration, sign-in, sessions and role-based admin access.
- Vehicle records, parking zones and slot availability.
- Parking booking, QR-related workflows, booking completion and receipt endpoints.
- Citizen complaint and emergency-contact pages and API routes.
- Admin pages for parking, users, complaints, devices, alerts, maps and executive analytics.
- UNS modules for congestion snapshots, predictions, incidents, decisions, alerts and feedback records.
- CLI scheduler and a demo city simulator.
- A shared device token is required for parking sensor event writes.

A payment provider, production IoT device sender, and external deployment are not included or verified. Payment status and receipt code exists, but that does not establish a live payment gateway.

## Architecture

~~~mermaid
flowchart LR
    Browser[Browser: public pages and admin pages] --> Apache[Apache on WAMP]
    Apache --> PHP[PHP routes and APIs]
    PHP --> Auth[Session and role checks]
    PHP --> Workflow[Parking and QR workflows]
    PHP --> UNS[UNS engines and agents]
    PHP --> DB[(MySQL)]
    Scheduler[CLI scheduler and simulator] --> PHP
    Scheduler --> DB
    PHP -. optional routing .-> ORS[OpenRouteService]
    Browser -. QR image URL .-> QR[QR image service]
~~~

See [ARCHITECTURE.md](ARCHITECTURE.md) for route boundaries and module details.

## Technology

- PHP 8.0 or newer (PHP 8.3 is used in the audited WAMP environment).
- MySQL 8.x with PDO MySQL.
- Apache with .htaccess, mod_rewrite and mod_headers.
- HTML, CSS and browser JavaScript.
- WAMP Server for local Windows development.

Some pages load Tailwind CSS and Font Awesome from CDNs. QR image URLs use an external QR service. OpenRouteService routing is optional and uses a server-side key.

## Project layout

~~~text
api/          JSON endpoints, including public, user and admin routes
database/     base schema, upgrade scripts and synthetic local seed
lib/          shared parking, QR, PDF and analytics helpers
private/      role-protected PHP admin pages and assets
public/       citizen pages and browser assets
scheduler/    CLI jobs for UNS agents
scripts/      CLI demo city simulator
uns/          UNS orchestration, analytics and agent modules
~~~

## Database

The base schema is [database/schema.sql](database/schema.sql). The repository also contains incremental SQL upgrade files. For a fresh local setup, import the base schema, configure a local environment, then use [database/seed.sql](database/seed.sql) for optional synthetic zones and slots. It does not insert users or credentials.

The app can create missing application and UNS support tables in local mode. Review [database/README.md](database/README.md) before applying upgrade files to an existing database. Never import a populated local dump into this repository.

## Local setup with WAMP

1. Install WAMP with Apache, PHP 8.0+ and MySQL 8.x. Enable Apache mod_rewrite and mod_headers, and allow .htaccess overrides for the project directory.
2. Place the project at C:\wamp64\www\VITACITY.
3. Create an empty MySQL database named vitacity in phpMyAdmin, then import database/schema.sql.
4. Copy .env.example to .env. Set the database host, port, database name, username and password for your WAMP instance. The example port is 3309; use the port shown by your WAMP MySQL service.
5. Keep APP_ENV=local while developing. In this mode the app's schema helpers may create missing tables and columns. Do not use runtime schema mutation in production.
6. Optionally import database/seed.sql for three synthetic demo zones and their slots. Existing rows are left in place.
7. Open http://localhost/VITACITY/public/index.html and register a local account.
8. To create the first local administrator, promote the account you just registered in phpMyAdmin:

   ~~~sql
   UPDATE users
   SET role = 'super_admin'
   WHERE email = 'your-local-admin@example.test';
   ~~~

9. Sign in to the admin area at http://localhost/VITACITY/private/login.php.

### Environment settings

| Variable | Purpose |
| --- | --- |
| APP_ENV | Set to local for development; production disables runtime schema mutation by default; leave ENABLE_RUNTIME_SCHEMA_MUTATION unset or false. |
| APP_URL, APP_BASE_PATH | Local application URL and path used by sessions and links. |
| DB_HOST, DB_PORT, DB_NAME, DB_USER, DB_PASS | MySQL connection settings. |
| APP_RUNTIME_DIR | Optional location for runtime cache files. |
| OPENROUTESERVICE_API_KEY | Optional routing key; kept on the server and not returned by settings APIs. |
| DEVICE_API_TOKEN | Required by POST /api/parking/sensor_event.php. Send the same value in the X-Device-Token header. |

Generate a device token with PHP, then place it in .env and in the device sender configuration:

~~~bash
php -r "echo bin2hex(random_bytes(32)), PHP_EOL;"
~~~

The endpoint returns HTTP 401 until a token is configured. Do not commit .env.

## Security notes

- .env, runtime sessions, caches and UNS settings JSON are ignored by Git.
- Admin APIs enforce a valid admin session and role checks. State-changing admin requests use CSRF validation.
- Sensor event writes require DEVICE_API_TOKEN.
- SQL uses PDO and prepared statements in the main workflows. Continue validating any future dynamic SQL identifiers against fixed allowlists.
- Keep the application behind HTTPS and use a dedicated database account outside local development.
- QR workflows can reveal vehicle owner and emergency-contact details to an authenticated scanner. Keep QR tokens private and review that disclosure model before a public deployment.
- The app contains legacy upgrade scripts and runtime schema helpers. Back up a database and review each migration before applying it.

## Screenshots

No screenshots were included in the workspace. See [screenshots/README.md](screenshots/README.md) for instructions to add genuine, privacy-safe captures.

## Future work

- Add automated integration tests against a disposable database.
- Add a documented, versioned migration runner.
- Verify and document real sensor sender authentication and deployment settings.
- Integrate and test a payment provider if online payments are a project requirement.
- Add consent and retention controls for location data and QR-disclosed contact details.
- Capture real screenshots after masking personal and operational data.

## Team and development

Built by **Team Tech Titans** for **SAMVED 2026**. The project progressed to Round 3.

**Author:** Mohit Kadam  
**GitHub:** [mohitkadam-ds](https://github.com/mohitkadam-ds)

## License

No license file has been added. The repository owner should choose a license before making the repository public.