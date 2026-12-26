# Runs the tests that a mutation control names, and says what the run proved.
# Sourced by the control scripts of CI's `php-static` job; it needs $PHP and $PHPUNIT.
#
# The script lists its test files once, with use_test_files. Without a file
# name PHPUnit loads every unit test file before it applies --filter, and that
# took longer than the tests themselves.
#
# ⚠ ONLY A TEST THAT RAN AND FAILED IS A KILL. PHPUnit also exits non-zero for
#   a file it cannot find or load, and exits 0 when the filter matches nothing.
#   Neither says anything about the mutation, so both are `broken`, which fails
#   the run.

TEST_FILES=()
NAMED_OUT=""
NAMED_RC=0

# use_test_files <test file>...
use_test_files () {
    local f
    [ $# -gt 0 ] || { echo "FATAL: no test file named"; exit 2; }
    for f in "$@"; do
        [ -f "$f" ] || { echo "FATAL: test file $f does not exist"; exit 2; }
    done
    TEST_FILES=("$@")
}

# run_named_tests <filter>
run_named_tests () {
    NAMED_OUT="$($PHP "$PHPUNIT" --no-coverage --colors=never --filter "$1" "${TEST_FILES[@]}" 2>&1)"
    NAMED_RC=$?
}

# Did at least one test run? PHPUnit ends with "OK (3 tests, …)" or "Tests: 3, …".
named_tests_ran () {
    printf '%s\n' "$NAMED_OUT" | grep -qE '^(OK \(|Tests: )[1-9]'
}

# judge_named_tests <filter> <label>: call it after the mutated file is restored.
judge_named_tests () {
    if ! named_tests_ran; then
        echo "  broken       $2 (NO test ran — the control tested nothing)  [$1]"
        printf '%s\n' "$NAMED_OUT" | tail -3 | sed 's/^/                 /'
        broken=$((broken + 1))
    elif [ "$NAMED_RC" -ne 0 ]; then
        echo "  killed       $2  [$1]"
        killed=$((killed + 1))
    else
        echo "  survived     $2  [$1]"
        printf '%s\n' "$NAMED_OUT" | tail -3 | sed 's/^/                 /'
        survived=$((survived + 1))
    fi
}
