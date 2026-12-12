#!/usr/bin/env bash
set -euo pipefail

root="$(cd "$(dirname "$0")" && pwd)"
source_dir="$root/php-client/src"
targets=(
  "pterodactyl/private"
  "pelican"
  "whmcs/modules/servers/arkyaguard"
)

for target in "${targets[@]}"; do
  module="$root/$target"
  if [ ! -d "$module" ]; then
    echo "skip $target (absent)"
    continue
  fi
  rm -rf "$module/lib"
  mkdir -p "$module/lib"
  cp -R "$source_dir/." "$module/lib/"
  echo "lib -> $target/lib"
done
