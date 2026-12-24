// SocialFlow Island — a Dynamic-Island style panel in the MacBook notch.
//
// The window never changes size (that is what made v1 shake): it is a fixed transparent
// panel at the top of the screen, and only the black island inside it animates. Mouse
// tracking decides when the panel takes clicks, so the empty area never blocks the Mac.
import AppKit
import SwiftUI
import ServiceManagement
import Charts
import Speech
import AVFoundation
import UserNotifications
import UniformTypeIdentifiers
import WebKit
import Carbon

let kServer = "https://socialflow.admepro.com"
let kKeyDefault = "sf_island_key"
let kWidgetsDefault = "sf_island_widgets"
let kPeekDefault = "sf_island_peek"
let kAccentDefault = "sf_island_accent"
let kThemeDefault = "sf_island_theme"
// Set at launch from the screen width: the island spans almost the whole top edge.
var kPanelSize = NSSize(width: 1000, height: 600)
var kWide: CGFloat = 920
let kTabBarSpace: CGFloat = 46
// Matched to this Mac's real notch at launch (height = notch height, width = notch + two small wings).
var kCollapsed = CGSize(width: 340, height: 34)
let kWing: CGFloat = 125   // room on each side of the notch for the clock / prayer text

// MARK: - Data from island.php

struct IslandTask: Codable, Identifiable {
    let id: String; let title: String; let client: String; let stage: String
    let due_date: String; let due_time: String; let overdue: Bool; let today: Bool
    let stage_key: String?
}
struct IslandTimer: Codable { let post_id: String?; let title: String; let client: String; let seconds: Int }
struct IslandPrayer: Codable, Identifiable { var id: String { key }; let key: String; let name: String; let time: String; var done: Bool }
struct IslandNotif: Codable, Identifiable { var id: String { title + at }; let title: String; let message: String; let at: String }
struct IslandLeads: Codable { let new: Int; let today: Int; let scope: String }
struct IslandAttendance: Codable { let check_in: String; let check_out: String; let status: String }
struct IslandDay: Codable, Identifiable { var id: String { date }; let date: String; let day: String; let tracked: Int; let prayers: Int; let done: Int }
struct IslandMoneyDay: Codable, Identifiable { var id: String { date }; let date: String; let amount: Double }
struct FinLabelAmount: Codable { let label: String; let amount: Double }
struct FinMonth: Codable { let month: String; let `in`: Double; let out: Double }
struct FinOverdue: Codable { let client: String; let number: String; let amount: Double; let days: Int }
struct FinSub: Codable { let client: String; let service: String; let amount: Double; let date: String }
struct FinTx: Codable { let `in`: Bool; let label: String; let amount: Double; let date: String }
struct IslandFinance: Codable { let received_month: Double; let received_last_month: Double; let unpaid: Double; let overdue_count: Int; let overdue_amount: Double; let expenses_month: Double; let days: [IslandMoneyDay]
    let months: [FinMonth]?; let in_split: [FinLabelAmount]?; let out_by_category: [FinLabelAmount]?; let overdue: [FinOverdue]?; let subs_due: [FinSub]?; let recent: [FinTx]? }
struct IslandApproval: Codable, Identifiable { let kind: String; let id: String; let title: String; let detail: String; let note: String }
struct IslandClient: Codable, Identifiable { let id: String; let name: String }
struct IslandCaps: Codable { let finance: Bool; let leads: Bool; let assign: Bool }
struct IslandBlock: Codable { let title: String; let client: String; let start: String; let end: String; let active: Bool }
struct IslandLaneItem: Codable { let title: String; let time: String; let client: String }
struct IslandLane: Codable { let name: String; let working: Bool; let items: [IslandLaneItem]; let blocks: [IslandBlock]? }
struct IslandTimeline: Codable { let blocks: [IslandBlock]; let lanes: [IslandLane] }
enum AddKind: String, CaseIterable, Identifiable {
    case task, lead, transaction
    var id: String { rawValue }
    var title: String { self == .task ? "Task" : (self == .lead ? "Lead" : "Transaction") }
    var icon: String { self == .task ? "checklist" : (self == .lead ? "person.crop.circle.badge.plus" : "banknote") }
}
struct CardPerson: Codable { let name: String; let role: String }
struct CardFile: Codable { let name: String; let url: String; let type: String }
struct CardComment: Codable { let author: String; let text: String; let system: Bool; let at: String }
struct TaskCard: Codable { let id: String; let title: String; let client: String; let stage: String; let stage_key: String; let due: String
    let platform: String; let post_type: String; let brief: String; let caption: String; let text_on_visual: String
    let people: [CardPerson]; let files: [CardFile]; let comments: [CardComment] }
struct IslandLive: Codable, Identifiable { var id: String { title + time }; let title: String; let client: String; let time: String }
struct IslandData: Codable {
    let name: String; let email: String?; let today: String; let timer: IslandTimer?; let tracked_today: Int
    let tasks: [IslandTask]; var prayers: [IslandPrayer]; let sunrise: String
    let unread: Int?; let notifications: [IslandNotif]?; let leads: IslandLeads?; let attendance: IslandAttendance?
    let going_live: [IslandLive]?; let prayers_month: Int?; let week: [IslandDay]?; let finance: IslandFinance?; let approvals: [IslandApproval]?; let clients: [IslandClient]?; let caps: IslandCaps?; let timeline: IslandTimeline?
}

enum IslandTab: String, CaseIterable, Identifiable {
    case home, timeline, tasks, finance, approvals, prayer, music, focus, pro, add, search, task
    var id: String { rawValue }
    var label: String {
        switch self {
        case .home: return "Home"
        case .timeline: return "Timeline"
        case .finance: return "Finance"
        case .search: return "Search  ⌥Space"
        case .task: return "Task"
        case .approvals: return "Approvals"
        case .add: return "Quick add"
        case .tasks: return "Tasks"
        case .prayer: return "Prayer"
        case .music: return "Music"
        case .focus: return "Focus"
        case .pro: return "Ask Pro"
        }
    }
    var icon: String {
        switch self {
        case .home: return "house.fill"
        case .timeline: return "calendar.day.timeline.left"
        case .finance: return "banknote.fill"
        case .search: return "magnifyingglass"
        case .task: return "doc.text"
        case .approvals: return "checkmark.seal.fill"
        case .add: return "plus"
        case .tasks: return "checklist"
        case .prayer: return "moon.stars.fill"
        case .music: return "music.note"
        case .focus: return "timer"
        case .pro: return "sparkles"
        }
    }
}
enum ClockStyle: String, CaseIterable, Identifiable {
    case big, stacked, analog, minimalAnalog, secondsRing, dayRing, orbit, flip, words, hijri, neon
    var id: String { rawValue }
    var title: String {
        switch self {
        case .big: return "Big digital"
        case .stacked: return "Stacked hours / minutes"
        case .analog: return "Analog with seconds"
        case .minimalAnalog: return "Minimal analog"
        case .secondsRing: return "Seconds ring"
        case .dayRing: return "Workday progress ring"
        case .orbit: return "Orbit (animated dots)"
        case .flip: return "Flip cards"
        case .words: return "In words"
        case .hijri: return "Hijri date"
        case .neon: return "Neon glow"
        }
    }
}

// Analog face; hands move smoothly (the seconds hand glides).
struct AnalogClock: View {
    let date: Date; var minimal = false; var tint: Color
    var body: some View {
        let c = Calendar.current
        let s = Double(c.component(.second, from: date)), mi = Double(c.component(.minute, from: date)) + s / 60
        let h = Double(c.component(.hour, from: date) % 12) + mi / 60
        GeometryReader { g in
            let r = min(g.size.width, g.size.height) / 2
            ZStack {
                Circle().fill(Color.white.opacity(minimal ? 0.04 : 0.08))
                if !minimal {
                    ForEach(0..<12, id: \.self) { i in
                        Capsule().fill(Color.white.opacity(i % 3 == 0 ? 0.9 : 0.35)).frame(width: i % 3 == 0 ? 2.5 : 1.5, height: i % 3 == 0 ? 7 : 4)
                            .offset(y: -r + 6).rotationEffect(.degrees(Double(i) * 30))
                    }
                }
                Capsule().fill(Color.white).frame(width: 3.5, height: r * 0.5).offset(y: -r * 0.25).rotationEffect(.degrees(h * 30))
                Capsule().fill(Color.white.opacity(0.85)).frame(width: 2.5, height: r * 0.75).offset(y: -r * 0.375).rotationEffect(.degrees(mi * 6))
                if !minimal { Capsule().fill(tint).frame(width: 1.2, height: r * 0.85).offset(y: -r * 0.42).rotationEffect(.degrees(s * 6)) }
                Circle().fill(tint).frame(width: 6, height: 6)
            }
            .frame(width: r * 2, height: r * 2).position(x: g.size.width / 2, y: g.size.height / 2)
            .animation(.linear(duration: 1), value: s)
        }
    }
}

struct FlipDigit: View {
    let text: String
    var body: some View {
        Text(text).font(.system(size: 30, weight: .heavy, design: .rounded)).monospacedDigit()
            .frame(width: 44, height: 50)
            .background(RoundedRectangle(cornerRadius: 8, style: .continuous).fill(Color.white.opacity(0.12)))
            .overlay(Rectangle().fill(Color.black.opacity(0.5)).frame(height: 1))
            .id(text)
            .transition(.asymmetric(insertion: .move(edge: .top).combined(with: .opacity), removal: .move(edge: .bottom).combined(with: .opacity)))
    }
}

func timeInWords(_ d: Date) -> String {
    let c = Calendar.current; let h = c.component(.hour, from: d) % 12, m = c.component(.minute, from: d)
    let names = ["twelve", "one", "two", "three", "four", "five", "six", "seven", "eight", "nine", "ten", "eleven"]
    let r = (m + 2) / 5 * 5
    let hour = names[(r > 30 ? h + 1 : h) % 12]
    switch r {
    case 0, 60: return "\(hour.capitalized) o'clock"
    case 15: return "Quarter past \(hour)"
    case 30: return "Half past \(hour)"
    case 45: return "Quarter to \(hour)"
    default: return r < 30 ? "\(r) past \(hour)" : "\(60 - r) to \(hour)"
    }
}
func hijriLine(_ d: Date) -> String {
    let f = DateFormatter(); f.calendar = Calendar(identifier: .islamicUmmAlQura); f.locale = Locale(identifier: "ar"); f.dateFormat = "d MMMM yyyy"
    return f.string(from: d) + " هـ"
}

// Light look: the dark design flipped to white, with hues kept (so green stays green, blue stays blue)
struct LightTheme: ViewModifier {
    let on: Bool
    @ViewBuilder func body(content: Content) -> some View {
        if on { content.colorInvert().hueRotation(.degrees(180)) } else { content }
    }
}

// Cards lift a little and brighten under the mouse
struct HoverLift: ViewModifier {
    @State private var on = false
    func body(content: Content) -> some View {
        content.scaleEffect(on ? 1.03 : 1).brightness(on ? 0.04 : 0)
            .shadow(color: .black.opacity(on ? 0.35 : 0), radius: 10, y: 5)
            .animation(.spring(response: 0.3, dampingFraction: 0.7), value: on)
            .onHover { on = $0 }
    }
}
// Moving equalizer bars while music plays
struct Equalizer: View {
    let playing: Bool; let tint: Color
    var body: some View {
        TimelineView(.periodic(from: .now, by: 0.18)) { ctx in
            let t = ctx.date.timeIntervalSinceReferenceDate
            HStack(alignment: .bottom, spacing: 2) {
                ForEach(0..<5, id: \.self) { i in
                    let h = playing ? 4 + 12 * abs(sin(t * (1.7 + Double(i) * 0.6) + Double(i))) : 3
                    Capsule().fill(tint).frame(width: 3, height: h).animation(.easeInOut(duration: 0.18), value: h)
                }
            }.frame(height: 16, alignment: .bottom)
        }
    }
}

struct IslandAlert: Identifiable, Equatable { let id = UUID(); let icon: String; let text: String; let tint: Color }
let dhikrList: [(String, Int)] = [("سبحان الله", 33), ("الحمد لله", 33), ("الله أكبر", 34), ("لا إله إلا الله", 100), ("أستغفر الله", 100), ("اللهم صلِّ على محمد", 100)]

struct NowPlaying: Equatable { var app = ""; var title = ""; var artist = ""; var playing = false }

// MARK: - Widgets (user can turn on/off and reorder)

enum WidgetKind: String, CaseIterable, Codable, Identifiable {
    case timer, music, prayers, tasks, week, finance, approvals, timeline, add, goingLive, notifications, leads, attendance, pro
    var id: String { rawValue }
    var title: String {
        switch self {
        case .timer: return "Task timer"
        case .music: return "Now playing"
        case .prayers: return "Prayer times"
        case .tasks: return "Today's tasks"
        case .week: return "This week"
        case .finance: return "Finance"
        case .approvals: return "Approvals"
        case .timeline: return "Timeline"
        case .add: return "Quick add"
        case .goingLive: return "Going live today"
        case .notifications: return "Notifications"
        case .leads: return "Leads"
        case .attendance: return "Attendance"
        case .pro: return "Ask Pro"
        }
    }
    var icon: String {
        switch self {
        case .timer: return "timer"
        case .music: return "music.note"
        case .prayers: return "moon.stars.fill"
        case .tasks: return "checklist"
        case .week: return "chart.bar.fill"
        case .finance: return "banknote.fill"
        case .approvals: return "checkmark.seal.fill"
        case .timeline: return "calendar.day.timeline.left"
        case .add: return "plus.circle.fill"
        case .goingLive: return "paperplane.fill"
        case .notifications: return "bell.fill"
        case .leads: return "person.crop.circle.badge.plus"
        case .attendance: return "clock.badge.checkmark"
        case .pro: return "sparkles"
        }
    }
    var wide: Bool { self == .tasks || self == .prayers || self == .pro || self == .timeline || self == .approvals || self == .add }
    // SocialFlow palette: every widget has its own colour (red stays the brand touch)
    var color: Color {
        switch self {
        case .timer: return Color(red: 0.20, green: 0.83, blue: 0.53)
        case .music: return Color(red: 0.66, green: 0.42, blue: 1.00)
        case .prayers: return Color(red: 0.16, green: 0.80, blue: 0.66)
        case .tasks: return Color(red: 0.26, green: 0.55, blue: 1.00)
        case .week: return Color(red: 1.00, green: 0.66, blue: 0.20)
        case .finance: return Color(red: 0.30, green: 0.85, blue: 0.45)
        case .approvals: return Color(red: 1.00, green: 0.55, blue: 0.30)
        case .timeline: return Color(red: 0.45, green: 0.60, blue: 1.00)
        case .add: return Color(red: 0.85, green: 0.04, blue: 0.17)
        case .goingLive: return Color(red: 1.00, green: 0.42, blue: 0.62)
        case .notifications: return Color(red: 1.00, green: 0.80, blue: 0.25)
        case .leads: return Color(red: 0.22, green: 0.80, blue: 0.95)
        case .attendance: return Color(red: 0.55, green: 0.75, blue: 0.30)
        case .pro: return Color(red: 0.85, green: 0.04, blue: 0.17)
        }
    }
}
struct WidgetSetting: Codable, Identifiable, Equatable { var kind: WidgetKind; var on: Bool; var id: String { kind.rawValue } }

enum Peek: String, CaseIterable, Identifiable {
    case auto, clock, timer, prayer, music
    var id: String { rawValue }
    var title: String {
        switch self {
        case .auto: return "Smart (timer, then music, then clock)"
        case .clock: return "Clock"
        case .timer: return "Task timer"
        case .prayer: return "Next prayer"
        case .music: return "Music"
        }
    }
}

let accents: [(String, Color)] = [("Admepro red", Color(red: 0.85, green: 0.04, blue: 0.17)), ("Blue", Color(red: 0.25, green: 0.52, blue: 1)),
                                  ("Green", Color(red: 0.2, green: 0.78, blue: 0.45)), ("Purple", Color(red: 0.62, green: 0.4, blue: 1)), ("Orange", Color(red: 1, green: 0.58, blue: 0.15))]

// MARK: - SocialFlow engine
// A hidden, signed-in copy of SocialFlow. The island asks it to run the website's own functions
// (start / pause timer, send to review), so the rules are exactly the same as clicking on the site.
let proAskJS = """
const sleep = ms => new Promise(r => setTimeout(r, ms));
const box = () => document.querySelector('#main-content textarea.composer-textarea');
for (let i = 0; i < 40 && !box(); i++) await sleep(200);
if (!box()) return JSON.stringify({error: 'nopage'});
window.__sfVoiceModeOn = true; window.__sfVoiceLang = lang;
// a fresh page starts a blank chat: go to the "Island" chat (or the picked one) before writing
const goal = chat || sessionStorage.getItem('sf_island_chat') || '';
for (let i = 0; goal && i < 125 && window.__sfProChatId !== goal; i++) {
  if (i % 10 === 0) window.dispatchEvent(new CustomEvent('sf-pro-open', {detail: goal}));
  await sleep(200);
}
if (!window.__sfIslandLog) { window.__sfIslandLog = true; const old = console.error; console.error = function(a, e) { if (a === '[ProHome]') window.__sfIslandErr = String((e && e.message) || e); return old.apply(console, arguments); }; }
const set = Object.getOwnPropertyDescriptor(HTMLTextAreaElement.prototype, 'value').set;
set.call(box(), text); box().dispatchEvent(new Event('input', {bubbles: true}));
await sleep(150);
window.__sfIslandErr = ''; window.__sfLastProReply = null;
const sentAt = Date.now();
box().dispatchEvent(new KeyboardEvent('keydown', {key: 'Enter', code: 'Enter', keyCode: 13, which: 13, bubbles: true, cancelable: true}));
while (Date.now() - sentAt < 90000) {
  await sleep(120);
  if (window.__sfLastProReply) break;
  if (window.__sfIslandErr) return JSON.stringify({error: window.__sfIslandErr.slice(0, 300)});
}
if (!window.__sfLastProReply) return JSON.stringify({error: lang === 'ar' ? 'معلش اتأخرت، جرب تاني' : 'That took too long. Try again.'});
await sleep(250);
let reply = String(window.__sfLastProReply).trim();
const pending = (window.__sfLastProPending || 0) >= sentAt;
if (pending) reply += lang === 'ar' ? ' … أعمل كده؟ قول أيوه أو لا.' : ' … Shall I go ahead? Say yes or no.';
return JSON.stringify({reply: reply, voice: window.__sfLastProVoice || 'onyx', pending: pending});
"""

// Before the page starts: which saved chat is the one called "Island"? The island always talks in that one.
let islandChatJS = """
try {
  var c = sessionStorage.getItem('sf_island_chat');
  if (!c) {
    var y = new XMLHttpRequest(); y.open('POST', '/island.php', false);
    y.setRequestHeader('X-SF-Session', k); y.setRequestHeader('Content-Type', 'application/json');
    y.send(JSON.stringify({action: 'island_chat'}));
    if (y.status === 200) { c = JSON.parse(y.responseText).id || ''; if (c) sessionStorage.setItem('sf_island_chat', c); }
  }
} catch (e) {}
"""

final class SFEngine: NSObject, WKUIDelegate {
    static let shared = SFEngine()
    private var web: WKWebView?
    private var window: NSWindow?
    private var lastAlert = ""

    private func ensure(_ key: String) {
        if web != nil { return }
        let cfg = WKWebViewConfiguration()
        let keyJS = (try? String(data: JSONSerialization.data(withJSONObject: [key]), encoding: .utf8)) ?? "[\"\"]"
        // Sign the hidden copy in: the key, plus the user profile the website keeps next to it.
        let boot = "try{var k=\(keyJS)[0];localStorage.setItem('sf_session',k);var x=new XMLHttpRequest();x.open('GET','/island.php?me=1',false);x.setRequestHeader('X-SF-Session',k);x.send();if(x.status===200&&x.responseText.length>2)localStorage.setItem('sf_user',x.responseText);sessionStorage.setItem('sf_tab_alive','1');localStorage.setItem('sf_page','home');}catch(e){}" + islandChatJS
        cfg.userContentController.addUserScript(WKUserScript(source: boot, injectionTime: .atDocumentStart, forMainFrameOnly: true))
        let w = WKWebView(frame: NSRect(x: 0, y: 0, width: 1280, height: 820), configuration: cfg)
        w.uiDelegate = self
        // kept in an invisible off-screen window so the page runs normally
        let win = NSWindow(contentRect: NSRect(x: -30000, y: -30000, width: 1280, height: 820), styleMask: [.borderless], backing: .buffered, defer: false)
        win.contentView = w; win.alphaValue = 0; win.ignoresMouseEvents = true; win.isReleasedWhenClosed = false
        win.orderBack(nil)
        window = win; web = w
        w.load(URLRequest(url: URL(string: kServer + "/?island_engine=1#home")!))
    }
    func reset() { web?.removeFromSuperview(); web = nil; window?.close(); window = nil }

    func webView(_ webView: WKWebView, runJavaScriptAlertPanelWithMessage message: String, initiatedByFrame frame: WKFrameInfo, completionHandler: @escaping () -> Void) {
        lastAlert = message; completionHandler()
    }
    func webView(_ webView: WKWebView, runJavaScriptConfirmPanelWithMessage message: String, initiatedByFrame frame: WKFrameInfo, completionHandler: @escaping (Bool) -> Void) {
        completionHandler(true)
    }

    private func whenReady(_ tries: Int, _ done: @escaping (Bool) -> Void) {
        web?.evaluateJavaScript("!!(window.__sfIsland && window.__sfIsland.ready())") { r, _ in
            if (r as? Bool) == true { done(true); return }
            if tries <= 0 { done(false); return }
            DispatchQueue.main.asyncAfter(deadline: .now() + 0.5) { self.whenReady(tries - 1, done) }
        }
    }
    /// Runs window.__sfIsland.<fn>(id) inside SocialFlow; returns the website's message (or "ok").
    func run(_ fn: String, _ id: String, key: String, done: @escaping (String) -> Void) {
        ensure(key)
        lastAlert = ""
        whenReady(80) { ok in
            guard ok, let web = self.web else { done("SocialFlow is still loading — try again in a moment"); return }
            web.callAsyncJavaScript("const r = await window.__sfIsland[fn](id); return String(r ?? 'ok');", arguments: ["fn": fn, "id": id], in: nil, in: .page) { res in
                DispatchQueue.main.asyncAfter(deadline: .now() + 1.2) {
                    if !self.lastAlert.isEmpty { done(self.lastAlert); return }
                    switch res {
                    case .success(let v): done((v as? String) ?? "ok")
                    case .failure: done("ok")
                    }
                }
            }
        }
    }
    // Asks the real Pro: types the question into SocialFlow's own Pro page (hidden) and waits for the answer. Same instructions, data,
    // memory, role rules and actions as on the website, because it is the website. done(answer, voice, error)
    private var chatId = ""                  // "" = the "Island" chat
    private var asking = false
    private(set) var waitingYes = false      // Pro proposed something and waits for yes / no
    /// Continue another saved chat (picked in the list, or a new "Island" one).
    func openChat(_ id: String) { waitingYes = false; chatId = id }
    /// You stopped the conversation while Pro was waiting for yes / no → that is a no, so a later "yes" can't start it.
    func dropWaiting(key: String) {
        guard waitingYes else { return }
        waitingYes = false
        ask("لا", arabic: true, key: key) { _, _, _ in }
    }
    func ask(_ text: String, arabic: Bool, key: String, retry: Bool = true, tries: Int = 300, done: @escaping (String, String, String) -> Void) {
        if asking && tries > 0 {             // a stopped question is still being answered in the page: wait for it, never mix two answers
            DispatchQueue.main.asyncAfter(deadline: .now() + 0.4) { self.ask(text, arabic: arabic, key: key, retry: retry, tries: tries - 1, done: done) }
            return
        }
        asking = true
        ensure(key)
        whenReady(80) { ok in
            guard ok, let web = self.web else { self.asking = false; done("", "", "SocialFlow is still loading. Try again in a moment."); return }
            web.callAsyncJavaScript(proAskJS, arguments: ["text": text, "lang": arabic ? "ar" : "en", "chat": self.chatId], in: nil, in: .page) { res in
                self.asking = false
                var j: [String: Any] = [:]
                if case .success(let v) = res, let s = v as? String, let o = (try? JSONSerialization.jsonObject(with: Data(s.utf8))) as? [String: Any] { j = o }
                let err = j["error"] as? String ?? (j.isEmpty ? "nopage" : "")
                if err == "nopage" && retry {
                    self.reset()
                    self.ask(text, arabic: arabic, key: key, retry: false, done: done); return
                }
                self.waitingYes = j["pending"] as? Bool ?? false
                done(j["reply"] as? String ?? "", j["voice"] as? String ?? "onyx", err == "nopage" ? "Couldn't open Pro. Try again in a moment." : err)
            }
        }
    }
    /// Loads it in the background ahead of time so the first button press is quick.
    func warmUp(key: String) { if !key.isEmpty { ensure(key) } }
}

// MARK: - ⌥Space command bar hotkey (Carbon; no extra permission needed)
var sfHotKeyRef: EventHotKeyRef?
var sfProHotKeyRef: EventHotKeyRef?
func registerCommandHotKey() {
    var spec = EventTypeSpec(eventClass: OSType(kEventClassKeyboard), eventKind: UInt32(kEventHotKeyPressed))
    InstallEventHandler(GetApplicationEventTarget(), { _, ev, _ in
        var hk = EventHotKeyID()
        GetEventParameter(ev, EventParamName(kEventParamDirectObject), EventParamType(typeEventHotKeyID), nil, MemoryLayout<EventHotKeyID>.size, nil, &hk)
        NotificationCenter.default.post(name: hk.id == 2 ? .islandProTalk : .islandCommandBar, object: nil); return noErr
    }, 1, &spec, nil, nil)
    RegisterEventHotKey(UInt32(kVK_Space), UInt32(optionKey), EventHotKeyID(signature: OSType(0x53464953), id: 1), GetApplicationEventTarget(), 0, &sfHotKeyRef)
    RegisterEventHotKey(UInt32(kVK_ANSI_P), UInt32(cmdKey | optionKey), EventHotKeyID(signature: OSType(0x53464953), id: 2), GetApplicationEventTarget(), 0, &sfProHotKeyRef)
}

// MARK: - Model

final class IslandModel: ObservableObject {
    @Published var data: IslandData?
    @Published var error: String?
    @Published var music = NowPlaying()
    @Published var now = Date()
    @Published var expanded = false {
        didSet {
            guard expanded && !oldValue else { return }
            grow = 0
            DispatchQueue.main.asyncAfter(deadline: .now() + 0.15) { withAnimation(.easeOut(duration: 0.9)) { self.grow = 1 } }
        }
    }
    @Published var pinned = false
    @Published var widgets: [WidgetSetting] = []
    @Published var peek: Peek = .auto
    @Published var accentIndex = 0
    @Published var contentSize = CGSize(width: 920, height: 300)
    @Published var tab: IslandTab = .home
    @Published var glass = false
    @Published var light = UserDefaults.standard.bool(forKey: "sf_island_light")
    @Published var grow: CGFloat = 1
    @Published var clockStyle: ClockStyle = ClockStyle(rawValue: UserDefaults.standard.string(forKey: "sf_island_clock") ?? "") ?? .big
    // Focus (pomodoro)
    @Published var focusLeft = 25 * 60
    @Published var focusRunning = false
    @Published var focusIsBreak = false
    @Published var focusDone = 0
    // Tasbeeh
    @Published var dhikrIndex = 0
    @Published var dhikrCount = 0
    @Published var dhikrTarget = max(33, UserDefaults.standard.integer(forKey: "sf_dhikr_target") == 0 ? 300 : UserDefaults.standard.integer(forKey: "sf_dhikr_target"))
    @Published var dhikrToday = 0
    @Published var dhikrStreak = UserDefaults.standard.integer(forKey: "sf_dhikr_streak")
    var dhikrDayKey: String { let f = DateFormatter(); f.dateFormat = "yyyy-MM-dd"; return "sf_dhikr_" + f.string(from: Date()) }
    func loadDhikr() { dhikrToday = UserDefaults.standard.integer(forKey: dhikrDayKey) }
    func setDhikrTarget(_ v: Int) { dhikrTarget = max(33, v); UserDefaults.standard.set(dhikrTarget, forKey: "sf_dhikr_target") }
    // Live alert shown in the notch for a few seconds
    @Published var alert: IslandAlert?
    private var lastUnread = -1
    private var lastApprovals = -1
    private var alerted = Set<String>()
    // Pro
    @Published var proInput = ""
    @Published var proReply = ""
    @Published var proBusy = false
    var proHistory: [[String: String]] = []
    private var fetchedAt = Date()
    private var timers: [Timer] = []

    var accent: Color { accents[min(max(accentIndex, 0), accents.count - 1)].1 }
    var key: String { UserDefaults.standard.string(forKey: kKeyDefault) ?? "" }

