// SocialFlow Island — a Dynamic-Island style panel in the MacBook notch.
// Collapsed: clock, running task timer, next prayer. Hover: expands to show
// music now playing (Spotify / Apple Music), today's tasks, timeline and prayers.
import AppKit
import SwiftUI

let kServer = "https://socialflow.admepro.com"
let kKeyDefault = "sf_island_key"

// MARK: - Data from island.php

struct IslandTask: Codable, Identifiable {
    let id: String; let title: String; let client: String; let stage: String
    let due_date: String; let due_time: String; let overdue: Bool; let today: Bool
}
struct IslandTimer: Codable { let title: String; let client: String; let seconds: Int }
struct IslandPrayer: Codable, Identifiable { var id: String { key }; let key: String; let name: String; let time: String; let done: Bool }
struct IslandData: Codable {
    let name: String; let today: String; let timer: IslandTimer?; let tracked_today: Int
    let tasks: [IslandTask]; let prayers: [IslandPrayer]; let sunrise: String
}

struct NowPlaying: Equatable { var app = ""; var title = ""; var artist = ""; var playing = false }

final class IslandModel: ObservableObject {
    @Published var data: IslandData?
    @Published var error: String?
    @Published var music = NowPlaying()
    @Published var now = Date()
    @Published var expanded = false { didSet { if expanded != oldValue { onExpand?(expanded) } } }
    var onExpand: ((Bool) -> Void)?
    private var fetchedAt = Date()
    private var timers: [Timer] = []

    var key: String { UserDefaults.standard.string(forKey: kKeyDefault) ?? "" }

    // MARK: Pro (SocialFlow's AI assistant) — always one hover away
    @Published var proInput = ""
    @Published var proReply = ""
    @Published var proBusy = false
    @Published var pinned = false          // keeps the island open while chatting with Pro
    private var proHistory: [[String: String]] = []

    func askPro() {
        let q = proInput.trimmingCharacters(in: .whitespacesAndNewlines)
        guard !q.isEmpty, !proBusy, let url = URL(string: kServer + "/ai-proxy.php") else { return }
        pinned = true; proBusy = true; proReply = ""; proInput = ""
        proHistory.append(["role": "user", "content": q])
        if proHistory.count > 12 { proHistory.removeFirst(proHistory.count - 12) }
        let d = data
        let tasks = (d?.tasks ?? []).prefix(15).map { "- \($0.title) (\($0.client), \($0.stage), due \($0.due_date) \($0.due_time))\($0.overdue ? " OVERDUE" : "")" }.joined(separator: "\n")
        let prayers = (d?.prayers ?? []).map { "\($0.name) \($0.time)\($0.done ? " ✓" : "")" }.joined(separator: ", ")
        let f = DateFormatter(); f.dateFormat = "EEEE d MMMM yyyy, h:mm a"; f.timeZone = TimeZone(identifier: "Africa/Cairo")
        let system = """
        You are Pro, the AI assistant inside SocialFlow by admepro, answering from the Mac notch island. Keep answers short (2-5 lines), friendly and practical. Reply in the user's language.
        Now in Cairo: \(f.string(from: Date())). User: \(d?.name ?? "team member").
        Running timer: \(d?.timer.map { "\($0.title) (\($0.client))" } ?? "none"). Tracked today: \(hms(d?.tracked_today ?? 0)).
        Open tasks:
        \(tasks.isEmpty ? "none" : tasks)
        Prayer times today (Cairo): \(prayers).
        """
        let body: [String: Any] = ["model": "claude-sonnet-5-5", "max_tokens": 600, "system": system, "messages": proHistory]
        var req = URLRequest(url: url); req.httpMethod = "POST"; req.timeoutInterval = 60
        req.setValue("application/json", forHTTPHeaderField: "Content-Type"); req.setValue(key, forHTTPHeaderField: "X-SF-Session")
        req.httpBody = try? JSONSerialization.data(withJSONObject: body)
        URLSession.shared.dataTask(with: req) { [weak self] b, _, err in
            var text = err?.localizedDescription ?? "Pro could not answer right now."
            if let b = b, let j = try? JSONSerialization.jsonObject(with: b) as? [String: Any] {
                if let c = j["content"] as? [[String: Any]] {
                    let t = c.compactMap { ($0["type"] as? String) == "text" ? $0["text"] as? String : nil }.joined()
                    if !t.isEmpty { text = t }
                } else if let e = j["error"] as? [String: Any], let msg = e["message"] as? String { text = "Pro: " + msg }
                else if let e = j["error"] as? String { text = "Pro: " + e }
            }
            DispatchQueue.main.async {
                guard let self = self else { return }
                self.proBusy = false; self.proReply = text
                self.proHistory.append(["role": "assistant", "content": text])
            }
        }.resume()
    }
    func closePro() { pinned = false; proReply = ""; proHistory = []; expanded = false }

