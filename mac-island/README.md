# SocialFlow Island (Mac notch app)

A Dynamic-Island style panel that lives in the MacBook notch.

- **Collapsed:** the clock (or your running task timer), plus the next prayer countdown or a music wave.
- **Hover:** it opens to show:
  - Music now playing in Spotify or Apple Music, with previous, play/pause and next buttons.
  - The task you're timing.
  - Today's and overdue tasks.
  - Hours tracked today.
  - Cairo prayer times, with the next one highlighted.
  - **Ask Pro**, the SocialFlow AI assistant. It already knows your tasks, timer and prayers, and the island stays open while you chat.

Data comes from `island.php` and refreshes every 30 seconds. Pro uses `ai-proxy.php`.

## Install

1. On the Mac, install the Xcode Command Line Tools (`xcode-select --install`). Skip this if you already have Xcode.
2. Build and open the app:
   ```bash
   cd mac-island && ./build.sh && open "SocialFlow Island.app"
   ```
3. In SocialFlow, go to **My account → Mac notch island → Copy key**, then paste the key into the box the app shows. You can open that box again later from the menu bar icon with "Set SocialFlow key…".
4. The first time you play music, macOS asks to allow control of Spotify or Music. Click **OK**.
5. Optional: to start it automatically, open **System Settings → General → Login Items** and add *SocialFlow Island*.

The key is your SocialFlow sign-in, so don't share it. If it expires, copy a new one.