    init() {
        let ud = UserDefaults.standard
        if let d = ud.data(forKey: kWidgetsDefault), let w = try? JSONDecoder().decode([WidgetSetting].self, from: d) {
            var list = w
            for k in WidgetKind.allCases where !list.contains(where: { $0.kind == k }) {
                let at = (list.firstIndex { $0.kind == .tasks }).map { $0 + 1 } ?? list.count
                list.insert(WidgetSetting(kind: k, on: true), at: min(at, list.count))
            }
            widgets = list
        } else {
            widgets = [WidgetKind.timer, .finance, .prayers, .tasks, .week, .music, .notifications, .leads, .attendance, .goingLive, .pro].map { WidgetSetting(kind: $0, on: true) }
        }
        peek = Peek(rawValue: ud.string(forKey: kPeekDefault) ?? "auto") ?? .auto
        accentIndex = ud.integer(forKey: kAccentDefault)
        glass = ud.bool(forKey: kThemeDefault)
    }
    func saveSettings() {
        let ud = UserDefaults.standard
        if let d = try? JSONEncoder().encode(widgets) { ud.set(d, forKey: kWidgetsDefault) }
        ud.set(peek.rawValue, forKey: kPeekDefault); ud.set(accentIndex, forKey: kAccentDefault); ud.set(glass, forKey: kThemeDefault); ud.set(light, forKey: "sf_island_light"); ud.set(clockStyle.rawValue, forKey: "sf_island_clock")
    }
    func isOn(_ k: WidgetKind) -> Bool { widgets.first { $0.kind == k }?.on ?? false }

    func start() {
        UNUserNotificationCenter.current().requestAuthorization(options: [.alert, .sound, .badge]) { _, _ in }
        loadDhikr()
        refresh(); readMusic()
        timers.append(Timer.scheduledTimer(withTimeInterval: 1, repeats: true) { [weak self] _ in self?.tick() })
        timers.append(Timer.scheduledTimer(withTimeInterval: 30, repeats: true) { [weak self] _ in self?.refresh() })
        timers.append(Timer.scheduledTimer(withTimeInterval: 3, repeats: true) { [weak self] _ in self?.readMusic() })
    }

    private func request(_ path: String, method: String = "GET", body: Data? = nil) -> URLRequest? {
        guard let url = URL(string: kServer + path) else { return nil }
        var r = URLRequest(url: url); r.httpMethod = method; r.timeoutInterval = 30
        r.setValue(key, forHTTPHeaderField: "X-SF-Session")
        if let body = body { r.httpBody = body; r.setValue("application/json", forHTTPHeaderField: "Content-Type") }
        return r
    }

    func refresh() {
        guard !key.isEmpty, let req = request("/island.php") else { error = "Connect your account: SocialFlow → My account → Connect this Mac."; return }
        URLSession.shared.dataTask(with: req) { [weak self] body, resp, err in
            DispatchQueue.main.async {
                guard let self = self else { return }
                if let err = err { self.error = err.localizedDescription; return }
                if (resp as? HTTPURLResponse)?.statusCode == 401 { self.error = "Signed out — reconnect from SocialFlow → My account."; return }
                guard let body = body, let d = try? JSONDecoder().decode(IslandData.self, from: body) else { self.error = "Could not read SocialFlow data."; return }
                let u = d.unread ?? 0
                if self.lastUnread >= 0 && u > self.lastUnread, let n = d.notifications?.first {
                    self.show(IslandAlert(icon: "bell.fill", text: n.title, tint: self.accent))
                    self.notify(n.title, n.message)
                }
                let ap = d.approvals?.count ?? 0
                if self.lastApprovals >= 0 && ap > self.lastApprovals, let a = d.approvals?.last { self.notify("Approval needed", "\(a.title) — \(a.detail)") }
                self.lastApprovals = ap
                self.lastUnread = u
                self.data = d; self.error = nil; self.fetchedAt = Date()
            }
        }.resume()
    }

    // Every second: clock, focus timer, and live alerts
    func tick() {
        now = Date()
        if Calendar.current.component(.hour, from: now) == 0 && Calendar.current.component(.minute, from: now) == 0 && Calendar.current.component(.second, from: now) == 1 { loadDhikr() }
        if focusRunning {
            focusLeft -= 1
            if focusLeft <= 0 {
                if !focusIsBreak { focusDone += 1 }
                focusIsBreak.toggle(); focusLeft = (focusIsBreak ? 5 : 25) * 60
                show(IslandAlert(icon: focusIsBreak ? "cup.and.saucer.fill" : "brain.head.profile", text: focusIsBreak ? "Focus done — take 5 minutes" : "Break over — back to focus", tint: .green))
                NSSound.beep()
            }
        }
        guard let d = data else { return }
        let cal = Calendar.current
        for p in d.prayers {
            if let t = prayerDate(p.time) {
                let diff = now.timeIntervalSince(t)
                let k = d.today + p.key
                if diff >= 0 && diff < 60 && !alerted.contains(k) { alerted.insert(k); show(IslandAlert(icon: "moon.stars.fill", text: "It's time for \(p.name) prayer", tint: accent)) }
            }
        }
        for task in d.tasks where task.today && !task.due_time.isEmpty {
            if let t = prayerDate(task.due_time) {
                let mins = t.timeIntervalSince(now) / 60
                let k = "task" + task.id
                if mins > 0 && mins <= 15 && !alerted.contains(k) { alerted.insert(k); show(IslandAlert(icon: "checklist", text: "Due in \(Int(mins.rounded()))m: \(task.title)", tint: .orange)) }
            }
        }
        _ = cal
    }
    func show(_ a: IslandAlert) {
        alert = a
        DispatchQueue.main.asyncAfter(deadline: .now() + 6) { [weak self] in if self?.alert?.id == a.id { self?.alert = nil } }
    }
    func toggleFocus() { focusRunning.toggle() }
    func resetFocus() { focusRunning = false; focusIsBreak = false; focusLeft = 25 * 60 }
    func dhikrTap() {
        if UserDefaults.standard.object(forKey: dhikrDayKey) == nil { loadDhikr() }
        dhikrCount += 1
        dhikrToday += 1
        UserDefaults.standard.set(dhikrToday, forKey: dhikrDayKey)
        if dhikrToday == dhikrTarget {
            // streak: consecutive days the target was reached
            let f = DateFormatter(); f.dateFormat = "yyyy-MM-dd"
            let yesterday = f.string(from: Date().addingTimeInterval(-86400))
            let last = UserDefaults.standard.string(forKey: "sf_dhikr_last_goal") ?? ""
            dhikrStreak = last == yesterday ? dhikrStreak + 1 : 1
            UserDefaults.standard.set(dhikrStreak, forKey: "sf_dhikr_streak")
            UserDefaults.standard.set(f.string(from: Date()), forKey: "sf_dhikr_last_goal")
            show(IslandAlert(icon: "sparkles", text: "ما شاء الله — you reached today's \(dhikrTarget) tasbeeh 🌙", tint: .green))
            notify("Daily tasbeeh done", "You reached \(dhikrTarget) today · streak \(dhikrStreak) day\(dhikrStreak == 1 ? "" : "s")")
            NSSound(named: "Glass")?.play()
        }
        if dhikrCount >= dhikrList[dhikrIndex].1 { dhikrCount = 0; dhikrIndex = (dhikrIndex + 1) % dhikrList.count; NSSound(named: "Tink")?.play() }
    }

    var timerSeconds: Int? { guard let t = data?.timer else { return nil }; return t.seconds + Int(now.timeIntervalSince(fetchedAt)) }

    // Tick a prayer from the island (+1 point in SocialFlow)
    func tickPrayer(_ key: String) {
        guard let d = data, let email = d.email, let i = d.prayers.firstIndex(where: { $0.key == key }), !d.prayers[i].done else { return }
        data?.prayers[i].done = true
        let body = try? JSONSerialization.data(withJSONObject: ["user_email": email, "prayer_date": d.today, "prayer": key])
        guard var req = request("/api/prayer_logs", method: "POST", body: body) else { return }
        req.setValue("return=representation", forHTTPHeaderField: "Prefer")
        URLSession.shared.dataTask(with: req) { [weak self] _, resp, _ in
            let ok = ((resp as? HTTPURLResponse)?.statusCode ?? 500) < 300
            DispatchQueue.main.async { if !ok { self?.refresh() } }
        }.resume()
    }