    func start() {
        refresh(); readMusic()
        timers.append(Timer.scheduledTimer(withTimeInterval: 1, repeats: true) { [weak self] _ in self?.now = Date() })
        timers.append(Timer.scheduledTimer(withTimeInterval: 30, repeats: true) { [weak self] _ in self?.refresh() })
        timers.append(Timer.scheduledTimer(withTimeInterval: 3, repeats: true) { [weak self] _ in self?.readMusic() })
    }

    func refresh() {
        guard !key.isEmpty, let url = URL(string: kServer + "/island.php") else { error = "Set your key from the menu bar icon."; return }
        var req = URLRequest(url: url); req.setValue(key, forHTTPHeaderField: "X-SF-Session"); req.timeoutInterval = 15
        URLSession.shared.dataTask(with: req) { [weak self] body, resp, err in
            DispatchQueue.main.async {
                guard let self = self else { return }
                if let err = err { self.error = err.localizedDescription; return }
                if (resp as? HTTPURLResponse)?.statusCode == 401 { self.error = "Key expired — copy a new one from SocialFlow → My account."; return }
                guard let body = body, let d = try? JSONDecoder().decode(IslandData.self, from: body) else { self.error = "Could not read SocialFlow data."; return }
                self.data = d; self.error = nil; self.fetchedAt = Date()
            }
        }.resume()
    }

    // Timer seconds keep ticking locally between refreshes.
    var timerSeconds: Int? { guard let t = data?.timer else { return nil }; return t.seconds + Int(now.timeIntervalSince(fetchedAt)) }

    // MARK: Music (AppleScript; macOS asks once for permission per player)
    private func run(_ src: String) -> String? {
        var err: NSDictionary?
        return NSAppleScript(source: src)?.executeAndReturnError(&err).stringValue
    }
    private func isRunning(_ bundle: String) -> Bool { !NSRunningApplication.runningApplications(withBundleIdentifier: bundle).isEmpty }
    func readMusic() {
        DispatchQueue.global(qos: .utility).async {
            var m = NowPlaying()
            for (app, bundle) in [("Spotify", "com.spotify.client"), ("Music", "com.apple.Music")] where self.isRunning(bundle) {
                let s = "tell application \"\(app)\" to if player state is playing then return \"1|\" & name of current track & \"|\" & artist of current track else if player state is paused then return \"0|\" & name of current track & \"|\" & artist of current track else return \"\""
                if let r = self.run(s), !r.isEmpty {
                    let p = r.components(separatedBy: "|")
                    m = NowPlaying(app: app, title: p.count > 1 ? p[1] : "", artist: p.count > 2 ? p[2] : "", playing: p.first == "1")
                    if m.playing { break }
                }
            }
            DispatchQueue.main.async { if self.music != m { self.music = m } }
        }
    }
    func musicCommand(_ cmd: String) {
        guard !music.app.isEmpty else { return }
        let app = music.app
        DispatchQueue.global().async { _ = self.run("tell application \"\(app)\" to \(cmd)"); DispatchQueue.main.asyncAfter(deadline: .now() + 0.4) { self.readMusic() } }
    }

