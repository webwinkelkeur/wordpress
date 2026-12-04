# Development

Run GNU Make to create Docker files for each PHP version:

    make all

Launch the development server using docker-compose:

    docker-compose up

This should get a WordPress instance on the latest support PHP version running
on http://localhost:13779 with the two plugins available.

Log in with username `admin` and password `password`.

An additional instance on the minimum supported PHP version is available for
testing:

| PHP version | URL                    |
| ----------- | ---------------------- |
| 7.4.33      | http://localhost:13778 |
| 8+          | http://localhost:13779 |


# Tests

The tests use PHPUnit with the WordPress test library (`WP_UnitTestCase`).
Run them in throwaway Docker containers on PHP 7.4 and 8.4:

    make test

Or on one PHP version, with arguments for PHPUnit:

    PHP_VERSION=7.4 tests/run.sh --filter ReviewSync

`WP_VERSION` and `WC_VERSION` select the WordPress and WooCommerce versions
(default: latest). Downloads are cached in the `wwk-test-cache` Docker volume.

Tests live in `tests/*Test.php`; shared helpers are in `tests/includes/`.

GitHub Actions runs the tests on every push to master and on pull requests
(`.github/workflows/tests.yml`).


# Release

Replace the `Unreleased` heading at the top of `changelog.md` with the
release version and date, e.g. `= 3.47 - YYYY-MM-DD =`. Merge that change to
`master`, then tag the release commit and push the tag to GitHub:

    git tag v3.47 <release-commit>
    git push origin refs/tags/v3.47

The release workflow verifies the tag and changelog, runs the test matrix, and
publishes both plugin ZIPs to WordPress.org SVN. It runs only for `v*` tag
pushes, not for changes to `master`. The `wordpress-org` GitHub environment
must allow release tags and contain `SVN_USERNAME` and `SVN_PASSWORD`.

Each plugin's SVN trunk and version tag are committed together. If only one
plugin publishes successfully, rerun the deploy job for the same Git tag. It
skips matching releases and refuses to overwrite a different release or
publish over a newer version. Use the existing ZIP artifacts when retrying.
