-- v1.9.0 Fase 2 (FNCTRL Analytics): lets a user save a named combination of report filters and reuse it
-- later, instead of re-entering the same period/customer/carrier/status combination every time.
-- Purely additive: a brand-new table, no change to any existing table.
-- A saved filter belongs to the user who created it (user_id FK, ON DELETE CASCADE -- when a user is
-- removed their saved filters go with them, same lifecycle as user_permissions). UNIQUE(user_id,name)
-- means a user cannot save two filters under the same name (re-saving a name overwrites via the
-- application, which does an UPDATE when the name already exists for that user, not a second INSERT).
-- `filters` stores the filter selection as JSON (period/dimension/customer/carrier/status) -- it is never
-- interpolated into SQL; app/core/reports.php reads named keys out of the decoded JSON and only ever
-- binds them as prepared-statement parameters, the same way every other filter in the app is handled.
-- Rollback: DROP TABLE saved_filters; -- safe, holds only per-user convenience data, nothing else
-- depends on it.
CREATE TABLE IF NOT EXISTS saved_filters (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id INT UNSIGNED NOT NULL,
  name VARCHAR(80) NOT NULL,
  filters JSON NOT NULL,
  created_at DATETIME NOT NULL DEFAULT UTC_TIMESTAMP(),
  PRIMARY KEY (id),
  UNIQUE KEY uq_saved_filters_user_name (user_id, name),
  CONSTRAINT fk_saved_filters_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
