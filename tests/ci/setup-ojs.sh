#!/bin/bash
# Installs OJS from its source with this plugin in it, for the tests.
# tests/ci/setup-ojs.sh DIRECTORY TAG DRIVER    DRIVER is mysqli or postgres9; the database "ojs" of user "ojs" (password "ojs") has to be there.
set -euo pipefail
plugin=$(cd "$(dirname "$0")/../.." && pwd)
directory=$1 tag=$2 driver=$3
if [[ ! -d $directory/lib/pkp/lib/vendor ]]; then
	git clone --quiet --depth 1 --branch "$tag" --recurse-submodules --shallow-submodules https://github.com/pkp/ojs "$directory"
	composer --working-dir="$directory/lib/pkp" install --no-interaction --no-progress --quiet
	# OJS downloads its list of languages here, and goes on without a word when that fails
	for wait in 2 10 30; do
		[[ -f $directory/lib/pkp/lib/weblateLanguages/languages.json ]] && break
		sleep "$wait"
		composer --working-dir="$directory/lib/pkp" run-script post-install-cmd --no-interaction --quiet
	done
	for path in plugins/generic/citationStyleLanguage plugins/paymethod/paypal; do
		composer --working-dir="$directory/$path" install --no-interaction --no-progress --no-dev --quiet
	done
	if [[ ${PSG_BUILD_JS:-} ]]; then
		(cd "$directory" && npm ci --silent && npm run build --silent)
	fi
fi
cd "$directory"
files=$(realpath -m ../ojs-files)
mkdir -p "$files" public cache/{t_cache,t_compile,t_config,_db,opcache}
cp config.TEMPLATE.inc.php config.inc.php
if [[ $driver == postgres9 ]]; then
	sed -i 's/^; port = 3306/port = 5432/' config.inc.php
fi
# The last thing that 3.5.0-0 to 3.5.0-2 do is to download the list of institutes (ROR), and they break off since that
# file looks different. They go on when there is no download, so they get a proxy that is not there.
if [[ $tag == 3_5_0-[012] ]]; then
	sed -i 's/^\[proxy\]$/&\nhttps_proxy = "http:\/\/127.0.0.1:9"/' config.inc.php
fi
printf '%s\n' en en "$files" admin admin admin admin@example.org "$driver" 127.0.0.1 ojs ojs ojs UTC https://ojs.test/oai y y | php tools/install.php >"$files/install.log" 2>&1 || true
grep -q 'Successfully installed' "$files/install.log" || { tail -50 "$files/install.log" >&2; exit 1; }
sed -i '/^https_proxy = "http:\/\/127.0.0.1:9"$/d' config.inc.php
sed -i -e "s#^base_url = .*#base_url = \"http://127.0.0.1:${PSG_PORT:-8035}\"#" -e 's/^allowed_hosts = .*/allowed_hosts = "[\\"127.0.0.1\\"]"/' config.inc.php
if [[ ! ${PSG_WITHOUT_PLUGIN:-} ]]; then
	ln -sfn "$plugin" plugins/generic/psgZenodo
	printf '\n[psgzenodo]\nsandbox_api_base = "%s"\nallow_sandbox_doi_writeback = On\n' "${PSG_SANDBOX_API:-}" >>config.inc.php
	php lib/pkp/tools/installPluginVersion.php plugins/generic/psgZenodo/version.xml
fi
