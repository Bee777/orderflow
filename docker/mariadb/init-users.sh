# Sourced once by the MariaDB entrypoint when the primary's volume is created.
# These statements are binlogged, so the replicas receive the same accounts.
# Passwords are hex strings from bin/setup, so they need no SQL escaping.

# "_" is a wildcard in GRANT database names. Escape it to match one name only.
schema="\`${MARIADB_DATABASE//_/\\_}\`"

docker_process_sql --binary-mode <<-EOSQL
	-- The API: no DELETE, no DDL.
	CREATE USER '${DB_APP_USER}'@'%' IDENTIFIED BY '${DB_APP_PASSWORD}';
	GRANT SELECT, INSERT, UPDATE ON ${schema}.* TO '${DB_APP_USER}'@'%';

	-- Migrations: no DROP, so migrate:fresh and db:wipe cannot work.
	CREATE USER '${DB_MIGRATOR_USER}'@'%' IDENTIFIED BY '${DB_MIGRATOR_PASSWORD}';
	GRANT SELECT, INSERT, UPDATE, CREATE, ALTER, INDEX, REFERENCES ON ${schema}.* TO '${DB_MIGRATOR_USER}'@'%';

	-- Replication status only, no table access.
	CREATE USER '${DB_MONITOR_USER}'@'%' IDENTIFIED BY '${DB_MONITOR_PASSWORD}';
	GRANT REPLICA MONITOR ON *.* TO '${DB_MONITOR_USER}'@'%';
EOSQL

# Test project only: the marker the safety guard looks for, and an account that
# can pause replication and see lock waits.
if [ -n "${ORDERFLOW_DISPOSABLE_TOKEN}" ]; then
	docker_process_sql --binary-mode <<-EOSQL
		CREATE TABLE \`${MARIADB_DATABASE}\`.orderflow_disposable_marker (token_hash CHAR(64) NOT NULL PRIMARY KEY);
		INSERT INTO \`${MARIADB_DATABASE}\`.orderflow_disposable_marker VALUES (SHA2('${ORDERFLOW_DISPOSABLE_TOKEN}', 256));

		CREATE USER '${DB_TEST_ADMIN_USER}'@'%' IDENTIFIED BY '${DB_TEST_ADMIN_PASSWORD}';
		GRANT REPLICATION REPLICA ADMIN, REPLICA MONITOR, PROCESS ON *.* TO '${DB_TEST_ADMIN_USER}'@'%';
		GRANT SELECT ON ${schema}.* TO '${DB_TEST_ADMIN_USER}'@'%';
	EOSQL
fi
