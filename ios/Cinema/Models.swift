import Foundation

struct Movie: Identifiable, Codable, Hashable {
    let mediaID, type, title, originalTitle, year, rating, synopsis, poster: String
    var id: String { type + "/" + mediaID }
    var posterURL: URL? {
        guard poster.range(of: #"^https://image\.tmdb\.org/t/p/w500/[a-zA-Z0-9_-]{1,120}\.(?i:jpg|jpeg|png|webp)\z"#, options: .regularExpression) != nil else { return nil }
        return URL(string: poster)
    }
    enum CodingKeys: String, CodingKey {
        case mediaID = "id", originalTitle = "original_title", type, title, year, rating, synopsis, poster
    }
    var parameters: [String:String] { ["media_id":mediaID, "media_type":type] }
}

struct Release: Identifiable, Hashable, Decodable {
    let id, title, tracker, quality: String
    let size: Int64
    let seeds, resolution: Int
}

struct Episode: Identifiable {
    let id: Int
    let name: String
    let size: Int64
}

struct Preview {
    let whole: Bool
    let files: [Episode]
    let parameters: [String:String]
}

struct Download: Decodable, Identifiable {
    let id, name, percent, label, state, size, speed, left, eta: String
    let active, canDelete: Bool
    let progress: Double
}

struct Video: Decodable, Identifiable {
    let index: Int?
    let name: String
    let size: Int64
    var id: String { name }
}

struct Removal: Identifiable {
    let id, kind, name: String
    var title: String {
        switch kind {
        case "torrent": return "Убрать из списка?"
        case "file": return "Удалить файл с SSD?"
        default: return "Удалить загрузку и файлы?"
        }
    }
    var consequence: String {
        switch kind {
        case "torrent": return "Файлы останутся на SSD."
        case "file": return "Файл будет удалён с SSD. Отменить это действие нельзя."
        default: return "Все файлы этой загрузки будут удалены с SSD, включая недокачанные."
        }
    }
}

struct Reply: Decodable {
    let status: String
    let code, message, pick, preview, kind, ticket, name: String?
    let item: Movie?
    let items: [Movie]?
    let releases: [Release]?
    let files: [Video]?
    let torrents: [Download]?
}

extension Int64 {
    var cinemaSize: String {
        guard self > 0 else { return "—" }
        let units = ["Б", "КБ", "МБ", "ГБ", "ТБ", "ПБ", "ЭБ"]
        var number = Double(self), n = 0
        while number >= 1024 && n < units.count - 1 { n += 1; number /= 1024 }
        return number.formatted(.number.locale(Locale(identifier: "ru_RU")).precision(.fractionLength(0...1))) + " " + units[n]
    }
}
