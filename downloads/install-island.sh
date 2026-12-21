#!/bin/bash
# SocialFlow Island installer — run on a Mac:
#   curl -fsSL https://socialflow.admepro.com/downloads/install-island.sh | bash
set -e
echo "Downloading SocialFlow Island…"
TMP=$(mktemp -d)
curl -fsSL "https://socialflow.admepro.com/downloads/SocialFlowIsland.zip?$(date +%s)" -o "$TMP/island.zip"
pkill -x SocialFlowIsland 2>/dev/null || true
rm -rf "/Applications/SocialFlow Island.app"
ditto -x -k "$TMP/island.zip" /Applications
xattr -dr com.apple.quarantine "/Applications/SocialFlow Island.app" 2>/dev/null || true
rm -rf "$TMP"
open "/Applications/SocialFlow Island.app"
echo "Done! Now go back to SocialFlow and click 'Connect this Mac'."
