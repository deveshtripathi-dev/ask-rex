-- SELECT-only database user for Ask REX on one REX server.
--
-- Why: with this user, MySQL itself refuses every write (INSERT, UPDATE, DELETE, DROP, ALTER, ...) that could come
-- through Ask REX reads, whatever SQL arrives. The REX door (/mcp) requires it: set db_readonly.required = true.
--
-- How to use (by IT, per server, with an admin account):
--   1. Replace the placeholders:
--        rex_db        the REX database name (config.inc.php: db.name)
--        app_host      the host the REX web server connects from ('localhost', an IP, or a subnet like '10.0.%')
--        <password>    a new random password (at least 24 characters); keep it out of tickets and chat
--   2. Run this script.
--   3. Put the user in REX config.inc.php:
--        "db_readonly" => ["user" => "rex_ai_ro", "password" => "<password>", "required" => true],
--   4. Check in Ask REX that a data question still works, and that "run DROP TABLE users" is refused.
--
-- With a read replica: run the same script on the replica and point REX's read-only connection at the replica host.

CREATE USER IF NOT EXISTS 'rex_ai_ro'@'app_host' IDENTIFIED BY '<password>';

-- Only SELECT on the REX schema. The views Ask REX uses (v_*) are built in each query from these tables.
GRANT SELECT ON `rex_db`.* TO 'rex_ai_ro'@'app_host';

-- Nothing else: no access to other schemas (the _data and _audit_log schemas included), no FILE, PROCESS, SUPER.
-- Limits against runaway use (optional, adjust per server):
ALTER USER 'rex_ai_ro'@'app_host' WITH MAX_USER_CONNECTIONS 10;

FLUSH PRIVILEGES;

-- Verify (should list only USAGE and SELECT on rex_db):
SHOW GRANTS FOR 'rex_ai_ro'@'app_host';
