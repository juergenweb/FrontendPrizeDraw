#!/usr/bin/env bash
# Installs a minimal ProcessWire site for the FrontendPrizeDraw test suite.
#
# Usage: install-processwire.sh <processwire-dir>
#
# Expects:
#   - ProcessWire core checked out in <processwire-dir> (wire/, site-blank/, index.php)
#   - FrontendPrizeDraw and FrontendForms checked out in <processwire-dir>/site/modules/
#     (the profile site-blank is copied next to them)
#   - A MySQL/MariaDB server reachable with the DB_* environment variables below
#
# Environment variables (with defaults):
#   DB_HOST=127.0.0.1  DB_PORT=3306  DB_NAME=processwire  DB_USER=root  DB_PASS=root
set -euo pipefail

PW_DIR="$(cd "${1:?ProcessWire directory missing}" && pwd)"
DB_HOST="${DB_HOST:-127.0.0.1}"
DB_PORT="${DB_PORT:-3306}"
DB_NAME="${DB_NAME:-processwire}"
DB_USER="${DB_USER:-root}"
DB_PASS="${DB_PASS:-root}"

mysql_cmd() {
    # password via MYSQL_PWD: avoids the "Using a password on the command line" warning
    MYSQL_PWD="$DB_PASS" mysql --host="$DB_HOST" --port="$DB_PORT" --user="$DB_USER" "$@"
}

echo "::group::Create site from site-blank profile"
if [ ! -d "$PW_DIR/site/install" ] && [ ! -f "$PW_DIR/site/config.php" ]; then
    mkdir -p "$PW_DIR/site"
    # copy the profile next to the already checked out site/modules/FrontendPrizeDraw and FrontendForms
    cp -r "$PW_DIR/site-blank/." "$PW_DIR/site/"
fi
mkdir -p "$PW_DIR/site/assets/"{cache,logs,sessions,files}
if [ -d "$PW_DIR/site/install/files" ]; then
    cp -r "$PW_DIR/site/install/files/." "$PW_DIR/site/assets/files/"
fi
echo "::endgroup::"

if grep -q -- "--generate" "$PW_DIR/install.php"; then
    # ProcessWire with the command line installer (dev branch, 3.0.27x and newer)
    echo "::group::Install ProcessWire (command line installer)"
    mysql_cmd -e "DROP DATABASE IF EXISTS \`$DB_NAME\`; CREATE DATABASE \`$DB_NAME\` CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci;"
    (cd "$PW_DIR" && php install.php --json "$(cat <<JSON
{"dbName": "$DB_NAME", "dbUser": "$DB_USER", "dbPass": "$DB_PASS", "dbHost": "$DB_HOST", "dbPort": $DB_PORT,
 "username": "admin", "userpass": "ci-Admin-pass-123", "useremail": "admin@beispiel.at",
 "timezone": "Europe/Vienna", "httpHosts": "localhost", "debugMode": 1}
JSON
)")
    cat >> "$PW_DIR/site/config.php" <<'PHP'

/* --- added by .github/ci/install-processwire.sh --- */
// a valid sender for the emails of the tests (the fallback noreply@localhost is no valid address)
$config->adminEmail = 'admin@beispiel.at';
PHP
    echo "::endgroup::"
else
    # older ProcessWire (master): import the database and write site/config.php like the web installer
    echo "::group::Import database"
    mysql_cmd -e "DROP DATABASE IF EXISTS \`$DB_NAME\`; CREATE DATABASE \`$DB_NAME\` CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci;"
    # import the core schema and the site profile the same way as the ProcessWire installer
    # (the mysql client fails on MySQL 8 because of the "--- WireDatabaseBackup" comment lines)
    php "$(dirname "$0")/import-sql.php" "$PW_DIR"
    echo "::endgroup::"

    echo "::group::Write site/config.php"
    cat >> "$PW_DIR/site/config.php" <<PHP

/* --- added by .github/ci/install-processwire.sh --- */
\$config->dbHost = '$DB_HOST';
\$config->dbName = '$DB_NAME';
\$config->dbUser = '$DB_USER';
\$config->dbPass = '$DB_PASS';
\$config->dbPort = '$DB_PORT';
\$config->dbEngine = 'InnoDB';
\$config->dbCharset = 'utf8mb4';
\$config->userAuthSalt = 'ci-user-auth-salt';
\$config->tableSalt = 'ci-table-salt';
\$config->chmodDir = '0755';
\$config->chmodFile = '0644';
\$config->timezone = 'Europe/Vienna';
\$config->defaultAdminTheme = 'AdminThemeUikit';
\$config->installed = 1700000000;
\$config->httpHosts = ['localhost'];
\$config->debug = true;
# a valid sender for the emails of the tests (the fallback noreply@localhost is no valid address)
\$config->adminEmail = 'admin@beispiel.at';
PHP
    touch "$PW_DIR/site/assets/installed.php"
    echo "::endgroup::"
fi

echo "::group::Install modules and test fixtures"
php "$(dirname "$0")/setup-site.php" "$PW_DIR" modules
php "$(dirname "$0")/setup-site.php" "$PW_DIR" languages
php "$(dirname "$0")/setup-site.php" "$PW_DIR" prizedraw
echo "::endgroup::"
