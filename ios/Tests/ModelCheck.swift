import Foundation

private actor Fixture: CinemaAPI {
    var counts: [String:Int] = [:]
    let movie = #"{"id":"7","type":"tv","title":"Тест","original_title":"Test","year":"2026","rating":"8,3","synopsis":"Сериал","poster":"https://image.tmdb.org/t/p/w500/demo.jpg"}"#
    func call(_ action: String, _ p: [String : String]) async throws -> Data {
        counts[action, default: 0] += 1
        let json: String
        switch action {
        case "session", "family-logout": json = #"{"status":"pair-required"}"#
        case "family-pair-request": json = #"{"status":"pair-required","code":"000000"}"#
        case "family-pair-claim": json = #"{"status":"ready"}"#
        case "search": json = #"{"status":"ok","items":[\#(movie)]}"#
        case "details":
            precondition(p["media_id"] == "7" && p["media_type"] == "tv")
            json = #"{"status":"ok","item":\#(movie),"releases":[{"id":"a","title":"Тест","tracker":"test","quality":"4K","size":21000000000,"seeds":10,"resolution":2160}]}"#
        case "catalog-download":
            precondition(p["target"] == "a")
            json = counts[action] == 1 ? #"{"status":"select-files","pick":"ticket","preview":"test","files":[{"index":0,"name":"1.mkv","size":200},{"index":2,"name":"2.mkv","size":100}]}"# : #"{"status":"confirm-whole"}"#
        case "download-files":
            precondition(p == ["files":"2","pick":"ticket","preview":"test"])
            json = #"{"status":"queued"}"#
        case "catalog-download-whole":
            precondition(p["target"] == "a")
            json = #"{"status":"already-added"}"#
        case "downloads":
            json = #"{"status":"ok","torrents":[{"id":"d","name":"Тест","progress":42.1,"percent":"42,1%","size":"4 ГБ","state":"active","active":true,"canDelete":true,"label":"Загрузка","eta":"10 мин","left":"2 ГБ","speed":"4 МБ/с"}]}"#
        case "files": json = #"{"status":"ok","files":[{"name":"Тест/1.mkv","size":4200000000}]}"#
        case "prepare-removal": json = #"{"status":"confirm-removal","kind":"file","ticket":"check","name":"1.mkv"}"#
        case "confirm-removal":
            precondition(p == ["ticket":"check"])
            json = #"{"status":"removed"}"#
        default: fatalError("Unknown request")
        }
        return Data(json.utf8)
    }
    func check(_ action: String, _ count: Int) { precondition(counts[action, default: 0] == count) }
}

@main
struct ModelCheck {
    @MainActor static func main() async throws {
        let suite = "CinemaTests.\(UUID().uuidString)"
        let defaults = UserDefaults(suiteName: suite)!
        defer { defaults.removePersistentDomain(forName: suite) }
        let api = Fixture()
        let m = CinemaModel(client: api, defaults: defaults)
        @MainActor func settle() async throws {
            for _ in 0..<100 where m.busy { try await Task.sleep(for: .milliseconds(10)) }
            precondition(!m.busy && m.error == nil, m.error ?? "Timeout")
        }
        m.foreground(true); try await settle()
        precondition(m.connected && !m.paired)
        m.pair(); try await settle()
        precondition(m.code.count == 6)
        m.pair(); try await settle()
        precondition(m.paired && m.code.isEmpty)
        m.query = " Тест "; m.search(); try await settle()
        let movie = m.results[0]
        precondition(movie.posterURL != nil && m.history == ["Тест"])
        m.toggleFavorite(movie)
        precondition(CinemaModel(client: api, defaults: defaults).favorites == [movie])
        m.show(movie); try await settle()
        for key in ["size", "quality", "seeds"] {
            m.sortBy(key); try await settle()
            precondition(m.sort == key && m.descending)
            m.sortBy(key); try await settle()
            precondition(!m.descending)
        }
        m.download(m.releases[0]); try await settle()
        precondition(m.preview?.files.map(\.id) == [0,2])
        m.choose([1]); m.choose([])
        precondition(!m.busy)
        m.choose([2]); try await settle()
        precondition(m.tab == .downloads && m.downloads.first?.progress == 42.1)
        try await Task.sleep(for: .milliseconds(2250))
        await api.check("downloads", 2)
        m.foreground(false)
        try await Task.sleep(for: .milliseconds(2200))
        await api.check("downloads", 2)
        m.tab = .search; m.foreground(true)
        m.show(movie); try await settle()
        m.download(m.releases[0]); try await settle()
        precondition(m.preview?.whole == true)
        m.confirmWhole(); try await settle()
        precondition(m.notice == "Уже в загрузках")
        m.tab = .files; m.refresh(); try await settle()
        let name = m.videos[0].name
        m.prepareRemoval(kind:"file", target:name); try await settle()
        m.cancelRemoval()
        await api.check("confirm-removal", 0)
        m.prepareRemoval(kind:"file", target:name); try await settle()
        m.confirmRemoval(m.removal!); try await settle()
        await api.check("confirm-removal", 1)
        m.clearSearch(); m.clearHistory()
        precondition(m.results.isEmpty && m.history.isEmpty)
        m.logout(); try await settle()
        precondition(!m.paired && m.videos.isEmpty && m.downloads.isEmpty)
        print("OK: pairing, catalog, favorites, six sort cases, episodes, whole release, status polling, background, files, cancellation, deletion, logout.")
    }
}