    // MARK: Music (AppleScript; macOS asks once per player)
    private let scriptLock = NSLock()      // one script at a time: two together can hang
    private func run(_ src: String) -> String? {
        scriptLock.lock(); defer { scriptLock.unlock() }
        var err: NSDictionary?
        let out: String? = NSAppleScript(source: src)?.executeAndReturnError(&err).stringValue
        if let e = err, let code = e[NSAppleScript.errorNumber] as? Int, code == -1743 { musicBlocked = true }
        return out
    }
    private var musicBlocked = false       // macOS doesn't let the island control Spotify / Music
    // While Pro listens the whole Mac goes nearly silent, so it hears you over any sound: Spotify, Music, YouTube, a video.
    private let macVolumeQueue = DispatchQueue(label: "sf.island.macvolume")
    private let macVolumeKey = "sf_island_mac_volume"
    private let macLow = 5
    @discardableResult private func osascript(_ line: String) -> String {
        let p = Process(), pipe = Pipe()
        p.executableURL = URL(fileURLWithPath: "/usr/bin/osascript")
        p.arguments = ["-e", line]
        p.standardOutput = pipe; p.standardError = Pipe()
        do { try p.run() } catch { return "" }
        let d = pipe.fileHandleForReading.readDataToEndOfFile()
        p.waitUntilExit()
        return (String(data: d, encoding: .utf8) ?? "").trimmingCharacters(in: .whitespacesAndNewlines)
    }
    func quietMac(done: @escaping () -> Void) {
        macVolumeQueue.async {
            guard UserDefaults.standard.object(forKey: self.macVolumeKey) == nil else { return }
            guard let v = Int(self.osascript("output volume of (get volume settings)")), v > self.macLow else { return }
            UserDefaults.standard.set(v, forKey: self.macVolumeKey)
            let mic: Int? = Int(self.osascript("input volume of (get volume settings)"))
            self.osascript("set volume output volume \(self.macLow)")
            // the microphone must stay as it was (some headsets move both together)
            if let mic = mic, let after = Int(self.osascript("input volume of (get volume settings)")), after < mic {
                self.osascript("set volume input volume \(mic)")
            }
            DispatchQueue.main.async(execute: done)
        }
    }
    func unquietMac() {
        macVolumeQueue.async {
            guard let v = UserDefaults.standard.object(forKey: self.macVolumeKey) as? Int else { return }
            UserDefaults.standard.removeObject(forKey: self.macVolumeKey)
            if let n = Int(self.osascript("output volume of (get volume settings)")), abs(n - self.macLow) > 3 { return }     // you changed it yourself: keep that
            self.osascript("set volume output volume \(v)")
        }
    }
    // While you talk to Pro the song goes down to a low volume, and back to its own volume when the conversation ends.
    private let volumeQueue = DispatchQueue(label: "sf.island.volume")
    private let loweredKey = "sf_island_lowered"      // player → its own volume; saved, so it is put back even if the app was closed meanwhile
    private let players: [(String, String)] = [("Spotify", "com.spotify.client"), ("Music", "com.apple.Music")]
    var musicLow = false
    private static func lowVolume(_ v: Int) -> Int { max(4, v * 12 / 100) }
    func lowerMusic(done: @escaping () -> Void) {
        volumeQueue.async {
            var saved: [String: Int] = UserDefaults.standard.dictionary(forKey: self.loweredKey) as? [String: Int] ?? [:]
            for (app, bundle) in self.players where saved[app] == nil && self.isRunning(bundle) && self.isPlaying(app) {
                guard let t = self.run("tell application \"\(app)\" to return (sound volume as text)"), let v = Int(t) else { continue }
                let low: Int = IslandModel.lowVolume(v)
                if v <= low { continue }
                saved[app] = v
                UserDefaults.standard.set(saved, forKey: self.loweredKey)
                _ = self.run("tell application \"\(app)\" to set sound volume to \(low)")
            }
            let any: Bool = !saved.isEmpty
            DispatchQueue.main.async { self.musicLow = any; if any { done() } }
        }
    }
    func restoreMusic() {
        musicLow = false
        unquietMac()
        volumeQueue.async {
            guard let saved = UserDefaults.standard.dictionary(forKey: self.loweredKey) as? [String: Int], !saved.isEmpty else { return }
            UserDefaults.standard.removeObject(forKey: self.loweredKey)
            for (app, bundle) in self.players where self.isRunning(bundle) {
                guard let v = saved[app] else { continue }
                let nowText: String = self.run("tell application \"\(app)\" to return (sound volume as text)") ?? ""
                if let n = Int(nowText), abs(n - IslandModel.lowVolume(v)) > 3 { continue }      // you changed it yourself: keep that
                let back: Int = app == "Spotify" ? min(100, v + 1) : v                            // Spotify always sets one less than asked
                _ = self.run("tell application \"\(app)\" to set sound volume to \(back)")
            }
        }
    }
    private func isRunning(_ bundle: String) -> Bool { !NSRunningApplication.runningApplications(withBundleIdentifier: bundle).isEmpty }
    func readMusic() {
        guard isOn(.music) else { return }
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
        let app = music.app.isEmpty ? "Music" : music.app
        DispatchQueue.global().async {
            _ = self.run("tell application \"\(app)\" to \(cmd)")
            DispatchQueue.main.asyncAfter(deadline: .now() + 0.4) { self.readMusic() }
        }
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

    // MARK: Pro
    /// Things only the Mac can do (play music, files on this Mac): the website's Pro cannot, so the island's own helper answers these.
    static func isMacRequest(_ q: String) -> Bool {
        if IslandOrder.find(q) == .search { return true }        // a song or singer: the helper turns it into search words
        let t = q.lowercased()
        let files = "(my mac|this mac|on the mac|my desktop|desktop folder|downloads folder|ديسكتوب|ديسك توب|الدسكتوب|على الماك|عالماك|من الماك|جهازي)"
        return t.range(of: files, options: .regularExpression) != nil
    }
    static func hasArabic(_ s: String) -> Bool { s.unicodeScalars.contains { $0.value >= 0x0600 && $0.value <= 0x06FF } }
    /// Audio of one sentence in Pro's voice (tts.php, the same voice as the website).
    func speech(_ text: String, voice: String, done: @escaping (Data?) -> Void) {
        guard let req = request("/tts.php", method: "POST", body: try? JSONSerialization.data(withJSONObject: ["text": text, "voice": voice])) else { done(nil); return }
        URLSession.shared.dataTask(with: req) { b, resp, _ in
            let ok: Bool = (resp as? HTTPURLResponse)?.statusCode == 200 && (b?.count ?? 0) > 200
            DispatchQueue.main.async { done(ok ? b : nil) }
        }.resume()
    }
    /// What was said, as text (transcribe-audio.php, the same as the website). nil = it did not work.
    func transcribe(_ wav: Data, done: @escaping (String?) -> Void) {
        let mark = "sf" + UUID().uuidString
        var body = Data("--\(mark)\r\nContent-Disposition: form-data; name=\"file\"; filename=\"voice.wav\"\r\nContent-Type: audio/wav\r\n\r\n".utf8)
        body.append(wav); body.append(Data("\r\n--\(mark)--\r\n".utf8))
        guard var req = request("/transcribe-audio.php", method: "POST", body: body) else { done(nil); return }
        req.setValue("multipart/form-data; boundary=\(mark)", forHTTPHeaderField: "Content-Type")
        req.timeoutInterval = 60
        URLSession.shared.dataTask(with: req) { b, _, _ in
            var text: String?
            if let b = b, let j = (try? JSONSerialization.jsonObject(with: b)) as? [String: Any] { text = j["text"] as? String }
            DispatchQueue.main.async { done(text) }
        }.resume()
    }
    func askPro() {
        let q = proInput.trimmingCharacters(in: .whitespacesAndNewlines)
        guard !q.isEmpty, !proBusy else { return }
        if expanded { pinned = true }
        if runOrder(q) { return }
        proTurn += 1
        let turn = proTurn
        proBusy = true; proReply = ""; proInput = ""
        lastQuestion = q
        proMessages.append(["role": "user", "content": q])
        if !IslandModel.isMacRequest(q) {
            SFEngine.shared.ask(q, arabic: IslandModel.hasArabic(q), key: key) { [weak self] reply, voice, err in
                guard let self = self else { return }
                guard turn == self.proTurn else { SFEngine.shared.dropWaiting(key: self.key); return }     // stopped meanwhile
                let text: String = err.isEmpty ? reply : err
                self.proBusy = false; self.proReply = text
                self.proMessages.append(["role": "assistant", "content": text])
                self.onProReply?(text, voice)
                DispatchQueue.main.asyncAfter(deadline: .now() + 3) { self.loadChats() }
            }
            return
        }
        proHistory.append(["role": "user", "content": q])
        if proHistory.count > 12 { proHistory.removeFirst(proHistory.count - 12) }
        let d = data
        let tasks = (d?.tasks ?? []).prefix(15).map { "- \($0.title) (\($0.client), \($0.stage), due \($0.due_date) \($0.due_time))\($0.overdue ? " OVERDUE" : "")" }.joined(separator: "\n")
        let prayers = (d?.prayers ?? []).map { "\($0.name) \($0.time)\($0.done ? " done" : "")" }.joined(separator: ", ")
        let f = DateFormatter(); f.dateFormat = "EEEE d MMMM yyyy, h:mm a"; f.timeZone = TimeZone(identifier: "Africa/Cairo")
        let timerLine = d?.timer.map { "\($0.title) (\($0.client))" } ?? "none"
        let system = """
        You are Pro, the AI assistant inside SocialFlow by admepro, answering from the Mac notch island. Keep answers short (2-5 lines), friendly and practical. Reply in the user's language.
        Now in Cairo: \(f.string(from: Date())). User: \(d?.name ?? "team member").
        Running timer: \(timerLine). Tracked today: \(hms(d?.tracked_today ?? 0)).
        Unread notifications: \(d?.unread ?? 0). New leads: \(d?.leads?.new ?? 0).
        Open tasks:
        \(tasks.isEmpty ? "none" : tasks)
        Prayer times today (Cairo): \(prayers).
        If the user asks to put/upload a file from their Mac into a task, add one last line exactly: UPLOAD: <file name words> | <folder: Desktop, Downloads, Documents or a folder name> | <task name words>
        If the user asks to download a task's files to their Mac, add one last line exactly: DOWNLOAD: <task name words> | <folder>
        Never say you cannot access files: the island app does it after the user confirms.
        If the user asks you to play music (any language, e.g. "شغل حاجة هادية"), reply briefly and add one last line exactly like: PLAY: <2-4 English search words such as calm piano, Amr Diab, quran Mishary, lofi>.
        """
        let payload: [String: Any] = ["model": "claude-sonnet-5-5", "max_tokens": 700, "system": system, "messages": proHistory]
        guard let req = request("/ai-proxy.php", method: "POST", body: try? JSONSerialization.data(withJSONObject: payload)) else { return }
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
                guard let self = self, turn == self.proTurn else { return }
                var text = text
                for key in ["UPLOAD:", "DOWNLOAD:"] {
                    if let r = text.range(of: key, options: .backwards) {
                        let line = text[r.upperBound...].components(separatedBy: "\n").first ?? ""
                        let parts = line.components(separatedBy: "|").map { $0.trimmingCharacters(in: .whitespaces) }
                        text = String(text[..<r.lowerBound]).trimmingCharacters(in: .whitespacesAndNewlines)
                        if key == "UPLOAD:", parts.count >= 3 { DispatchQueue.main.async { self.proUpload(file: parts[0], folder: parts[1], task: parts[2]) } }
                        if key == "DOWNLOAD:", parts.count >= 1 { DispatchQueue.main.async { self.proDownload(task: parts[0], folder: parts.count > 1 ? parts[1] : "Downloads") } }
                    }
                }
                if let r = text.range(of: "PLAY:", options: .backwards) {
                    let q = text[r.upperBound...].trimmingCharacters(in: .whitespacesAndNewlines).components(separatedBy: "\n").first ?? ""
                    text = String(text[..<r.lowerBound]).trimmingCharacters(in: .whitespacesAndNewlines)
                    if !q.isEmpty { self.playMusic(q); self.endAfterReply = true }
                }
                self.proBusy = false; self.proReply = text
                self.proHistory.append(["role": "assistant", "content": text])
                self.proMessages.append(["role": "assistant", "content": text])
                self.saveExchange(self.lastQuestion, text)
                self.onProReply?(text, "onyx")
            }
        }.resume()
    }

    // MARK: Orders the island does itself (Orders.swift): stop, new session, music, "last file → task"
    private var proTurn = 0                       // goes up with every question; an answer to an older one is ignored
    var endAfterReply = false                     // music was started: Pro doesn't listen again after its answer
    private var filesWaiting: [URL] = []          // Pro asked "which task?" for these files
    var talking: Bool { ["listening", "thinking", "speaking"].contains(voiceState) }
    /// Forget the question being answered.
    func cancelAsk() { proTurn += 1; proBusy = false; filesWaiting = [] }
    /// Stop button, or "stop": Pro stops talking and listening. "Hi Pro" starts again, in the same chat.
    func stopPro() {
        cancelAsk()
        pendingFile = nil
        SFEngine.shared.dropWaiting(key: key)
        onCloseVoice?()
    }
    /// The island's own answer: written, and spoken when you are talking to Pro (then it listens again).
    private func answer(_ text: String) {
        proBusy = false; proReply = text
        proMessages.append(["role": "assistant", "content": text])
        onProReply?(text, "onyx")
    }
    private func heard(_ q: String) {
        proTurn += 1
        proReply = ""; proInput = ""; lastQuestion = q
        proMessages.append(["role": "user", "content": q])
    }
    /// true = it was an order for the island, nothing to ask Pro.
    private func runOrder(_ q: String) -> Bool {
        let latin: Bool = q.range(of: "[A-Za-z][23578][A-Za-z']|\\b[23578][a-z]{2}", options: .regularExpression) != nil     // 7aga, 5od, sha3'aly
        let ar: Bool = IslandModel.hasArabic(q) || latin
        let known: IslandOrder? = IslandOrder.find(q)
        if known == .stop {
            proInput = ""; stopPro()
            return true
        }
        // "Put it on this task?" is open: yes / no, or another task's name
        if let waiting = pendingFile {
            if IslandOrder.isYes(q) {
                heard(q); pendingFile = nil; waiting.run()
                answer(ar ? "تمام، برفعه دلوقتي." : "Okay, uploading it now.")
                return true
            }
            if IslandOrder.isNo(q) {
                heard(q); pendingFile = nil
                answer(ar ? "تمام، مش هرفعه." : "Okay, I won't upload it.")
                return true
            }
        }
        if !filesWaiting.isEmpty && known == nil {
            let files = filesWaiting
            filesWaiting = []
            heard(q)
            if IslandOrder.isNo(q) { answer(ar ? "تمام، مش هرفعه." : "Okay, I won't upload it."); return true }
            let n = IslandOrder.answerName(q)
            putFiles(files, task: n.name, current: n.current, arabic: ar)
            return true
        }
        guard let order = known else { return false }
        switch order {
        case .stop, .search:
            return false
        case .newSession:
            heard(q)
            newChat { [weak self] ok in
                let yes: String = ar ? "تمام، بدأنا محادثة جديدة. معاك." : "Okay, this is a new session. Go ahead."
                let no: String = ar ? "معرفتش أبدأ محادثة جديدة، جرب تاني." : "I couldn't start a new session. Try again."
                self?.answer(ok ? yes : no)
            }
        case .play:
            heard(q); playAnything(ar)
        case .pause:
            heard(q); musicOrder("pause", icon: "pause.fill", text: ar ? "وقفت المزيكا" : "Music paused")
        case .next:
            heard(q); musicOrder("next track", icon: "forward.fill", text: ar ? "الأغنية اللي بعدها" : "Next song")
        case .previous:
            heard(q); musicOrder("previous track", icon: "backward.fill", text: ar ? "الأغنية اللي قبلها" : "Previous song")
        case .louder, .quieter:
            heard(q)
            let up: Bool = order == .louder
            changeVolume(by: up ? 20 : -20, to: nil)
            finished(icon: up ? "speaker.wave.3.fill" : "speaker.wave.1.fill", text: up ? (ar ? "عليت الصوت" : "Volume up") : (ar ? "وطيت الصوت" : "Volume down"))
        case .volume(let n):
            heard(q)
            changeVolume(by: 0, to: n)
            finished(icon: "speaker.wave.2.fill", text: ar ? "الصوت \(n)" : "Volume \(n)")
        case .restart:
            heard(q); musicOrder("set player position to 0", icon: "backward.end.fill", text: ar ? "الأغنية من الأول" : "Song from the beginning")
        case .whatSong:
            heard(q); proBusy = true
            let turn = proTurn
            DispatchQueue.global().async {
                let app: String? = self.players.first { self.isRunning($0.1) && self.isPlaying($0.0) }?.0
                var song = ""
                if let app = app { song = self.run("tell application \"\(app)\" to return (name of current track) & \" - \" & (artist of current track)") ?? "" }
                let name: String = song
                DispatchQueue.main.async {
                    guard turn == self.proTurn else { return }
                    if name.isEmpty { self.answer(ar ? "مفيش أغنية شغالة على Spotify أو Music." : "Nothing is playing in Spotify or Music."); return }
                    self.answer(name)
                }
            }
        case .fileToTask(let which, let task, let current):
            heard(q); proBusy = true
            let turn = proTurn
            DispatchQueue.global(qos: .userInitiated).async {
                let files = IslandModel.latestFiles(which)
                DispatchQueue.main.async {
                    guard turn == self.proTurn else { return }
                    if files.isEmpty {
                        self.answer(ar ? "ملقيتش الملف في الـ Downloads ولا الـ Desktop ولا الـ Documents. لو الماك سألك على إذن الملفات، وافق وجرب تاني." : "I couldn't find that file in Downloads, Desktop or Documents. If your Mac asks to allow the files, allow it and try again.")
                        return
                    }
                    self.putFiles(files, task: task, current: current, arabic: ar)
                }
            }
        }
        return true
    }
    /// Done, with a small line in the notch. The conversation ends here, so Pro doesn't listen to the music.
    private func finished(icon: String, text: String) {
        proBusy = false; proReply = text
        proMessages.append(["role": "assistant", "content": text])
        if talking { onCloseVoice?() }
        show(IslandAlert(icon: icon, text: text, tint: .green))
    }
    /// The song's own volume; the Mac's volume when no song is playing, or the song is already at its loudest.
    private func changeVolume(by step: Int, to exact: Int?) {
        DispatchQueue.main.async {      // after the conversation has ended and the song has its own volume back
            self.volumeQueue.async {
                var song: (String, Int)?
                for (app, bundle) in self.players where song == nil && self.isRunning(bundle) && self.isPlaying(app) {
                    if let v = Int(self.run("tell application \"\(app)\" to return (sound volume as text)") ?? "") { song = (app, v) }
                }
                if let s = song, !(step > 0 && s.1 >= 98) {
                    let want: Int = max(0, min(100, exact ?? (s.1 + step)))
                    let ask: Int = s.0 == "Spotify" && want > 0 ? min(100, want + 1) : want
                    _ = self.run("tell application \"\(s.0)\" to set sound volume to \(ask)")
                    return
                }
                let sign: String = step > 0 ? "+ 15" : "- 15"
                let line: String = exact.map { "set volume output volume \($0)" } ?? "set volume output volume ((output volume of (get volume settings)) \(sign))"
                self.macVolumeQueue.async { self.osascript(line) }
            }
        }
    }
    private func musicOrder(_ cmd: String, icon: String, text: String) {
        // the player that is really playing, also when the music widget is off
        proBusy = true
        let turn = proTurn
        let ar: Bool = IslandModel.hasArabic(text)
        DispatchQueue.global().async {
            self.musicBlocked = false
            let open: [String] = self.players.filter { self.isRunning($0.1) }.map { $0.0 }
            let playing: [String] = open.filter { self.isPlaying($0) }
            let targets: [String] = playing.isEmpty ? Array(open.prefix(cmd == "pause" ? 0 : 1)) : playing
            for app in targets { _ = self.run("tell application \"\(app)\" to \(cmd)") }
            let blocked: Bool = self.musicBlocked
            let done: Bool = !playing.isEmpty || (!targets.isEmpty && !blocked)
            DispatchQueue.main.async {
                self.readMusic()
                guard turn == self.proTurn else { return }
                if done { self.finished(icon: icon, text: text); return }
                if blocked {
                    self.answer(ar ? "الماك مانعني أتحكم في المزيكا. افتح System Settings، بعدين Privacy & Security، بعدين Automation، وشغل Spotify و Music تحت SocialFlow Island." : "Your Mac doesn't let me control the music. Open System Settings, Privacy & Security, Automation, and turn on Spotify and Music under SocialFlow Island.")
                } else {
                    self.answer(ar ? "مش لاقي أغنية شغالة على Spotify أو Music. لو شغالة من المتصفح، مقدرش أتحكم فيها." : "I can't find a song playing in Spotify or Music. I can't control one that plays in the browser.")
                }
            }
        }
    }
    /// "Play music": carries on in the player that is open, or opens one.
    private func playAnything(_ ar: Bool) {
        proBusy = true
        let turn = proTurn
        DispatchQueue.global().async {
            let spotify = "com.spotify.client", apple = "com.apple.Music"
            let hasSpotify: Bool = NSWorkspace.shared.urlForApplication(withBundleIdentifier: spotify) != nil
            let first: String = self.isRunning(spotify) || (hasSpotify && !self.isRunning(apple)) ? "Spotify" : "Music"
            let started: Bool = self.startPlayer(first)
            let ok: Bool = started || (first == "Spotify" && self.startPlayer("Music"))
            DispatchQueue.main.async {
                self.readMusic()
                guard turn == self.proTurn else { return }
                if ok { self.finished(icon: "music.note", text: ar ? "شغلت المزيكا" : "Playing music"); return }
                self.answer(ar ? "معرفتش أشغل المزيكا. افتح Spotify أو Music وشغل أغنية مرة، ولو الماك سألك على إذن، وافق." : "I couldn't start the music. Open Spotify or Music and play a song once, and if your Mac asks for permission, allow it.")
            }
        }
    }
    private func startPlayer(_ app: String) -> Bool {
        let bundle: String = app == "Spotify" ? "com.spotify.client" : "com.apple.Music"
        let wasOpen: Bool = isRunning(bundle)
        _ = run("tell application \"\(app)\" to play")
        if !wasOpen { Thread.sleep(forTimeInterval: 4); _ = run("tell application \"\(app)\" to play") }
        Thread.sleep(forTimeInterval: 1)
        if isPlaying(app) { return true }
        if app == "Music" {      // nothing was queued: shuffle the library
            _ = run("tell application \"Music\" to set shuffle enabled to true")
            _ = run("tell application \"Music\" to play library playlist 1")
            Thread.sleep(forTimeInterval: 1.5)
            return isPlaying(app)
        }
        return false
    }
    private func isPlaying(_ app: String) -> Bool {
        run("tell application \"\(app)\" to if player state is playing then return \"yes\"") == "yes"
    }

    /// The newest files on this Mac (what Finder shows at the top of Recents): Downloads, Desktop and Documents.
    static func latestFiles(_ which: IslandOrder.LatestFile) -> [URL] {
        let fm = FileManager.default, home = fm.homeDirectoryForCurrentUser
        let names: [String] = which.folder.isEmpty ? ["Downloads", "Desktop", "Documents"] : [which.folder]
        let keys: [URLResourceKey] = [.isRegularFileKey, .isDirectoryKey, .contentModificationDateKey, .addedToDirectoryDateKey]
        let images: Set<String> = ["jpg", "jpeg", "png", "gif", "webp", "heic", "tif", "tiff", "svg", "psd"]
        let videos: Set<String> = ["mp4", "mov", "m4v", "webm", "avi", "mkv"]
        let unfinished: Set<String> = ["crdownload", "download", "part", "tmp", "partial"]
        var found: [(URL, Date)] = []
        for n in names {
            guard let en = fm.enumerator(at: home.appendingPathComponent(n), includingPropertiesForKeys: keys, options: [.skipsHiddenFiles, .skipsPackageDescendants]) else { continue }
            var seen = 0
            for case let u as URL in en {
                seen += 1
                if seen > 6000 { break }
                guard let v = try? u.resourceValues(forKeys: Set(keys)) else { continue }
                if v.isDirectory == true {
                    if en.level >= 3 || u.lastPathComponent == "node_modules" { en.skipDescendants() }
                    continue
                }
                guard v.isRegularFile == true else { continue }
                let ext: String = u.pathExtension.lowercased()
                let low: String = u.lastPathComponent.lowercased()
                if unfinished.contains(ext) { continue }
                switch which.kind {
                case "image": if !images.contains(ext) { continue }
                case "video": if !videos.contains(ext) { continue }
                case "pdf": if ext != "pdf" { continue }
                case "screenshot": if !(low.contains("screen") || low.contains("لقطة")) { continue }
                default: break
                }
                let changed: Date = v.contentModificationDate ?? .distantPast
                let added: Date = v.addedToDirectoryDate ?? .distantPast
                found.append((u, max(changed, added)))
            }
        }
        found.sort { $0.1 > $1.1 }
        return found.prefix(which.count).map { $0.0 }
    }
    /// Files are known, now the task: find it, then ask before anything is uploaded.
    private func putFiles(_ files: [URL], task: String, current: Bool, arabic ar: Bool) {
        let label: String = files.count == 1 ? files[0].lastPathComponent : "\(files.count) files"
        let ready: (String, String) -> Void = { [weak self] id, title in
            guard let self = self else { return }
            self.pendingFile = PendingFileAction(text: "Upload \(label) → \(title)?") { [weak self] in self?.upload(files, to: id, title: title) }
            self.answer(ar ? "لقيت \(label). أحطه على تاسك \(title)؟" : "I found \(label). Put it on the task \(title)?")
        }
        if task.isEmpty {
            // "the task": the one open in the island, or the one whose timer is running
            if let c = card, tab == .task { ready(c.id, c.title); return }
            if let t = data?.timer, let id = t.post_id, !id.isEmpty { ready(id, t.title); return }
            filesWaiting = files
            answer(ar ? "لقيت \(label). أحطه على أنهي تاسك؟" : "I found \(label). Which task should I put it on?")
            return
        }
        proBusy = true
        let turn = proTurn
        matchTask(task) { [weak self] t in
            guard let self = self, turn == self.proTurn else { return }
            if let id = t?["id"] as? String, let title = t?["title"] as? String { ready(id, title); return }
            self.filesWaiting = files
            self.answer(ar ? "ملقيتش تاسك اسمها \(task). قولي اسمها تاني؟" : "I couldn't find a task called \(task). What is its name?")
        }
    }
    /// By name first. If the spelling is different (an English name said in Arabic), Pro picks it from your open tasks.
    private func matchTask(_ q: String, done: @escaping ([String: Any]?) -> Void) {
        findTask(q) { [weak self] list in
            guard let self = self else { return }
            if let t = list.first { done(t); return }
            guard let req = self.request("/island.php", method: "POST", body: try? JSONSerialization.data(withJSONObject: ["action": "open_tasks"])) else { done(nil); return }
            URLSession.shared.dataTask(with: req) { [weak self] b, _, _ in
                var tasks: [[String: Any]] = []
                if let b = b, let j = (try? JSONSerialization.jsonObject(with: b)) as? [String: Any] { tasks = j["tasks"] as? [[String: Any]] ?? [] }
                DispatchQueue.main.async {
                    guard let self = self, !tasks.isEmpty else { done(nil); return }
                    self.pickTask(q, from: tasks, done: done)
                }
            }.resume()
        }
    }
    private func pickTask(_ q: String, from tasks: [[String: Any]], done: @escaping ([String: Any]?) -> Void) {
        var lines: [String] = []
        for (i, t) in tasks.enumerated() {
            let title: String = t["title"] as? String ?? ""
            let client: String = t["client"] as? String ?? ""
            lines.append("\(i + 1). \(title) (\(client))")
        }
        let ask: String = "Someone said the name of a task out loud: \"\(q)\". It may be an English name written in Arabic letters, or misspelled. Which line is it? Answer with the line number only, or 0 if none clearly fits.\n\n" + lines.joined(separator: "\n")
        let payload: [String: Any] = ["model": "claude-sonnet-5-5", "max_tokens": 300, "messages": [["role": "user", "content": ask]]]
        guard let req = request("/ai-proxy.php", method: "POST", body: try? JSONSerialization.data(withJSONObject: payload)) else { done(nil); return }
        URLSession.shared.dataTask(with: req) { b, _, _ in
            var text = ""
            if let b = b, let j = (try? JSONSerialization.jsonObject(with: b)) as? [String: Any], let c = j["content"] as? [[String: Any]] {
                for part in c { text += part["text"] as? String ?? "" }
            }
            var n = 0
            if let r = text.range(of: "[0-9]+", options: .regularExpression) { n = Int(text[r]) ?? 0 }
            DispatchQueue.main.async { done(n > 0 && n <= tasks.count ? tasks[n - 1] : nil) }
        }.resume()
    }

    // MARK: Actions (approvals, quick add, uploads) — the server checks the role for each one
    @Published var actionMessage = ""
    @Published var uploadingTo: String?
    func action(_ body: [String: Any], done: ((Bool) -> Void)? = nil) { actionJSON(body) { ok, _ in done?(ok) } }
    func actionJSON(_ body: [String: Any], done: ((Bool, [String: Any]) -> Void)? = nil) {
        guard let req = request("/island.php", method: "POST", body: try? JSONSerialization.data(withJSONObject: body)) else { return }
        URLSession.shared.dataTask(with: req) { [weak self] b, resp, _ in
            let code = (resp as? HTTPURLResponse)?.statusCode ?? 500
            var err = "Something went wrong"
            var json: [String: Any] = [:]
            if let b = b, let j = try? JSONSerialization.jsonObject(with: b) as? [String: Any] { json = j; if let e = j["error"] as? String { err = e } }
            DispatchQueue.main.async {
                guard let self = self else { return }
                self.actionMessage = code < 300 ? "" : err
                if code < 300 { self.refresh() }
                done?(code < 300, json)
            }
        }.resume()
    }
    func decide(_ a: IslandApproval, approve: Bool) {
        action(["action": "decide_leave", "id": a.id, "decision": approve ? "approve" : "reject"]) { [weak self] ok in
            if ok { self?.show(IslandAlert(icon: approve ? "checkmark.seal.fill" : "xmark.seal.fill", text: "\(a.title): \(approve ? "approved" : "rejected")", tint: approve ? .green : .red)) }
        }
    }
    func openTask(_ id: String) {
        if let u = URL(string: kServer + "/?open_post=" + (id.addingPercentEncoding(withAllowedCharacters: .urlQueryAllowed) ?? id)) { NSWorkspace.shared.open(u) }
    }
    // Upload dropped files to the task: /storage first, then attach to the task's files
    func upload(_ urls: [URL], to postId: String, title: String) {
        uploadingTo = postId
        let group = DispatchGroup(); var okCount = 0; var lastErr = ""
        for url in urls {
            guard let data = try? Data(contentsOf: url), data.count < 300 * 1024 * 1024 else { lastErr = "Could not read \(url.lastPathComponent)"; continue }
            let safe = url.lastPathComponent.replacingOccurrences(of: "[^A-Za-z0-9._-]", with: "_", options: .regularExpression)
            let path = "island/\(Int(Date().timeIntervalSince1970 * 1000))_\(safe)"
            guard var req = request("/storage/object/socialflow-media/\(path)", method: "POST", body: data) else { continue }
            let ext = url.pathExtension.lowercased()
            let isImg = ["jpg", "jpeg", "png", "gif", "webp", "heic"].contains(ext), isVid = ["mp4", "mov", "m4v", "webm"].contains(ext)
            req.setValue(isImg ? "image/\(ext == "jpg" ? "jpeg" : ext)" : (isVid ? "video/\(ext == "mov" ? "quicktime" : ext)" : "application/octet-stream"), forHTTPHeaderField: "Content-Type")
            req.setValue("true", forHTTPHeaderField: "x-upsert")
            req.timeoutInterval = 600
            group.enter()
            URLSession.shared.dataTask(with: req) { [weak self] b, resp, _ in
                guard let self = self else { group.leave(); return }
                if ((resp as? HTTPURLResponse)?.statusCode ?? 500) < 300, let b = b,
                   let j = try? JSONSerialization.jsonObject(with: b) as? [String: Any], let pub = j["publicUrl"] as? String {
                    DispatchQueue.main.async {
                        self.action(["action": "attach", "post_id": postId, "url": pub, "name": url.lastPathComponent, "type": isImg ? "image" : (isVid ? "video" : "file")]) { ok in
                            if ok { okCount += 1 } else { lastErr = self.actionMessage }
                            group.leave()
                        }
                    }
                } else { lastErr = "Upload failed for \(url.lastPathComponent)"; group.leave() }
            }.resume()
        }
        group.notify(queue: .main) { [weak self] in
            self?.uploadingTo = nil
            if okCount > 0 { self?.show(IslandAlert(icon: "arrow.up.doc.fill", text: "\(okCount) file\(okCount == 1 ? "" : "s") added to \(title)", tint: .green)) }
            if !lastErr.isEmpty { self?.show(IslandAlert(icon: "exclamationmark.triangle.fill", text: lastErr, tint: .orange)) }
        }
    }


    // MARK: Pro file commands — "put the file ahmed on the Desktop in task New Year" / "download New Year files to Downloads"
    struct PendingFileAction { let text: String; let run: () -> Void }
    @Published var pendingFile: PendingFileAction? {
        didSet { if pendingFile != nil && !expanded { tab = .pro; pinned = true; expanded = true } }   // needs your Confirm click, so it opens
    }

    func folderURL(_ hint: String) -> URL {
        let fm = FileManager.default, home = fm.homeDirectoryForCurrentUser
        let h = hint.lowercased()
        if h.contains("download") || h.contains("داونلود") || h.contains("تنزيل") { return home.appendingPathComponent("Downloads") }
        if h.contains("document") || h.contains("مستند") { return home.appendingPathComponent("Documents") }
        if h.contains("desktop") || h.contains("ديسك") || h.contains("سطح") { return home.appendingPathComponent("Desktop") }
        if !h.isEmpty {
            for base in ["Desktop", "Documents", "Downloads"] {
                let b = home.appendingPathComponent(base)
                if let items = try? fm.contentsOfDirectory(at: b, includingPropertiesForKeys: [.isDirectoryKey]),
                   let f = items.first(where: { $0.hasDirectoryPath && $0.lastPathComponent.lowercased().contains(h) }) { return f }
            }
        }
        return home.appendingPathComponent("Desktop")
    }
    func findFile(_ name: String, in folder: URL) -> URL? {
        let fm = FileManager.default, n = name.lowercased()
        let roots = [folder] + ["Desktop", "Downloads", "Documents"].map { fm.homeDirectoryForCurrentUser.appendingPathComponent($0) }
        for r in roots {
            guard let en = fm.enumerator(at: r, includingPropertiesForKeys: [.isRegularFileKey], options: [.skipsHiddenFiles, .skipsPackageDescendants]) else { continue }
            var depth = 0
            for case let u as URL in en {
                depth += 1; if depth > 4000 { break }
                if !u.hasDirectoryPath && u.lastPathComponent.lowercased().contains(n) { return u }
            }
        }
        return nil
    }
    func findTask(_ q: String, done: @escaping ([[String: Any]]) -> Void) {
        guard let req = request("/island.php", method: "POST", body: try? JSONSerialization.data(withJSONObject: ["action": "find_task", "q": q])) else { done([]); return }
        URLSession.shared.dataTask(with: req) { b, _, _ in
            var list: [[String: Any]] = []
            if let b = b, let j = try? JSONSerialization.jsonObject(with: b) as? [String: Any], let t = j["tasks"] as? [[String: Any]] { list = t }
            DispatchQueue.main.async { done(list) }
        }.resume()
    }
    func proUpload(file: String, folder: String, task: String) {
        guard let f = findFile(file, in: folderURL(folder)) else { proReply += "\n\nI couldn't find a file named “\(file)” on your Desktop, Downloads or Documents."; return }
        findTask(task) { [weak self] list in
            guard let self = self else { return }
            guard let t = list.first, let id = t["id"] as? String, let title = t["title"] as? String else { self.proReply += "\n\nI couldn't find a task called “\(task)” that you can upload to."; return }
            self.pendingFile = PendingFileAction(text: "Upload \(f.lastPathComponent) → \(title)?") { [weak self] in self?.upload([f], to: id, title: title) }
        }
    }
    func proDownload(task: String, folder: String) {
        findTask(task) { [weak self] list in
            guard let self = self else { return }
            guard let t = list.first, let title = t["title"] as? String else { self.proReply += "\n\nI couldn't find a task called “\(task)”."; return }
            let files = (t["files"] as? [[String: Any]]) ?? []
            if files.isEmpty { self.proReply += "\n\n“\(title)” has no files yet."; return }
            let dest = self.folderURL(folder)
            self.pendingFile = PendingFileAction(text: "Download \(files.count) file\(files.count == 1 ? "" : "s") from \(title) → \(dest.lastPathComponent)?") { [weak self] in
                self?.download(files, to: dest, title: title)
            }
        }
    }
    func download(_ files: [[String: Any]], to dest: URL, title: String) {
        let g = DispatchGroup(); var n = 0
        for f in files {
            guard let s = f["url"] as? String, let u = URL(string: s.hasPrefix("http") ? s : kServer + s) else { continue }
            var name = (f["name"] as? String) ?? u.lastPathComponent
            if name.isEmpty { name = u.lastPathComponent }
            g.enter()
            URLSession.shared.downloadTask(with: u) { tmp, _, _ in
                if let tmp = tmp {
                    var target = dest.appendingPathComponent(name)
                    var i = 1
                    while FileManager.default.fileExists(atPath: target.path) { target = dest.appendingPathComponent("\(i)_" + name); i += 1 }
                    if (try? FileManager.default.moveItem(at: tmp, to: target)) != nil { n += 1 }
                }
                g.leave()
            }.resume()
        }
        g.notify(queue: .main) { [weak self] in
            self?.show(IslandAlert(icon: "arrow.down.circle.fill", text: "\(n) file\(n == 1 ? "" : "s") from \(title) saved to \(dest.lastPathComponent)", tint: .green))
            NSWorkspace.shared.activateFileViewerSelecting([dest])
        }
    }


    // MARK: Top-5 actions
    @Published var busyTask: String?
    func timerToggle(_ t: IslandTask) {
        let running = data?.timer?.post_id == t.id
        busyTask = t.id
        SFEngine.shared.run(running ? "pause" : "start", t.id, key: key) { [weak self] msg in
            guard let self = self else { return }
            self.busyTask = nil
            if msg != "ok" && !msg.isEmpty && msg != "undefined" { self.show(IslandAlert(icon: "exclamationmark.triangle.fill", text: msg, tint: .orange)) }
            else { self.show(IslandAlert(icon: running ? "pause.circle.fill" : "play.circle.fill", text: (running ? "Paused: " : "Started: ") + t.title, tint: .green)) }
            DispatchQueue.main.asyncAfter(deadline: .now() + 1.5) { self.refresh() }
        }
    }
    func sendToReview(_ t: IslandTask) {
        busyTask = t.id
        SFEngine.shared.run("review", t.id, key: key) { [weak self] msg in
            guard let self = self else { return }
            self.busyTask = nil
            if msg == "ok" || msg.isEmpty || msg == "undefined" { self.show(IslandAlert(icon: "paperplane.fill", text: "Sent to review: " + t.title, tint: .green)) }
            else { self.show(IslandAlert(icon: "exclamationmark.triangle.fill", text: msg, tint: .orange)) }
            DispatchQueue.main.asyncAfter(deadline: .now() + 2) { self.refresh() }
        }
    }

    // Check in / out — the attendance endpoint applies all the rules (late, early leave, WFH)
    @Published var checkinChoice = false
    func checkin(_ mode: String) { attendance(["action": "checkin", "mode": mode]) }
    func checkout() { attendance(["action": "checkout"]) }
    private func attendance(_ body: [String: Any]) {
        guard let req = request("/attendance-checkin.php", method: "POST", body: try? JSONSerialization.data(withJSONObject: body)) else { return }
        URLSession.shared.dataTask(with: req) { [weak self] b, _, _ in
            var j: [String: Any] = [:]
            if let b = b, let x = try? JSONSerialization.jsonObject(with: b) as? [String: Any] { j = x }
            DispatchQueue.main.async {
                guard let self = self else { return }
                if (j["need_choice"] as? Bool) == true { self.checkinChoice = true; return }
                self.checkinChoice = false
                let msgs = (j["messages"] as? [String]) ?? []
                if (j["ok"] as? Bool) == true {
                    let head = (body["action"] as? String) == "checkout" ? "Checked out · \(j["check_out"] as? String ?? "")" : "Checked in · \(j["check_in"] as? String ?? "")"
                    self.show(IslandAlert(icon: "clock.badge.checkmark.fill", text: ([head] + msgs).joined(separator: " — "), tint: .green))
                    if !msgs.isEmpty { self.notify(head, msgs.joined(separator: "\n")) }
                } else {
                    self.show(IslandAlert(icon: "exclamationmark.triangle.fill", text: (j["error"] as? String) ?? (msgs.first ?? "Could not record attendance"), tint: .orange))
                }
                self.refresh()
            }
        }.resume()
    }

    // ⌥Space command bar: search tasks / clients / leads, or ask Pro
    @Published var searchText = ""
    @Published var searchResults: [[String: String]] = []
    private var searchWork: DispatchWorkItem?
    func search(_ q: String) {
        searchWork?.cancel()
        let w = DispatchWorkItem { [weak self] in
            guard let self = self, q.count >= 2 else { self?.searchResults = []; return }
            guard let req = self.request("/island.php", method: "POST", body: try? JSONSerialization.data(withJSONObject: ["action": "search", "q": q])) else { return }
            URLSession.shared.dataTask(with: req) { b, _, _ in
                var out: [[String: String]] = []
                if let b = b, let j = try? JSONSerialization.jsonObject(with: b) as? [String: Any], let r = j["results"] as? [[String: Any]] {
                    out = r.map { ["kind": $0["kind"] as? String ?? "", "id": $0["id"] as? String ?? "", "title": $0["title"] as? String ?? "", "sub": $0["sub"] as? String ?? ""] }
                }
                DispatchQueue.main.async { if self.searchText == q { self.searchResults = out } }
            }.resume()
        }
        searchWork = w
        DispatchQueue.main.asyncAfter(deadline: .now() + 0.25, execute: w)
    }
    func openResult(_ r: [String: String]) {
        let id = r["id"] ?? ""
        switch r["kind"] {
        case "task": openCard(id)
        case "client": NSWorkspace.shared.open(URL(string: kServer + "/?page=clients&client=" + id)!)
        default: NSWorkspace.shared.open(URL(string: kServer + "/?page=leads&lead=" + id)!)
        }
    }

    // Auto-update: compare the published build with this app; one click installs it
    @Published var updateAvailable = false
    func checkForUpdate() {
        guard let u = URL(string: kServer + "/downloads/SocialFlowIsland.zip") else { return }
        var r = URLRequest(url: u); r.httpMethod = "HEAD"; r.cachePolicy = .reloadIgnoringLocalCacheData
        URLSession.shared.dataTask(with: r) { [weak self] _, resp, _ in
            guard let h = resp as? HTTPURLResponse, let lm = h.value(forHTTPHeaderField: "Last-Modified") else { return }
            let f = DateFormatter(); f.locale = Locale(identifier: "en_US_POSIX"); f.dateFormat = "EEE, dd MMM yyyy HH:mm:ss zzz"
            guard let remote = f.date(from: lm) else { return }
            let exe = Bundle.main.executableURL ?? Bundle.main.bundleURL
            let mine = (try? FileManager.default.attributesOfItem(atPath: exe.path)[.modificationDate] as? Date) ?? Date()
            DispatchQueue.main.async { self?.updateAvailable = remote.timeIntervalSince(mine) > 600 }
        }.resume()
    }
    func installUpdate() {
        let p = Process()
        p.executableURL = URL(fileURLWithPath: "/bin/bash")
        p.arguments = ["-c", "curl -fsSL '\(kServer)/downloads/install-island.sh' | bash"]
        try? p.run()
    }

    // Task card
    @Published var card: TaskCard?
    @Published var commentText = ""
    var cardBackTab: IslandTab = .tasks
    func openCard(_ id: String) {
        if tab != .task { cardBackTab = tab }
        if card?.id != id { card = nil }
        tab = .task; pinned = true
        guard let req = request("/island.php", method: "POST", body: try? JSONSerialization.data(withJSONObject: ["action": "task_detail", "id": id])) else { return }
        URLSession.shared.dataTask(with: req) { [weak self] b, resp, _ in
            struct Wrap: Codable { let task: TaskCard }
            let ok = ((resp as? HTTPURLResponse)?.statusCode ?? 500) < 300
            let w = b.flatMap { try? JSONDecoder().decode(Wrap.self, from: $0) }
            DispatchQueue.main.async {
                guard let self = self else { return }
                if ok, let w = w { self.card = w.task } else { self.show(IslandAlert(icon: "exclamationmark.triangle.fill", text: "Couldn't open this task", tint: .orange)); self.tab = self.cardBackTab }
            }
        }.resume()
    }
    func sendComment() {
        let text = commentText.trimmingCharacters(in: .whitespacesAndNewlines)
        guard !text.isEmpty, let id = card?.id else { return }
        commentText = ""
        action(["action": "add_comment", "id": id, "text": text]) { [weak self] ok in if ok { self?.openCard(id) } }
    }
    func timerToggleId(_ id: String, _ title: String) {
        let t = IslandTask(id: id, title: title, client: "", stage: "", due_date: "", due_time: "", overdue: false, today: false, stage_key: nil)
        timerToggle(t)
    }
    func sendToReviewId(_ id: String, _ title: String) {
        let t = IslandTask(id: id, title: title, client: "", stage: "", due_date: "", due_time: "", overdue: false, today: false, stage_key: nil)
        sendToReview(t)
        DispatchQueue.main.asyncAfter(deadline: .now() + 4) { [weak self] in self?.openCard(id) }
    }

    // Quick-add form
    @Published var addKind: AddKind = .task
    @Published var fTitle = ""
    @Published var fClient = ""
    @Published var fDate = Date()
    @Published var fCompany = ""
    @Published var fPhone = ""
    @Published var fNotes = ""
    @Published var fAmount = ""
    @Published var fCategory = ""
    @Published var fMoneyIn = false
    @Published var fBrief = ""
    @Published var fFiles: [URL] = []
    func pickFiles() {
        let p = NSOpenPanel(); p.allowsMultipleSelection = true; p.canChooseDirectories = false; p.title = "Attach files to the task"
        NSApp.activate(ignoringOtherApps: true)
        if p.runModal() == .OK { fFiles.append(contentsOf: p.urls.filter { u in !fFiles.contains(u) }) }
    }
    func submitAdd() {
        var body: [String: Any] = [:]
        switch addKind {
        case .task:
            let d = DateFormatter(); d.dateFormat = "yyyy-MM-dd"; let t = DateFormatter(); t.dateFormat = "HH:mm"
            if fBrief.trimmingCharacters(in: .whitespacesAndNewlines).isEmpty { actionMessage = "Add a brief for the task"; return }
            body = ["action": "add_task", "title": fTitle, "description": fBrief, "client_id": fClient, "due_date": d.string(from: fDate), "due_time": t.string(from: fDate)]
        case .lead:
            body = ["action": "add_lead", "name": fTitle, "company": fCompany, "phone": fPhone, "notes": fNotes]
        case .transaction:
            body = ["action": "add_transaction", "type": fMoneyIn ? "in" : "out", "amount": Double(fAmount.replacingOccurrences(of: ",", with: "")) ?? 0, "category": fCategory.isEmpty ? "other" : fCategory, "description": fNotes]
        }
        let kind = addKind, files = fFiles, title = fTitle
        actionJSON(body) { [weak self] ok, json in
            guard let self = self, ok else { return }
            self.show(IslandAlert(icon: "checkmark.circle.fill", text: "\(kind.title) saved to SocialFlow", tint: .green))
            if kind == .task, !files.isEmpty, let id = json["id"] as? String { self.upload(files, to: id, title: title) }
            self.fTitle = ""; self.fCompany = ""; self.fPhone = ""; self.fNotes = ""; self.fAmount = ""; self.fCategory = ""; self.fBrief = ""; self.fFiles = []
        }
    }

    // Native macOS notifications
    func notify(_ title: String, _ body: String) {
        let c = UNMutableNotificationContent(); c.title = title; c.body = body; c.sound = .default
        // SocialFlow logo as the notification picture (the system moves the file, so hand it a copy)
        if let logo = Bundle.main.url(forResource: "sf-logo", withExtension: "png") {
            let tmp = FileManager.default.temporaryDirectory.appendingPathComponent("sf-logo-\(UUID().uuidString).png")
            if (try? FileManager.default.copyItem(at: logo, to: tmp)) != nil, let att = try? UNNotificationAttachment(identifier: "logo", url: tmp) { c.attachments = [att] }
        }
        UNUserNotificationCenter.current().add(UNNotificationRequest(identifier: UUID().uuidString, content: c, trigger: nil))
    }

    // "Hi Pro, play something calm" → Pro answers with PLAY: <words>; we start it in Music / Spotify
    func playMusic(_ q: String) {
        let query = q.replacingOccurrences(of: "\"", with: "")
        DispatchQueue.global().async {
            let musicScript = """
            tell application "Music"
                set q to "\(query)"
                set pl to (every user playlist whose name contains q)
                if (count of pl) > 0 then
                    play item 1 of pl
                    return "ok"
                end if
                set tr to (every track of library playlist 1 whose name contains q or artist contains q or genre contains q or album contains q)
                if (count of tr) > 0 then
                    play item 1 of tr
                    return "ok"
                end if
                return "none"
            end tell
            """
            var err: NSDictionary?
            let r = NSAppleScript(source: musicScript)?.executeAndReturnError(&err).stringValue ?? "none"
            if r != "ok" {
                if !NSRunningApplication.runningApplications(withBundleIdentifier: "com.spotify.client").isEmpty || FileManager.default.fileExists(atPath: "/Applications/Spotify.app") {
                    let enc = query.addingPercentEncoding(withAllowedCharacters: .urlPathAllowed) ?? query
                    DispatchQueue.main.async { if let u = URL(string: "spotify:search:" + enc) { NSWorkspace.shared.open(u) } }
                } else {
                    _ = NSAppleScript(source: "tell application \"Music\" to set shuffle enabled to true\ntell application \"Music\" to play library playlist 1")?.executeAndReturnError(&err)
                }
            }
            DispatchQueue.main.asyncAfter(deadline: .now() + 1.5) { self.readMusic() }
        }
    }

    // Recent Pro chats (the same saved conversations as Pro in SocialFlow)
    @Published var proChats: [[String: String]] = []
    @Published var islandChatsOnly = true { didSet { loadChats() } }     // the list shows chats made in this app, or all your Pro chats
    @Published var proChatId: String?
    @Published var proMessages: [[String: String]] = []
    func loadChats() {
        let mine: Bool = islandChatsOnly
        actionJSON(["action": "pro_chats", "island": mine]) { [weak self] ok, j in
            guard ok, self?.islandChatsOnly == mine else { return }
            self?.proChats = ((j["chats"] as? [[String: Any]]) ?? []).map { ["id": $0["id"] as? String ?? "", "title": $0["title"] as? String ?? "", "updated": $0["updated"] as? String ?? "", "preview": $0["preview"] as? String ?? ""] }
        }
    }
    func openChat(_ id: String) {
        SFEngine.shared.openChat(id)
        proChatId = id; proReply = ""
        actionJSON(["action": "pro_chat", "id": id]) { [weak self] _, j in
            guard let self = self else { return }
            let msgs = ((j["messages"] as? [[String: Any]]) ?? []).map { ["role": $0["role"] as? String ?? "user", "content": $0["content"] as? String ?? ""] }
            self.proMessages = msgs
            self.proHistory = msgs.suffix(12).map { ["role": $0["role"] ?? "user", "content": $0["content"] ?? ""] }
            // the API needs the history to start with the user
            while let f = self.proHistory.first, f["role"] != "user" { self.proHistory.removeFirst() }
        }
    }
    /// The "Island" chat the island always talks in: shown when nothing else is open.
    func showIslandChat() {
        guard proChatId == nil, proMessages.isEmpty else { return }
        actionJSON(["action": "island_chat"]) { [weak self] ok, j in
            guard let self = self, ok, let id = j["id"] as? String, self.proChatId == nil else { return }
            self.proChatId = id
            self.actionJSON(["action": "pro_chat", "id": id]) { [weak self] _, j in
                guard let self = self, self.proChatId == id, self.proMessages.isEmpty else { return }
                self.proMessages = ((j["messages"] as? [[String: Any]]) ?? []).map { ["role": $0["role"] as? String ?? "user", "content": $0["content"] as? String ?? ""] }
            }
        }
    }
    /// Only when you ask for it ("start new session", or the New chat button). The old chat stays in the list.
    func newChat(done: ((Bool) -> Void)? = nil) {
        actionJSON(["action": "island_chat", "fresh": true]) { [weak self] ok, j in
            guard let self = self else { return }
            guard ok, let id = j["id"] as? String else { done?(false); return }
            SFEngine.shared.openChat(id)
            self.proChatId = id; self.proMessages = []; self.proHistory = []; self.proReply = ""
            self.loadChats()
            done?(true)
        }
    }
    func saveExchange(_ q: String, _ a: String) {
        var body: [String: Any] = ["action": "pro_save", "messages": [["role": "user", "content": q], ["role": "assistant", "content": a]]]
        if let id = proChatId { body["id"] = id }
        actionJSON(body) { [weak self] ok, j in
            if ok, let id = j["id"] as? String { self?.proChatId = id; self?.loadChats() }
        }
    }

    func closeAll() {
        pinned = false; pendingFile = nil; filesWaiting = []; actionMessage = ""; proReply = ""; proInput = ""; voiceState = ""
        onCloseVoice?()
        if tab == .add || tab == .pro { tab = .home }
        expanded = false
    }
    func closePro() { pinned = false; proReply = ""; proHistory = []; onCloseVoice?() }
    var onProReply: ((String, String) -> Void)?   // answer, voice name
    var lastQuestion = ""
    var onCloseVoice: (() -> Void)?
    @Published var voiceOn = UserDefaults.standard.object(forKey: "sf_island_voice") as? Bool ?? false
    @Published var voiceArabic = UserDefaults.standard.object(forKey: "sf_island_voice_ar") as? Bool ?? true
    @Published var voiceState = ""   // "", "listening", "thinking", "speaking"
}