    // MARK: Prayers
    func prayerDate(_ hhmm: String) -> Date? {
        let p = hhmm.split(separator: ":"); guard p.count == 2, let h = Int(p[0]), let m = Int(p[1]) else { return nil }
        var cal = Calendar(identifier: .gregorian); cal.timeZone = TimeZone(identifier: "Africa/Cairo")!
        return cal.date(bySettingHour: h, minute: m, second: 0, of: now)
    }
    var nextPrayer: (IslandPrayer, TimeInterval)? {
        guard let ps = data?.prayers else { return nil }
        for p in ps { if let d = prayerDate(p.time), d > now { return (p, d.timeIntervalSince(now)) } }
        if let f = ps.first, let d = prayerDate(f.time) { return (f, d.addingTimeInterval(86400).timeIntervalSince(now)) }
        return nil
    }
}

func hms(_ s: Int) -> String { let h = s / 3600, m = (s % 3600) / 60, x = s % 60; return h > 0 ? String(format: "%d:%02d:%02d", h, m, x) : String(format: "%02d:%02d", m, x) }
func left(_ t: TimeInterval) -> String { let m = Int(t) / 60; return m >= 60 ? "\(m / 60)h \(m % 60)m" : "\(m)m" }
func ampm(_ hhmm: String) -> String {
    let p = hhmm.split(separator: ":"); guard p.count == 2, var h = Int(p[0]) else { return hhmm }
    let suf = h >= 12 ? "PM" : "AM"; h = h % 12 == 0 ? 12 : h % 12; return "\(h):\(p[1]) \(suf)"
}

// MARK: - Views

let accent = Color(red: 0.85, green: 0.04, blue: 0.17)

// Square top (flush with the screen edge), rounded bottom corners — works on macOS 13.
struct NotchShape: Shape {
    var radius: CGFloat
    var animatableData: CGFloat { get { radius } set { radius = newValue } }
    func path(in r: CGRect) -> Path {
        var p = Path(); let c = min(radius, r.height / 2, r.width / 2)
        p.move(to: CGPoint(x: r.minX, y: r.minY))
        p.addLine(to: CGPoint(x: r.maxX, y: r.minY))
        p.addLine(to: CGPoint(x: r.maxX, y: r.maxY - c))
        p.addQuadCurve(to: CGPoint(x: r.maxX - c, y: r.maxY), control: CGPoint(x: r.maxX, y: r.maxY))
        p.addLine(to: CGPoint(x: r.minX + c, y: r.maxY))
        p.addQuadCurve(to: CGPoint(x: r.minX, y: r.maxY - c), control: CGPoint(x: r.minX, y: r.maxY))
        p.closeSubpath(); return p
    }
}

struct IslandView: View {
    @ObservedObject var m: IslandModel
    var body: some View {
        VStack(spacing: 0) {
            if m.expanded { expanded } else { collapsed }
        }
        .frame(maxWidth: .infinity, maxHeight: .infinity, alignment: .top)
        .background(
            NotchShape(radius: m.expanded ? 28 : 14).fill(Color.black)
        )
        .foregroundColor(.white)
        .onHover { h in if h || !m.pinned { withAnimation(.spring(response: 0.35, dampingFraction: 0.8)) { m.expanded = h } } }
    }

    var clock: String { let f = DateFormatter(); f.dateFormat = "h:mm"; return f.string(from: m.now) }

    // Collapsed: left wing = timer or clock, right wing = next prayer / music
    var collapsed: some View {
        HStack(spacing: 8) {
            if let s = m.timerSeconds {
                Circle().fill(Color.green).frame(width: 7, height: 7)
                Text(hms(s)).font(.system(size: 12, weight: .semibold, design: .rounded)).monospacedDigit()
            } else {
                Text(clock).font(.system(size: 12, weight: .semibold, design: .rounded)).monospacedDigit()
            }
            Spacer(minLength: 140) // the notch
            if m.music.playing {
                Image(systemName: "waveform").font(.system(size: 11, weight: .bold)).foregroundColor(.green)
            } else if let np = m.nextPrayer {
                Image(systemName: "moon.stars").font(.system(size: 10))
                Text("\(np.0.name) \(left(np.1))").font(.system(size: 11, weight: .semibold))
            }
        }
        .padding(.horizontal, 14).frame(height: 32)
    }

