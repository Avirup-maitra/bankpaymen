# Source from repository root. All PHP overrides are local to this shell.
runtime="$PWD/app/Modules/DevInvoiceWorkflow/Tests/.runtime"
mkdir -p "$runtime/views"
export APP_ENV=testing DB_CONNECTION=sqlite DB_DATABASE=:memory: APP_KEY="base64:$(openssl rand -base64 32)" LOG_CHANNEL=null VIEW_COMPILED_PATH="$runtime/views" APP_CONFIG_CACHE="$runtime/config.php" APP_ROUTES_CACHE="$runtime/routes.php" APP_SERVICES_CACHE="$runtime/services.php" APP_PACKAGES_CACHE="$runtime/packages.php"
if ! php -m | grep -qx pdo_sqlite; then
  driver="$runtime/usr/lib/php/20220829/pdo_sqlite.so"
  test -f "$driver" || return 1
  echo "extension=$driver" > "$runtime/sqlite.ini"
  export PHP_INI_SCAN_DIR=":$runtime"
fi
php -r 'exit(extension_loaded("pdo_sqlite")?0:1);' || return 1