func hms(_ s: Int) -> String { let h = s / 3600, m = (s % 3600) / 60, x = s % 60; return h > 0 ? String(format: "%d:%02d:%02d", h, m, x) : String(format: "%02d:%02d", m, x) }
func money(_ v: Double) -> String { v >= 1_000_000 ? String(format: "%.1fM", v / 1_000_000) : (v >= 1000 ? String(format: "%.0fK", v / 1000) : String(format: "%.0f", v)) }
func hm(_ s: Int) -> String { let h = s / 3600, m = (s % 3600) / 60; return h > 0 ? "\(h)h \(m)m" : "\(m)m" }
func left(_ t: TimeInterval) -> String { let m = Int(t) / 60; return m >= 60 ? "\(m / 60)h \(m % 60)m" : "\(m)m" }
func ampm(_ hhmm: String) -> String {
    let p = hhmm.split(separator: ":"); guard p.count == 2, var h = Int(p[0]) else { return hhmm }
    let suf = h >= 12 ? "PM" : "AM"; h = h % 12 == 0 ? 12 : h % 12; return "\(h):\(p[1]) \(suf)"
}

// MARK: - Shapes & building blocks

struct NotchShape: Shape {
    var radius: CGFloat
    var animatableData: CGFloat { get { radius } set { radius = newValue } }
    func path(in r: CGRect) -> Path {
        var p = Path(); let c = min(radius, r.height / 2, r.width / 2)
        p.move(to: CGPoint(x: r.minX, y: r.minY)); p.addLine(to: CGPoint(x: r.maxX, y: r.minY))
        p.addLine(to: CGPoint(x: r.maxX, y: r.maxY - c))
        p.addQuadCurve(to: CGPoint(x: r.maxX - c, y: r.maxY), control: CGPoint(x: r.maxX, y: r.maxY))
        p.addLine(to: CGPoint(x: r.minX + c, y: r.maxY))
        p.addQuadCurve(to: CGPoint(x: r.minX, y: r.maxY - c), control: CGPoint(x: r.minX, y: r.maxY))
        p.closeSubpath(); return p
    }
}

struct Card<Content: View>: View {
    let kind: WidgetKind
    let accent: Color
    var trailing: String = ""
    @ViewBuilder var content: () -> Content
    var body: some View {
        VStack(alignment: .leading, spacing: 8) {
            HStack(spacing: 6) {
                Image(systemName: kind.icon).font(.system(size: 10, weight: .bold)).foregroundColor(kind.color)
                Text(kind.title.uppercased()).font(.system(size: 9, weight: .heavy)).kerning(0.8).foregroundColor(.white.opacity(0.5))
                Spacer()
                if !trailing.isEmpty { Text(trailing).font(.system(size: 9, weight: .bold)).foregroundColor(.white.opacity(0.5)) }
            }
            content()
        }
        .padding(12)
        .frame(maxWidth: .infinity, alignment: .topLeading)
        .background(RoundedRectangle(cornerRadius: 16, style: .continuous)
            .fill(LinearGradient(colors: [kind.color.opacity(0.16), Color.white.opacity(0.04)], startPoint: .topLeading, endPoint: .bottomTrailing)))
        .overlay(RoundedRectangle(cornerRadius: 16, style: .continuous).stroke(kind.color.opacity(0.16), lineWidth: 1))
    }
}

struct SizeKey: PreferenceKey {
    static var defaultValue: CGSize = .zero
    static func reduce(value: inout CGSize, nextValue: () -> CGSize) { value = nextValue() }
}

// MARK: - Island view

struct IslandView: View {
    @ObservedObject var m: IslandModel
    @ViewBuilder func islandBackground(_ r: CGFloat) -> some View {
        if m.glass {
            NotchShape(radius: r).fill(.ultraThinMaterial).environment(\.colorScheme, .dark)
                .overlay(NotchShape(radius: r).fill(Color.black.opacity(0.18)))
                .overlay(NotchShape(radius: r).stroke(LinearGradient(colors: [Color.white.opacity(0.35), Color.white.opacity(0.05)], startPoint: .top, endPoint: .bottom), lineWidth: 1))
        } else {
            NotchShape(radius: r).fill(Color.black)
        }
    }
    // One shape that morphs (like Apple's Dynamic Island): its size and corners spring between the notch
    // and the open island, while the content fades/shrinks a moment before it closes and after it opens.
    var liveWide: Bool { m.alert != nil || ["listening", "thinking", "speaking"].contains(m.voiceState) }
    var islandW: CGFloat { m.expanded ? kWide : (liveWide ? 460 : kCollapsed.width) }
    var islandH: CGFloat { m.expanded ? max(m.contentSize.height, 120) : kCollapsed.height }
    var morph: Animation { .spring(response: 0.48, dampingFraction: 0.8, blendDuration: 0.1) }
    var body: some View {
        VStack(spacing: 8) {
            ZStack(alignment: .top) {
                Group {
                    if m.expanded { islandBackground(32) } else { NotchShape(radius: 16).fill(Color.black) }
                }
                .frame(width: islandW, height: islandH)
                .shadow(color: .black.opacity(m.expanded ? 0.45 : 0), radius: 24, y: 10)
                if m.expanded {
                    expandedView
                        .transition(.asymmetric(
                            insertion: .opacity.combined(with: .scale(scale: 0.9, anchor: .top)).animation(.spring(response: 0.42, dampingFraction: 0.82).delay(0.07)),
                            removal: .opacity.combined(with: .scale(scale: 0.92, anchor: .top)).animation(.easeIn(duration: 0.14))))
                } else {
                    collapsedView
                        .transition(.asymmetric(insertion: .opacity.animation(.easeOut(duration: 0.22).delay(0.16)), removal: .opacity.animation(.easeIn(duration: 0.08))))
                }
            }
            .frame(width: islandW, height: islandH, alignment: .top)
            .clipShape(NotchShape(radius: m.expanded ? 32 : 16))
            if m.expanded {
                tabBar.transition(.asymmetric(
                    insertion: .opacity.combined(with: .offset(y: -14)).animation(.spring(response: 0.42, dampingFraction: 0.8).delay(0.1)),
                    removal: .opacity.combined(with: .offset(y: -18)).animation(.easeIn(duration: 0.12))))
            }
            Spacer(minLength: 0)
        }
        .frame(width: kPanelSize.width, height: kPanelSize.height, alignment: .top)
        .foregroundColor(.white)
        .modifier(LightTheme(on: m.light && !m.glass))
        .animation(morph, value: m.expanded)
        .animation(morph, value: liveWide)
        .animation(.spring(response: 0.4, dampingFraction: 0.85), value: m.contentSize)
    }

    var clock: String { let f = DateFormatter(); f.dateFormat = "h:mm"; return f.string(from: m.now) }
    var dateLine: String { let f = DateFormatter(); f.dateFormat = "EEEE, d MMMM"; return f.string(from: m.now) }

    // MARK: Collapsed (a live activity on both sides of the notch)
    @ViewBuilder var peekLeft: some View {
        if (m.peek == .auto || m.peek == .timer), let s = m.timerSeconds {
            HStack(spacing: 6) {
                Circle().fill(Color.green).frame(width: 7, height: 7).shadow(color: .green, radius: 4)
                Text(hms(s)).font(.system(size: 12, weight: .bold, design: .rounded)).monospacedDigit()
            }
        } else if (m.peek == .auto || m.peek == .music) && m.music.playing {
            HStack(spacing: 6) {
                Image(systemName: "waveform").font(.system(size: 11, weight: .bold)).foregroundColor(.green)
                Text(m.music.title).font(.system(size: 11, weight: .semibold)).lineLimit(1).frame(maxWidth: 90, alignment: .leading)
            }
        } else {
            Text(clock).font(.system(size: 12, weight: .bold, design: .rounded)).monospacedDigit()
        }
    }
    @ViewBuilder var peekRight: some View {
        if m.peek != .music, let np = m.nextPrayer {
            HStack(spacing: 5) {
                Image(systemName: "moon.stars.fill").font(.system(size: 9)).foregroundColor(m.accent)
                Text("\(np.0.name) \(left(np.1))").font(.system(size: 11, weight: .semibold)).monospacedDigit()
            }
        } else if let u = m.data?.unread, u > 0 {
            HStack(spacing: 4) {
                Image(systemName: "bell.fill").font(.system(size: 9))
                Text("\(u)").font(.system(size: 11, weight: .bold))
            }.foregroundColor(m.accent)
        }
    }
    @ViewBuilder var collapsedView: some View {
        if ["listening", "thinking", "speaking"].contains(m.voiceState) {
            // words on the left and a sign on the right, so nothing hides behind the camera notch
            HStack(spacing: 6) {
                Image(systemName: "sparkles").font(.system(size: 10, weight: .bold)).foregroundColor(WidgetKind.pro.color)
                Text(m.voiceState == "listening" ? "Listening…" : (m.voiceState == "thinking" ? "Thinking…" : "Answering…"))
                    .font(.system(size: 12, weight: .semibold)).lineLimit(1)
                Spacer(minLength: 0)
                Image(systemName: m.voiceState == "speaking" ? "speaker.wave.2.fill" : (m.voiceState == "thinking" ? "ellipsis" : "waveform"))
                    .font(.system(size: 12, weight: .bold)).foregroundColor(m.voiceState == "listening" ? Color.green : WidgetKind.pro.color)
                stopButton
            }
            .padding(.leading, 16).padding(.trailing, 10).frame(width: 460, height: kCollapsed.height)
        } else if let a = m.alert {
            HStack(spacing: 8) {
                Image(systemName: a.icon).font(.system(size: 11, weight: .bold)).foregroundColor(a.tint)
                Text(a.text).font(.system(size: 12, weight: .semibold)).lineLimit(1)
                Spacer(minLength: 0)
            }
            .padding(.horizontal, 16).frame(width: 460, height: kCollapsed.height)
        } else {
            HStack(spacing: 0) {
                peekLeft
                Spacer(minLength: kCollapsed.width - 2 * kWing + 8)
                peekRight
            }
            .padding(.horizontal, 16).frame(width: kCollapsed.width, height: kCollapsed.height)
        }
    }

    // MARK: Expanded
    var cardKinds: [WidgetKind] { m.widgets.filter { $0.on && $0.kind != .pro && $0.kind != .timeline && $0.kind != .add && hasContent($0.kind) }.map { $0.kind } }

    var tabs: [IslandTab] {
        IslandTab.allCases.filter { t in
            switch t {
            case .music: return m.isOn(.music)
            case .prayer: return m.isOn(.prayers)
            case .pro: return m.isOn(.pro)
            case .tasks: return m.isOn(.tasks)
            case .approvals: return !(m.data?.approvals ?? []).isEmpty
            case .finance: return m.data?.finance != nil
            case .add, .search, .task: return false
            default: return true
            }
        }
    }
    // The tab pill follows the island's theme (glass → frosted, dark → black; light is flipped with the island)
    @ViewBuilder var tabBarBackground: some View {
        if m.glass {
            Capsule().fill(.ultraThinMaterial).environment(\.colorScheme, .dark)
                .overlay(Capsule().fill(Color.black.opacity(0.18)))
                .overlay(Capsule().stroke(LinearGradient(colors: [Color.white.opacity(0.35), Color.white.opacity(0.05)], startPoint: .top, endPoint: .bottom), lineWidth: 1))
        } else {
            Capsule().fill(Color.black).overlay(Capsule().stroke(Color.white.opacity(0.08), lineWidth: 1))
        }
    }
    var tabBar: some View {
        HStack(spacing: 4) {
            ForEach(tabs) { t in
                Button { withAnimation(.easeInOut(duration: 0.2)) { m.tab = t } } label: {
                    Image(systemName: t.icon).font(.system(size: 12, weight: .semibold))
                        .frame(width: 36, height: 28)
                        .background(Circle().fill(m.tab == t ? Color.white.opacity(0.18) : Color.clear))
                        .foregroundColor(m.tab == t ? .white : .white.opacity(0.55))
                        .contentShape(Rectangle())
                        .help(t.label)
                }.buttonStyle(.plain)
            }
        }
        .padding(.horizontal, 8).padding(.vertical, 4)
        .background(tabBarBackground.shadow(color: .black.opacity(0.35), radius: 10, y: 4))
    }
    @ViewBuilder var page: some View {
        switch m.tab {
        case .home:
            VStack(spacing: 10) {
                HStack(alignment: .top, spacing: 10) {
                    clockCard.frame(width: 190)
                    ForEach(Array(cardKinds.prefix(5))) { k in
                        mini(k).frame(maxWidth: .infinity)   // all cards the same width
                    }
                }
                .frame(height: 150)
                if m.isOn(.pro) { homeProShortcut }
            }
        case .tasks:
            HStack(alignment: .top, spacing: 10) {
                tasksCard
                VStack(spacing: 10) {
                    if hasContent(.goingLive) { goingLiveCard }
                    if hasContent(.leads) { leadsCard }
                    if hasContent(.notifications) { notificationsCard }
                }.frame(width: 230)
            }
        case .prayer:
            VStack(spacing: 10) { prayersCard; dhikrCard }
        case .music:
            musicCard
        case .timeline:
            timelineCard
        case .finance:
            financeTab
        case .search:
            searchTab
        case .task:
            taskCardTab
        case .approvals:
            approvalsCard
        case .add:
            addCard
        case .focus:
            focusCard
        case .pro:
            proTab
        }
    }

    @ViewBuilder var clockFace: some View {
        let c = Calendar.current
        let hh = String(format: "%02d", { let h = c.component(.hour, from: m.now) % 12; return h == 0 ? 12 : h }())
        let mm = String(format: "%02d", c.component(.minute, from: m.now))
        let sec = c.component(.second, from: m.now)
        switch m.clockStyle {
        case .big:
            Text(clock).font(.system(size: 40, weight: .bold, design: .rounded)).monospacedDigit().minimumScaleFactor(0.7).lineLimit(1)
            Text(dateLine).font(.system(size: 11, weight: .medium)).foregroundColor(.white.opacity(0.55)).lineLimit(1)
        case .stacked:
            VStack(alignment: .leading, spacing: -6) {
                Text(hh).font(.system(size: 36, weight: .heavy, design: .rounded)).monospacedDigit()
                Text(mm).font(.system(size: 36, weight: .heavy, design: .rounded)).monospacedDigit().foregroundColor(Color(red: 0.55, green: 0.5, blue: 1))
            }
            Text(dateLine).font(.system(size: 10)).foregroundColor(.white.opacity(0.55)).lineLimit(1)
        case .analog, .minimalAnalog:
            HStack(spacing: 10) {
                AnalogClock(date: m.now, minimal: m.clockStyle == .minimalAnalog, tint: m.accent).frame(width: 74, height: 74)
                VStack(alignment: .leading, spacing: 2) {
                    Text(clock).font(.system(size: 15, weight: .bold, design: .rounded)).monospacedDigit()
                    Text(dateLine.components(separatedBy: ",").first ?? "").font(.system(size: 10)).foregroundColor(.white.opacity(0.55))
                }
            }
        case .secondsRing:
            ZStack {
                Circle().stroke(Color.white.opacity(0.08), lineWidth: 5)
                Circle().trim(from: 0, to: CGFloat(sec) / 60).stroke(AngularGradient(colors: [Color(red: 0.36, green: 0.3, blue: 0.95), m.accent], center: .center), style: StrokeStyle(lineWidth: 5, lineCap: .round))
                    .rotationEffect(.degrees(-90)).animation(.linear(duration: 1), value: sec)
                Text(clock).font(.system(size: 20, weight: .bold, design: .rounded)).monospacedDigit()
            }.frame(width: 84, height: 84)
        case .dayRing:
            let mins = Double(c.component(.hour, from: m.now) * 60 + c.component(.minute, from: m.now))
            let p = min(max((mins - 540) / 600, 0), 1)
            HStack(spacing: 10) {
                ZStack {
                    Circle().stroke(Color.white.opacity(0.08), lineWidth: 7)
                    Circle().trim(from: 0, to: p * m.grow).stroke(AngularGradient(colors: [WidgetKind.prayers.color, WidgetKind.week.color, m.accent], center: .center), style: StrokeStyle(lineWidth: 7, lineCap: .round))
                        .rotationEffect(.degrees(-90))
                    Text("\(Int(p * 100))%").font(.system(size: 13, weight: .heavy, design: .rounded))
                }.frame(width: 64, height: 64)
                VStack(alignment: .leading, spacing: 2) {
                    Text(clock).font(.system(size: 20, weight: .bold, design: .rounded)).monospacedDigit()
                    Text("of the workday").font(.system(size: 9)).foregroundColor(.white.opacity(0.55))
                }
            }
        case .orbit:
            ZStack {
                ForEach(0..<3, id: \.self) { i in
                    Circle().fill([m.accent, WidgetKind.tasks.color, WidgetKind.prayers.color][i]).frame(width: 7, height: 7)
                        .offset(y: -38 + CGFloat(i) * 7)
                        .rotationEffect(.degrees(Double(sec) * 6 * Double(i + 1)))
                        .animation(.linear(duration: 1), value: sec)
                }
                Circle().stroke(Color.white.opacity(0.07), lineWidth: 1).frame(width: 76, height: 76)
                Text(clock).font(.system(size: 19, weight: .bold, design: .rounded)).monospacedDigit()
            }.frame(width: 86, height: 86)
        case .flip:
            HStack(spacing: 4) {
                FlipDigit(text: hh)
                Text(":").font(.system(size: 22, weight: .heavy)).opacity(sec % 2 == 0 ? 1 : 0.25).animation(.easeInOut(duration: 0.4), value: sec)
                FlipDigit(text: mm)
            }
            .animation(.spring(response: 0.45, dampingFraction: 0.8), value: mm)
            Text(dateLine).font(.system(size: 10)).foregroundColor(.white.opacity(0.55)).lineLimit(1)
        case .words:
            Text(timeInWords(m.now)).font(.system(size: 19, weight: .bold, design: .serif)).lineLimit(3).minimumScaleFactor(0.7)
            Text(dateLine).font(.system(size: 10)).foregroundColor(.white.opacity(0.55)).lineLimit(1)
        case .hijri:
            Text(clock).font(.system(size: 32, weight: .bold, design: .rounded)).monospacedDigit()
            Text(hijriLine(m.now)).font(.system(size: 13, weight: .bold)).foregroundColor(WidgetKind.prayers.color).lineLimit(1).minimumScaleFactor(0.7)
            Text(dateLine).font(.system(size: 10)).foregroundColor(.white.opacity(0.55)).lineLimit(1)
        case .neon:
            Text(clock).font(.system(size: 38, weight: .heavy, design: .monospaced))
                .foregroundColor(Color(red: 0.45, green: 0.95, blue: 1))
                .shadow(color: Color(red: 0.2, green: 0.9, blue: 1).opacity(sec % 2 == 0 ? 0.9 : 0.4), radius: 8)
                .animation(.easeInOut(duration: 1), value: sec)
            Text(dateLine).font(.system(size: 10)).foregroundColor(.white.opacity(0.55)).lineLimit(1)
        }
    }
    // Slowly drifting gradient (one turn a minute) so the card feels alive
    var clockBackground: some View {
        let t = Double(Calendar.current.component(.second, from: m.now)) / 60
        let a = UnitPoint(x: 0.5 + 0.5 * cos(t * 2 * .pi), y: 0.5 + 0.5 * sin(t * 2 * .pi))
        let b = UnitPoint(x: 1 - a.x, y: 1 - a.y)
        return RoundedRectangle(cornerRadius: 16, style: .continuous)
            .fill(LinearGradient(colors: [Color(red: 0.36, green: 0.30, blue: 0.95).opacity(0.6), m.accent.opacity(0.35), Color.black.opacity(0.2)], startPoint: a, endPoint: b))
            .overlay(RoundedRectangle(cornerRadius: 16, style: .continuous).stroke(LinearGradient(colors: [Color.white.opacity(0.25), Color.clear], startPoint: a, endPoint: b), lineWidth: 1))
            .animation(.linear(duration: 1), value: t)
    }
    var clockCard: some View {
        VStack(alignment: .leading, spacing: 2) {
            clockFace
            Spacer(minLength: 0)
            if let s = m.timerSeconds {
                HStack(spacing: 5) {
                    Circle().fill(Color.green).frame(width: 7, height: 7)
                    Text(hms(s)).font(.system(size: 13, weight: .bold, design: .rounded)).monospacedDigit().foregroundColor(.green)
                }
            } else if let d = m.data {
                Text("Tracked \(hm(d.tracked_today))").font(.system(size: 11, weight: .semibold)).foregroundColor(.white.opacity(0.6))
            }
        }
        .padding(12)
        .frame(maxWidth: .infinity, maxHeight: .infinity, alignment: .topLeading)
        .background(clockBackground)
        .modifier(HoverLift())
        .contentShape(Rectangle())
        .onTapGesture {
            let all = ClockStyle.allCases
            let i = all.firstIndex(of: m.clockStyle) ?? 0
            withAnimation(.spring(response: 0.4, dampingFraction: 0.8)) { m.clockStyle = all[(i + 1) % all.count] }
            m.saveSettings()
        }
        .help("Click to change the clock style")
    }