    var expanded: some View {
        VStack(alignment: .leading, spacing: 12) {
            // Row 1: clock + timer + music
            HStack(alignment: .top, spacing: 14) {
                VStack(alignment: .leading, spacing: 2) {
                    Text(clock).font(.system(size: 30, weight: .bold, design: .rounded)).monospacedDigit()
                    Text(m.data.map { "Hi \($0.name.split(separator: " ").first.map(String.init) ?? "")" } ?? "SocialFlow").font(.system(size: 11)).foregroundColor(.gray)
                }
                if let t = m.data?.timer, let s = m.timerSeconds {
                    VStack(alignment: .leading, spacing: 3) {
                        HStack(spacing: 5) { Circle().fill(Color.green).frame(width: 7, height: 7); Text("Working on").font(.system(size: 10)).foregroundColor(.gray) }
                        Text(t.title).font(.system(size: 12, weight: .semibold)).lineLimit(1)
                        Text(hms(s)).font(.system(size: 16, weight: .bold, design: .rounded)).monospacedDigit().foregroundColor(.green)
                    }.frame(maxWidth: 170, alignment: .leading)
                }
                Spacer()
                musicCard
            }
            // Row 2: prayers
            HStack(spacing: 6) {
                ForEach(m.data?.prayers ?? []) { p in
                    let isNext = m.nextPrayer?.0.key == p.key
                    VStack(spacing: 2) {
                        Text(p.name).font(.system(size: 9, weight: .bold)).foregroundColor(p.done ? .green : (isNext ? .white : .gray))
                        Text(ampm(p.time)).font(.system(size: 11, weight: .semibold)).monospacedDigit()
                    }
                    .frame(maxWidth: .infinity).padding(.vertical, 6)
                    .background(RoundedRectangle(cornerRadius: 9).fill(isNext ? accent : Color.white.opacity(0.08)))
                }
                if let np = m.nextPrayer {
                    Text("\(np.0.name) in \(left(np.1))").font(.system(size: 10, weight: .bold)).foregroundColor(accent).frame(width: 92)
                }
            }
            // Row 3: tasks / timeline
            VStack(alignment: .leading, spacing: 5) {
                HStack {
                    Text("Today's tasks").font(.system(size: 11, weight: .bold)).foregroundColor(.gray)
                    Spacer()
                    if let d = m.data { Text("Tracked \(hms(d.tracked_today))").font(.system(size: 10)).foregroundColor(.gray) }
                }
                if let e = m.error { Text(e).font(.system(size: 11)).foregroundColor(.orange) }
                let list = (m.data?.tasks ?? []).filter { $0.today || $0.overdue }
                let shown = list.isEmpty ? Array((m.data?.tasks ?? []).prefix(4)) : Array(list.prefix(5))
                if shown.isEmpty && m.error == nil { Text("Nothing due today 🎉").font(.system(size: 11)).foregroundColor(.gray) }
                ForEach(shown) { t in
                    HStack(spacing: 8) {
                        Text(t.due_time.isEmpty ? (t.today ? "Today" : String(t.due_date.suffix(5))) : ampm(t.due_time))
                            .font(.system(size: 10, weight: .semibold)).monospacedDigit().frame(width: 58, alignment: .leading)
                            .foregroundColor(t.overdue ? .red : .gray)
                        Text(t.title).font(.system(size: 12, weight: .medium)).lineLimit(1)
                        Spacer(minLength: 4)
                        Text(t.client).font(.system(size: 10)).foregroundColor(.gray).lineLimit(1)
                    }
                }
            }
            .contentShape(Rectangle())
            .onTapGesture { NSWorkspace.shared.open(URL(string: kServer + "/?page=my_timeline")!) }
            proBox
        }
        .padding(.horizontal, 20).padding(.top, 38).padding(.bottom, 16)
    }

