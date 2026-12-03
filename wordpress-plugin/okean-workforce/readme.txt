=== Okean Workforce Server ===
Contributors: okean
Tags: workforce, employees, shifts, api
Requires at least: 6.5
Tested up to: 7.0
Requires PHP: 8.1
Stable tag: 0.1.0
License: GPLv2 or later

Модульная серверная платформа учёта сотрудников Okean и REST API для приложения СМЕНА.

== Installation ==

1. Upload the okean-workforce directory to wp-content/plugins/.
2. Activate "Okean Workforce Server" in WordPress Plugins.
3. The plugin creates only its own prefixed tables.
4. Verify /wp-json/okean-workforce/v1/health.

== Data safety ==

Deactivation and uninstall do not delete Workforce data. The plugin does not create WordPress administrator accounts for employees and does not modify WooCommerce tables.

== Development status ==

Foundation release only. Employee authentication, invitations, shifts, payroll, manager cabinet and Android synchronization are not implemented yet.
