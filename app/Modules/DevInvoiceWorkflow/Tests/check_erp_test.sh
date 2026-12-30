#!/bin/sh
set -eu
cd "$(dirname "$0")"
runner=.runtime/oracle-qa/env/bin/python
if [ ! -x "$runner" ]; then
    echo 'The private Oracle diagnostic environment is missing. See Docs/ERP_TEST_PILOT.md.' >&2
    exit 1
fi
case "${1:-}" in
    --tns|--check-client|--apps-test)
        export LD_LIBRARY_PATH="$PWD/.runtime/oracle-qa/instantclient_23_26"
        export TNS_ADMIN="$HOME/.config/epayment-erp-test"
        ;;
esac
exec "$runner" -IB check_erp_test.py "$@"
