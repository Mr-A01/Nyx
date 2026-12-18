#!/bin/sh
# NYX Linux portable launcher: runs the bundled AppImage.
set -eu
DIR="$(CDPATH= cd -- "$(dirname -- "$0")" && pwd)"
exec "$DIR/NYX-x86_64.AppImage" "$@"
