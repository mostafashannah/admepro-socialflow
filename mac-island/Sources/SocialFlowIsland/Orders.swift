import Foundation

// MARK: - Orders the island does itself
// "شغل مزيكا", "play music", "خد آخر حاجة في الريسنت حطها على التاسك", "stop", "new session"…
// Written as word lists on purpose: Egyptian Arabic, English, and Arabic in Latin letters (sha3'aly mazeka, 5od a5r 7aga).
// Anything not recognised here goes to Pro as before.
enum IslandOrder: Equatable {
    case stop                    // stop talking and listening
    case newSession
    case play                    // just music, nothing particular
    case pause, next, previous
    case louder, quieter
    case volume(Int)             // "volume 50", "الصوت ٥٠"
    case restart                 // the same song from the beginning
    case whatSong
    case search                  // a particular song or singer: Pro finds the words to search for
    case fileToTask(LatestFile, task: String, current: Bool)   // current = "this task"

    struct LatestFile: Equatable { var count: Int; var kind: String; var folder: String }   // kind: "", image, video, pdf, screenshot

    // MARK: words
    static let wStop = "stop|stop it|stop talking|stop listening|stop now|enough|thats enough|that is enough|quiet|be quiet|shut up|bye|goodbye|thats all|thanks|thank you|وقف|وقفي|اقف|توقف|استوب|ستوب|اسكت|اسكتي|بس|خلاص|كفايه|خلصنا|سلام|مع السلامه|باي|اقفل|بطل|بطل كلام|متتكلمش|ماتتكلمش|مش عايز حاجه|شكرا|5alas|khalas|bas|eskot|oskot|uskut|wa2af|wa2ef|kefaya"
    static let wPolite = "pro|bro|برو|يا|ya|hey|hi|please|لو سمحت|من فضلك|كده|kda|keda|بقي|ba2a|ok|okay|طيب|tayeb"
    static let wNew = "new session|new chat|new conversation|fresh chat|fresh session|start over|سيشن جديد|سيشن جديده|شات جديد|شات جديده|محادثه جديده|جلسه جديده|كلام جديد|نيو سيشن|نيو شات|session gdeeda|session gdeda|session gedida|session gdida|chat gdeed|chat gded|chat gedid"
    static let wMusic = "music|musics|song|songs|spotify|mazeka|mazika|mazzika|mazikka|mzeka|mazeeka|aghany|aghani|a8any|a8ani|oghnya|oghneya|oghniya|o3naya|o3nya|o3neya|o3niya|o8nya|o8neya|oghnia|a3any|a3ani|elo3naya|elmazeka|elmazika|مزيكا|المزيكا|مزيكه|المزيكه|مزيكتي|موسيقي|الموسيقي|موسيقا|الموسيقا|ميوزك|الميوزك|ميوزيك|الميوزيك|اغاني|الاغاني|اغنيه|الاغنيه|اغنيتي|سبوتيفاي"
    static let wPlay = "(?:[وبهحتاين]|هت|بت|حت)?شغل(?:ل)?(?:ي|ني|يني|لي|ليلي|نا|لنا|ها|هالي|هولي|يلي|يلنا)?|(?:ا|ت|ن)?سمع(?:ي|ني|يني|نا|هالي)|play|start|resume|put on|turn on|شغل|شغلي|شغللي|شغلنا|شغلها|شغلهالي|اشغل|اشغلي|تشغل|تشغلي|تشغللي|تشغلنا|نسمع|اسمع|سمعني|سمعنا|سمعيني|حط|حطلي|افتح|افتحلي|كمل|عايز|عايزه|عاوز|sh?a?(?:3|8|gh)+h?a?l+(?:y|i|ly|li|na|ha)?|sm3ny|sama3ny|eftah|efta7|3ayez|3ayz"
    static let wPause = "(?:[وهحتاين]|هت|حت)?(?:قفل|وقف|طفي|طف|سكت|بطل)(?:ي|لي|ولي|يلي|ها|ه|هالي|يها)?|stop|pause|turn off|mute|وقف|وقفي|وقفلي|اقفل|اقفلي|قفل|سكت|طفي|اطفي|بوز|استوب|ستوب|افل|افلي|ايفل|اقفلها|وقفها|wa2af|wa2ef|wa2afly|wa2afy|e2fel|e2fl|e2fly|a2fel|a2fl|2fel|2fl|ekfel|e2felly"
    static let wNext = "next|skip|change|3ady|3addy|3adi|3addi|3adeha|3adiha|fawet|fawetha|عديها|فوت|فوتها|التاليه|التالي|الجايه|اللي بعدها|الي بعدها|اللي بعده|بعدها|غير|غيرها|غيري|عدي|نكست|elly ba3daha|elli ba3daha|ghayar|8ayar|ghayarha|8ayarha"
    static let wPrev = "previous|back|last one|السابقه|اللي قبلها|الي قبلها|اللي قبله|قبلها|رجع|رجعها|elly 2ablaha|elli 2ablaha"
    static let wUp = "louder|raise|turn up|increase|علي|عليلي|عالي|ارفع|زود|عليه|عليها|زوده|زودي|3aly|3ali|3ally|3alli|3alely|3alih|3aliha|zawed|zawwed|erfa3"
    static let wDown = "quieter|lower|turn down|decrease|وطي|وطيلي|واطي|قلل|قللي|قلله|وطيه|وطيها|هديه|watty|watti|waty|wati|watih|watiha|2alel|2alele|2alely|2alelo|2alil|2allel|2allil|allel|hady|hadi"
    static let wSound = "volume|sound|الصوت|صوت|فوليوم|الفوليوم|sot|soot|sout|sowt|elsot|elsoot|elsout"
    // Work words: with these it is about a task, never about playing music
    static let wWork = "task|tasks|timer|client|clients|brief|caption|post|posts|reel|reels|video|videos|design|designs|project|meeting|تاسك|التاسك|تاسكات|التاسكات|مهمه|المهمه|تايمر|التايمر|العداد|كلاينت|الكلاينت|عميل|العميل|بريف|البريف|كابشن|الكابشن|بوست|البوست|ريل|الريل|ريلز|فيديو|الفيديو|ديزاين|الديزاين|تصميم|التصميم|مشروع|ميتنج|اجتماع"
    static let wAsk = "what|how|when|why|who|which|ايه|كام|فين|امتي|ليه|ازاي|مين|النهارده|بكره|امبارح|متاخر|كتير|خلص|لسه|فاضل|واقف|حلو|كويس|جامد|ممتاز|تحفه|eh|kam|enaharda|elnaharda|bokra"
    static let wFiller = "some|any|something|anything|a|the|me|my|for|on|from|now|again|please|حاجه|شويه|اي|لي|ليا|لينا|على|من|في|تاني|دلوقتي|7aga|shwaya|ay|el|fe|men|3la|3ala"

