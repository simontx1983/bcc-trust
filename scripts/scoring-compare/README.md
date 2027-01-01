# Do two copies of the plugin calculate the same scores?

For moving or changing a number in `includes/config/`. Pure PHP: no WordPress, no database, no network. Run it by hand; CI doesn't.

```bash
# the code as it was, in a folder of its own
mkdir /tmp/old && git archive origin/main | tar -x -C /tmp/old

php scripts/scoring-compare/run.php /tmp/old .     # every result must be equal
php scripts/scoring-compare/run.php --control .    # every number must be noticed (some minutes)
```

**The comparison** runs the plugin's own classes from each folder over the same made-up members and pages. For anything measured in days it takes every day, so each border comes with both neighbours. A result must be equal to the last digit, and `5` is not `5.0`. SQL is compared as text.

**The control** changes each constant in `includes/config/` by one step, one at a time, and expects a different result. A number nobody notices is either not read from config, or no made-up case reaches it. Lists count per entry: `BCC_ATTEST_FADING` has a number for each factor and one for each day.

`not-covered.php` names the numbers the control leaves out, each with its reason. An entry that matches nothing fails the run, so the list can't grow stale.

## What it doesn't show

- What the repositories read from the database. They are stand-ins here (`doubles.php`); the integration tests cover them.
- Numbers changed by a WordPress filter or a site option. The shipped values are compared.
- `rank-scoring.php`: it is a list, not constants, so the control doesn't try its numbers. The comparison uses each folder's own copy. `scripts/calibration` covers Rank.

## When you move more numbers

1. Add their made-up cases to `snapshot.php` first, and compare the old code with itself.
2. Move the numbers, then compare old and new.
3. Take their names out of `not-covered.php` and run the control.
4. Add the files to `FILES` in `tests/Unit/ScoringNumbersInConfigTest.php`.
