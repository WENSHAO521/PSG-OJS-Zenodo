#!/bin/bash
# Installs a package in a real OJS, uses it, upgrades it, turns it off and removes it.
# tests/e2e/package.sh OJS_DIRECTORY PACKAGE [OLD_PACKAGE]    OLD_PACKAGE is a published release to upgrade from. The OJS must be a new one that may be thrown away, without the plugin.
set -euo pipefail
here=$(cd "$(dirname "$0")/.." && pwd)
package=$(realpath "$2")
old=${3:+$(realpath "$3")}
cd "$1"
plugin=plugins/generic/psgZenodo
[[ ! -e $plugin ]] || { echo "The plugin is there already" >&2; exit 1; }
tool="php $plugin/tools/psgzenodo.php"
port=${PSG_PACKAGE_PORT:-8036}

say() { echo "== $*"; }
status() { curl -s -o /dev/null -w '%{http_code}' --noproxy '*' "http://127.0.0.1:$port/index.php/$1"; }
expect() { local got; got=$(status "$1"); [[ $got == "$2" ]] || { echo "$1 answers $got and not $2" >&2; exit 1; }; echo "$1: $got"; }
workflow() { php lib/pkp/lib/vendor/bin/phpunit --configuration lib/pkp/tests/phpunit.xml --no-coverage "$plugin/tests/integration/WorkflowTest.php" >"$scratch/phpunit.log" 2>&1 || { cat "$scratch/phpunit.log"; exit 1; }; grep -a '^OK\|^Tests' "$scratch/phpunit.log"; }

scratch=$(mktemp -d)
php -S "127.0.0.1:$port" -t . >"$scratch/web.log" 2>&1 &
server=$!
trap 'kill $server 2>/dev/null; rm -r "$scratch"' EXIT
sleep 1

say "Install"
php "$here/e2e/install.php" "$package"
$tool check
expect index/login 200

say "Use the installed files"
cp -r "$here" "$plugin/tests"
workflow
rm -r "$plugin/tests"

say "Upgrade, with data"
php -r '
	require "tools/bootstrap.php"; new PKP\cliTool\CommandLineTool([]);
	$d = Illuminate\Support\Facades\DB::table("psg_zenodo_audit");
	$d->insert(["context_id" => 0, "action" => "kept", "outcome" => "success", "created_at" => "2026-01-01 00:00:00"]);'
mkdir "$scratch/next"
tar -xzf "$package" -C "$scratch/next"
sed -i 's:<release>\(.*\)\.\([0-9]*\)</release>:<release>\1.999</release>:' "$scratch/next/psgZenodo/version.xml"
tar -czf "$scratch/psgZenodo-next.tar.gz" -C "$scratch/next" psgZenodo
php "$here/e2e/install.php" "$scratch/psgZenodo-next.tar.gz" | tee "$scratch/version"
grep -q '\.999$' "$scratch/version"
$tool export "$scratch/export" >/dev/null
grep -q kept "$scratch/export/psg_zenodo_audit.csv"
[[ ! -e $scratch/export/psg_zenodo_connections.csv ]]
expect index/login 200

say "Turn it off"
enable() { php -r 'require "tools/bootstrap.php"; new PKP\cliTool\CommandLineTool([]); PKP\db\DAORegistry::getDAO("PluginSettingsDAO")->updateSetting(null, "psgzenodoplugin", "enabled", (bool) $argv[1], "bool");' "$1"; }
enable 0
expect index/login 200
enable 1

say "Remove it"
$tool uninstall "$scratch/last" | tail -1
$tool export "$scratch/still" >/dev/null
$tool uninstall "$scratch/last" --yes | tail -2
grep -q kept "$scratch/last/psg_zenodo_audit.csv"
expect index/login 200
rm -r "$plugin"
expect index/login 200
if [[ $old ]]; then
	# OJS runs no migration here, and what is loaded while it replaces the files is the old release
	say "Upgrade a published release"
	# OJS remembers the newer release that was here
	php -r 'require "tools/bootstrap.php"; new PKP\cliTool\CommandLineTool([]); Illuminate\Support\Facades\DB::table("versions")->where("product", "psgZenodo")->delete();'
	php "$here/e2e/install.php" "$old"
	$tool check | grep "schema .* 1 / 1"
	php "$here/e2e/install.php" "$package"
	expect index/login 200
	$tool check | grep "^OK .*schema"
	rm -r "$plugin"
fi
say "Good"