    static let wUpload = "upload|put|add|attach|take|move|drop|get|grab|send|خد|خدي|خذ|هات|هاتي|حط|حطي|حطها|حطه|حطهم|حطيها|حطهالي|ارفع|ارفعي|ارفعها|ارفعه|ارفعهم|ضيف|ضيفي|ضيفها|ضيفه|ضيفهم|اضف|ابعت|ابعتها|ابعته|نزل|نزلها|نزله|وحط|وحطها|وحطه|وحطهم|وارفعها|وارفعه|وارفعهم|وضيفها|وضيفه|5od|5ody|khod|7ot|7otha|7oto|7ottaha|7othom|hotha|hoto|hat|haty|erfa3|erfa3ha|arfa3|arfa3ha|deef|deefha|w7otha|we7otha|w7oto"
    static let wLast = "last|latest|newest|recent|recents|اخر|الاخر|احدث|ريسنت|الريسنت|ريسنتس|الريسنتس|ريسينت|الريسينت|a5r|a5er|a5ir|akher|akhr|a7dath"
    static let wThing = "file|files|thing|things|item|items|one|image|images|photo|photos|picture|pictures|pic|video|videos|screenshot|screenshots|pdf|pdfs|design|designs|ديزاين|تصميم|download|downloads|recent|recents|حاجه|حاجات|ملف|ملفات|فايل|فايلات|صوره|صور|صورتين|ملفين|فيديو|فيديوهات|فيديوهين|سكرين|سكرينشوت|سكرين شوت|بي دي اف|داونلود|الداونلود|ريسنت|الريسنت|الريسنتس|الريسينت|7aga|7agat|sora|swar|sowar|malaf|malafat"
    static let wTask = "task|تاسك|التاسك|للتاسك|عالتاسك|بالتاسك|تسك|التسك|المهمه|مهمه|للمهمه|عالمهمه|tasks|el task|eltask"
    static let wPlace = "recent|recents|download|downloads|desktop|documents|ريسنت|الريسنت|الريسنتس|الريسينت|داونلود|الداونلود|داونلودز|الداونلودز|ديسكتوب|الديسكتوب|ديسك توب|الديسك توب|الدسكتوب|دسكتوب|سطح المكتب|الماك"
    static let wCurrent = "this|current|open|دي|ده|دا|الحالي|الحاليه|المفتوحه|المفتوح|اللي شغال عليها|اللي شغال عليه|اللي انا شغال عليها|اللي انا شغال عليه|اللي فاتحها|di|dy|da"
    static let wJoin = "بتاع|بتاعه|بتاعت|اللي|الي|اسمها|اسمه|اسم|الخاصه|بعنوان|called|named|name|of|for|the|is|with|el|bta3|bta3et|bta3t|esmha|esmaha|elly"
    static let wBefore = "on|to|in|into|onto|على|علي|عل|ع|في|3ala|3la|ala"

