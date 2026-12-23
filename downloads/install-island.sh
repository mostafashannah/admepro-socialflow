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
# refresh macOS's cached icon so notifications show the SocialFlow logo
/System/Library/Frameworks/CoreServices.framework/Frameworks/LaunchServices.framework/Support/lsregister -f "/Applications/SocialFlow Island.app" 2>/dev/null || true
killall NotificationCenter 2>/dev/null || true
# macOS ties the microphone permission to one exact build: after an update the old "allowed" no longer counts, so ask again
tccutil reset Microphone com.admepro.socialflow.island >/dev/null 2>&1 || true
tccutil reset SpeechRecognition com.admepro.socialflow.island >/dev/null 2>&1 || true
open "/Applications/SocialFlow Island.app"
echo "Done! Now go back to SocialFlow and click 'Connect this Mac'."
