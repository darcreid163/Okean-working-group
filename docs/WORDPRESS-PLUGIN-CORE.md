# Okean Workforce Server — foundation 0.1.0

## Purpose

This document describes the first code foundation of the approved WordPress-plugin architecture. It does not claim that Workforce is ready for production or that the plugin has been installed on Okean.market.

## Repository location

`wordpress-plugin/okean-workforce/`

The directory is a standard installable WordPress plugin. It can later be packaged as a ZIP without including the Android application or the legacy Node.js prototype.

## Runtime requirements

- WordPress 6.5 or later.
- PHP 8.1 or later.
- MySQL/MariaDB supported by the active WordPress installation.
- HTTPS for all authenticated mobile and cabinet API traffic.

## Core composition

- `okean-workforce.php`: plugin header, constants, activation/deactivation hooks and bootstrap.
- `includes/Autoloader.php`: isolated Okean Workforce namespace loader.
- `Contracts/ModuleInterface.php`: contract for independently developed modules.
- `Core/ModuleRegistry.php`: duplicate-safe, idempotent module registration.
- `Core/Plugin.php`: composition root and `owf_register_modules` extension point.
- `Database/Schema.php`: versioned schema installation using WordPress dbDelta.
- `Modules/System/HealthModule.php`: minimal public health endpoint.
- `uninstall.php`: deliberately retains data.

Extension modules implement `Okean\\Workforce\\Contracts\\ModuleInterface` and are supplied through the `owf_register_modules` filter. Module registration must not run schema migrations on ordinary front-end requests.

## Initial owned tables

Names are derived from the active WordPress table prefix; the examples below use `wp_`.

| Table | Purpose |
|---|---|
| `wp_owf_organizations` | Organization workspaces |
| `wp_owf_users` | Workforce identities, roles and password hashes |
| `wp_owf_departments` | Organization departments |
| `wp_owf_audit_events` | Append-oriented security/business audit events |

The schema intentionally does not create foreign keys in the initial dbDelta migration. Referential integrity and organization scoping must be enforced by repository/service layers and verified with integration tests before business endpoints are exposed.

The initial users table has a unique key on (organization_id, email). Authentication must therefore include an organization/workspace identifier or another unambiguous account discovery mechanism; email alone is not globally unique.

No organization, owner, employee, or password is seeded during activation. The authentication and first-owner provisioning design is documented in [AUTHENTICATION-SECURITY-DESIGN.md](AUTHENTICATION-SECURITY-DESIGN.md). Never ship a default password.

## API foundation

- Namespace: `okean-workforce/v1`.
- Health: `GET /wp-json/okean-workforce/v1/health`.
- Health response contains only service status, product name and API/plugin versions. It does not expose database, PHP, WordPress, host or configuration details.

## Data safety

- Activation creates/updates only Workforce-owned tables.
- Deactivation does not delete data.
- Uninstall does not delete data.
- No existing WordPress, WooCommerce, Elementor, Woodmart or customer tables are altered.
- No employee WordPress administrator accounts are created.
- No production credentials or personal data belong in Git.

## Current implementation boundary

Implemented in this foundation:
- plugin bootstrap and namespace autoloading;
- module contract, registry and extension hook;
- first non-sensitive health endpoint;
- initial owned-table schema;
- non-destructive lifecycle behavior;
- database-free module registry, table-prefix and plugin bootstrap/health route tests;
- WordPress + MySQL integration assertions for schema creation, REST route, no WordPress employee account seeding and deactivation preservation.

Not implemented:
- workforce login, invitations, password reset, sessions, refresh-token rotation/revocation;
- role/organization authorization middleware;
- repositories and domain services;
- employee/departments management endpoints;
- shifts, approval, rates, accruals or payouts;
- manager cabinet;
- Android API client and offline synchronization;
- staging deployment or production installation.

## Next engineering gate

The security design is documented but not yet implemented. Before business endpoints:
1. obtain a successful current-head WordPress + MySQL integration CI run;
2. add additive session/invitation/password-reset/rate-limit schema migrations and fresh-install/upgrade tests;
3. implement password/session primitives, first-owner invitation provisioning and refresh-token rotation;
4. implement centralized permission checks and two-tenant isolation fixtures;
5. standardize API errors and request validation;
6. complete Android Keystore token storage and manager-cabinet cookie/CSRF handling before enabling client sign-in;
7. pass staging acceptance on a disposable environment.
