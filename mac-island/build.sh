#!/bin/bash
# Builds "SocialFlow Island.app" next to this script. Run on a Mac (Xcode or the Command Line Tools installed):
#   cd mac-island && ./build.sh && open "SocialFlow Island.app"
set -e
cd "$(dirname "$0")"
# Universal (Apple Silicon + Intel) needs full Xcode; with only the Command Line Tools it builds for this Mac.
if swift build -c release --arch arm64 --arch x86_64 >/dev/null 2>&1 && [ -f .build/apple/Products/Release/SocialFlowIsland ]; then
  BIN=.build/apple/Products/Release
else
  swift build -c release
  BIN=$(swift build -c release --show-bin-path)
fi
APP="SocialFlow Island.app"
rm -rf "$APP"
mkdir -p "$APP/Contents/MacOS" "$APP/Contents/Resources"
cp "$BIN/SocialFlowIsland" "$APP/Contents/MacOS/SocialFlowIsland"
cat > "$APP/Contents/Info.plist" <<'PLIST'
<?xml version="1.0" encoding="UTF-8"?>
<!DOCTYPE plist PUBLIC "-//Apple//DTD PLIST 1.0//EN" "http://www.apple.com/DTDs/PropertyList-1.0.dtd">
<plist version="1.0"><dict>
  <key>CFBundleName</key><string>SocialFlow Island</string>
  <key>CFBundleDisplayName</key><string>SocialFlow Island</string>
  <key>CFBundleIdentifier</key><string>com.admepro.socialflow.island</string>
  <key>CFBundleExecutable</key><string>SocialFlowIsland</string>
  <key>CFBundlePackageType</key><string>APPL</string>
  <key>CFBundleShortVersionString</key><string>2.0</string>
  <key>CFBundleVersion</key><string>1</string>
  <key>LSMinimumSystemVersion</key><string>13.0</string>
  <key>LSUIElement</key><true/>
  <key>CFBundleURLTypes</key><array><dict><key>CFBundleURLName</key><string>SocialFlow Island</string><key>CFBundleURLSchemes</key><array><string>socialflow-island</string></array></dict></array>
  <key>NSDesktopFolderUsageDescription</key><string>Pro uploads files you name from your Desktop to SocialFlow tasks, and saves task files there.</string>
  <key>NSDocumentsFolderUsageDescription</key><string>Pro uploads files you name from Documents to SocialFlow tasks.</string>
  <key>NSDownloadsFolderUsageDescription</key><string>Pro saves task files to Downloads and uploads files from there.</string>
  <key>NSMicrophoneUsageDescription</key><string>SocialFlow Island listens for "Hi Pro" so you can talk to Pro.</string>
  <key>NSSpeechRecognitionUsageDescription</key><string>SocialFlow Island understands your questions to Pro.</string>
  <key>NSAppleEventsUsageDescription</key><string>SocialFlow Island shows and controls the song playing in Spotify or Music.</string>
</dict></plist>
PLIST
codesign --force --deep --sign - "$APP" >/dev/null 2>&1 || true
echo "Built: $(pwd)/$APP"
