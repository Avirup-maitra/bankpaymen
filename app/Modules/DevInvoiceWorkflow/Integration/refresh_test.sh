#!/bin/sh
set -eu
cd "$(dirname "$0")/../Tests"
umask 077
export LD_LIBRARY_PATH="$PWD/.runtime/oracle-qa/instantclient_23_26"
export TNS_ADMIN="$HOME/.config/epayment-erp-test"
exec .runtime/oracle-qa/env/bin/python -IB ../Integration/refresh_test.py "$@"