    // MARK: text helpers
    /// Small letters, no punctuation, no Arabic vowel marks. "sha3'aly" and "sha3.ly" → "sha3aly", "sha3ly".
    static func clean(_ s: String) -> String {
        var t = s.lowercased()
        t = t.replacingOccurrences(of: "[\\u064B-\\u0652\\u0640\\u0670]", with: "", options: .regularExpression)
        t = t.replacingOccurrences(of: "(?<=[a-z0-9])['’‘`.](?=[a-z0-9])", with: "", options: .regularExpression)
        t = t.replacingOccurrences(of: "[^\\p{L}\\p{N}]+", with: " ", options: .regularExpression)
        return t.trimmingCharacters(in: .whitespaces)
    }
    /// One spelling for letters people mix up. Letter for letter, so positions stay the same as in clean().
    static func same(_ s: String) -> String {
        let map: [Character: Character] = ["أ": "ا", "إ": "ا", "آ": "ا", "ٱ": "ا", "ى": "ي", "ة": "ه"]
        return String(s.map { map[$0] ?? $0 })
    }
    static func has(_ t: String, _ words: String) -> Bool {
        let list: String = same(words)
        return t.range(of: "(?<!\\S)(?:" + list + ")(?!\\S)", options: .regularExpression) != nil
    }
    static func only(_ t: String, _ words: String) -> Bool {
        let list: String = same(words)
        return t.range(of: "^(?:" + list + ")(?: (?:" + list + "))*$", options: .regularExpression) != nil
    }
    static func drop(_ t: String, _ words: String) -> String {
        let list: String = same(words)
        let r = t.replacingOccurrences(of: "(?<!\\S)(?:" + list + ")(?!\\S)", with: " ", options: .regularExpression)
        return r.replacingOccurrences(of: "\\s+", with: " ", options: .regularExpression).trimmingCharacters(in: .whitespaces)
    }
    static func wordCount(_ t: String) -> Int { t.split(separator: " ").count }

    // MARK: yes / no (for "put it on this task?")
    static func isYes(_ s: String) -> Bool {
        let t = same(clean(s))
        let yes = "yes|yeah|yep|sure|ok|okay|go|go ahead|do it|confirm|ايوه|ايوا|اه|تمام|ماشي|اوك|اوكي|موافق|يلا|نفذ|اعمل|حطها|حطه|ارفعها|aywa|ah|tmam|tamam|mashy|yalla"
        return wordCount(t) <= 5 && has(t, yes) && !isNo(s)
    }
    static func isNo(_ s: String) -> Bool {
        let t = same(clean(s))
        return wordCount(t) <= 5 && t.range(of: "^(?:no|nope|cancel|dont|لا|لاء|بلاش|الغي|الغيها|مش دي|مش ده|la|la2|balash)(?!\\S)", options: .regularExpression) != nil
    }
    static func isStop(_ s: String) -> Bool {
        let t = same(clean(s))
        if t.isEmpty || wordCount(t) > 6 { return false }
        if only(t, wStop) { return true }
        let rest = drop(t, wPolite)
        return !rest.isEmpty && only(rest, wStop)
    }

    // MARK: which order is it?
    static func find(_ s: String) -> IslandOrder? {
        let soft = clean(s)
        let t = same(soft)
        if t.isEmpty { return nil }
        if isStop(s) { return .stop }
        if wordCount(t) <= 8 && has(t, wNew) && !has(t, wTask) { return .newSession }
        if let f = fileOrder(soft, t) { return f }
        return musicOrder(t)
    }