    // Compact cards for the Home row (fixed height, side by side)
    func miniBox<C: View>(_ k: WidgetKind, _ tab: IslandTab, trailing: String = "", @ViewBuilder _ c: () -> C) -> some View {
        VStack(alignment: .leading, spacing: 6) {
            HStack(spacing: 5) {
                Image(systemName: k.icon).font(.system(size: 9, weight: .bold)).foregroundColor(k.color)
                Text(k.title.uppercased()).font(.system(size: 9, weight: .heavy)).kerning(0.6).foregroundColor(.white.opacity(0.5)).lineLimit(1)
                Spacer(minLength: 4)
                if !trailing.isEmpty { Text(trailing).font(.system(size: 8, weight: .bold)).foregroundColor(.white.opacity(0.45)).lineLimit(1) }
            }
            c()
            Spacer(minLength: 0)
        }
        .padding(11)
        .frame(maxWidth: .infinity, maxHeight: .infinity, alignment: .topLeading)
        .background(RoundedRectangle(cornerRadius: 16, style: .continuous)
            .fill(LinearGradient(colors: [k.color.opacity(0.20), Color.white.opacity(0.04)], startPoint: .topLeading, endPoint: .bottomTrailing)))
        .overlay(RoundedRectangle(cornerRadius: 16, style: .continuous).stroke(k.color.opacity(0.18), lineWidth: 1))
        .modifier(HoverLift())
        .contentShape(Rectangle())
        .onTapGesture { withAnimation(.easeInOut(duration: 0.2)) { m.tab = tab } }
    }
    @ViewBuilder func mini(_ k: WidgetKind) -> some View {
        switch k {
        case .prayers:
            let list = m.data?.prayers ?? []
            let done = list.filter { $0.done }.count
            let soon = (m.nextPrayer?.1 ?? 9999) < 900
            miniBox(k, .prayer, trailing: "Tasbeeh \(m.dhikrToday)/\(m.dhikrTarget)") {
                HStack(spacing: 10) {
                    Spacer().frame(width: 0)
                    ZStack {
                        Circle().stroke(Color.white.opacity(0.1), lineWidth: 5)
                        Circle().trim(from: 0, to: CGFloat(done) / 5 * m.grow).stroke(Color.green, style: StrokeStyle(lineWidth: 5, lineCap: .round)).rotationEffect(.degrees(-90))
                        Text("\(done)/5").font(.system(size: 11, weight: .bold, design: .rounded))
                    }.frame(width: 46, height: 46)
                    .scaleEffect(soon && Calendar.current.component(.second, from: m.now) % 2 == 0 ? 1.08 : 1)
                    .shadow(color: WidgetKind.prayers.color.opacity(soon ? 0.7 : 0), radius: 8)
                    .animation(.easeInOut(duration: 0.9), value: m.now)
                    if let np = m.nextPrayer {
                        VStack(alignment: .leading, spacing: 1) {
                            Text(np.0.name).font(.system(size: 14, weight: .bold))
                            Text(ampm(np.0.time)).font(.system(size: 11)).foregroundColor(.white.opacity(0.6))
                            Text("in \(left(np.1))").font(.system(size: 11, weight: .bold)).foregroundColor(WidgetKind.prayers.color)
                        }
                    }
                }
                HStack(spacing: 5) {
                    ForEach(list) { p in
                        let past = (m.prayerDate(p.time) ?? Date.distantFuture) <= m.now
                        Button { if past { m.tickPrayer(p.key) } } label: {
                            VStack(spacing: 2) {
                                Image(systemName: p.done ? "checkmark.circle.fill" : "circle").font(.system(size: 11)).foregroundColor(p.done ? .green : .white.opacity(0.5))
                                Text(p.name).font(.system(size: 9, weight: .bold)).lineLimit(1).minimumScaleFactor(0.6)
                                Text(String(ampm(p.time).dropLast(3))).font(.system(size: 9)).foregroundColor(.white.opacity(0.5)).lineLimit(1).minimumScaleFactor(0.7)
                            }
                            .frame(maxWidth: .infinity).padding(.vertical, 4)
                            .background(RoundedRectangle(cornerRadius: 8, style: .continuous).fill(m.nextPrayer?.0.key == p.key ? WidgetKind.prayers.color.opacity(0.85) : Color.white.opacity(0.06)))
                        }.buttonStyle(.plain)
                    }
                }
            }
        case .tasks:
            let all = m.data?.tasks ?? []
            let due = all.filter { $0.today || $0.overdue }
            miniBox(k, .tasks) {
                ForEach(Array((due.isEmpty ? all : due).prefix(3))) { t in
                    HStack(spacing: 6) {
                        RoundedRectangle(cornerRadius: 1).fill(t.overdue ? Color.red : WidgetKind.tasks.color).frame(width: 2, height: 14)
                            .onTapGesture { m.openCard(t.id) }
                            .opacity(t.overdue && Calendar.current.component(.second, from: m.now) % 2 == 0 ? 0.3 : 1)
                            .animation(.easeInOut(duration: 0.8), value: m.now)
                        Text(t.title).font(.system(size: 11, weight: .semibold)).lineLimit(1)
                    }
                }
                if all.isEmpty { Text("Nothing due").font(.system(size: 11)).foregroundColor(.white.opacity(0.6)) }
                if due.count > 3 { Text("+\(due.count - 3) more").font(.system(size: 9, weight: .bold)).foregroundColor(.white.opacity(0.5)) }
            }
        case .music:
            miniBox(k, .music) {
                HStack(spacing: 6) {
                    Equalizer(playing: m.music.playing, tint: k.color)
                    Text(m.music.title.isEmpty ? "Nothing playing" : m.music.title).font(.system(size: 12, weight: .semibold)).lineLimit(1)
                }
                Text(m.music.artist.isEmpty ? "Spotify · Music" : m.music.artist).font(.system(size: 10)).foregroundColor(.white.opacity(0.5)).lineLimit(1)
                HStack(spacing: 14) {
                    Button { m.musicCommand("previous track") } label: { Image(systemName: "backward.fill") }
                    Button { m.musicCommand("playpause") } label: { Image(systemName: m.music.playing ? "pause.fill" : "play.fill").font(.system(size: 14)) }
                    Button { m.musicCommand("next track") } label: { Image(systemName: "forward.fill") }
                }.buttonStyle(.plain).font(.system(size: 11)).padding(.top, 4)
            }
        case .timer:
            miniBox(k, .focus) {
                Text(hms(m.timerSeconds ?? 0)).font(.system(size: 22, weight: .bold, design: .rounded)).monospacedDigit().foregroundColor(.green)
                    .shadow(color: .green.opacity(Calendar.current.component(.second, from: m.now) % 2 == 0 ? 0.8 : 0.2), radius: 8)
                    .animation(.easeInOut(duration: 1), value: m.now)
                Text(m.data?.timer?.title ?? "").font(.system(size: 11, weight: .semibold)).lineLimit(2)
            }
        case .leads:
            miniBox(k, .tasks) {
                Text("\(Int(Double(m.data?.leads?.new ?? 0) * Double(m.grow)))").font(.system(size: 26, weight: .bold, design: .rounded)).monospacedDigit()
                Text("new · \(m.data?.leads?.today ?? 0) today").font(.system(size: 10)).foregroundColor(.white.opacity(0.5))
            }
        case .notifications:
            miniBox(k, .tasks) {
                Text("\(m.data?.unread ?? 0) unread").font(.system(size: 13, weight: .bold)).foregroundColor(m.accent)
                ForEach(Array((m.data?.notifications ?? []).prefix(2))) { n in Text(n.title).font(.system(size: 10)).lineLimit(1) }
            }
        case .attendance:
            let inT = m.data?.attendance?.check_in ?? ""
            miniBox(k, .tasks) {
                Text(inT.isEmpty ? "Not in" : ampm(inT)).font(.system(size: 18, weight: .bold, design: .rounded)).foregroundColor(inT.isEmpty ? .orange : .white)
                Text(inT.isEmpty ? "Check in on SocialFlow" : "checked in").font(.system(size: 10)).foregroundColor(.white.opacity(0.5))
            }
        case .goingLive:
            miniBox(k, .tasks) {
                ForEach(Array((m.data?.going_live ?? []).prefix(3))) { p in
                    Text("\(p.time.isEmpty ? "" : ampm(p.time) + " ")\(p.client.isEmpty ? p.title : p.client)").font(.system(size: 10, weight: .semibold)).lineLimit(1)
                }
            }
        case .finance:
            let f = m.data?.finance
            let up = (f?.received_last_month ?? 0) > 0 ? ((f?.received_month ?? 0) / (f?.received_last_month ?? 1) - 1) * 100 : 0
            miniBox(k, .finance) {
                HStack(alignment: .firstTextBaseline, spacing: 6) {
                    Text(money((f?.received_month ?? 0) * Double(m.grow))).font(.system(size: 17, weight: .bold, design: .rounded)).monospacedDigit()
                    Text("received").font(.system(size: 9)).foregroundColor(.white.opacity(0.5))
                    if up != 0 { Text("\(up > 0 ? "▲" : "▼")\(Int(abs(up)))%").font(.system(size: 9, weight: .bold)).foregroundColor(up > 0 ? .green : .red) }
                }
                Chart(f?.days ?? []) { d in
                    AreaMark(x: .value("Day", d.date), y: .value("EGP", d.amount * Double(m.grow)))
                        .foregroundStyle(LinearGradient(colors: [k.color.opacity(0.5), k.color.opacity(0.02)], startPoint: .top, endPoint: .bottom))
                        .interpolationMethod(.catmullRom)
                    LineMark(x: .value("Day", d.date), y: .value("EGP", d.amount * Double(m.grow))).foregroundStyle(k.color).interpolationMethod(.catmullRom)
                }
                .chartXAxis(.hidden).chartYAxis(.hidden).frame(height: 34)
                HStack(spacing: 8) {
                    Text("Unpaid \(money(f?.unpaid ?? 0))").font(.system(size: 9, weight: .semibold)).foregroundColor(.white.opacity(0.6))
                    if (f?.overdue_count ?? 0) > 0 { Text("\(f?.overdue_count ?? 0) overdue").font(.system(size: 9, weight: .bold)).foregroundColor(.red) }
                }
            }
        case .week:
            let w = m.data?.week ?? []
            miniBox(k, .home) {
                HStack(alignment: .firstTextBaseline, spacing: 6) {
                    Text(hm(w.reduce(0) { $0 + $1.tracked })).font(.system(size: 16, weight: .bold, design: .rounded))
                    Text("tracked · \(w.reduce(0) { $0 + $1.done }) delivered").font(.system(size: 9)).foregroundColor(.white.opacity(0.5)).lineLimit(1)
                }
                Chart(w) { d in
                    BarMark(x: .value("Day", String(d.day.prefix(2))), y: .value("Hours", Double(d.tracked) / 3600 * Double(m.grow)))
                        .foregroundStyle(LinearGradient(colors: [WidgetKind.week.color, WidgetKind.week.color.opacity(0.4)], startPoint: .top, endPoint: .bottom))
                        .cornerRadius(3)
                    LineMark(x: .value("Day", String(d.day.prefix(2))), y: .value("Prayers", Double(d.prayers) * 1.6 * Double(m.grow)))
                        .foregroundStyle(WidgetKind.prayers.color).interpolationMethod(.catmullRom)
                        .symbol(Circle()).symbolSize(12)
                }
                .chartYAxis(.hidden)
                .chartXAxis { AxisMarks { _ in AxisValueLabel().font(.system(size: 8)).foregroundStyle(Color.white.opacity(0.5)) } }
                .frame(height: 64)
            }
        case .approvals:
            let list = m.data?.approvals ?? []
            miniBox(k, .approvals) {
                Text("\(list.count) waiting").font(.system(size: 18, weight: .bold, design: .rounded)).foregroundColor(k.color)
                ForEach(Array(list.prefix(2))) { a in Text("\(a.title) · \(a.detail)").font(.system(size: 10)).lineLimit(1) }
            }
        case .pro, .timeline, .add:
            EmptyView()
        }
    }


    // MARK: Approvals

    // MARK: Finance tab (admins / accountants — the server only sends it to them)
    func finRow(_ label: String, _ amount: Double, _ color: Color, _ max: Double) -> some View {
        HStack(spacing: 8) {
            Text(label).font(.system(size: 10, weight: .semibold)).lineLimit(1).frame(width: 110, alignment: .leading)
            GeometryReader { g in
                Capsule().fill(color.opacity(0.85)).frame(width: max > 0 ? g.size.width * CGFloat(amount / max) * m.grow : 0, height: 8).frame(maxHeight: .infinity, alignment: .center)
            }.frame(height: 10)
            Text(money(amount)).font(.system(size: 10, weight: .bold)).monospacedDigit().frame(width: 52, alignment: .trailing)
        }
    }
    var financeTab: some View {
        let f = m.data?.finance
        let inM = f?.received_month ?? 0, outM = f?.expenses_month ?? 0, net = inM - outM
        let last = f?.received_last_month ?? 0
        let ch = last > 0 ? (inM / last - 1) * 100 : 0
        return VStack(spacing: 10) {
            HStack(alignment: .top, spacing: 10) {
                // headline numbers
                Card(kind: .finance, accent: m.accent, trailing: "this month") {
                    HStack(spacing: 18) {
                        VStack(alignment: .leading, spacing: 2) { Text("Money in").font(.system(size: 9)).foregroundColor(.white.opacity(0.5)); Text(money(inM * Double(m.grow))).font(.system(size: 22, weight: .bold, design: .rounded)).foregroundColor(.green) }
                        VStack(alignment: .leading, spacing: 2) { Text("Money out").font(.system(size: 9)).foregroundColor(.white.opacity(0.5)); Text(money(outM * Double(m.grow))).font(.system(size: 22, weight: .bold, design: .rounded)).foregroundColor(.red.opacity(0.9)) }
                        VStack(alignment: .leading, spacing: 2) { Text("Net").font(.system(size: 9)).foregroundColor(.white.opacity(0.5)); Text(money(net * Double(m.grow))).font(.system(size: 22, weight: .bold, design: .rounded)) }
                    }
                    HStack(spacing: 10) {
                        if ch != 0 { Text("\(ch > 0 ? "▲" : "▼") \(Int(abs(ch)))% vs last month").font(.system(size: 10, weight: .bold)).foregroundColor(ch > 0 ? .green : .red) }
                        Text("Unpaid \(money(f?.unpaid ?? 0))").font(.system(size: 10, weight: .semibold)).foregroundColor(.white.opacity(0.6))
                        if (f?.overdue_count ?? 0) > 0 { Text("\(f?.overdue_count ?? 0) overdue · \(money(f?.overdue_amount ?? 0))").font(.system(size: 10, weight: .bold)).foregroundColor(.red) }
                    }
                    let split = f?.in_split ?? []
                    let mx = split.map { $0.amount }.max() ?? 0
                    ForEach(Array(split.enumerated()), id: \.offset) { _, r in finRow(r.label, r.amount, .green, mx) }
                }
                // 6-month in/out chart
                Card(kind: .week, accent: m.accent, trailing: "6 months") {
                    Chart {
                        ForEach(Array((f?.months ?? []).enumerated()), id: \.offset) { _, mo in
                            BarMark(x: .value("Month", mo.month), y: .value("EGP", mo.in * Double(m.grow))).foregroundStyle(by: .value("Type", "In")).position(by: .value("Type", "In")).cornerRadius(3)
                            BarMark(x: .value("Month", mo.month), y: .value("EGP", mo.out * Double(m.grow))).foregroundStyle(by: .value("Type", "Out")).position(by: .value("Type", "Out")).cornerRadius(3)
                        }
                    }
                    .chartForegroundStyleScale(["In": Color.green, "Out": Color.red.opacity(0.8)])
                    .chartYAxis { AxisMarks { v in AxisValueLabel { if let d = v.as(Double.self) { Text(money(d)).font(.system(size: 8)) } } } }
                    .chartLegend(position: .top, alignment: .trailing)
                    .frame(height: 130)
                }
                // where the money went
                Card(kind: .finance, accent: m.accent, trailing: "spent by category") {
                    let cats = f?.out_by_category ?? []
                    let mx = cats.map { $0.amount }.max() ?? 0
                    if cats.isEmpty { Text("No spending this month").font(.system(size: 11)).foregroundColor(.white.opacity(0.6)) }
                    ForEach(Array(cats.enumerated()), id: \.offset) { _, r in finRow(r.label, r.amount, .orange, mx) }
                }
            }
            HStack(alignment: .top, spacing: 10) {
                Card(kind: .approvals, accent: m.accent, trailing: "overdue invoices") {
                    let od = f?.overdue ?? []
                    if od.isEmpty { Text("Nothing overdue 🎉").font(.system(size: 11)).foregroundColor(.white.opacity(0.6)) }
                    ForEach(Array(od.enumerated()), id: \.offset) { _, o in
                        HStack { Text(o.client.isEmpty ? o.number : o.client).font(.system(size: 11, weight: .semibold)).lineLimit(1); Spacer()
                            Text("\(o.days)d late").font(.system(size: 9, weight: .bold)).foregroundColor(.red); Text(money(o.amount)).font(.system(size: 11, weight: .bold)).monospacedDigit() }
                    }
                }
                Card(kind: .goingLive, accent: m.accent, trailing: "subscriptions due · 7 days") {
                    let sd = f?.subs_due ?? []
                    if sd.isEmpty { Text("No renewals this week").font(.system(size: 11)).foregroundColor(.white.opacity(0.6)) }
                    ForEach(Array(sd.enumerated()), id: \.offset) { _, x in
                        HStack { Text(x.client).font(.system(size: 11, weight: .semibold)).lineLimit(1); Text(x.service).font(.system(size: 9)).foregroundColor(.white.opacity(0.5)).lineLimit(1); Spacer()
                            Text(String(x.date.suffix(5))).font(.system(size: 9)).foregroundColor(.white.opacity(0.6)); Text(money(x.amount)).font(.system(size: 11, weight: .bold)).monospacedDigit() }
                    }
                }
                Card(kind: .finance, accent: m.accent, trailing: "latest") {
                    ForEach(Array((f?.recent ?? []).enumerated()), id: \.offset) { _, r in
                        HStack(spacing: 6) {
                            Image(systemName: r.in ? "arrow.down.left.circle.fill" : "arrow.up.right.circle.fill").font(.system(size: 11)).foregroundColor(r.in ? .green : .red)
                            Text(r.label).font(.system(size: 10, weight: .semibold)).lineLimit(1); Spacer()
                            Text(String(r.date.suffix(5))).font(.system(size: 9)).foregroundColor(.white.opacity(0.5))
                            Text((r.in ? "+" : "−") + money(r.amount)).font(.system(size: 10, weight: .bold)).monospacedDigit().foregroundColor(r.in ? .green : .white)
                        }
                    }
                }
            }
            HStack {
                Spacer()
                Button { NSWorkspace.shared.open(URL(string: kServer + "/?page=finance")!) } label: {
                    Label("Open Finance in SocialFlow", systemImage: "arrow.up.right.square").font(.system(size: 11, weight: .bold)).padding(.horizontal, 12).padding(.vertical, 6).background(Capsule().fill(Color.white.opacity(0.1)))
                }.buttonStyle(.plain)
            }
        }
    }


    // MARK: Task card (opens in the island when you click a task)
    func cardSection<C: View>(_ title: String, _ icon: String, _ color: Color, @ViewBuilder _ c: () -> C) -> some View {
        VStack(alignment: .leading, spacing: 8) {
            HStack(spacing: 6) {
                Image(systemName: icon).font(.system(size: 10, weight: .bold)).foregroundColor(color)
                Text(title.uppercased()).font(.system(size: 9, weight: .heavy)).kerning(0.8).foregroundColor(.white.opacity(0.5))
            }
            c()
        }
        .padding(12).frame(maxWidth: .infinity, alignment: .topLeading)
        .background(RoundedRectangle(cornerRadius: 16, style: .continuous).fill(LinearGradient(colors: [color.opacity(0.14), Color.white.opacity(0.04)], startPoint: .topLeading, endPoint: .bottomTrailing)))
        .overlay(RoundedRectangle(cornerRadius: 16, style: .continuous).stroke(color.opacity(0.15), lineWidth: 1))
    }
    var taskCardTab: some View {
        Group {
            if let t = m.card {
                let running = m.data?.timer?.post_id == t.id
                VStack(alignment: .leading, spacing: 10) {
                    // header
                    HStack(alignment: .center, spacing: 12) {
                        Button { withAnimation(.easeInOut(duration: 0.2)) { m.tab = m.cardBackTab } } label: {
                            Image(systemName: "chevron.left").font(.system(size: 12, weight: .bold)).frame(width: 30, height: 30).background(Circle().fill(Color.white.opacity(0.1)))
                        }.buttonStyle(.plain)
                        VStack(alignment: .leading, spacing: 3) {
                            Text(t.title).font(.system(size: 18, weight: .bold)).lineLimit(1)
                            HStack(spacing: 6) {
                                Text(t.stage.capitalized).font(.system(size: 10, weight: .bold)).padding(.horizontal, 8).padding(.vertical, 3).background(Capsule().fill(WidgetKind.tasks.color.opacity(0.6)))
                                Text([t.client, t.platform.capitalized, t.post_type.capitalized].filter { !$0.isEmpty }.joined(separator: " · ")).font(.system(size: 11)).foregroundColor(.white.opacity(0.6)).lineLimit(1)
                                if !t.due.isEmpty { Label(t.due, systemImage: "calendar").font(.system(size: 10, weight: .semibold)).foregroundColor(.white.opacity(0.7)) }
                            }
                        }
                        Spacer()
                        Button { if let it = m.data?.tasks.first(where: { $0.id == t.id }) { m.timerToggle(it) } else { m.timerToggleId(t.id, t.title) } } label: {
                            Label(running ? "Pause" : "Start", systemImage: running ? "pause.fill" : "play.fill").font(.system(size: 12, weight: .bold))
                                .padding(.horizontal, 14).padding(.vertical, 7).background(Capsule().fill(running ? Color.green.opacity(0.85) : Color.white.opacity(0.12)))
                        }.buttonStyle(.plain)
                        if ["design", "content_creation"].contains(t.stage_key) {
                            Button { m.sendToReviewId(t.id, t.title) } label: {
                                Label("Send to review", systemImage: "paperplane.fill").font(.system(size: 12, weight: .bold))
                                    .padding(.horizontal, 14).padding(.vertical, 7).background(Capsule().fill(WidgetKind.approvals.color.opacity(0.85)))
                            }.buttonStyle(.plain)
                        }
                        Button { m.openTask(t.id) } label: {
                            Image(systemName: "arrow.up.right.square").font(.system(size: 12, weight: .bold)).frame(width: 30, height: 30).background(Circle().fill(Color.white.opacity(0.1)))
                        }.buttonStyle(.plain).help("Open in SocialFlow")
                    }
                    HStack(alignment: .top, spacing: 10) {
                        // brief + copy
                        VStack(spacing: 10) {
                            cardSection("Brief", "doc.text.fill", WidgetKind.tasks.color) {
                                ScrollView { Text(t.brief.isEmpty ? "No brief yet." : t.brief).font(.system(size: 12)).textSelection(.enabled).frame(maxWidth: .infinity, alignment: .leading) }.frame(height: 110)
                            }
                            if !t.caption.isEmpty || !t.text_on_visual.isEmpty {
                                cardSection("Caption & text on visual", "text.quote", WidgetKind.music.color) {
                                    ScrollView {
                                        VStack(alignment: .leading, spacing: 6) {
                                            if !t.caption.isEmpty { Text(t.caption).font(.system(size: 11)).textSelection(.enabled) }
                                            if !t.text_on_visual.isEmpty { Text("On visual: " + t.text_on_visual).font(.system(size: 11, weight: .semibold)).foregroundColor(.white.opacity(0.75)).textSelection(.enabled) }
                                        }.frame(maxWidth: .infinity, alignment: .leading)
                                    }.frame(height: 70)
                                }
                            }
                        }.frame(maxWidth: .infinity)
                        // files
                        cardSection("Files · \(t.files.count)", "photo.on.rectangle.angled", WidgetKind.week.color) {
                            ScrollView {
                                LazyVGrid(columns: [GridItem(.adaptive(minimum: 84), spacing: 8)], spacing: 8) {
                                    ForEach(Array(t.files.enumerated()), id: \.offset) { _, f in
                                        Button { if let u = URL(string: f.url.hasPrefix("http") ? f.url : kServer + f.url) { NSWorkspace.shared.open(u) } } label: {
                                            VStack(spacing: 3) {
                                                ZStack {
                                                    RoundedRectangle(cornerRadius: 8).fill(Color.white.opacity(0.06))
                                                    if f.type == "image" || f.type.hasPrefix("image") || f.type == "video" {
                                                        AsyncImage(url: URL(string: kServer + "/thumb.php?w=240&u=" + (f.url.addingPercentEncoding(withAllowedCharacters: .urlQueryAllowed) ?? f.url))) { img in img.resizable().scaledToFill() } placeholder: { ProgressView().controlSize(.small) }
                                                            .clipShape(RoundedRectangle(cornerRadius: 8))
                                                        if f.type == "video" { Image(systemName: "play.circle.fill").font(.system(size: 18)).shadow(radius: 3) }
                                                    } else {
                                                        Image(systemName: f.type == "link" ? "link" : "doc.fill").font(.system(size: 20)).foregroundColor(.white.opacity(0.6))
                                                    }
                                                }.frame(height: 70).clipped()
                                                Text(f.name).font(.system(size: 9)).lineLimit(1)
                                            }
                                        }.buttonStyle(.plain)
                                    }
                                }
                            }.frame(height: 150)
                            HStack(spacing: 6) {
                                Image(systemName: "arrow.up.doc").font(.system(size: 10))
                                Text(m.uploadingTo == t.id ? "Uploading…" : "Drop files here to add them").font(.system(size: 10, weight: .semibold))
                            }
                            .foregroundColor(.white.opacity(0.6)).frame(maxWidth: .infinity).padding(.vertical, 8)
                            .background(RoundedRectangle(cornerRadius: 10).strokeBorder(style: StrokeStyle(lineWidth: 1, dash: [4])).foregroundColor(.white.opacity(0.25)))
                        }
                        .frame(maxWidth: .infinity)
                        .onDrop(of: [UTType.fileURL], isTargeted: nil) { providers in
                            var urls: [URL] = []; let g = DispatchGroup()
                            for pr in providers {
                                g.enter()
                                pr.loadItem(forTypeIdentifier: UTType.fileURL.identifier, options: nil) { item, _ in
                                    if let d = item as? Data, let u = URL(dataRepresentation: d, relativeTo: nil) { urls.append(u) } else if let u = item as? URL { urls.append(u) }
                                    g.leave()
                                }
                            }
                            g.notify(queue: .main) { if !urls.isEmpty { m.upload(urls, to: t.id, title: t.title); DispatchQueue.main.asyncAfter(deadline: .now() + 4) { m.openCard(t.id) } } }
                            return true
                        }
                        // people + comments
                        cardSection("Team & comments", "bubble.left.and.bubble.right.fill", WidgetKind.pro.color) {
                            HStack(spacing: 6) {
                                ForEach(Array(t.people.enumerated()), id: \.offset) { _, p in
                                    Text(p.name.split(separator: " ").first.map(String.init) ?? p.name).font(.system(size: 10, weight: .bold))
                                        .padding(.horizontal, 8).padding(.vertical, 3).background(Capsule().fill(Color.white.opacity(0.1))).help(p.role)
                                }
                            }
                            ScrollViewReader { proxy in
                                ScrollView {
                                    VStack(alignment: .leading, spacing: 6) {
                                        if t.comments.isEmpty { Text("No comments yet").font(.system(size: 11)).foregroundColor(.white.opacity(0.5)) }
                                        ForEach(Array(t.comments.enumerated()), id: \.offset) { i, c in
                                            VStack(alignment: .leading, spacing: 1) {
                                                Text(c.author + (c.at.isEmpty ? "" : " · " + String(c.at.suffix(5)))).font(.system(size: 9, weight: .bold)).foregroundColor(.white.opacity(0.5))
                                                Text(c.text).font(.system(size: 11)).foregroundColor(c.system ? .white.opacity(0.55) : .white).italic(c.system).textSelection(.enabled)
                                            }.id(i)
                                        }
                                    }.frame(maxWidth: .infinity, alignment: .leading)
                                }
                                .frame(height: 120)
                                .onAppear { proxy.scrollTo(t.comments.count - 1, anchor: .bottom) }
                            }
                            HStack(spacing: 6) {
                                TextField("Write a comment…", text: $m.commentText, onCommit: { m.sendComment() })
                                    .textFieldStyle(.plain).font(.system(size: 11)).padding(.horizontal, 10).padding(.vertical, 6).background(Capsule().fill(Color.white.opacity(0.09)))
                                    .onTapGesture { m.pinned = true }
                                Button { m.sendComment() } label: { Image(systemName: "paperplane.fill").font(.system(size: 11)).frame(width: 28, height: 28).background(Circle().fill(WidgetKind.pro.color.opacity(0.85))) }.buttonStyle(.plain)
                            }
                        }
                        .frame(maxWidth: .infinity)
                    }
                }
            } else {
                HStack { ProgressView().controlSize(.small); Text("Opening task…").font(.system(size: 12)).foregroundColor(.white.opacity(0.6)) }.frame(maxWidth: .infinity, minHeight: 120)
            }
        }
    }

    var searchTab: some View {
        VStack(alignment: .leading, spacing: 10) {
            HStack(spacing: 10) {
                Image(systemName: "magnifyingglass").font(.system(size: 16, weight: .bold)).foregroundColor(.white.opacity(0.6))
                TextField("Search tasks, clients, leads… or ask Pro", text: $m.searchText, onCommit: {
                    if let f = m.searchResults.first { m.openResult(f) }
                    else if !m.searchText.isEmpty { m.proInput = m.searchText; m.tab = .pro; m.askPro() }
                })
                .textFieldStyle(.plain).font(.system(size: 18, weight: .medium))
                .onChange(of: m.searchText) { v in m.search(v) }
                Text("⏎ open · ⎋ close").font(.system(size: 10)).foregroundColor(.white.opacity(0.4))
            }
            .padding(14).background(RoundedRectangle(cornerRadius: 14).fill(Color.white.opacity(0.08)))
            ForEach(Array(m.searchResults.enumerated()), id: \.offset) { _, r in
                Button { m.openResult(r) } label: {
                    HStack(spacing: 10) {
                        Image(systemName: r["kind"] == "task" ? "checklist" : (r["kind"] == "client" ? "building.2.fill" : "person.crop.circle.badge.plus"))
                            .foregroundColor(r["kind"] == "task" ? WidgetKind.tasks.color : (r["kind"] == "client" ? WidgetKind.music.color : WidgetKind.leads.color)).frame(width: 20)
                        Text(r["title"] ?? "").font(.system(size: 13, weight: .semibold)).lineLimit(1)
                        Text(r["sub"] ?? "").font(.system(size: 11)).foregroundColor(.white.opacity(0.5)).lineLimit(1)
                        Spacer()
                        Text((r["kind"] ?? "").capitalized).font(.system(size: 9, weight: .bold)).foregroundColor(.white.opacity(0.4))
                    }
                    .padding(.horizontal, 12).padding(.vertical, 8).background(RoundedRectangle(cornerRadius: 10).fill(Color.white.opacity(0.05)))
                }.buttonStyle(.plain)
            }
            if m.searchText.count >= 2 && m.searchResults.isEmpty {
                Text("No match — press ⏎ to ask Pro").font(.system(size: 11)).foregroundColor(.white.opacity(0.5))
            }
        }
    }

