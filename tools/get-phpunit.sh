#!/usr/bin/env bash
#
# Fetch a standalone PHPUnit .phar into tools/phpunit.phar.
#
# No Composer required — this plugin has none installed/working in some dev
# environments (see TESTING.md / tests/README.md), so PHPUnit is downloaded
# directly from the official phar distribution instead.
#
set -euo pipefail

VERSION="${1:-13}"
DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
DEST="${DIR}/phpunit.phar"

echo "Downloading phpunit-${VERSION}.phar..."
curl -fsSL "https://phar.phpunit.de/phpunit-${VERSION}.phar" -o "${DEST}"
chmod +x "${DEST}"

echo "Saved to ${DEST}"
echo "Verify with: php ${DEST} --version"
