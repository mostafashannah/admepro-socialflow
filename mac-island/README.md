# SocialFlow Island (Mac notch app)

A Dynamic-Island style panel in the MacBook notch. It has tabs for Home, Tasks, Prayer (with a tasbeeh counter), Music, Focus (a Pomodoro-style timer) and Pro. Alerts for prayer time, tasks due soon and new notifications pop up in the notch. Widgets can be turned on or off and reordered, and there's a black or glass theme.

## Install (team)

1. In Terminal, run: `curl -fsSL https://socialflow.admepro.com/downloads/install-island.sh | bash`
2. In SocialFlow, go to My account → SocialFlow Island → **Connect this Mac**.

The app is built automatically by `.github/workflows/mac-island.yml` whenever `mac-island/` changes. The built zip goes to `downloads/SocialFlowIsland.zip`.

## Build by hand

`cd mac-island && ./build.sh && open "SocialFlow Island.app"`