    var approvalsCard: some View {
        let list = m.data?.approvals ?? []
        return Card(kind: .approvals, accent: m.accent, trailing: "\(list.count) waiting") {
            if list.isEmpty { Text("Nothing waiting for you").font(.system(size: 12)).foregroundColor(.white.opacity(0.6)) }
            ForEach(list) { a in
                HStack(spacing: 10) {
                    Image(systemName: a.kind == "leave" ? "calendar.badge.clock" : "eye.fill").foregroundColor(WidgetKind.approvals.color).frame(width: 18)
                    VStack(alignment: .leading, spacing: 1) {
                        Text(a.title).font(.system(size: 12, weight: .semibold)).lineLimit(1)
                        Text(a.detail + (a.note.isEmpty ? "" : " · " + a.note)).font(.system(size: 10)).foregroundColor(.white.opacity(0.55)).lineLimit(1)
                    }
                    Spacer()
                    if a.kind == "leave" {
                        Button { m.decide(a, approve: false) } label: {
                            Text("Reject").font(.system(size: 11, weight: .bold)).padding(.horizontal, 10).padding(.vertical, 5).background(Capsule().fill(Color.red.opacity(0.25)))
                        }.buttonStyle(.plain)
                        Button { m.decide(a, approve: true) } label: {
                            Text("Approve").font(.system(size: 11, weight: .bold)).padding(.horizontal, 10).padding(.vertical, 5).background(Capsule().fill(Color.green.opacity(0.85)))
                        }.buttonStyle(.plain)
                    } else {
                        Button { m.openCard(a.id) } label: {
                            Text("Review").font(.system(size: 11, weight: .bold)).padding(.horizontal, 10).padding(.vertical, 5).background(Capsule().fill(WidgetKind.approvals.color.opacity(0.8)))
                        }.buttonStyle(.plain)
                    }
                }
            }
            if !m.actionMessage.isEmpty { Text(m.actionMessage).font(.system(size: 10, weight: .semibold)).foregroundColor(.orange) }
        }
    }

    // MARK: Timeline (8 AM → 11 PM)
    func hourX(_ hhmm: String, _ w: CGFloat) -> CGFloat? {
        let p = hhmm.split(separator: ":"); guard p.count >= 2, let h = Double(p[0]), let mi = Double(p[1]) else { return nil }
        let v = (h + mi / 60 - 9) / 13
        return v < 0 || v > 1 ? nil : CGFloat(v) * w
    }
    var nowHHMM: String { let f = DateFormatter(); f.dateFormat = "HH:mm"; f.timeZone = TimeZone(identifier: "Africa/Cairo"); return f.string(from: m.now) }
    var timelineCard: some View {
        let t = m.data?.timeline
        return Card(kind: .timeline, accent: m.accent, trailing: "today") {
            GeometryReader { g in
                let w = g.size.width
                ZStack(alignment: .topLeading) {
                    ForEach(Array(stride(from: 9, through: 22, by: 1)), id: \.self) { h in
                        Text("\(h % 12 == 0 ? 12 : h % 12)\(h < 12 ? "a" : "p")").font(.system(size: 8)).foregroundColor(.white.opacity(0.4))
                            .position(x: CGFloat(h - 9) / 13 * w, y: 6)
                        Rectangle().fill(Color.white.opacity(0.05)).frame(width: 1, height: 78).position(x: CGFloat(h - 9) / 13 * w, y: 52)
                    }
                    // tracked work blocks
                    ForEach(Array((t?.blocks ?? []).enumerated()), id: \.offset) { _, b in
                        if let x1 = hourX(b.start, w) {
                            let x2 = hourX(b.end, w) ?? w
                            RoundedRectangle(cornerRadius: 6).fill(LinearGradient(colors: [WidgetKind.tasks.color, WidgetKind.tasks.color.opacity(0.6)], startPoint: .top, endPoint: .bottom))
                                .overlay(Text(b.title).font(.system(size: 9, weight: .semibold)).lineLimit(1).padding(.horizontal, 4), alignment: .leading)
                                .frame(width: max(6, x2 - x1), height: 22).position(x: x1 + max(6, x2 - x1) / 2, y: 30)
                                .opacity(b.active ? 1 : 0.85)
                        }
                    }
                    // tasks due at a time
                    ForEach((m.data?.tasks ?? []).filter { $0.today && !$0.due_time.isEmpty }) { task in
                        if let x = hourX(task.due_time, w) {
                            VStack(spacing: 1) {
                                Circle().fill(task.overdue ? Color.red : WidgetKind.week.color).frame(width: 8, height: 8)
                                Text(task.title).font(.system(size: 8)).lineLimit(1).frame(width: 70)
                            }.position(x: x, y: 60).onTapGesture { m.openCard(task.id) }
                        }
                    }
                    // prayers
                    ForEach(m.data?.prayers ?? []) { p in
                        if let x = hourX(p.time, w) {
                            Image(systemName: "moon.fill").font(.system(size: 8)).foregroundColor(p.done ? .green : WidgetKind.prayers.color).position(x: x, y: 82)
                        }
                    }
                    // now line
                    if let x = hourX(nowHHMM, w) {
                        Rectangle().fill(m.accent).frame(width: 2, height: 80).position(x: x, y: 50)
                        Circle().fill(m.accent).frame(width: 7, height: 7).position(x: x, y: 10)
                    }
                }
            }.frame(height: 92)
            // team lanes (admins / account directors)
            if let lanes = t?.lanes, !lanes.isEmpty {
                Divider().background(Color.white.opacity(0.1))
                Text("TEAM TODAY · \(lanes.filter { $0.working }.count) working now").font(.system(size: 9, weight: .heavy)).foregroundColor(.white.opacity(0.5))
                // hour ruler, aligned with the lanes
                HStack(spacing: 8) {
                    Color.clear.frame(width: 6 + 120, height: 12)
                    GeometryReader { g in
                        ZStack(alignment: .topLeading) {
                            ForEach(Array(stride(from: 9, through: 22, by: 1)), id: \.self) { h in
                                if let x = hourX(String(format: "%02d:00", h), g.size.width) {
                                    Text("\(h % 12 == 0 ? 12 : h % 12)\(h < 12 ? "am" : "pm")").font(.system(size: 8, weight: .semibold)).foregroundColor(.white.opacity(0.45)).position(x: x, y: 6)
                                }
                            }
                        }
                    }.frame(height: 12)
                    Color.clear.frame(width: 44, height: 12)
                }
                VStack(alignment: .leading, spacing: 5) {
                    ForEach(Array(lanes.prefix(16).enumerated()), id: \.offset) { _, l in
                        HStack(spacing: 8) {
                            Circle().fill(l.working ? Color.green : Color.white.opacity(0.2)).frame(width: 6, height: 6)
                            Text(l.name.split(separator: " ").prefix(2).joined(separator: " ")).font(.system(size: 11, weight: .bold)).lineLimit(1).frame(width: 120, alignment: .leading)
                            GeometryReader { g in
                                let w = g.size.width
                                ZStack(alignment: .topLeading) {
                                    RoundedRectangle(cornerRadius: 6).fill(Color.white.opacity(0.04)).frame(height: 30)
                                    // hour grid
                                    ForEach(Array(stride(from: 9, through: 22, by: 1)), id: \.self) { h in
                                        if let x = hourX(String(format: "%02d:00", h), w) { Rectangle().fill(Color.white.opacity(0.06)).frame(width: 1, height: 30).position(x: x, y: 15) }
                                    }
                                    // task slots: one hour ending at the due time, with the task name
                                    ForEach(Array(l.items.enumerated()), id: \.offset) { _, it in
                                        laneSlot(it, w)
                                    }
                                    // what they actually worked on (thin bar under the slots)
                                    ForEach(Array((l.blocks ?? []).enumerated()), id: \.offset) { _, b in
                                        laneWorked(b, w)
                                    }
                                    if let x = hourX(nowHHMM, w) { Rectangle().fill(m.accent).frame(width: 2, height: 32).position(x: x, y: 15) }
                                }
                            }.frame(height: 30)
                            Text(l.items.isEmpty ? ((l.blocks ?? []).isEmpty ? "—" : "") : String(l.items.count) + " due").font(.system(size: 9, weight: .semibold)).foregroundColor(.white.opacity(0.5)).frame(width: 44, alignment: .trailing)
                        }
                    }
                }
                HStack(spacing: 14) {
                    HStack(spacing: 4) { RoundedRectangle(cornerRadius: 3).fill(WidgetKind.week.color).frame(width: 14, height: 8); Text("Task slot (1h before due)") }
                    HStack(spacing: 4) { Capsule().fill(WidgetKind.tasks.color).frame(width: 14, height: 4); Text("Time worked") }
                    HStack(spacing: 4) { Capsule().fill(Color.green).frame(width: 14, height: 4); Text("Working now") }
                    HStack(spacing: 4) { Rectangle().fill(m.accent).frame(width: 2, height: 10); Text("Now") }
                }.font(.system(size: 9)).foregroundColor(.white.opacity(0.55))
            }
        }
    }

    // One task slot in a team lane: a 1-hour block ending at the due time, with the task name
    @ViewBuilder func laneSlot(_ it: IslandLaneItem, _ w: CGFloat) -> some View {
        if let x2 = hourX(it.time, w) {
            let x1: CGFloat = max(0, x2 - w / 13)
            let width: CGFloat = max(18, x2 - x1)
            let tint: Color = WidgetKind.week.color
            let fill = LinearGradient(colors: [tint.opacity(0.9), tint.opacity(0.6)], startPoint: .top, endPoint: .bottom)
            let label = Text(it.title).font(.system(size: 9, weight: .bold)).foregroundColor(Color.black.opacity(0.85))
            let tip: String = it.client.isEmpty ? it.title + " · due " + ampm(it.time) : it.title + " · " + it.client + " · due " + ampm(it.time)
            ZStack(alignment: .leading) {
                RoundedRectangle(cornerRadius: 5).fill(fill)
                RoundedRectangle(cornerRadius: 5).stroke(Color.black.opacity(0.35), lineWidth: 1)
                label.lineLimit(1).padding(.horizontal, 4)
            }
            .frame(width: width, height: 18)
            .position(x: x1 + width / 2, y: 11)
            .help(tip)
        }
    }
    // Time actually worked: a thin bar under the slots
    @ViewBuilder func laneWorked(_ b: IslandBlock, _ w: CGFloat) -> some View {
        if let x1 = hourX(b.start, w) {
            let x2: CGFloat = hourX(b.end, w) ?? w
            let width: CGFloat = max(4, x2 - x1)
            let tint: Color = b.active ? Color.green : WidgetKind.tasks.color
            Capsule().fill(tint).frame(width: width, height: 5).position(x: x1 + width / 2, y: 26).help("Worked: " + b.title + " · " + b.start + "–" + b.end)
        }
    }

    // MARK: Quick add (task / lead / transaction — by role)
    var addCard: some View {
        let caps = m.data?.caps
        return Card(kind: .add, accent: m.accent) {
            HStack(spacing: 6) {
                ForEach(AddKind.allCases.filter { k in k == .task || (k == .lead && caps?.leads == true) || (k == .transaction && caps?.finance == true) }) { k in
                    Button { m.addKind = k } label: {
                        Label(k.title, systemImage: k.icon).font(.system(size: 11, weight: .bold)).padding(.horizontal, 12).padding(.vertical, 6)
                            .background(Capsule().fill(m.addKind == k ? m.accent : Color.white.opacity(0.08)))
                    }.buttonStyle(.plain)
                }
            }
            Group {
                switch m.addKind {
                case .task:
                    HStack(spacing: 8) {
                        field("Task title", $m.fTitle).frame(maxWidth: .infinity)
                        Picker("", selection: $m.fClient) {
                            Text("No client").tag("")
                            ForEach(m.data?.clients ?? []) { c in Text(c.name).tag(c.id) }
                        }.labelsHidden().frame(width: 170)
                        DatePicker("", selection: $m.fDate).labelsHidden().frame(width: 190)
                    }
                    TextField("Brief — what needs to be done (required)", text: $m.fBrief, axis: .vertical)
                        .lineLimit(2...5).textFieldStyle(.plain).font(.system(size: 12))
                        .padding(.horizontal, 10).padding(.vertical, 8).background(RoundedRectangle(cornerRadius: 9).fill(Color.white.opacity(0.09)))
                    HStack(spacing: 6) {
                        Button { m.pickFiles() } label: {
                            Label("Attach files", systemImage: "paperclip").font(.system(size: 11, weight: .bold)).padding(.horizontal, 10).padding(.vertical, 5).background(Capsule().fill(Color.white.opacity(0.1)))
                        }.buttonStyle(.plain)
                        Text(m.fFiles.isEmpty ? "or drop files here" : "").font(.system(size: 10)).foregroundColor(.white.opacity(0.45))
                        ForEach(m.fFiles, id: \.self) { u in
                            HStack(spacing: 4) {
                                Image(systemName: "doc.fill").font(.system(size: 9))
                                Text(u.lastPathComponent).font(.system(size: 10, weight: .semibold)).lineLimit(1).frame(maxWidth: 140)
                                Button { m.fFiles.removeAll { $0 == u } } label: { Image(systemName: "xmark.circle.fill").font(.system(size: 10)) }.buttonStyle(.plain)
                            }
                            .padding(.horizontal, 8).padding(.vertical, 4).background(Capsule().fill(WidgetKind.tasks.color.opacity(0.3)))
                        }
                    }
                    .onDrop(of: [UTType.fileURL], isTargeted: nil) { providers in
                        for pr in providers {
                            pr.loadItem(forTypeIdentifier: UTType.fileURL.identifier, options: nil) { item, _ in
                                var url: URL?
                                if let d = item as? Data { url = URL(dataRepresentation: d, relativeTo: nil) } else if let u = item as? URL { url = u }
                                if let u = url { DispatchQueue.main.async { if !m.fFiles.contains(u) { m.fFiles.append(u) } } }
                            }
                        }
                        return true
                    }
                case .lead:
                    HStack(spacing: 8) { field("Name", $m.fTitle); field("Company", $m.fCompany); field("Phone", $m.fPhone); field("Notes", $m.fNotes) }
                case .transaction:
                    HStack(spacing: 8) {
                        Picker("", selection: $m.fMoneyIn) { Text("Money out").tag(false); Text("Money in").tag(true) }.labelsHidden().pickerStyle(.segmented).frame(width: 180)
                        field("Amount (EGP)", $m.fAmount).frame(width: 130)
                        field("Category", $m.fCategory).frame(width: 140)
                        field("Description", $m.fNotes)
                    }
                }
            }
            HStack {
                if !m.actionMessage.isEmpty { Text(m.actionMessage).font(.system(size: 11, weight: .semibold)).foregroundColor(.orange) }
                Spacer()
                Button { withAnimation(.easeInOut(duration: 0.2)) { m.closeAll() } } label: {
                    Text("Cancel").font(.system(size: 12, weight: .bold)).padding(.horizontal, 16).padding(.vertical, 7).background(Capsule().fill(Color.white.opacity(0.12)))
                }.buttonStyle(.plain).keyboardShortcut(.cancelAction)
                Button { m.submitAdd() } label: {
                    Text("Save to SocialFlow").font(.system(size: 12, weight: .bold)).padding(.horizontal, 16).padding(.vertical, 7).background(Capsule().fill(m.accent))
                }.buttonStyle(.plain)
            }
        }
        .onAppear { m.pinned = true }
    }
    func field(_ title: String, _ text: Binding<String>) -> some View {
        TextField(title, text: text).textFieldStyle(.plain).font(.system(size: 12))
            .padding(.horizontal, 10).padding(.vertical, 7).background(RoundedRectangle(cornerRadius: 9).fill(Color.white.opacity(0.09)))
    }

    var dhikrCard: some View {
        let d = dhikrList[m.dhikrIndex]
        let p = min(1, Double(m.dhikrToday) / Double(max(1, m.dhikrTarget)))
        return Card(kind: .prayers, accent: m.accent, trailing: "streak \(m.dhikrStreak) day\(m.dhikrStreak == 1 ? "" : "s")") {
            HStack(spacing: 10) {
                Text("Today").font(.system(size: 10, weight: .bold)).foregroundColor(.white.opacity(0.6))
                GeometryReader { g in
                    ZStack(alignment: .leading) {
                        Capsule().fill(Color.white.opacity(0.08))
                        Capsule().fill(LinearGradient(colors: [WidgetKind.prayers.color, .green], startPoint: .leading, endPoint: .trailing)).frame(width: g.size.width * CGFloat(p) * m.grow)
                    }
                }.frame(height: 8)
                Text("\(m.dhikrToday) / \(m.dhikrTarget)").font(.system(size: 11, weight: .bold, design: .rounded)).monospacedDigit()
                    .foregroundColor(m.dhikrToday >= m.dhikrTarget ? .green : .white)
                Stepper("", value: Binding(get: { m.dhikrTarget }, set: { m.setDhikrTarget($0) }), in: 33...10000, step: 33).labelsHidden().help("Daily target")
            }
            HStack(spacing: 16) {
                ZStack {
                    Circle().stroke(Color.white.opacity(0.1), lineWidth: 5)
                    Circle().trim(from: 0, to: CGFloat(m.dhikrCount) / CGFloat(d.1)).stroke(Color.green, style: StrokeStyle(lineWidth: 5, lineCap: .round)).rotationEffect(.degrees(-90))
                    Text("\(m.dhikrCount)").font(.system(size: 18, weight: .bold, design: .rounded)).monospacedDigit()
                }.frame(width: 58, height: 58)
                VStack(alignment: .leading, spacing: 3) {
                    Text(d.0).font(.system(size: 20, weight: .bold))
                    Text("\(d.1) times").font(.system(size: 10)).foregroundColor(.white.opacity(0.5))
                }
                Spacer()
                Button { m.dhikrTap() } label: {
                    Text("+1").font(.system(size: 16, weight: .heavy)).frame(width: 64, height: 44)
                        .background(RoundedRectangle(cornerRadius: 14, style: .continuous).fill(m.accent))
                }.buttonStyle(.plain)
            }
        }
    }
    var focusCard: some View {
        let total = (m.focusIsBreak ? 5 : 25) * 60
        return Card(kind: .timer, accent: m.accent, trailing: "\(m.focusDone) sessions today") {
            HStack(spacing: 22) {
                ZStack {
                    Circle().stroke(Color.white.opacity(0.1), lineWidth: 7)
                    Circle().trim(from: 0, to: 1 - CGFloat(m.focusLeft) / CGFloat(total))
                        .stroke(m.focusIsBreak ? Color.green : m.accent, style: StrokeStyle(lineWidth: 7, lineCap: .round)).rotationEffect(.degrees(-90))
                    VStack(spacing: 0) {
                        Text(hms(m.focusLeft)).font(.system(size: 22, weight: .bold, design: .rounded)).monospacedDigit()
                        Text(m.focusIsBreak ? "BREAK" : "FOCUS").font(.system(size: 9, weight: .heavy)).foregroundColor(.white.opacity(0.5))
                    }
                }.frame(width: 110, height: 110)
                VStack(alignment: .leading, spacing: 10) {
                    Text(m.data?.timer?.title ?? "Pick a task and focus for 25 minutes").font(.system(size: 13, weight: .semibold)).lineLimit(2)
                    HStack(spacing: 8) {
                        Button { m.toggleFocus() } label: {
                            Label(m.focusRunning ? "Pause" : "Start", systemImage: m.focusRunning ? "pause.fill" : "play.fill")
                                .font(.system(size: 12, weight: .bold)).padding(.horizontal, 14).padding(.vertical, 8)
                                .background(Capsule().fill(m.accent))
                        }.buttonStyle(.plain)
                        Button { m.resetFocus() } label: {
                            Label("Reset", systemImage: "arrow.counterclockwise").font(.system(size: 12, weight: .bold))
                                .padding(.horizontal, 12).padding(.vertical, 8).background(Capsule().fill(Color.white.opacity(0.1)))
                        }.buttonStyle(.plain)
                    }
                }
                Spacer()
            }
        }
    }

    var expandedView: some View {
        VStack(alignment: .leading, spacing: 12) {
            header
            page
        }
        .padding(.horizontal, 16).padding(.top, 34).padding(.bottom, 14)
        .frame(width: kWide, alignment: .topLeading)
        .fixedSize(horizontal: false, vertical: true)
        .background(GeometryReader { g in
            Color.clear
                .onAppear { m.contentSize = g.size }
                .onChange(of: g.size) { v in m.contentSize = v }
        })
    }

    // Wide widgets take a full row; small ones share a row (up to 3) in the order you chose.
    func layoutRows(_ kinds: [WidgetKind]) -> [[WidgetKind]] {
        var rows: [[WidgetKind]] = []
        var pending: [WidgetKind] = []
        for k in kinds {
            if k.wide {
                if !pending.isEmpty { rows.append(pending); pending = [] }
                rows.append([k])
            } else {
                pending.append(k)
                if pending.count == 3 { rows.append(pending); pending = [] }
            }
        }
        if !pending.isEmpty { rows.append(pending) }
        return rows
    }
    func hasContent(_ k: WidgetKind) -> Bool {
        switch k {
        case .timer: return m.data?.timer != nil
        case .leads: return m.data?.leads != nil
        case .finance: return m.data?.finance != nil
        case .approvals: return !(m.data?.approvals ?? []).isEmpty
        case .timeline, .add: return false
        case .attendance: return m.data?.attendance != nil
        case .goingLive: return !(m.data?.going_live ?? []).isEmpty
        case .notifications: return (m.data?.unread ?? 0) > 0
        default: return true
        }
    }

    var greeting: String {
        guard let d = m.data else { return "SocialFlow" }
        return "Hi " + (d.name.split(separator: " ").first.map(String.init) ?? "")
    }

    var header: some View {
        HStack(alignment: .center, spacing: 14) {
            if m.tab != .home {
                Text(clock).font(.system(size: 22, weight: .bold, design: .rounded)).monospacedDigit()
            }
            VStack(alignment: .leading, spacing: 2) {
                Text(greeting).font(.system(size: m.tab == .home ? 12 : 15, weight: .bold))
                if let e = m.error {
                    Text(e).font(.system(size: 11)).foregroundColor(.orange).lineLimit(2)
                } else if let d = m.data, m.tab != .home {
                    Text("Tracked today \(hm(d.tracked_today)) · \(d.tasks.filter { $0.today || $0.overdue }.count) tasks due")
                        .font(.system(size: 11)).foregroundColor(.white.opacity(0.5))
                }
            }
            Spacer()
            HStack(spacing: 6) {
                if let d = m.data { Text("Tracked \(hm(d.tracked_today))").font(.system(size: 10, weight: .semibold)).foregroundColor(.white.opacity(0.5)).padding(.trailing, 4) }
                if let u = m.data?.unread, u > 0 { chip("bell.fill", u > 99 ? "99+" : "\(u)") }
                if let l = m.data?.leads, l.new > 0 { chip("person.fill.badge.plus", "\(l.new)") }
                if m.updateAvailable {
                    Button { m.installUpdate() } label: {
                        Label("Update", systemImage: "arrow.down.circle.fill").font(.system(size: 11, weight: .bold)).padding(.horizontal, 10).padding(.vertical, 6).background(Capsule().fill(Color.green.opacity(0.85)))
                    }.buttonStyle(.plain).help("A new version of SocialFlow Island is ready — click to install")
                }
                iconButton("magnifyingglass") { withAnimation(.easeInOut(duration: 0.2)) { m.tab = .search; m.pinned = true } }
                iconButton("plus") { withAnimation(.easeInOut(duration: 0.2)) { m.tab = .add; m.pinned = true } }
                iconButton("arrow.up.right.square") { NSWorkspace.shared.open(URL(string: kServer)!) }
                iconButton("gearshape.fill") { NotificationCenter.default.post(name: .openIslandSettings, object: nil) }
                iconButton("xmark") { withAnimation(.easeInOut(duration: 0.2)) { m.closeAll() } }
            }
        }
    }
    func chip(_ icon: String, _ text: String) -> some View {
        HStack(spacing: 4) {
            Image(systemName: icon).font(.system(size: 9, weight: .bold))
            Text(text).font(.system(size: 11, weight: .bold))
        }
        .padding(.horizontal, 8).padding(.vertical, 5).background(Capsule().fill(m.accent.opacity(0.9)))
    }
    func iconButton(_ icon: String, action: @escaping () -> Void) -> some View {
        Button(action: action) {
            Image(systemName: icon).font(.system(size: 12, weight: .semibold)).frame(width: 28, height: 28).background(Circle().fill(Color.white.opacity(0.1)))
        }.buttonStyle(.plain)
    }

    @ViewBuilder func widget(_ k: WidgetKind) -> some View {
        switch k {
        case .timer: timerCard
        case .music: musicCard
        case .prayers: prayersCard
        case .tasks: tasksCard
        case .goingLive: goingLiveCard
        case .notifications: notificationsCard
        case .leads: leadsCard
        case .attendance: attendanceCard
        case .week: mini(.week)
        case .finance: mini(.finance)
        case .approvals: approvalsCard
        case .timeline: timelineCard
        case .add: addCard
        case .pro: EmptyView()
        }
    }

    var timerCard: some View {
        Card(kind: .timer, accent: m.accent) {
            if let t = m.data?.timer, let s = m.timerSeconds {
                Text(hms(s)).font(.system(size: 24, weight: .bold, design: .rounded)).monospacedDigit().foregroundColor(.green)
                Text(t.title).font(.system(size: 12, weight: .semibold)).lineLimit(1)
                Text(t.client).font(.system(size: 10)).foregroundColor(.white.opacity(0.5)).lineLimit(1)
            }
        }
    }
    var musicCard: some View {
        Card(kind: .music, accent: m.accent, trailing: m.music.app) {
            HStack(spacing: 10) {
                ZStack {
                    RoundedRectangle(cornerRadius: 10, style: .continuous)
                        .fill(LinearGradient(colors: [m.accent, m.accent.opacity(0.4)], startPoint: .topLeading, endPoint: .bottomTrailing))
                        .frame(width: 42, height: 42)
                    Image(systemName: m.music.playing ? "waveform" : "music.note").font(.system(size: 16, weight: .bold))
                }
                VStack(alignment: .leading, spacing: 2) {
                    Text(m.music.title.isEmpty ? "Nothing playing" : m.music.title).font(.system(size: 12, weight: .semibold)).lineLimit(1)
                    Text(m.music.artist.isEmpty ? "Spotify · Apple Music" : m.music.artist).font(.system(size: 10)).foregroundColor(.white.opacity(0.5)).lineLimit(1)
                }
            }
            HStack(spacing: 18) {
                Button { m.musicCommand("previous track") } label: { Image(systemName: "backward.fill") }
                Button { m.musicCommand("playpause") } label: { Image(systemName: m.music.playing ? "pause.fill" : "play.fill").font(.system(size: 15)) }
                Button { m.musicCommand("next track") } label: { Image(systemName: "forward.fill") }
            }
            .buttonStyle(.plain).font(.system(size: 12)).frame(maxWidth: .infinity)
        }
    }

    func prayerTile(_ p: IslandPrayer, isNext: Bool) -> some View {
        let past = (m.prayerDate(p.time) ?? Date.distantFuture) <= m.now
        let bg: Color = isNext ? m.accent : (p.done ? Color.green.opacity(0.15) : Color.white.opacity(0.06))
        let fg: Color = p.done ? .green : (isNext ? .white : .white.opacity(0.55))
        return Button { if past { m.tickPrayer(p.key) } } label: {
            VStack(spacing: 2) {
                HStack(spacing: 3) {
                    if p.done { Image(systemName: "checkmark").font(.system(size: 8, weight: .black)) }
                    Text(p.name).font(.system(size: 10, weight: .bold))
                }.foregroundColor(fg)
                Text(ampm(p.time)).font(.system(size: 12, weight: .semibold)).monospacedDigit()
                Text(!p.done && past ? "tap ✓" : "+1 pt").font(.system(size: 8, weight: .bold)).foregroundColor(.white.opacity(0.4))
            }
            .frame(maxWidth: .infinity).padding(.vertical, 7)
            .background(RoundedRectangle(cornerRadius: 11, style: .continuous).fill(bg))
        }
        .buttonStyle(.plain)
    }
    var prayersCard: some View {
        let np = m.nextPrayer
        let list = m.data?.prayers ?? []
        let done = list.filter { $0.done }.count
        return Card(kind: .prayers, accent: m.accent, trailing: "\(done)/5 today · \(m.data?.prayers_month ?? 0) this month") {
            HStack(spacing: 6) {
                ForEach(list) { p in prayerTile(p, isNext: np?.0.key == p.key) }
                if let n = np {
                    VStack(spacing: 2) {
                        Text("NEXT").font(.system(size: 8, weight: .heavy)).foregroundColor(.white.opacity(0.5))
                        Text(left(n.1)).font(.system(size: 15, weight: .bold, design: .rounded)).foregroundColor(m.accent)
                    }.frame(width: 70)
                }
            }
        }
    }

