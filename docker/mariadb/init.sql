-- Runs on first container init (fresh volume only). See README/tests for
-- why this exists: feature tests use RefreshDatabase, which would otherwise
-- wipe the dev database on every test run.
CREATE DATABASE IF NOT EXISTS laravel12_testing;
GRANT ALL PRIVILEGES ON laravel12_testing.* TO 'laravel12'@'%';
FLUSH PRIVILEGES;
