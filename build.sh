#!/bin/bash
# ./build.sh [version]   builds packages/intel-gpu-pro-<version>.txz and stamps
# intel-gpu-pro.plg with the version, SHA-256 and CHANGELOG.md
set -e
NAME=intel-gpu-pro
VERSION="${1:-$(date +%Y.%m.%d)}"
cd "$(dirname "$0")"

sha() { if command -v sha256sum >/dev/null; then sha256sum "$1" | cut -d' ' -f1; else shasum -a 256 "$1" | cut -d' ' -f1; fi; }

# the bundled intel_gpu_top must be the one vendor/build-igt.sh made
[ "$(sha vendor/intel_gpu_top)" = "$(cat vendor/intel_gpu_top.sha256)" ] || { echo "vendor/intel_gpu_top does not match vendor/intel_gpu_top.sha256" >&2; exit 1; }

PLUG="usr/local/emhttp/plugins/$NAME"
rm -rf package-temp packages
mkdir -p package-temp packages
cp -R source/* package-temp/
mkdir -p "package-temp/$PLUG/bin" "package-temp/$PLUG/LICENSES"
cp vendor/intel_gpu_top "package-temp/$PLUG/bin/intel_gpu_top"
cp vendor/igt-gpu-tools.COPYING "package-temp/$PLUG/LICENSES/igt-gpu-tools.txt"
cp LICENSE "package-temp/$PLUG/LICENSES/intel-gpu-pro.txt"
cat > "package-temp/$PLUG/LICENSES/README.txt" <<TXT
bin/intel_gpu_top is built from igt-gpu-tools $(grep -o 'IGT_VERSION="[^"]*"' vendor/build-igt.sh | cut -d'"' -f2) (MIT licence, igt-gpu-tools.txt) by vendor/build-igt.sh in
https://github.com/joshmans/unraid-intel-gpu-pro . Source: https://xorg.freedesktop.org/archive/individual/app/
The rest of this plugin is MIT licensed (intel-gpu-pro.txt).
TXT
echo "$VERSION" > "package-temp/$PLUG/VERSION"
find package-temp -type d -exec chmod 755 {} \;
find package-temp -type f -exec chmod 644 {} \;
chmod 755 "package-temp/$PLUG/bin/intel_gpu_top" "package-temp/$PLUG/scripts/"*

# COPYFILE_DISABLE keeps macOS from adding ._ files to the archive
# Only the plugin's own folder goes in the archive. Entries for usr/, usr/local/ and so on would set the owner of
# those system folders when installpkg unpacks it as root.
COPYFILE_DISABLE=1 tar -C package-temp --owner=0 --group=0 --numeric-owner -cJf "packages/$NAME-$VERSION.txz" "$PLUG" 2>/dev/null \
  || COPYFILE_DISABLE=1 tar -C package-temp --uid 0 --gid 0 -cJf "packages/$NAME-$VERSION.txz" "$PLUG"
# Refuse to publish a package that touches anything outside that folder
if tar -tJf "packages/$NAME-$VERSION.txz" | grep -v "^$PLUG/" ; then echo "package has entries outside $PLUG/" >&2; exit 1; fi
rm -rf package-temp
SHA256=$(sha "packages/$NAME-$VERSION.txz")

# the plg ships the changelog; "]]>" is the one string that would end the CDATA early
python3 - "$VERSION" "$SHA256" <<'PY'
import re, sys
version, sha256 = sys.argv[1:3]
s = open('intel-gpu-pro.plg').read()
log = open('CHANGELOG.md').read().replace(']]>', ']]]]><![CDATA[>')
s = re.sub(r'<!ENTITY version "[^"]*">', f'<!ENTITY version "{version}">', s)
s = re.sub(r'<!ENTITY sha256 "[^"]*">', f'<!ENTITY sha256 "{sha256}">', s)
s = re.sub(r'(<CHANGES><!\[CDATA\[\n).*?(\n\]\]></CHANGES>)', lambda m: m.group(1) + log.strip() + m.group(2), s, flags=re.S)
open('intel-gpu-pro.plg', 'w').write(s)
PY
python3 -c "import xml.etree.ElementTree as E; E.parse('intel-gpu-pro.plg')"
echo "built packages/$NAME-$VERSION.txz (sha256 $SHA256)"
