import Foundation
import Combine

protocol CinemaAPI: Sendable {
    func call(_ action: String, _ parameters: [String:String]) async throws -> Data
}
extension GigaClient: CinemaAPI {}

enum CinemaTab: String { case search, downloads, files }

@MainActor final class CinemaModel: ObservableObject {
    @Published var query = ""
    @Published var hasSearched = false
    @Published var results: [Movie] = []
    @Published var favorites: [Movie]
    @Published var history: [String]
    @Published var selected: Movie?
    @Published var releases: [Release] = []
    @Published var sort = "seeds"
    @Published var descending = true
    @Published var preview: Preview?
    @Published var busy = false
    @Published var error: String?
    @Published var notice: String?
    @Published var removal: Removal?
    @Published var downloads: [Download] = []
    @Published var videos: [Video] = []
    @Published var tab: CinemaTab = .search
    @Published var paired = false
    @Published var code = ""
    @Published var connected = false
    @Published var refreshFailed = false

    private let client: any CinemaAPI
    private let defaults: UserDefaults
    private var polling: Task<Void, Never>?
    private var visible = false

    init(client: any CinemaAPI = GigaClient(), defaults: UserDefaults = .standard) {
        self.client = client
        self.defaults = defaults
        history = defaults.stringArray(forKey: "recent") ?? []
        favorites = defaults.data(forKey: "saved").flatMap { try? JSONDecoder().decode([Movie].self, from: $0) } ?? []
    }

    func foreground(_ active: Bool) {
        visible = active
        polling?.cancel()
        if active && !busy && removal == nil {
            if !paired { connect() } else { refresh() }
        }
    }

    func connect() { send("session") }
    func pair() { send(code.isEmpty ? "family-pair-request" : "family-pair-claim") }
    func logout() { send("family-logout") }

    func toggleFavorite(_ movie: Movie) {
        if favorites.contains(where: { $0.id == movie.id }) {
            favorites.removeAll { $0.id == movie.id }
        } else {
            favorites.insert(movie, at: 0)
        }
        defaults.set(try? JSONEncoder().encode(favorites), forKey: "saved")
    }
    func clearSearch() {
        query = ""
        hasSearched = false
        results = []
        error = nil
    }
    func clearHistory() { history = []; defaults.removeObject(forKey: "recent") }
    func search() {
        let q = String(query.trimmingCharacters(in: .whitespacesAndNewlines).prefix(120))
        guard !q.isEmpty else { return }
        send("search", ["q":q])
    }
    func show(_ movie: Movie) {
        guard !busy else { return }
        selected = movie
        releases = []
        sort = "seeds"
        descending = true
        sortDetails(sort, descending)
    }
    func sortBy(_ key: String) {
        guard ["quality", "size", "seeds"].contains(key) else { return }
        sortDetails(key, key == sort ? !descending : true)
    }
    private func sortDetails(_ key: String, _ desc: Bool) {
        guard var params = selected?.parameters else { return }
        params["sort"] = key
        params["dir"] = desc ? "desc" : "asc"
        send("details", params)
    }
    func closeDetails() {
        selected = nil
        releases = []
        preview = nil
        error = nil
    }
    func download(_ release: Release) {
        guard var params = selected?.parameters, releases.contains(release) else { return }
        params["target"] = release.id
        send("catalog-download", params)
    }
    func choose(_ indices: Set<Int>) {
        guard let preview, !preview.whole, !indices.isEmpty,
              indices.isSubset(of: Set(preview.files.map(\.id))) else { return }
        var params = preview.parameters
        params["files"] = indices.sorted().map(String.init).joined(separator: ",")
        send("download-files", params)
    }
    func confirmWhole() {
        guard let preview, preview.whole else { return }
        send("catalog-download-whole", preview.parameters)
    }
    func cancelPreview() { preview = nil; error = nil }

    func prepareRemoval(kind: String, target: String) {
        guard !target.isEmpty, removal == nil else { return }
        send("prepare-removal", ["kind":kind, "target":target])
    }
    func confirmRemoval(_ request: Removal) {
        removal = nil
        send("confirm-removal", ["ticket":request.id])
    }
    func cancelRemoval() { removal = nil; schedule() }

    func refresh() {
        polling?.cancel()
        guard visible, paired, !busy, removal == nil, tab != .search else { return }
        send(tab.rawValue)
    }