    private static func musicOrder(_ full: String) -> IslandOrder? {
        // "اقفل المزيكا" counts even inside a long text: with a song playing, its words can be written down too
        let off = "(?<!\\S)(?:" + same(wPause) + ") (?:(?:the|el|this|ال|دي) )?(?:" + same(wMusic) + ")(?!\\S)"
        if wordCount(full) <= 60 && !has(full, wWork) && full.range(of: off, options: .regularExpression) != nil { return .pause }
        let t = drop(full, "pro|bro|برو|يا|ya|please|لو سمحت|ممكن|can you|could you|momken|kda|كده")
        if t.isEmpty || wordCount(t) > 12 || has(t, wWork) { return nil }
        let music: Bool = has(t, wMusic)
        if has(t, wSound) || music {
            // "الصوت 50", "volume 30"
            if has(t, wSound), wordCount(t) <= 7, let r = t.range(of: "(?<!\\S)[0-9٠-٩]{1,3}(?!\\S)", options: .regularExpression) {
                let digits: String = String(t[r].compactMap { $0.wholeNumberValue }.map { String($0) }.joined())
                if let n = Int(digits), n <= 100 { return .volume(n) }
            }
            if wordCount(t) <= 5 && has(t, wUp) && !has(t, wPlay) { return .louder }
            if wordCount(t) <= 5 && has(t, wDown) { return .quieter }
        }
        if music && wordCount(t) <= 7 && has(t, "ايه|مين|اسم|اسمها|what|whats|which|who|name|eh|meen|esm|esmaha") && !has(t, wPlay) { return .whatSong }
        if wordCount(t) <= 7 && has(t, "replay|restart|عيد|عيدها|اعد|3eed|3eedha|3edha|من الاول|mn el awel|men el awel|from the beginning|from the start") && (music || wordCount(t) <= 3) { return .restart }
        if only(t, "play it from the beginning|play it again|شغلها من الاول|شغلها تاني") { return .restart }
        if wordCount(t) <= 4 && has(t, wSound) && has(t, wPause) { return .volume(0) }
        if only(t, "عليه|عليها|زوده|3alih|3aliha|louder") { return .louder }
        if only(t, "وطيه|وطيها|هديه|watih|watiha|quieter") { return .quieter }
        if music && has(t, wPause) { return .pause }
        if only(t, "pause|pause it|turn it off|اقفلها|وقفها|سكتها|طفيها|e2felha|e2flha|wa2afha") { return .pause }
        if music && wordCount(t) <= 6 && has(t, wNext) { return .next }
        if music && wordCount(t) <= 6 && has(t, wPrev) { return .previous }
        if only(t, "next|skip|next one|skip it|عديها|فوتها|3adeha|3adiha|fawetha|اللي بعدها|غيرها|elly ba3daha") { return .next }
        if only(t, "اللي قبلها|previous one|elly 2ablaha") { return .previous }
        if has(t, wAsk) { return nil }
        let start = "^(?:و)?(?:" + same(wPlay) + ")(?!\\S)"
        let begins: Bool = t.range(of: start, options: .regularExpression) != nil
        let rest = drop(drop(drop(t, wPlay), wMusic), wFiller)
        if music && (begins || has(t, wPlay)) { return rest.isEmpty ? .play : .search }
        if only(t, wMusic) { return .play }
        if music && wordCount(t) <= 4 { return rest.isEmpty ? .play : .search }      // "مزيكا هادية", or a verb written in a new way
        // no music word: "play Amr Diab", "شغل عمرو دياب". Only the plain playing words, so "افتح …" or "عايز …" still go to Pro.
        let plain = "^(?:شغلني|شغلوني|شغلولي|شغليلي|play|put on|شغل|شغلي|شغللي|شغلنا|تشغل|تشغلي|تشغللي|سمعني|سمعنا|sh?a?(?:3|8|gh)+h?a?l+(?:y|i|ly|li|na)?|sm3ny|sama3ny)(?!\\S)"
        if t.range(of: plain, options: .regularExpression) != nil { return rest.isEmpty ? .play : .search }
        return nil
    }

