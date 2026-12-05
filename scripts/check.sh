#!/usr/bin/env bash
# Runs the tests and the code-style check. Run this yourself after every task.
set -euo pipefail
cd "$(dirname "$0")/.."
php artisan test
./vendor/bin/pint --test