    func taskRow(_ t: IslandTask) -> some View {
        let when = t.overdue ? "Overdue" : (t.due_time.isEmpty ? (t.today ? "Today" : String(t.due_date.suffix(5))) : ampm(t.due_time))
        let sub = [t.client, t.stage].filter { !$0.isEmpty }.joined(separator: " · ")
        return HStack(spacing: 10) {
            RoundedRectangle(cornerRadius: 2).fill(t.overdue ? Color.red : m.accent).frame(width: 3, height: 26)
            VStack(alignment: .leading, spacing: 1) {
                Text(t.title).font(.system(size: 12, weight: .semibold)).lineLimit(1)
                Text(sub).font(.system(size: 10)).foregroundColor(.white.opacity(0.5)).lineLimit(1)
            }
            Spacer()
            Text(when).font(.system(size: 10, weight: .bold)).monospacedDigit().foregroundColor(t.overdue ? .red : .white.opacity(0.6))
            if m.busyTask == t.id {
                ProgressView().controlSize(.small).frame(width: 60)
            } else {
                let running = m.data?.timer?.post_id == t.id
                Button { m.timerToggle(t) } label: {
                    Image(systemName: running ? "pause.fill" : "play.fill").font(.system(size: 10, weight: .bold)).frame(width: 26, height: 22)
                        .background(Capsule().fill(running ? Color.green.opacity(0.85) : Color.white.opacity(0.12)))
                }.buttonStyle(.plain).help(running ? "Pause timer" : "Start timer")
                if ["design", "content_creation"].contains(t.stage_key ?? "") {
                    Button { m.sendToReview(t) } label: {
                        Text("Review").font(.system(size: 10, weight: .bold)).padding(.horizontal, 8).frame(height: 22)
                            .background(Capsule().fill(WidgetKind.approvals.color.opacity(0.75)))
                    }.buttonStyle(.plain).help("Send to review")
                }
            }
        }
        .padding(.vertical, 2)
        .background(RoundedRectangle(cornerRadius: 8).fill(m.uploadingTo == t.id ? Color.green.opacity(0.2) : Color.clear))
        .contentShape(Rectangle())
        .onTapGesture { withAnimation(.easeInOut(duration: 0.2)) { m.openCard(t.id) } }
        .onDrop(of: [UTType.fileURL], isTargeted: nil) { providers in dropFiles(providers, t) }
        .help("Click to open the task · drop files here to upload them")
    }
    func dropFiles(_ providers: [NSItemProvider], _ t: IslandTask) -> Bool {
        var urls: [URL] = []; let g = DispatchGroup()
        for pr in providers {
            g.enter()
            pr.loadItem(forTypeIdentifier: UTType.fileURL.identifier, options: nil) { item, _ in
                if let d = item as? Data, let u = URL(dataRepresentation: d, relativeTo: nil) { urls.append(u) }
                else if let u = item as? URL { urls.append(u) }
                g.leave()
            }
        }
        g.notify(queue: .main) { if !urls.isEmpty { m.upload(urls, to: t.id, title: t.title) } }
        return true
    }
    var tasksCard: some View {
        let all = m.data?.tasks ?? []
        let due = all.filter { $0.today || $0.overdue }
        let shown = due.isEmpty ? Array(all.prefix(4)) : Array(due.prefix(6))
        return Card(kind: .tasks, accent: m.accent, trailing: due.isEmpty ? "next up" : "\(due.count) due") {
            if shown.isEmpty { Text("Nothing due — nice work").font(.system(size: 12)).foregroundColor(.white.opacity(0.6)) }
            ForEach(shown) { t in taskRow(t) }
        }
    }
    var goingLiveCard: some View {
        Card(kind: .goingLive, accent: m.accent, trailing: "\(m.data?.going_live?.count ?? 0)") {
            ForEach(m.data?.going_live ?? []) { p in
                HStack {
                    Text(p.time.isEmpty ? "—" : ampm(p.time)).font(.system(size: 10, weight: .bold)).foregroundColor(m.accent).frame(width: 52, alignment: .leading)
                    Text(p.client.isEmpty ? p.title : p.client).font(.system(size: 11, weight: .semibold)).lineLimit(1)
                }
            }
        }
    }
    var notificationsCard: some View {
        Card(kind: .notifications, accent: m.accent, trailing: "\(m.data?.unread ?? 0) unread") {
            ForEach(Array((m.data?.notifications ?? []).prefix(3))) { n in
                VStack(alignment: .leading, spacing: 1) {
                    Text(n.title).font(.system(size: 11, weight: .semibold)).lineLimit(1)
                    Text(n.message).font(.system(size: 10)).foregroundColor(.white.opacity(0.5)).lineLimit(1)
                }
            }
        }
        .onTapGesture { NSWorkspace.shared.open(URL(string: kServer + "/?page=notifications")!) }
    }
    var leadsCard: some View {
        Card(kind: .leads, accent: m.accent, trailing: m.data?.leads?.scope == "team" ? "team" : "mine") {
            HStack(spacing: 18) {
                VStack(alignment: .leading) {
                    Text("\(m.data?.leads?.new ?? 0)").font(.system(size: 24, weight: .bold, design: .rounded))
                    Text("new").font(.system(size: 10)).foregroundColor(.white.opacity(0.5))
                }
                VStack(alignment: .leading) {
                    Text("\(m.data?.leads?.today ?? 0)").font(.system(size: 24, weight: .bold, design: .rounded)).foregroundColor(m.accent)
                    Text("came today").font(.system(size: 10)).foregroundColor(.white.opacity(0.5))
                }
            }
        }
        .onTapGesture { NSWorkspace.shared.open(URL(string: kServer + "/?page=leads")!) }
    }
    var attendanceCard: some View {
        let a = m.data?.attendance
        let inT = a?.check_in ?? ""
        let outT = a?.check_out ?? ""
        let st = (a?.status ?? "").replacingOccurrences(of: "_", with: " ")
        return Card(kind: .attendance, accent: m.accent) {
            if inT.isEmpty {
                Text("Not checked in").font(.system(size: 14, weight: .bold)).foregroundColor(.orange)
                if m.checkinChoice {
                    Text("Not at the office network — where are you working?").font(.system(size: 10)).foregroundColor(.white.opacity(0.6))
                    HStack(spacing: 6) {
                        Button("Office") { m.checkin("office") }.buttonStyle(.plain).font(.system(size: 11, weight: .bold)).padding(.horizontal, 10).padding(.vertical, 5).background(Capsule().fill(Color.white.opacity(0.12)))
                        Button("Work from home") { m.checkin("wfh") }.buttonStyle(.plain).font(.system(size: 11, weight: .bold)).padding(.horizontal, 10).padding(.vertical, 5).background(Capsule().fill(WidgetKind.attendance.color.opacity(0.8)))
                    }
                } else {
                    Button { m.checkin("office") } label: {
                        Label("Check in", systemImage: "clock.badge.checkmark").font(.system(size: 12, weight: .bold)).padding(.horizontal, 12).padding(.vertical, 6).background(Capsule().fill(WidgetKind.attendance.color.opacity(0.85)))
                    }.buttonStyle(.plain)
                }
            } else {
                Text("In \(ampm(inT))").font(.system(size: 18, weight: .bold, design: .rounded))
                Text(outT.isEmpty ? "Working · \(st)" : "Out \(ampm(outT))").font(.system(size: 10)).foregroundColor(.white.opacity(0.5))
                if outT.isEmpty {
                    Button { m.checkout() } label: {
                        Label("Check out", systemImage: "door.left.hand.open").font(.system(size: 11, weight: .bold)).padding(.horizontal, 10).padding(.vertical, 5).background(Capsule().fill(Color.white.opacity(0.12)))
                    }.buttonStyle(.plain)
                }
            }
        }
    }

    func chatFilter(_ name: String, on: Bool, _ pick: @escaping () -> Void) -> some View {
        Button(action: pick) {
            Text(name).font(.system(size: 10, weight: .bold)).foregroundColor(.white.opacity(on ? 1 : 0.5))
                .padding(.horizontal, 8).padding(.vertical, 4)
                .background(Capsule().fill(Color.white.opacity(on ? 0.16 : 0.05)))
        }.buttonStyle(.plain)
    }
    /// Pro stops talking and listening. Shown whenever a conversation is on.
    var stopButton: some View {
        Button { m.stopPro() } label: {
            HStack(spacing: 5) {
                Image(systemName: "stop.fill").font(.system(size: 9, weight: .bold))
                Text("Stop").font(.system(size: 11, weight: .bold))
            }
            .foregroundColor(.white)
            .padding(.horizontal, 10).padding(.vertical, 4)
            .background(Capsule().fill(Color.red.opacity(0.9)))
            .contentShape(Capsule())
        }.buttonStyle(.plain).help("Stop Pro talking and listening")
    }

    // Ask Pro right from Home: 🎤 to talk (same as ⌥⌘P) or type and press ⏎
    var homeProShortcut: some View {
        HStack(spacing: 10) {
            ZStack {
                Circle().fill(LinearGradient(colors: [WidgetKind.pro.color, WidgetKind.pro.color.opacity(0.5)], startPoint: .top, endPoint: .bottom))
                Image(systemName: "sparkles").font(.system(size: 12, weight: .bold))
            }.frame(width: 30, height: 30)
            TextField("Ask Pro anything…  (⏎ to send)", text: $m.proInput, onCommit: {
                guard !m.proInput.trimmingCharacters(in: .whitespaces).isEmpty else { return }
                m.tab = .pro; m.askPro()
            })
            .textFieldStyle(.plain).font(.system(size: 13))
            .padding(.horizontal, 14).padding(.vertical, 9)
            .background(Capsule().fill(Color.white.opacity(0.09)))
            .onTapGesture { m.pinned = true }
            if m.talking { stopButton }
            Button { NotificationCenter.default.post(name: .islandProTalk, object: nil) } label: {
                Image(systemName: m.voiceState == "listening" ? "waveform" : "mic.fill").font(.system(size: 13, weight: .bold))
                    .frame(width: 34, height: 34)
                    .background(Circle().fill(m.voiceState == "listening" ? Color.green : WidgetKind.pro.color.opacity(0.85)))
            }.buttonStyle(.plain).help("Talk to Pro (⌥⌘P)")
            Button { withAnimation(.easeInOut(duration: 0.2)) { m.tab = .pro } } label: {
                Image(systemName: "bubble.left.and.bubble.right.fill").font(.system(size: 12, weight: .bold))
                    .frame(width: 34, height: 34).background(Circle().fill(Color.white.opacity(0.1)))
            }.buttonStyle(.plain).help("Recent Pro chats")
        }
    }

    var proTab: some View {
        HStack(alignment: .top, spacing: 10) {
            // recent chats
            VStack(alignment: .leading, spacing: 6) {
                Button { m.newChat() } label: {
                    Label("New chat", systemImage: "square.and.pencil").font(.system(size: 11, weight: .bold)).frame(maxWidth: .infinity, alignment: .leading)
                        .padding(.horizontal, 10).padding(.vertical, 7).background(RoundedRectangle(cornerRadius: 10).fill(WidgetKind.pro.color.opacity(0.8)))
                }.buttonStyle(.plain)
                HStack(spacing: 6) {
                    chatFilter("Island chats", on: m.islandChatsOnly) { m.islandChatsOnly = true }
                    chatFilter("All chats", on: !m.islandChatsOnly) { m.islandChatsOnly = false }
                }.padding(.top, 2)
                if m.proChats.isEmpty { Text("No chats yet").font(.system(size: 10)).foregroundColor(.white.opacity(0.45)) }
                ScrollView {
                  VStack(alignment: .leading, spacing: 4) {
                    ForEach(Array(m.proChats.enumerated()), id: \.offset) { _, c in
                    Button { m.openChat(c["id"] ?? "") } label: {
                        VStack(alignment: .leading, spacing: 1) {
                            Text(c["title"] ?? "").font(.system(size: 11, weight: .semibold)).lineLimit(1)
                            Text(c["preview"] ?? "").font(.system(size: 9)).foregroundColor(.white.opacity(0.5)).lineLimit(1)
                        }
                        .frame(maxWidth: .infinity, alignment: .leading).padding(.horizontal, 8).padding(.vertical, 5)
                        .background(RoundedRectangle(cornerRadius: 8).fill(m.proChatId == c["id"] ? Color.white.opacity(0.14) : Color.clear))
                    }.buttonStyle(.plain)
                    }
                  }
                }
                .frame(height: 220)   // fixed height: a scroll view inside the self-sizing island needs one
            }
            .frame(width: 230)
            // conversation
            VStack(alignment: .leading, spacing: 8) {
                ScrollViewReader { proxy in
                    ScrollView {
                        VStack(alignment: .leading, spacing: 8) {
                            if m.proMessages.isEmpty { Text("Ask Pro anything — or pick a recent chat on the left.").font(.system(size: 12)).foregroundColor(.white.opacity(0.5)) }
                            ForEach(Array(m.proMessages.enumerated()), id: \.offset) { i, msg in
                                let mine = msg["role"] == "user"
                                HStack {
                                    if mine { Spacer(minLength: 60) }
                                    Text(msg["content"] ?? "").font(.system(size: 12)).textSelection(.enabled)
                                        .padding(.horizontal, 10).padding(.vertical, 7)
                                        .background(RoundedRectangle(cornerRadius: 12).fill(mine ? WidgetKind.pro.color.opacity(0.55) : Color.white.opacity(0.08)))
                                    if !mine { Spacer(minLength: 60) }
                                }.id(i)
                            }
                            if m.proBusy { Text("Pro is thinking…").font(.system(size: 11)).foregroundColor(.white.opacity(0.5)).id(-1) }
                        }
                    }
                    .frame(height: 230)   // fixed height: a scroll view inside the self-sizing island needs one
                    .onChange(of: m.proMessages.count) { n in withAnimation { proxy.scrollTo(n - 1, anchor: .bottom) } }
                }
                proBar
            }
        }
        .onAppear { m.loadChats(); m.showIslandChat() }
    }

    var proBar: some View {
        VStack(alignment: .leading, spacing: 8) {
            if let pf = m.pendingFile {
                HStack(spacing: 8) {
                    Image(systemName: "doc.badge.arrow.up").foregroundColor(WidgetKind.approvals.color)
                    Text(pf.text).font(.system(size: 12, weight: .semibold)).lineLimit(1)
                    Spacer()
                    Button { m.pendingFile = nil } label: { Text("Cancel").font(.system(size: 11, weight: .bold)).padding(.horizontal, 10).padding(.vertical, 5).background(Capsule().fill(Color.white.opacity(0.12))) }.buttonStyle(.plain)
                    Button { let r = pf.run; m.pendingFile = nil; r() } label: { Text("Confirm").font(.system(size: 11, weight: .bold)).padding(.horizontal, 12).padding(.vertical, 5).background(Capsule().fill(Color.green.opacity(0.85))) }.buttonStyle(.plain)
                }
                .padding(10).background(RoundedRectangle(cornerRadius: 12).fill(Color.white.opacity(0.06)))
            }
            if !m.voiceState.isEmpty {
                HStack(spacing: 6) {
                    Image(systemName: m.voiceState == "speaking" ? "speaker.wave.2.fill" : (m.voiceState == "thinking" ? "ellipsis" : "waveform"))
                        .foregroundColor(WidgetKind.pro.color)
                    Text(m.voiceState == "listening" ? "Listening… أنا سامعك" : (m.voiceState == "thinking" ? "Pro is thinking…" : (m.voiceState == "speaking" ? "Pro is answering" : m.voiceState)))
                        .font(.system(size: 11, weight: .semibold)).foregroundColor(.white.opacity(0.7))
                    if m.talking {
                        Spacer(minLength: 0)
                        stopButton
                    }
                }
            }
            HStack(spacing: 10) {
                ZStack {
                    Circle().fill(LinearGradient(colors: [m.accent, m.accent.opacity(0.5)], startPoint: .top, endPoint: .bottom))
                    Image(systemName: "sparkles").font(.system(size: 11, weight: .bold))
                }.frame(width: 28, height: 28)
                TextField("Ask Pro anything…", text: $m.proInput, onCommit: { m.askPro() })
                    .textFieldStyle(.plain).font(.system(size: 13))
                    .padding(.horizontal, 12).padding(.vertical, 8)
                    .background(Capsule().fill(Color.white.opacity(0.09)))
                    .onTapGesture { m.pinned = true }
                Button { NotificationCenter.default.post(name: .islandProTalk, object: nil) } label: {
                    Image(systemName: m.voiceState == "listening" ? "waveform" : "mic.fill").font(.system(size: 13, weight: .bold))
                        .frame(width: 34, height: 34)
                        .background(Circle().fill(m.voiceState == "listening" ? Color.green : WidgetKind.pro.color.opacity(0.85)))
                }.buttonStyle(.plain).help("Talk to Pro (⌥⌘P)")
            }
        }
    }
}

// MARK: - "Hi Pro" voice — the same as voice mode in SocialFlow
// macOS only listens for the words "Hi Pro" / "يا برو". After that everything is SocialFlow's: the question is written down by
// transcribe-audio.php (Egyptian Arabic + English), answered by the real Pro, and spoken by tts.php in Pro's own voice.

final class ProVoice: NSObject, AVAudioPlayerDelegate {
    private enum Mode { case off, wake, capture, thinking, talking }
    weak var m: IslandModel?
    private var mode: Mode = .off
    private var running = false             // "Always listen" is on
    // microphone
    private let engine = AVAudioEngine()
    private var tapOn = false
    private var rate: Double = 48000
    private var preroll: [Float] = []       // the last 1.5 s, so words said right after "Hi Pro" are not lost
    private var recording: [Float] = []
    private var noise: Float = 0.004
    private var lastLoud = Date.distantPast
    private var spoke = false
    private var quietAt: Date?              // when the song / the Mac went quiet in this question
    private var peak: Float = 0             // your voice in this question; with a song in the background, much quieter than this = silence
    private var captureStart = Date()
    private var turn = 0                    // goes up with every step; late answers from an older step are ignored
    // wake word
    private var recognizer: SFSpeechRecognizer?
    private var req: SFSpeechAudioBufferRecognitionRequest?
    private let reqLock = NSLock()
    private var task: SFSpeechRecognitionTask?
    private var session = 0
    private var useServer = false           // the on-device speech model is missing on this Mac → use Apple's normal one
    private var quickFails = 0
    private var startedAt = Date()
    private var restartTimer: Timer?
    // speaking
    private var player: AVAudioPlayer?
    private var parts: [String] = []
    private var partIndex = 0
    private var partVoice = "onyx"
    private var audioCache: [String: Data] = [:]
    private var afterTalk: (() -> Void)?

    init(model: IslandModel) {
        super.init(); m = model
        model.onProReply = { [weak self] text, voice in self?.reply(text, voice: voice) }
        model.onCloseVoice = { [weak self] in self?.endConversation() }
        // Headphones plugged in / out: macOS stops the microphone, so start it again.
        NotificationCenter.default.addObserver(forName: .AVAudioEngineConfigurationChange, object: engine, queue: .main) { [weak self] _ in
            guard let self = self, !self.engine.isRunning else { return }
            self.tapOn = false
            if self.mode == .wake { self.startWake() } else if self.mode == .capture { _ = self.startMic() }
        }
    }

    private var arabic: Bool { m?.voiceArabic ?? true }
    private var greeting: String { arabic ? "أيوه، سامعك" : "Yes, I'm listening" }

    // MARK: on / off
    func start() {
        guard m?.voiceOn == true else { return }
        SFSpeechRecognizer.requestAuthorization { st in
            DispatchQueue.main.async {
                guard st == .authorized else { self.m?.voiceState = "Allow Speech Recognition in System Settings"; return }
                self.withMic {
                    self.running = true; self.useServer = false; self.quickFails = 0
                    self.fetchAudio(self.greeting, voice: "onyx") { _ in }      // ready before the first "Hi Pro"
                    self.startWake()
                }
            }
        }
    }
    func stop() {
        running = false
        endConversation()
        m?.voiceState = ""
    }
    /// ⌥⌘P or the mic button: talk right away, no "Hi Pro" needed.
    func listenOnce() {
        if mode == .capture { if spoke { sendRecording() } else { endConversation() }; return }   // pressed again → send now
        if mode == .thinking { return }
        if SFSpeechRecognizer.authorizationStatus() == .notDetermined { SFSpeechRecognizer.requestAuthorization { _ in } }   // to hear "stop" while Pro talks
        withMic {
            self.stopTalking()
            NSSound(named: "Pop")?.play()
            self.show()
            self.startCapture()
        }
    }
    private func withMic(_ go: @escaping () -> Void) {
        AVCaptureDevice.requestAccess(for: .audio) { ok in
            DispatchQueue.main.async {
                guard ok else { self.m?.voiceState = "Allow the Microphone in System Settings"; return }
                go()
            }
        }
    }
    private func show() {
        guard let m = m else { return }
        m.proReply = ""
        if m.expanded { m.pinned = true; m.tab = .pro }     // closed stays closed: the notch only shows a small "Listening…"
    }
    /// Back to waiting for "Hi Pro" (or fully off when always-listening is off).
    private func endConversation() {
        if mode == .capture || mode == .thinking || mode == .talking, let m = m {
            m.cancelAsk()
            SFEngine.shared.dropWaiting(key: m.key)
        }
        turn += 1
        stopTalking()
        m?.restoreMusic()
        recording = []; spoke = false
        if ["listening", "thinking", "speaking"].contains(m?.voiceState ?? "") { m?.voiceState = "" }
        if running { startWake() } else { mode = .off; stopWake(); stopMic() }
    }

    // MARK: microphone
    private func startMic() -> Bool {
        if engine.isRunning && tapOn { return true }
        let input = engine.inputNode
        input.removeTap(onBus: 0)
        let format = input.outputFormat(forBus: 0)
        guard format.sampleRate > 0, format.channelCount > 0 else { m?.voiceState = "No microphone found"; return false }
        rate = format.sampleRate
        input.installTap(onBus: 0, bufferSize: 4096, format: format) { [weak self] buf, _ in
            guard let self = self else { return }
            self.reqLock.lock(); self.req?.append(buf); self.reqLock.unlock()
            guard let ch = buf.floatChannelData else { return }
            let n = Int(buf.frameLength)
            guard n > 0 else { return }
            let samples = Array(UnsafeBufferPointer(start: ch[0], count: n))
            DispatchQueue.main.async { self.heardSound(samples) }
        }
        tapOn = true
        engine.prepare()
        do { try engine.start() } catch { m?.voiceState = "The microphone could not start"; stopMic(); return false }
        return true
    }
    private func stopMic() {
        if tapOn { engine.inputNode.removeTap(onBus: 0); tapOn = false }
        if engine.isRunning { engine.stop() }
    }
    private func heardSound(_ s: [Float]) {
        var sum: Float = 0
        for v in s { sum += v * v }
        let level: Float = (sum / Float(s.count)).squareRoot()
        // Learns how noisy the room is, so a fan or a quiet mic both work.
        noise = level < noise ? noise * 0.7 + level * 0.3 : min(noise * 1.005, 0.02)
        // While Pro listens it catches a quieter voice too: a loud song just before must not raise the bar for you.
        var loud: Bool = level > max(0.006, noise * 3.5)
        if mode == .capture {
            let starting: Bool = Date().timeIntervalSince(captureStart) < 1      // the room's noise is still being measured without the song
            let room: Float = starting ? min(noise, 0.006) : noise
            loud = level > max(0.004, room * 2.5)
        }
        if mode == .capture && spoke && m?.musicLow == true {
            // only to notice that you finished: the soft song that is left is not your voice
            peak = max(peak * 0.985, level)
            if level < peak * 0.18 { loud = false }
        }
        if loud { lastLoud = Date() }
        if mode == .wake {
            preroll.append(contentsOf: s)
            let keep = Int(rate * 1.5)
            if preroll.count > keep { preroll.removeFirst(preroll.count - keep) }
            return
        }
        guard mode == .capture else { return }
        recording.append(contentsOf: s)
        if loud { spoke = true }
        let length = Date().timeIntervalSince(captureStart)
        let quiet = Date().timeIntervalSince(lastLoud)
        // Same timing as voice mode in SocialFlow: 1.3 s of silence sends it, 25 s is the longest question.
        // Sound only from before it went quiet may have been the song, not you: wait longer for your voice.
        var patience: Double = 1.3
        if let q = quietAt, lastLoud < q.addingTimeInterval(0.2) { patience = 4 }
        let longest: Double = m?.musicLow == true ? 12 : 25      // a song may never leave silence
        if spoke && (quiet > patience || length > longest) { sendRecording() }
        else if !spoke && length > 10 { closeQuietly() }
    }
    /// Nobody said anything more: stop the conversation and let the island fold again.
    private func closeQuietly() {
        endConversation()
        DispatchQueue.main.asyncAfter(deadline: .now() + 8) { [weak self] in
            guard let m = self?.m, m.voiceState.isEmpty, m.pendingFile == nil, !m.proBusy else { return }
            m.pinned = false
        }
    }

    // MARK: wake word
    private func startWake() {
        guard running else { return }
        mode = .wake; preroll = []
        guard startMic() else { return }
        beginSession()
    }
    /// While Pro thinks or talks, the Mac only waits for "stop" (or "Hi Pro", to ask something else).
    private func listenForStop(_ spoken: String) {
        let t = spoken.lowercased()
        guard SFSpeechRecognizer.authorizationStatus() == .authorized,
              t.range(of: "\\b(stop|khalas|enough|shut up|hi pro|hey pro)", options: .regularExpression) == nil,     // Pro says the word itself: it would stop on its own voice
              startMic() else { stopWake(); return }
        beginSession()
    }
    static func saidStop(_ text: String) -> Bool {
        let words = "\\b(stop|khalas|enough|shut up)\\b"
        return text.lowercased().range(of: words, options: .regularExpression) != nil
    }
    static func calledAgain(_ text: String) -> Bool {
        text.lowercased().range(of: "\\b(hi|hey|hello),? pro\\b", options: .regularExpression) != nil
    }
    private func stopWake() {
        session += 1; restartTimer?.invalidate()
        task?.cancel(); task = nil
        reqLock.lock(); req?.endAudio(); req = nil; reqLock.unlock()
    }
    private func beginSession() {
        stopWake()
        let mine = session
        // The English recogniser hears both "Hi Pro" and "يا برو" (it writes "yeah bro"), so one is enough for both languages.
        if recognizer == nil { recognizer = SFSpeechRecognizer(locale: Locale(identifier: "en-US")) }
        let r = SFSpeechAudioBufferRecognitionRequest()
        r.shouldReportPartialResults = true
        let state0 = mode                       // waiting for "Hi Pro", or for "stop" while Pro thinks / talks
        r.contextualStrings = state0 == .wake ? ["Hi Pro", "Hey Pro", "Ya Pro"] : ["Stop", "Stop Pro", "Hi Pro"]
        let onDevice: Bool = !useServer && (recognizer?.supportsOnDeviceRecognition ?? false)
        if onDevice { r.requiresOnDeviceRecognition = true }
        reqLock.lock(); req = r; reqLock.unlock()
        startedAt = Date()
        let state: String = m?.voiceState ?? ""
        if quickFails == 0 && !["", "listening", "thinking", "speaking"].contains(state) { m?.voiceState = "" }
        task = recognizer?.recognitionTask(with: r) { [weak self] res, err in
            let text: String? = res?.bestTranscription.formattedString
            let ended: Bool = err != nil || (res?.isFinal ?? false)
            let code: Int = (err as NSError?)?.code ?? 0
            DispatchQueue.main.async {
                guard let self = self, mine == self.session, self.mode == state0 else { return }
                if let text = text {
                    self.quickFails = 0
                    if state0 != .wake {
                        if ProVoice.saidStop(text) { self.m?.stopPro(); return }
                        if state0 == .talking && ProVoice.calledAgain(text) { self.stopTalking(); self.startCapture(); return }
                    } else if ProVoice.isWake(text) { self.woke(); return }
                }
                if ended { self.sessionEnded(mine, code: code, failed: err != nil && text == nil, onDevice: onDevice) }
            }
        }
        // Recognition sessions last about a minute: refresh before that.
        restartTimer = Timer.scheduledTimer(withTimeInterval: 50, repeats: false) { [weak self] _ in
            guard let self = self, mine == self.session, self.mode == state0 else { return }
            self.beginSession()
        }
    }
    private func sessionEnded(_ mine: Int, code: Int, failed: Bool, onDevice: Bool) {
        var wait: Double = 0.4
        let noSpeech: Bool = code == 1110
        if failed && !noSpeech && Date().timeIntervalSince(startedAt) < 2 {
            quickFails += 1
            if onDevice { useServer = true }
            else if quickFails >= 3 && mode != .wake { return }      // the Stop button still works
            else if quickFails >= 3 { m?.voiceState = "Turn on Dictation: System Settings → Keyboard"; wait = 30 }
        }
        let state0 = mode
        DispatchQueue.main.asyncAfter(deadline: .now() + wait) { [weak self] in
            guard let self = self, mine == self.session, self.mode == state0 else { return }
            self.beginSession()
        }
    }
    static func isWake(_ text: String) -> Bool {
        let t = text.lowercased()
        let prefixed = "(^|\\s)(hi|hey|high|hay|hello|ok|okay|yo|ya|yah|yeah|yes),?\\s+(pro|bro|probe|prob)\\b"
        let alone = "^\\s*(pro|bro|yabro|yapro|hypro|hybro)\\b"
        return t.range(of: prefixed, options: .regularExpression) != nil || t.range(of: alone, options: .regularExpression) != nil
    }
    private func woke() {
        let before = preroll
        stopWake()
        show()
        turn += 1; let mine = turn
        beginCapture(with: before)
        checkOnlyCalled(mine, since: Date())
    }
    /// Only "Hi Pro" and then quiet → answer straight away. Still talking after it → keep recording the question.
    private func checkOnlyCalled(_ mine: Int, since wokeAt: Date) {
        DispatchQueue.main.asyncAfter(deadline: .now() + 0.15) { [weak self] in
            guard let self = self, mine == self.turn, self.mode == .capture else { return }
            if self.lastLoud.timeIntervalSince(wokeAt) > 0.45 { return }
            if Date().timeIntervalSince(self.lastLoud) > 0.45 { self.greet(); return }
            self.checkOnlyCalled(mine, since: wokeAt)
        }
    }
    private func greet() {
        recording = []
        say(greeting, voice: "onyx") { [weak self] in self?.startCapture() }
    }