    var proBox: some View {
        VStack(alignment: .leading, spacing: 6) {
            if m.proBusy || !m.proReply.isEmpty {
                ScrollView { Text(m.proBusy ? "Pro is thinking…" : m.proReply).font(.system(size: 12)).textSelection(.enabled).frame(maxWidth: .infinity, alignment: .leading) }
                    .frame(maxHeight: 90)
            }
            HStack(spacing: 8) {
                Circle().fill(accent).frame(width: 22, height: 22).overlay(Text("P").font(.system(size: 11, weight: .black)))
                TextField("Ask Pro anything…", text: $m.proInput, onCommit: { m.askPro() })
                    .textFieldStyle(.plain).font(.system(size: 12))
                    .padding(.horizontal, 10).padding(.vertical, 6)
                    .background(RoundedRectangle(cornerRadius: 10).fill(Color.white.opacity(0.1)))
                    .onTapGesture { m.pinned = true }
                if m.pinned { Button { m.closePro() } label: { Image(systemName: "xmark.circle.fill").foregroundColor(.gray) }.buttonStyle(.plain) }
            }
        }
    }

    var musicCard: some View {
        HStack(spacing: 10) {
            ZStack {
                RoundedRectangle(cornerRadius: 8).fill(Color.white.opacity(0.1)).frame(width: 38, height: 38)
                Image(systemName: m.music.app == "Spotify" ? "music.note" : "music.note.list").foregroundColor(m.music.playing ? .green : .gray)
            }
            VStack(alignment: .leading, spacing: 2) {
                Text(m.music.title.isEmpty ? "Nothing playing" : m.music.title).font(.system(size: 12, weight: .semibold)).lineLimit(1)
                Text(m.music.artist.isEmpty ? "Spotify / Music" : m.music.artist).font(.system(size: 10)).foregroundColor(.gray).lineLimit(1)
                HStack(spacing: 14) {
                    Button { m.musicCommand("previous track") } label: { Image(systemName: "backward.fill") }
                    Button { m.musicCommand("playpause") } label: { Image(systemName: m.music.playing ? "pause.fill" : "play.fill") }
                    Button { m.musicCommand("next track") } label: { Image(systemName: "forward.fill") }
                }.buttonStyle(.plain).font(.system(size: 11)).padding(.top, 2)
            }.frame(width: 150, alignment: .leading)
        }
    }
}

// MARK: - Window in the notch

final class IslandPanel: NSPanel {
    override var canBecomeKey: Bool { true }   // so you can type to Pro
    override var canBecomeMain: Bool { false }
}

final class AppDelegate: NSObject, NSApplicationDelegate {
    let model = IslandModel()
    var panel: IslandPanel!
    var status: NSStatusItem!
    let small = NSSize(width: 330, height: 32)
    let big = NSSize(width: 640, height: 400)

    func applicationDidFinishLaunching(_ n: Notification) {
        NSApp.setActivationPolicy(.accessory)
        panel = IslandPanel(contentRect: frame(for: small), styleMask: [.borderless, .nonactivatingPanel], backing: .buffered, defer: false)
        panel.isOpaque = false; panel.backgroundColor = .clear; panel.hasShadow = false
        panel.level = .statusBar + 1
        panel.collectionBehavior = [.canJoinAllSpaces, .stationary, .fullScreenAuxiliary, .ignoresCycle]
        panel.isMovable = false
        let host = NSHostingView(rootView: IslandView(m: model))
        host.wantsLayer = true
        panel.contentView = host
        panel.orderFrontRegardless()
        model.onExpand = { [weak self] open in self?.resize(open) }
        model.start()
        setupMenu()
        setupEditMenu()
        NotificationCenter.default.addObserver(forName: NSApplication.didChangeScreenParametersNotification, object: nil, queue: .main) { [weak self] _ in
            guard let self = self else { return }; self.panel.setFrame(self.frame(for: self.model.expanded ? self.big : self.small), display: true)
        }
        if model.key.isEmpty { askKey() }
    }

