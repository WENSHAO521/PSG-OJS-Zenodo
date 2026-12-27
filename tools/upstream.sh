#!/bin/bash
# Lists what PKP changed in its Zenodo plugin since the last commit that was looked at (docs/UPSTREAM_COMMIT).
# Ends with 1 when there is something new. It only reads.
set -euo pipefail
cd "$(dirname "$0")/.."
known=$(<docs/UPSTREAM_COMMIT)
git fetch --quiet https://github.com/pkp/zenodo main
new=$(git rev-parse FETCH_HEAD)
if [[ $new == "$known" ]]; then
	echo "PKP's Zenodo plugin has not changed since $known."
	exit 0
fi
echo "PKP's Zenodo plugin has changed since $known:"
echo
git log --no-merges --date=short --format='- %ad `%h` %s' "$known..$new"
echo
git diff --stat "$known" "$new"
echo
echo "Look at each change, port what matters, describe it in docs/UPSTREAM_CHANGELOG.md, then write $new to docs/UPSTREAM_COMMIT."
exit 1
