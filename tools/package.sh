#!/bin/bash
# Builds the installation package: tools/package.sh [output directory]
# Only what a server needs goes in. Tests, development files and local files stay out.
set -euo pipefail
cd "$(dirname "$0")/.."
out=${1:-dist}
version=$(sed -n 's:.*<release>\(.*\)</release>.*:\1:p' version.xml)
[[ $version =~ ^[0-9]+\.[0-9]+\.[0-9]+\.[0-9]+$ ]] || { echo "version.xml has no valid release" >&2; exit 1; }
grep -q "^## $version" CHANGELOG.md || { echo "CHANGELOG.md says nothing about $version" >&2; exit 1; }

files=(PsgZenodoPlugin.php version.xml LICENSE README.md CHANGELOG.md api classes css docs images jobs js locale pages templates tools/psgzenodo.php)
# From git, so that nothing that is only on this computer can get in
if ! git diff --quiet HEAD -- "${files[@]}" || [[ -n $(git ls-files --others --exclude-standard -- "${files[@]}") ]]; then
	echo "There are changes that are not committed" >&2
	exit 1
fi
mkdir -p "$out"
package="$out/psgZenodo-$version.tar.gz"
git archive --format=tar --prefix=psgZenodo/ --mtime="$(git log -1 --format=%cI)" HEAD "${files[@]}" | gzip -n9 >"$package"

# Look at what is really in the package
list=$(tar -tzf "$package")
if grep -E '(^|/)(tests|node_modules|\.git|\.github|\.env|config\.inc\.php|.*\.(sql|sqlite|log|bak))(/|$)' <<<"$list"; then
	echo "The package has files that must not be in it" >&2
	exit 1
fi
if tar -xzOf "$package" | grep -aEq 'gh[pousr]_[A-Za-z0-9]{30,}|-----BEGIN [A-Z ]*PRIVATE KEY'; then
	echo "The package seems to have a secret in it" >&2
	exit 1
fi
grep -q '^psgZenodo/version.xml$' <<<"$list"
(cd "$out" && sha256sum "$(basename "$package")" >"$(basename "$package").sha256")
echo "$package"
