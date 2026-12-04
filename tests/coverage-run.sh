#!/bin/sh
# Runs a command (phpdbg running a PHP script for tests/coverage.php) and returns its exit code, except that a
# crash after tests/coverage-prepend.php saved the script's coverage counts as the normal end it was: phpdbg
# with opcache sometimes crashes as it shuts down, after the script and the recording are done. What it wrote
# to stderr is passed on, unless it was only that crash.
err="$LYN_COVERAGE_DONE.err"
{ "$@"; } 2> "$err" # in braces: also takes the shell's own "Abort trap" line
rc=$?
if [ -f "$LYN_COVERAGE_DONE" ]; then
    rm -f "$LYN_COVERAGE_DONE"
    grep -v -e 'zend_mm_heap corrupted' -e 'Abort trap' -e 'Segmentation fault' "$err" >&2
    rm -f "$err"
    exit 0
fi
cat "$err" >&2
rm -f "$err"
exit $rc