    private func schedule() {
        polling?.cancel()
        guard visible, paired, !busy, removal == nil, tab == .downloads,
              downloads.contains(where: \.active) else { return }
        let delay = refreshFailed ? 8 : 2
        polling = Task { [weak self] in
            do { try await Task.sleep(for: .seconds(delay)) } catch { return }
            guard let self, self.visible, self.tab == .downloads, self.removal == nil else { return }
            self.send("downloads", silent: true)
        }
    }

    private func send(_ action: String, _ params: [String:String] = [:], silent: Bool = false) {
        guard !busy else { return }
        polling?.cancel()
        if !silent { busy = true; error = nil }
        Task {
            defer {
                if !silent { busy = false }
                schedule()
            }
            do {
                let response = try await request(action, params)
                if silent && (tab != .downloads || !visible) { return }
                if try accept(response, action, params) {
                    // A follow-up read can fail independently. Never resubmit the write.
                    do {
                        let section = tab.rawValue
                        _ = try accept(try await request(section, [:]), section, [:])
                    } catch {
                        refreshFailed = true
                        self.error = "Giga подтвердил действие. Обновите список, чтобы увидеть результат."
                    }
                }
            } catch {
                if silent { refreshFailed = true }
                else { self.error = (error as? LocalizedError)?.errorDescription ?? "Не удалось получить ответ от Giga." }
            }
        }
    }

    private func request(_ action: String, _ params: [String:String]) async throws -> Reply {
        let data = try await client.call(action, params)
        return try JSONDecoder().decode(Reply.self, from: data)
    }

    private func accept(_ reply: Reply, _ action: String, _ params: [String:String]) throws -> Bool {
        connected = true
        switch reply.status {
        case "pair-required":
            paired = false
            code = reply.code ?? ""
            closeDetails()
            removal = nil
            notice = nil
            downloads = []
            videos = []
            tab = .search
        case "ready":
            paired = true
            code = ""
        case "ok":
            switch action {
            case "search":
                guard let items = reply.items, let q = params["q"] else { throw InvalidReply() }
                results = items
                hasSearched = true
                history.removeAll { $0.caseInsensitiveCompare(q) == .orderedSame }
                history = Array(([q] + history).prefix(8))
                defaults.set(history, forKey: "recent")
            case "details":
                guard let movie = reply.item, movie.id == selected?.id,
                      let list = reply.releases else { throw InvalidReply() }
                selected = movie
                releases = list
                sort = params["sort"] ?? "seeds"
                descending = params["dir"] != "asc"
            case "downloads":
                guard let list = reply.torrents else { throw InvalidReply() }
                downloads = list
                refreshFailed = false
            case "files":
                guard let files = reply.files else { throw InvalidReply() }
                videos = files
                refreshFailed = false
            default: throw InvalidReply()
            }
        case "select-files":
            guard let pick = reply.pick, let nonce = reply.preview, let options = reply.files, !options.isEmpty else { throw InvalidReply() }
            let episodes = try options.map { entry -> Episode in
                guard let index = entry.index, index >= 0 else { throw InvalidReply() }
                return Episode(id: index, name: entry.name, size: entry.size)
            }
            preview = Preview(whole: false, files: episodes, parameters: ["pick":pick, "preview":nonce])
        case "confirm-whole":
            guard action == "catalog-download" else { throw InvalidReply() }
            preview = Preview(whole: true, files: [], parameters: params)
        case "confirm-removal":
            guard let ticket = reply.ticket, !ticket.isEmpty, let name = reply.name,
                  let kind = reply.kind, kind == params["kind"] else { throw InvalidReply() }
            removal = Removal(id: ticket, kind: kind, name: name)
        case "queued", "already-added":
            closeDetails()
            notice = reply.status == "queued" ? "Добавлено в загрузки" : "Уже в загрузках"
            tab = .downloads
            return true
        case "removed":
            notice = reply.message ?? "Готово"
            return true
        case "error":
            error = reply.message ?? "Giga не смог выполнить запрос."
        default: throw InvalidReply()
        }
        return false
    }
}

private struct InvalidReply: LocalizedError {
    var errorDescription: String? { "Giga вернул неполные данные. Обновите страницу приложения." }
}
