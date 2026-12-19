#!/bin/bash
# Builds intel_gpu_top from the upstream igt-gpu-tools release tarball, in a clean Debian container,
# so the binary in this repo can be rebuilt by anyone and checked against vendor/intel_gpu_top.sha256.
#
#   vendor/build-igt.sh            builds vendor/intel_gpu_top (needs Docker, x86_64)
#
# The tarball is pinned by SHA-256. intel_gpu_top is built from igt-gpu-tools, which is MIT licensed;
# its licence text is shipped with the plugin (LICENSES/igt-gpu-tools.txt).
set -euo pipefail
cd "$(dirname "$0")"
IGT_VERSION="2.7"
IGT_SHA256="$(cat igt.tarball.sha256)"
OUT="$PWD"

docker run --rm --platform linux/amd64 -e IGT_VERSION="$IGT_VERSION" -e IGT_SHA256="$IGT_SHA256" \
  -v "$OUT:/out" debian:bookworm-slim bash -euo pipefail -c '
apt-get update -qq
DEBIAN_FRONTEND=noninteractive apt-get install -y -qq --no-install-recommends \
  ca-certificates curl xz-utils gcc make meson ninja-build pkg-config flex bison python3 python3-docutils \
  libdrm-dev libpciaccess-dev libkmod-dev libproc2-dev libudev-dev libunwind-dev libglib2.0-dev \
  libjson-c-dev libcairo2-dev libpixman-1-dev libssl-dev libxmlrpc-core-c3-dev libgsl-dev libasound2-dev \
  libelf-dev libdw-dev libpci-dev zlib1g-dev >/dev/null
cd /tmp
curl -fsSL -o igt.tar.xz "https://xorg.freedesktop.org/archive/individual/app/igt-gpu-tools-${IGT_VERSION}.tar.xz"
echo "${IGT_SHA256}  igt.tar.xz" | sha256sum -c -
tar xf igt.tar.xz
cd igt-gpu-tools-${IGT_VERSION}
meson setup build -Dtests=disabled -Drunner=disabled -Ddocs=disabled -Dman=disabled -Dtestplan=disabled -Dsphinx=disabled \
  -Doverlay=disabled -Dchamelium=disabled -Dvalgrind=disabled -Dvmtb=disabled -Dlibunwind=disabled -Dxe_driver=enabled \
  --buildtype=release >/tmp/meson.log 2>&1 || { tail -40 /tmp/meson.log; exit 1; }
ninja -C build tools/intel_gpu_top >/tmp/ninja.log 2>&1 || { tail -40 /tmp/ninja.log; exit 1; }
strip -o /out/intel_gpu_top build/tools/intel_gpu_top
cp COPYING /out/igt-gpu-tools.COPYING 2>/dev/null || cp LICENSE /out/igt-gpu-tools.COPYING 2>/dev/null || true
ldd /out/intel_gpu_top
'
( cd "$OUT" && shasum -a 256 intel_gpu_top | cut -d" " -f1 > intel_gpu_top.sha256 )
echo "built vendor/intel_gpu_top (sha256 $(cat "$OUT/intel_gpu_top.sha256"))"