    func frame(for size: NSSize) -> NSRect {
        let s = NSScreen.screens.first { $0.safeAreaInsets.top > 0 } ?? NSScreen.main ?? NSScreen.screens[0]
        let f = s.frame
        return NSRect(x: f.midX - size.width / 2, y: f.maxY - size.height, width: size.width, height: size.height)
    }
    func resize(_ open: Bool) {
        NSAnimationContext.runAnimationGroup { ctx in
            ctx.duration = 0.25
            panel.animator().setFrame(frame(for: open ? big : small), display: true)
        }
    }

    func setupMenu() {
        status = NSStatusBar.system.statusItem(withLength: NSStatusItem.squareLength)
        status.button?.image = NSImage(systemSymbolName: "capsule.fill", accessibilityDescription: "SocialFlow Island")
        let menu = NSMenu()
        menu.addItem(withTitle: "Open SocialFlow", action: #selector(openApp), keyEquivalent: "o").target = self
        menu.addItem(withTitle: "Ask Pro…", action: #selector(openPro), keyEquivalent: "p").target = self
        menu.addItem(withTitle: "Refresh now", action: #selector(refresh), keyEquivalent: "r").target = self
        menu.addItem(withTitle: "Set SocialFlow key…", action: #selector(askKey), keyEquivalent: "k").target = self
        menu.addItem(withTitle: "Paste key from clipboard", action: #selector(pasteKey), keyEquivalent: "").target = self
        menu.addItem(.separator())
        menu.addItem(withTitle: "Quit SocialFlow Island", action: #selector(NSApplication.terminate(_:)), keyEquivalent: "q")
        status.menu = menu
    }
    @objc func openPro() { model.pinned = true; model.expanded = true; panel.makeKey() }
    @objc func openApp() { NSWorkspace.shared.open(URL(string: kServer)!) }
    @objc func refresh() { model.refresh(); model.readMusic() }
    @objc func pasteKey() {
        let k = (NSPasteboard.general.string(forType: .string) ?? "").trimmingCharacters(in: .whitespacesAndNewlines)
        guard !k.isEmpty else { return }
        UserDefaults.standard.set(k, forKey: kKeyDefault); model.refresh()
    }
    // Accessory apps have no Edit menu, so ⌘V/⌘C/⌘A need one to work in text fields.
    func setupEditMenu() {
        let main = NSMenu(); let editItem = NSMenuItem(); main.addItem(editItem)
        let edit = NSMenu(title: "Edit"); editItem.submenu = edit
        edit.addItem(withTitle: "Cut", action: #selector(NSText.cut(_:)), keyEquivalent: "x")
        edit.addItem(withTitle: "Copy", action: #selector(NSText.copy(_:)), keyEquivalent: "c")
        edit.addItem(withTitle: "Paste", action: #selector(NSText.paste(_:)), keyEquivalent: "v")
        edit.addItem(withTitle: "Select All", action: #selector(NSText.selectAll(_:)), keyEquivalent: "a")
        NSApp.mainMenu = main
    }
    @objc func askKey() {
        NSApp.activate(ignoringOtherApps: true)
        let a = NSAlert()
        a.messageText = "SocialFlow key"
        a.informativeText = "In SocialFlow open My account → Mac notch island → Copy key, then paste it here."
        let field = NSSecureTextField(frame: NSRect(x: 0, y: 0, width: 320, height: 24))
        field.stringValue = model.key
        a.accessoryView = field
        a.addButton(withTitle: "Save"); a.addButton(withTitle: "Cancel")
        if a.runModal() == .alertFirstButtonReturn {
            UserDefaults.standard.set(field.stringValue.trimmingCharacters(in: .whitespacesAndNewlines), forKey: kKeyDefault)
            model.refresh()
        }
    }
}

let app = NSApplication.shared
let delegate = AppDelegate()
app.delegate = delegate
app.run()