    private static func fileOrder(_ soft: String, _ t: String) -> IslandOrder? {
        guard has(t, wUpload), has(t, wLast), has(t, wThing) else { return nil }
        guard has(t, wTask) || has(t, wPlace) else { return nil }
        if has(t, "comment|comments|كومنت|تعليق|التعليق|last task|latest task|اخر تاسك|اخر مهمه|a5r task") { return nil }   // about a task, not a file

        var f = LatestFile(count: 1, kind: "", folder: "")
        if has(t, "screenshot|screenshots|سكرين|سكرينشوت|سكرين شوت") { f.kind = "screenshot" }
        else if has(t, "image|images|photo|photos|picture|pictures|pic|صوره|صور|صورتين|sora|swar|sowar") { f.kind = "image" }
        else if has(t, "video|videos|فيديو|فيديوهات|فيديوهين") { f.kind = "video" }
        else if has(t, "pdf|pdfs|بي دي اف") { f.kind = "pdf" }
        if has(t, "download|downloads|داونلود|الداونلود|داونلودز|الداونلودز") { f.folder = "Downloads" }
        else if has(t, "desktop|ديسكتوب|الديسكتوب|ديسك توب|الديسك توب|الدسكتوب|دسكتوب|سطح المكتب") { f.folder = "Desktop" }
        else if has(t, "documents") { f.folder = "Documents" }
        let numbers: [(String, Int)] = [("2|٢|two|اتنين|صورتين|ملفين|فيديوهين", 2), ("3|٣|three|تلات|تلاته|ثلاث|ثلاثه", 3), ("4|٤|four|اربع|اربعه", 4), ("5|٥|five|خمس|خمسه", 5), ("6|٦|six|ست|سته", 6)]
        for (w, n) in numbers {
            let p = "(?<!\\S)(?:" + same(wLast) + ")(?: (?:the|el))? (?:" + w + ")(?!\\S)"
            if t.range(of: p, options: .regularExpression) != nil { f.count = n }
        }
        let name = taskName(soft, t)
        return .fileToTask(f, task: name.name, current: name.current)
    }

    /// The task's name in "… on task New Year", "… on the New Year task", "… على تاسك العربية". "" when no name was said.
    static func taskName(_ soft: String, _ t: String) -> (name: String, current: Bool) {
        let list: String = same(wTask)
        guard let r = t.range(of: ".*(?<!\\S)(?:" + list + ")(?!\\S)", options: .regularExpression) else { return ("", false) }
        let end: Int = t.distance(from: t.startIndex, to: r.upperBound)
        var after = String(soft.dropFirst(end)).trimmingCharacters(in: .whitespaces)
        // "… task New Year the last file from downloads": the name ends where the file part starts
        let cut = "(?<!\\S)(?:(?:the )?(?:last|latest|newest|recent|recents)|from|please|now|and|اخر|آخر|من|لو سمحت|دلوقتي|خد|حط)(?!\\S).*$"
        after = after.replacingOccurrences(of: cut, with: "", options: .regularExpression).trimmingCharacters(in: .whitespaces)
        if !after.isEmpty && only(same(after), wCurrent) { return ("", true) }
        after = trimJoin(after)
        if !after.isEmpty { return (after, false) }
        // name before the word: between the last on / to / على and "task"
        let softHead = String(soft.prefix(end))
        let head = String(t.prefix(end))
        guard let w = head.range(of: "(?<!\\S)(?:" + list + ")$", options: .regularExpression) else { return ("", false) }
        let stop: Int = head.distance(from: head.startIndex, to: w.lowerBound)
        let before = String(head.prefix(stop))
        guard let p = before.range(of: ".*(?<!\\S)(?:" + same(wBefore) + ")(?!\\S)", options: .regularExpression) else { return ("", false) }
        let from: Int = before.distance(from: before.startIndex, to: p.upperBound)
        let middle = String(softHead.prefix(stop).dropFirst(from)).trimmingCharacters(in: .whitespaces)
        if !middle.isEmpty && only(same(middle), wCurrent + "|the|my") { return ("", has(same(middle), wCurrent)) }
        let name = trimJoin(middle)
        return (name, false)
    }
    /// Takes "called", "بتاعت", "the"… off the front of a name.
    static func trimJoin(_ s: String) -> String {
        var words = s.split(separator: " ").map(String.init)
        while let w = words.first, only(same(w), wJoin + "|my") { words.removeFirst() }
        while let w = words.last, only(same(w), "please|now|بس|كده|kda|pro|برو") { words.removeLast() }
        return words.joined(separator: " ")
    }
    /// What you say when Pro asks "which task?": "تاسك نيو يير", "the New Year one", "New Year".
    static func answerName(_ s: String) -> (name: String, current: Bool) {
        let soft = clean(s), t = same(soft)
        if has(t, wTask) { let n = taskName(soft, t); if !n.name.isEmpty || n.current { return n } }
        if only(t, wCurrent + "|" + wBefore + "|one|the|" + wTask) { return ("", has(t, wCurrent)) }
        var words = trimJoin(soft).split(separator: " ").map(String.init)
        while let w = words.first, only(same(w), wBefore + "|" + wJoin + "|" + wUpload + "|it|" + wTask) { words.removeFirst() }
        while let w = words.last, only(same(w), "one|" + wTask) { words.removeLast() }
        return (words.joined(separator: " "), false)
    }
}
