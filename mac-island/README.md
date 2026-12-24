# SocialFlow Island (Mac notch app)

A Dynamic-Island style panel in the MacBook notch. It has tabs for Home, Tasks, Prayer (with a tasbeeh counter), Music, Focus (a Pomodoro-style timer) and Pro. Alerts for prayer time, tasks due soon and new notifications pop up in the notch. Widgets can be turned on or off and reordered, and there's a black or glass theme.

## Talking to Pro

Say "Hi Pro" or press ⌥⌘P. The island always uses one saved chat called **Island**; say "start new session" / "ابدأ محادثة جديدة" for a new one.

- Stop: the red **Stop** button in the notch, or say "stop" (while Pro is listening also "خلاص", "بس", "وقف", "اسكت").
- Music: "شغل مزيكا", "play music", "play Amr Diab", "3ady el o3'naya", "next song", "اقفل المزيكا", "عيد الأغنية", "3aly el soot", "2alel el soot", "الصوت 50", "ايه الأغنية دي". A song goes quiet while you talk to Pro and gets its volume back after.
- Files: "خد آخر حاجة في الـ recent حطها على تاسك …", "put the last screenshot on task …". Pro shows the file and the task and uploads only after a yes.

The words it knows are in `Sources/SocialFlowIsland/Orders.swift`.

## Install (team)

1. In Terminal, run: `curl -fsSL https://socialflow.admepro.com/downloads/install-island.sh | bash`
2. In SocialFlow, go to My account → SocialFlow Island → **Connect this Mac**.

The app is built automatically by `.github/workflows/mac-island.yml` whenever `mac-island/` changes. The built zip goes to `downloads/SocialFlowIsland.zip`.

## Build by hand

`cd mac-island && ./build.sh && open "SocialFlow Island.app"`
