#!/usr/bin/env bash
set -euo pipefail
root=$(cd "$(dirname "$0")/.." && pwd)
tmp=$(mktemp -d)
trap 'rm -rf "$tmp"' EXIT

expect_failure() {
    if "$@"; then
        echo "Unexpected success: $*" >&2
        exit 1
    fi
}

cd "$tmp"
git init --quiet
printf '= 3.47 - 2026-12-04 =\n' > changelog.md
git add changelog.md
GIT_AUTHOR_NAME=Test GIT_AUTHOR_EMAIL=test@example.org GIT_COMMITTER_NAME=Test GIT_COMMITTER_EMAIL=test@example.org git commit -qm Release
git update-ref refs/remotes/origin/master HEAD
git tag v3.47
git tag v03.47
git tag v3.46
[[ $("$root/bin/release-version" v3.47) == 3.47 ]]
expect_failure "$root/bin/release-version" v03.47
expect_failure "$root/bin/release-version" v3.46
printf '= Unreleased =\n\n= 3.48 - 2026-12-04 =\n' > changelog.md
GIT_AUTHOR_NAME=Test GIT_AUTHOR_EMAIL=test@example.org GIT_COMMITTER_NAME=Test GIT_COMMITTER_EMAIL=test@example.org git commit -qam Unreleased
git tag v3.48
expect_failure "$root/bin/release-version" v3.48
git update-ref refs/remotes/origin/master HEAD
expect_failure "$root/bin/release-version" v3.48

mkdir bin dist repositories
cp "$root/bin/publish" bin/
export WORDPRESS_SVN_TEST_ROOT="file://$tmp/repositories"
for plugin in webwinkelkeur trustprofile; do
    svnadmin create "repositories/$plugin"
    mkdir -p "initial/trunk/obsolete" initial/tags
    printf '<?php\n/*\nVersion: 3.46\n*/\n' > "initial/trunk/$plugin.php"
    touch initial/trunk/obsolete/file
    svn import -q initial "$WORDPRESS_SVN_TEST_ROOT/$plugin" -m Initial
    rm -r initial
    mkdir "$plugin"
    printf '<?php\n/*\nVersion: 3.47\n*/\n' > "$plugin/$plugin.php"
    printf 'Release file\n' > "$plugin/readme.txt"
    zip -qr "dist/wordpress-$plugin-3.47.zip" "$plugin"
    rm -r "$plugin"
done

# A missing second package must not let the first plugin publish.
mv dist/wordpress-trustprofile-3.47.zip second.zip
expect_failure bin/publish 3.47
[[ $(svnlook youngest repositories/webwinkelkeur) == 1 ]]
mv second.zip dist/wordpress-trustprofile-3.47.zip

# SVN cannot commit across repositories. Confirm a retry completes a partial release.
printf '#!/bin/sh\nexit 1\n' > repositories/trustprofile/hooks/pre-commit
chmod +x repositories/trustprofile/hooks/pre-commit
expect_failure bin/publish 3.47
[[ $(svnlook youngest repositories/webwinkelkeur) == 2 ]]
[[ $(svnlook youngest repositories/trustprofile) == 1 ]]
rm repositories/trustprofile/hooks/pre-commit
bin/publish 3.47
bin/publish 3.47

for plugin in webwinkelkeur trustprofile; do
    [[ $(svnlook youngest "repositories/$plugin") == 2 ]]
    repo="$WORDPRESS_SVN_TEST_ROOT/$plugin"
    svn export -q "$repo/trunk" trunk
    svn export -q "$repo/tags/3.47" tag
    diff -qr trunk tag
    [[ -f trunk/readme.txt && ! -e trunk/obsolete ]]
    rm -r trunk tag
    mkdir "$plugin"
    printf '<?php\n/*\nVersion: 3.46\n*/\n' > "$plugin/$plugin.php"
    zip -qr "dist/wordpress-$plugin-3.46.zip" "$plugin"
    rm -r "$plugin"
done
expect_failure bin/publish 3.46

repo="$WORDPRESS_SVN_TEST_ROOT/webwinkelkeur"
svn delete -q "$repo/tags/3.47" -m 'Simulate a missing tag from a legacy publish'
bin/publish 3.47
[[ $(svnlook youngest repositories/webwinkelkeur) == 4 ]]
[[ $(svnlook youngest repositories/trustprofile) == 2 ]]
svn delete -q "$repo/tags/3.47/readme.txt" -m 'Simulate conflicting tag contents'
expect_failure bin/publish 3.47
[[ $(svnlook youngest repositories/webwinkelkeur) == 5 ]]
echo 'Release checks passed'
