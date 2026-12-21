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
# App icon from SocialFlow's icon-1024.png
if [ -f ../icon-1024.png ]; then
  ICON=$(mktemp -d)/AppIcon.iconset; mkdir -p "$ICON"
  for sz in 16 32 64 128 256 512; do
    sips -z $sz $sz ../icon-1024.png --out "$ICON/icon_${sz}x${sz}.png" >/dev/null 2>&1
    sips -z $((sz*2)) $((sz*2)) ../icon-1024.png --out "$ICON/icon_${sz}x${sz}@2x.png" >/dev/null 2>&1
  done
  iconutil -c icns "$ICON" -o "$APP/Contents/Resources/AppIcon.icns" || echo "⚠️  App icon could not be made (iconutil) — the app will work but show a blank icon"
  sips -z 256 256 ../icon-1024.png --out "$APP/Contents/Resources/sf-logo.png" >/dev/null 2>&1 || true
else
  echo "⚠️  ../icon-1024.png not found — build from inside the admepro-socialflow folder to get the SocialFlow icon"
fi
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
  <key>CFBundleIconFile</key><string>AppIcon</string>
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