    // MARK: the question
    private func startCapture() {
        turn += 1
        stopWake()
        beginCapture(with: [])
    }
    private func beginCapture(with first: [Float]) {
        mode = .capture
        recording = first; spoke = false; captureStart = Date(); peak = 0
        m?.proInput = ""; m?.voiceState = "listening"
        quietAt = nil
        m?.quietMac { [weak self] in self?.quietAt = Date() }
        m?.lowerMusic { [weak self] in self?.peak = 0; self?.quietAt = Date() }      // measured again without the loud song
        if !startMic() { mode = .off; m?.restoreMusic() }
    }
    private func sendRecording() {
        let samples = recording
        recording = []; mode = .thinking; turn += 1
        let mine = turn
        m?.voiceState = "thinking"
        guard samples.count > Int(rate * 0.3), let m = m else { startCapture(); return }
        listenForStop("")
        m.transcribe(ProVoice.wav(ProVoice.boosted(samples), rate: rate)) { [weak self] text in
            guard let self = self, mine == self.turn else { return }
            guard let heard = text else {
                self.say(self.arabic ? "معلش مسمعتكش كويس، ممكن تقول تاني؟" : "Sorry, I didn't catch that. Can you say it again?", voice: "onyx") { [weak self] in self?.startCapture() }
                return
            }
            let q = ProVoice.dropWake(heard)
            if q.count <= 2 {
                if q.isEmpty && heard.trimmingCharacters(in: .whitespacesAndNewlines).isEmpty { self.startCapture() } else { self.greet() }
                return
            }
            if let m = self.m, m.proBusy { m.cancelAsk() }       // an older question: this one counts
            self.m?.proInput = q
            self.m?.askPro()
        }
    }
    /// "يا برو …" / "Hi Pro, …" at the start is only the call, not part of the question.
    static func dropWake(_ s: String) -> String {
        let t = s.trimmingCharacters(in: .whitespacesAndNewlines)
        let p = "^[\\s,،.!؟?]*(يا|هاي|هاى|ya|hey|hi|high|hello)?[\\s,،]*(برو|بروو|برّو|pro|bro)(?=[\\s,،.!?؟]|$)[\\s,،.!?؟]*"
        return t.replacingOccurrences(of: p, with: "", options: [.regularExpression, .caseInsensitive]).trimmingCharacters(in: .whitespacesAndNewlines)
    }
    /// A quiet voice is made louder before it is written down (never more than 10 times).
    static func boosted(_ s: [Float]) -> [Float] {
        var top: Float = 0
        for v in s { top = max(top, abs(v)) }
        guard top > 0.001, top < 0.6 else { return s }
        let gain: Float = min(10, 0.7 / top)
        return s.map { $0 * gain }
    }
    /// 16 kHz mono WAV: small to send, and what the transcription wants.
    static func wav(_ s: [Float], rate: Double) -> Data {
        let step: Double = max(1, rate / 16000)
        let outRate = UInt32(rate / step)
        let count = Int(Double(s.count) / step)
        var pcm = Data(capacity: count * 2)
        for i in 0..<count {
            let a = Int(Double(i) * step)
            let b = min(s.count, max(a + 1, Int(Double(i + 1) * step)))
            var sum: Float = 0
            for k in a..<b { sum += s[k] }
            let v: Float = max(-1, min(1, sum / Float(b - a)))
            var x = Int16(v * 32767).littleEndian
            withUnsafeBytes(of: &x) { pcm.append(contentsOf: $0) }
        }
        var d = Data()
        func u32(_ v: UInt32) { var x = v.littleEndian; withUnsafeBytes(of: &x) { d.append(contentsOf: $0) } }
        func u16(_ v: UInt16) { var x = v.littleEndian; withUnsafeBytes(of: &x) { d.append(contentsOf: $0) } }
        d.append(Data("RIFF".utf8)); u32(UInt32(36 + pcm.count)); d.append(Data("WAVEfmt ".utf8))
        u32(16); u16(1); u16(1); u32(outRate); u32(outRate * 2); u16(2); u16(16)
        d.append(Data("data".utf8)); u32(UInt32(pcm.count)); d.append(pcm)
        return d
    }

    // MARK: Pro's voice
    private func reply(_ text: String, voice: String) {
        guard mode == .thinking else { return }      // a typed question gets a written answer only
        let end: Bool = m?.endAfterReply ?? false
        m?.endAfterReply = false
        say(text, voice: voice) { [weak self] in
            if end { self?.endConversation() } else { self?.startCapture() }     // then keep listening, like the website
        }
    }
    private func say(_ text: String, voice: String, then: @escaping () -> Void) {
        stopTalking()
        turn += 1
        mode = .talking; m?.voiceState = "speaking"
        m?.unquietMac()          // so you hear the answer; the song itself stays low
        m?.lowerMusic { }
        parts = ProVoice.split(text); partIndex = 0; partVoice = voice; afterTalk = then
        if parts.isEmpty { finishTalking(); return }
        if text == greeting { stopWake() } else { listenForStop(text) }
        playPart()
    }
    private func playPart() {
        guard partIndex < parts.count else { finishTalking(); return }
        let mine = turn
        if partIndex + 1 < parts.count { fetchAudio(parts[partIndex + 1], voice: partVoice) { _ in } }
        fetchAudio(parts[partIndex], voice: partVoice) { [weak self] data in
            guard let self = self, mine == self.turn, self.mode == .talking else { return }
            guard let data = data, let p = try? AVAudioPlayer(data: data) else { self.partIndex += 1; self.playPart(); return }
            p.delegate = self; p.enableRate = true; p.rate = 1.25       // the website's normal speaking speed
            self.player = p
            if !p.play() { self.partIndex += 1; self.playPart() }
        }
    }
    func audioPlayerDidFinishPlaying(_ p: AVAudioPlayer, successfully flag: Bool) {
        DispatchQueue.main.async {
            guard p === self.player, self.mode == .talking else { return }
            self.player = nil; self.partIndex += 1; self.playPart()
        }
    }
    private func finishTalking() {
        let next = afterTalk; afterTalk = nil; player = nil
        let mine = turn
        // a short pause, so Pro does not hear the end of its own voice
        DispatchQueue.main.asyncAfter(deadline: .now() + 0.25) { [weak self] in
            guard let self = self, mine == self.turn, self.mode == .talking else { return }
            next?()
        }
    }
    private func stopTalking() { player?.stop(); player = nil; afterTalk = nil; parts = [] }
    /// tts.php audio, tried three times so Pro always keeps the same voice.
    private func fetchAudio(_ text: String, voice: String, tries: Int = 3, done: @escaping (Data?) -> Void) {
        let id = voice + "|" + text
        if let d = audioCache[id] { done(d); return }
        guard let m = m else { done(nil); return }
        m.speech(text, voice: voice) { [weak self] data in
            guard let self = self else { return }
            if let data = data {
                if self.audioCache.count > 40 { self.audioCache = [:] }
                self.audioCache[id] = data; done(data)
            } else if tries > 1 {
                DispatchQueue.main.asyncAfter(deadline: .now() + 0.6) { self.fetchAudio(text, voice: voice, tries: tries - 1, done: done) }
            } else { done(nil) }
        }
    }
    /// Reads like the website: no markdown or links, sentences grouped so the first one starts quickly.
    static func split(_ text: String) -> [String] {
        var t = text.replacingOccurrences(of: "https?://\\S+", with: " ", options: .regularExpression)
        t = t.replacingOccurrences(of: "[*_#`>|\\[\\]]", with: "", options: .regularExpression)
        t = t.replacingOccurrences(of: "\\s+", with: " ", options: .regularExpression).trimmingCharacters(in: .whitespaces)
        t = String(t.prefix(1500))
        var out: [String] = []; var cur = ""
        for c in t {
            cur.append(c)
            let limit = out.isEmpty ? 25 : 120
            if ".!؟?".contains(c) && cur.count >= limit { out.append(cur.trimmingCharacters(in: .whitespaces)); cur = "" }
            else if c == " " && cur.count > 260 { out.append(cur.trimmingCharacters(in: .whitespaces)); cur = "" }
        }
        let rest = cur.trimmingCharacters(in: .whitespaces)
        if !rest.isEmpty { out.append(rest) }
        return out
    }
}

// MARK: - Settings window

extension Notification.Name {
    static let openIslandSettings = Notification.Name("openIslandSettings")
    static let islandVoiceChanged = Notification.Name("islandVoiceChanged")
    static let islandCommandBar = Notification.Name("islandCommandBar")
    static let islandProTalk = Notification.Name("islandProTalk")
}

struct SettingsView: View {
    @ObservedObject var m: IslandModel
    @State private var launchAtLogin = SMAppService.mainApp.status == .enabled
    var body: some View {
        Form {
            Section("Widgets — turn on/off and reorder") {
                ForEach(m.widgets.indices, id: \.self) { i in
                    HStack {
                        Image(systemName: m.widgets[i].kind.icon).frame(width: 20)
                        Toggle(m.widgets[i].kind.title, isOn: Binding(get: { m.widgets[i].on }, set: { v in m.widgets[i].on = v; m.saveSettings() }))
                        Spacer()
                        Button { move(i, -1) } label: { Image(systemName: "chevron.up") }.disabled(i == 0)
                        Button { move(i, 1) } label: { Image(systemName: "chevron.down") }.disabled(i == m.widgets.count - 1)
                    }
                }
            }
            Section("Island") {
                Picker("Next to the notch show", selection: Binding(get: { m.peek }, set: { v in m.peek = v; m.saveSettings() })) {
                    ForEach(Peek.allCases) { p in Text(p.title).tag(p) }
                }
                Stepper("Daily tasbeeh target: \(m.dhikrTarget)", value: Binding(get: { m.dhikrTarget }, set: { m.setDhikrTarget($0) }), in: 33...10000, step: 33)
                Picker("Clock style", selection: Binding(get: { m.clockStyle }, set: { v in m.clockStyle = v; m.saveSettings() })) {
                    ForEach(ClockStyle.allCases) { c in Text(c.title).tag(c) }
                }
                Picker("Accent colour", selection: Binding(get: { m.accentIndex }, set: { v in m.accentIndex = v; m.saveSettings() })) {
                    ForEach(accents.indices, id: \.self) { i in Text(accents[i].0).tag(i) }
                }
                Toggle("Always listen for “Hi Pro” (off = use ⌥⌘P to talk)", isOn: Binding(get: { m.voiceOn }, set: { v in m.voiceOn = v; UserDefaults.standard.set(v, forKey: "sf_island_voice"); NotificationCenter.default.post(name: .islandVoiceChanged, object: nil) }))
                Picker("Pro answers “Hi Pro” in", selection: Binding(get: { m.voiceArabic }, set: { v in m.voiceArabic = v; UserDefaults.standard.set(v, forKey: "sf_island_voice_ar"); NotificationCenter.default.post(name: .islandVoiceChanged, object: nil) })) {
                    Text("English").tag(false); Text("Arabic (أيوه، سامعك)").tag(true)
                }
                Picker("Theme", selection: Binding(get: { m.glass ? 2 : (m.light ? 1 : 0) }, set: { v in m.glass = v == 2; m.light = v == 1; m.saveSettings() })) {
                    Text("Dark").tag(0); Text("Light").tag(1); Text("Glass (transparent, Apple style)").tag(2)
                }.pickerStyle(.segmented)
                Toggle("Open at login", isOn: Binding(get: { launchAtLogin }, set: { on in
                    launchAtLogin = on
                    do { if on { try SMAppService.mainApp.register() } else { try SMAppService.mainApp.unregister() } } catch {}
                }))
            }
            Section("Account") {
                Text(m.data.map { "Connected as \($0.name)" } ?? "Not connected").foregroundColor(.secondary)
                Button("Reconnect (opens SocialFlow)") { NSWorkspace.shared.open(URL(string: kServer + "/?page=account")!) }
            }
        }
        .formStyle(.grouped)
        .frame(width: 440, height: 560)
    }
    func move(_ i: Int, _ d: Int) {
        let j = i + d
        guard j >= 0, j < m.widgets.count else { return }
        m.widgets.swapAt(i, j); m.saveSettings()
    }
}

// MARK: - Panel + app

final class IslandPanel: NSPanel {
    override var canBecomeKey: Bool { true }   // so you can type to Pro
    override var canBecomeMain: Bool { false }
}

final class AppDelegate: NSObject, NSApplicationDelegate {
    let model = IslandModel()
    var panel: IslandPanel!
    var status: NSStatusItem!
    var settingsWindow: NSWindow?
    var monitors: [Any] = []
    var collapseWork: DispatchWorkItem?
    var lastActivity = Date()
    var openMaxHeight: CGFloat = 0      // tallest the island has been while open — the safe area never shrinks under the mouse
    var lastTabChange = Date.distantPast
    var lastTab: IslandTab = .home
    var voice: ProVoice!
    var overStop = false                // the mouse is on the Stop button in the closed notch
    var justStopped = false

    func applicationDidFinishLaunching(_ n: Notification) {
        NSApp.setActivationPolicy(.accessory)
        // Links like socialflow-island://connect?key=… come from the "Connect this Mac" button in SocialFlow.
        NSAppleEventManager.shared().setEventHandler(self, andSelector: #selector(handleURL(_:reply:)),
                                                     forEventClass: AEEventClass(kInternetEventClass), andEventID: AEEventID(kAEGetURL))

        let scr = screen()
        let notchH = scr.safeAreaInsets.top > 0 ? scr.safeAreaInsets.top : NSStatusBar.system.thickness
        var notchW: CGFloat = 200
        if let l = scr.auxiliaryTopLeftArea, let r = scr.auxiliaryTopRightArea { notchW = scr.frame.width - l.width - r.width }
        kCollapsed = CGSize(width: notchW + 2 * kWing, height: notchH)
        let sw = scr.frame.width
        kWide = min(max(sw - 90, 760), 1380)
        kPanelSize = NSSize(width: kWide + 60, height: 600)
        panel = IslandPanel(contentRect: panelFrame(), styleMask: [.borderless, .nonactivatingPanel], backing: .buffered, defer: false)
        panel.isOpaque = false; panel.backgroundColor = .clear; panel.hasShadow = false
        panel.level = .statusBar + 1
        panel.collectionBehavior = [.canJoinAllSpaces, .stationary, .fullScreenAuxiliary, .ignoresCycle]
        panel.isMovable = false
        panel.ignoresMouseEvents = true
        panel.contentView = NSHostingView(rootView: IslandView(m: model))
        panel.orderFrontRegardless()

        model.start()
        model.restoreMusic()      // the app was closed in the middle of a conversation: give the song its volume back
        voice = ProVoice(model: model)
        voice.start()
        NotificationCenter.default.addObserver(forName: .islandVoiceChanged, object: nil, queue: .main) { [weak self] _ in
            guard let self = self else { return }
            self.voice.stop(); if self.model.voiceOn { self.voice.start() }
        }
        setupMenu(); setupEditMenu()
        registerCommandHotKey()
        NotificationCenter.default.addObserver(forName: .islandCommandBar, object: nil, queue: .main) { [weak self] _ in
            guard let self = self else { return }
            if self.model.expanded && self.model.tab == .search { self.closeIsland(); return }
            self.lastActivity = Date()
            self.model.searchText = ""; self.model.searchResults = []
            self.model.tab = .search; self.model.pinned = true; self.model.expanded = true
            NSApp.activate(ignoringOtherApps: true)
            self.panel.ignoresMouseEvents = false
            self.panel.makeKeyAndOrderFront(nil)
        }
        NotificationCenter.default.addObserver(forName: .islandProTalk, object: nil, queue: .main) { [weak self] _ in
            guard let self = self else { return }
            self.lastActivity = Date()
            if self.model.expanded {     // closed: keep the keyboard in the app you are using
                NSApp.activate(ignoringOtherApps: true)
                self.panel.makeKeyAndOrderFront(nil)
            }
            self.voice.listenOnce()
        }
        DispatchQueue.main.asyncAfter(deadline: .now() + 8) { [weak self] in if let k = self?.model.key { SFEngine.shared.warmUp(key: k) } }
        DispatchQueue.main.asyncAfter(deadline: .now() + 30) { [weak self] in self?.model.checkForUpdate() }
        Timer.scheduledTimer(withTimeInterval: 6 * 3600, repeats: true) { [weak self] _ in self?.model.checkForUpdate() }
        // Track the mouse ourselves: the window never resizes, so nothing shakes.
        if let g = NSEvent.addGlobalMonitorForEvents(matching: [.mouseMoved, .leftMouseDragged], handler: { [weak self] _ in self?.track() }) { monitors.append(g) }
        if let l = NSEvent.addLocalMonitorForEvents(matching: [.mouseMoved, .leftMouseDragged], handler: { [weak self] e in self?.track(); return e }) { monitors.append(l) }
        Timer.scheduledTimer(withTimeInterval: 0.25, repeats: true) { [weak self] _ in self?.track() }
        // Click anywhere outside the island → it closes (and drops anything it was holding open)
        if let g = NSEvent.addGlobalMonitorForEvents(matching: [.leftMouseDown, .rightMouseDown], handler: { [weak self] _ in
            guard let self = self, self.model.expanded else { return }
            if !self.islandRect().insetBy(dx: -12, dy: -12).contains(NSEvent.mouseLocation) { self.closeIsland() }
        }) { monitors.append(g) }
        // Esc closes it while the island has the keyboard
        if let l = NSEvent.addLocalMonitorForEvents(matching: [.keyDown], handler: { [weak self] e in
            if e.keyCode == 53 { self?.closeIsland(); return nil }
            self?.lastActivity = Date(); return e
        }) { monitors.append(l) }
        // Safety: kept open but untouched for 45 seconds → close
        Timer.scheduledTimer(withTimeInterval: 5, repeats: true) { [weak self] _ in
            guard let self = self, self.model.pinned || self.model.expanded else { return }
            if Date().timeIntervalSince(self.lastActivity) > 45 && !self.islandRect().contains(NSEvent.mouseLocation) && self.model.voiceState.isEmpty { self.closeIsland() }
        }

        NotificationCenter.default.addObserver(forName: NSApplication.didChangeScreenParametersNotification, object: nil, queue: .main) { [weak self] _ in
            guard let self = self else { return }
            self.panel.setFrame(self.panelFrame(), display: true)
        }
        NotificationCenter.default.addObserver(forName: .openIslandSettings, object: nil, queue: .main) { [weak self] _ in self?.openSettings() }
        if UserDefaults.standard.object(forKey: "sf_island_login_set") == nil {
            try? SMAppService.mainApp.register()
            UserDefaults.standard.set(true, forKey: "sf_island_login_set")
        }
    }

    func screen() -> NSScreen { NSScreen.screens.first { $0.safeAreaInsets.top > 0 } ?? NSScreen.main ?? NSScreen.screens[0] }
    func panelFrame() -> NSRect {
        let f = screen().frame
        return NSRect(x: f.midX - kPanelSize.width / 2, y: f.maxY - kPanelSize.height, width: kPanelSize.width, height: kPanelSize.height)
    }

    // Visible island rect in screen coordinates
    func islandRect() -> NSRect {
        let f = panelFrame()
        if model.expanded { openMaxHeight = max(openMaxHeight, model.contentSize.height) } else { openMaxHeight = 0 }
        let size = model.expanded ? CGSize(width: kWide, height: max(openMaxHeight, model.contentSize.height) + kTabBarSpace + 20) : kCollapsed
        return NSRect(x: f.midX - size.width / 2, y: f.maxY - size.height, width: size.width, height: size.height)
    }
    func track() {
        let p = NSEvent.mouseLocation
        if justStopped {       // the mouse is still where the Stop button was: open the island only after it has moved away
            if !model.expanded && islandRect().insetBy(dx: -30, dy: -8).contains(p) { return }
            justStopped = false
        }
        if overStop && !model.talking { overStop = false; justStopped = true; panel.ignoresMouseEvents = true; return }
        if !model.expanded && model.talking {
            // the Stop button at the right end of the closed notch takes the click itself, the island stays closed
            let f = panelFrame()
            let stop = NSRect(x: f.midX + 230 - 92, y: f.maxY - kCollapsed.height - 2, width: 96, height: kCollapsed.height + 4)
            overStop = false
            if stop.contains(p) { panel.ignoresMouseEvents = false; overStop = true; return }
        }
        let r = islandRect()
        let hot = model.expanded ? r.insetBy(dx: -24, dy: -24) : r.insetBy(dx: -6, dy: -4)
        let inside = hot.contains(p)
        if model.tab != lastTab { lastTab = model.tab; lastTabChange = Date() }
        panel.ignoresMouseEvents = !inside   // only the visible island ever takes clicks — the rest of the screen always works
        if inside { lastActivity = Date() }
        if inside {
            collapseWork?.cancel(); collapseWork = nil
            if !model.expanded { model.expanded = true }
        } else if model.expanded && !model.pinned && collapseWork == nil && Date().timeIntervalSince(lastTabChange) > 1.5 {
            let w = DispatchWorkItem { [weak self] in
                guard let self = self else { return }
                // still outside after the delay? then fold
                if !self.islandRect().insetBy(dx: -24, dy: -24).contains(NSEvent.mouseLocation) { self.model.expanded = false }
                self.collapseWork = nil
            }
            collapseWork = w
            DispatchQueue.main.asyncAfter(deadline: .now() + 0.6, execute: w)
        }
    }

    @objc func handleURL(_ event: NSAppleEventDescriptor, reply: NSAppleEventDescriptor) {
        guard let s = event.paramDescriptor(forKeyword: keyDirectObject)?.stringValue,
              let u = URLComponents(string: s),
              let key = u.queryItems?.first(where: { $0.name == "key" })?.value, !key.isEmpty else { return }
        UserDefaults.standard.set(key, forKey: kKeyDefault)
        SFEngine.shared.reset()
        model.refresh()
        model.expanded = true
        DispatchQueue.main.asyncAfter(deadline: .now() + 4) { [weak self] in
            if self?.model.pinned == false { self?.model.expanded = false }
        }
    }

    func setupMenu() {
        status = NSStatusBar.system.statusItem(withLength: NSStatusItem.squareLength)
        status.button?.image = socialFlowMark()
        let menu = NSMenu()
        menu.addItem(withTitle: "Close island", action: #selector(closeIsland), keyEquivalent: "").target = self
        menu.addItem(.separator())
        menu.addItem(withTitle: "Open SocialFlow", action: #selector(openApp), keyEquivalent: "o").target = self
        menu.addItem(withTitle: "Ask Pro…  (⌥⌘P to talk)", action: #selector(openPro), keyEquivalent: "").target = self
        menu.addItem(withTitle: "Customize widgets…", action: #selector(openSettings), keyEquivalent: ",").target = self
        menu.addItem(withTitle: "Refresh now", action: #selector(refresh), keyEquivalent: "r").target = self
        menu.addItem(withTitle: "Search…  (⌥Space)", action: #selector(openSearch), keyEquivalent: "").target = self
        menu.addItem(withTitle: "Install latest version", action: #selector(updateNow), keyEquivalent: "").target = self
        menu.addItem(withTitle: "Paste key from clipboard", action: #selector(pasteKey), keyEquivalent: "").target = self
        menu.addItem(.separator())
        menu.addItem(withTitle: "Quit SocialFlow Island", action: #selector(NSApplication.terminate(_:)), keyEquivalent: "q")
        status.menu = menu
    }
    // The SocialFlow mark (three bars + dot), drawn as a template image so it follows the menu bar colour.
    func socialFlowMark() -> NSImage {
        let img = NSImage(size: NSSize(width: 18, height: 18), flipped: true) { _ in
            NSColor.black.setFill()
            let k: CGFloat = 18.0 / 100.0 * 1.05, ox: CGFloat = 0.2, oy: CGFloat = 0.6
            func bar(_ x: CGFloat, _ y: CGFloat, _ w: CGFloat) {
                NSBezierPath(roundedRect: NSRect(x: ox + x * k, y: oy + y * k, width: w * k, height: 17 * k), xRadius: 8.5 * k, yRadius: 8.5 * k).fill()
            }
            bar(8, 9, 50); bar(8, 37.5, 66); bar(8, 66, 36)
            NSBezierPath(ovalIn: NSRect(x: ox + 71 * k, y: oy + 64.5 * k, width: 20 * k, height: 20 * k)).fill()
            return true
        }
        img.isTemplate = true
        img.accessibilityDescription = "SocialFlow"
        return img
    }
    func setupEditMenu() {
        let main = NSMenu()
        let editItem = NSMenuItem()
        main.addItem(editItem)
        let edit = NSMenu(title: "Edit")
        editItem.submenu = edit
        edit.addItem(withTitle: "Cut", action: #selector(NSText.cut(_:)), keyEquivalent: "x")
        edit.addItem(withTitle: "Copy", action: #selector(NSText.copy(_:)), keyEquivalent: "c")
        edit.addItem(withTitle: "Paste", action: #selector(NSText.paste(_:)), keyEquivalent: "v")
        edit.addItem(withTitle: "Select All", action: #selector(NSText.selectAll(_:)), keyEquivalent: "a")
        NSApp.mainMenu = main
    }
    @objc func closeIsland() {
        collapseWork?.cancel(); collapseWork = nil
        model.closeAll()
        panel.ignoresMouseEvents = true
        panel.resignKey()     // give the keyboard back to the app you were using
    }
    @objc func openSearch() { NotificationCenter.default.post(name: .islandCommandBar, object: nil) }
    @objc func updateNow() { model.installUpdate() }
    @objc func openApp() { NSWorkspace.shared.open(URL(string: kServer)!) }
    @objc func refresh() { model.refresh(); model.readMusic() }
    @objc func openPro() { lastActivity = Date(); model.pinned = true; model.expanded = true; model.tab = .pro; panel.makeKey() }
    @objc func pasteKey() {
        let k = (NSPasteboard.general.string(forType: .string) ?? "").trimmingCharacters(in: .whitespacesAndNewlines)
        guard !k.isEmpty else { return }
        UserDefaults.standard.set(k, forKey: kKeyDefault)
        model.refresh()
    }
    @objc func openSettings() {
        if settingsWindow == nil {
            let w = NSWindow(contentRect: NSRect(x: 0, y: 0, width: 440, height: 560), styleMask: [.titled, .closable], backing: .buffered, defer: false)
            w.title = "SocialFlow Island"
            w.isReleasedWhenClosed = false
            w.contentView = NSHostingView(rootView: SettingsView(m: model))
            w.center()
            settingsWindow = w
        }
        NSApp.activate(ignoringOtherApps: true)
        settingsWindow?.makeKeyAndOrderFront(nil)
    }
}

let app = NSApplication.shared
let delegate = AppDelegate()
app.delegate = delegate
app.run()
