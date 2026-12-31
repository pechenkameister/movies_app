import Foundation
import Security
import CryptoKit

private enum GigaFailure: LocalizedError {
    case storage, certificate, network, response, request, uncertain

    var errorDescription: String? {
        switch self {
        case .storage: return "Не удалось открыть связку ключей. Разблокируйте устройство и повторите попытку."
        case .certificate: return "Не удалось подтвердить сертификат Giga. Проверьте домашнюю сеть и дату на устройстве."
        case .network: return "Нет связи с Giga. Проверьте домашний Wi-Fi и разрешение доступа к локальной сети."
        case .response: return "Неожиданный ответ Giga. Проверьте версию сервера."
        case .request: return "Проверьте параметры запроса."
        case .uncertain: return "Ответ Giga не получен. Перед повтором проверьте загрузки и файлы."
        }
    }
}

protocol GigaCredentialStore: Sendable {
    func read() throws -> String?
    func save(_ value: String?) throws
}

struct GigaKeychain: GigaCredentialStore {
    private var query: [String: Any] {
        [kSecClass as String: kSecClassGenericPassword,
         kSecAttrService as String: "ru.pechenev.familymovies.giga.v3",
         kSecAttrAccount as String: "device",
         kSecAttrSynchronizable as String: false]
    }

    func read() throws -> String? {
        var request = query
        request[kSecReturnData as String] = true
        var item: CFTypeRef?
        let status = SecItemCopyMatching(request as CFDictionary, &item)
        if status == errSecItemNotFound { return nil }
        guard status == errSecSuccess, let bytes = item as? Data,
              let value = String(data: bytes, encoding: .utf8) else { throw GigaFailure.storage }
        return value
    }

    func save(_ value: String?) throws {
        guard let value else {
            let status = SecItemDelete(query as CFDictionary)
            guard status == errSecSuccess || status == errSecItemNotFound else { throw GigaFailure.storage }
            return
        }
        let attributes: [String: Any] = [
            kSecValueData as String: Data(value.utf8),
            kSecAttrAccessible as String: kSecAttrAccessibleWhenUnlockedThisDeviceOnly
        ]
        let status = SecItemUpdate(query as CFDictionary, attributes as CFDictionary)
        if status == errSecItemNotFound {
            let item = query.merging(attributes) { _, value in value }
            guard SecItemAdd(item as CFDictionary, nil) == errSecSuccess else { throw GigaFailure.storage }
        } else if status != errSecSuccess {
            throw GigaFailure.storage
        }
    }
}

// This trust policy applies only to the dedicated Giga session. Artwork uses a separate client.
private final class GigaTrust: NSObject, URLSessionTaskDelegate {
    static let host = "192.168.1.1"
    let certificate: Data

    init(certificate: Data) {
        self.certificate = certificate
    }

    func urlSession(_ session: URLSession, didReceive challenge: URLAuthenticationChallenge,
                    completionHandler: @escaping (URLSession.AuthChallengeDisposition, URLCredential?) -> Void) {
        let space = challenge.protectionSpace
        guard space.authenticationMethod == NSURLAuthenticationMethodServerTrust,
              !space.isProxy(), space.host == Self.host, space.port == 9443,
              let trust = space.serverTrust,
              let anchor = SecCertificateCreateWithData(nil, certificate as CFData),
              let chain = SecTrustCopyCertificateChain(trust) as? [SecCertificate],
              let leaf = chain.first, SecCertificateCopyData(leaf) as Data == certificate,
              SecTrustSetPolicies(trust, SecPolicyCreateSSL(true, Self.host as CFString)) == errSecSuccess,
              SecTrustSetAnchorCertificates(trust, [anchor] as CFArray) == errSecSuccess,
              SecTrustSetAnchorCertificatesOnly(trust, true) == errSecSuccess,
              SecTrustSetNetworkFetchAllowed(trust, false) == errSecSuccess,
              Self.checkTrust(trust, certificate: certificate) else {
            completionHandler(.cancelAuthenticationChallenge, nil)
            return
        }
        if #available(iOS 18, macOS 15, *) {
            let now = Date()
            guard let start = SecCertificateCopyNotValidBeforeDate(leaf) as Date?,
                  let end = SecCertificateCopyNotValidAfterDate(leaf) as Date?,
                  start <= now, now < end else {
                completionHandler(.cancelAuthenticationChallenge, nil)
                return
            }
        }
        completionHandler(.useCredential, URLCredential(trust: trust))
    }

    private static func checkTrust(_ trust: SecTrust, certificate: Data) -> Bool {
        var error: CFError?
        if SecTrustEvaluateWithError(trust, &error) { return true }

        // A manually approved, exact local pin may exceed the SSL issuance
        // lifetime. The leaf, host, port and validity dates still have to match.
        guard #available(iOS 18, macOS 15, *),
              let error, CFErrorGetCode(error) == errSecCertificateValidityPeriodTooLong,
              host == "192.168.1.1",
              let approved = RouterPolicy.legacyDigest,
              SHA256.hash(data: certificate).map({ String(format: "%02x", $0) }).joined() == approved,
              SecTrustSetPolicies(trust, SecPolicyCreateBasicX509()) == errSecSuccess else { return false }
        return SecTrustEvaluateWithError(trust, nil)
    }

    func urlSession(_ session: URLSession, task: URLSessionTask,
                    willPerformHTTPRedirection response: HTTPURLResponse, newRequest request: URLRequest,
                    completionHandler: @escaping (URLRequest?) -> Void) {
        completionHandler(nil)
    }
}

actor GigaClient {
    private static let endpoint = URL(string: "https://\(GigaTrust.host):9443/giga-family.php")!
    private static let device = "giganative_device"
    private static let lengths = [device: 64, "giganative_pair": 64, "giganative_login": 48, "giganative": 48]
    private static let reads = ["session", "details", "search", "downloads", "files"]
    private static let writes = ["family-pair-request", "family-pair-claim", "family-logout",
                                 "prepare-removal", "confirm-removal", "catalog-download",
                                 "catalog-download-whole", "download-files"]
    private let session: URLSession?
    private let credentials: any GigaCredentialStore
    private var csrf = ""
    private var cookies: [String: String] = [:]
    private var loaded = false
    private var busy = false
    private var waiting: [CheckedContinuation<Void, Never>] = []

    init(certificate: Data? = nil, credentials: any GigaCredentialStore = GigaKeychain()) {
        self.credentials = credentials
        let bundled = Bundle.main.url(forResource: "giga_router", withExtension: "der")
        guard let pin = certificate ?? bundled.flatMap({ try? Data(contentsOf: $0) }), !pin.isEmpty else {
            session = nil
            return
        }
        let config = URLSessionConfiguration.ephemeral
        config.urlCache = nil
        config.httpCookieStorage = nil
        config.httpShouldSetCookies = false
        config.urlCredentialStorage = nil
        config.connectionProxyDictionary = [:]
        config.allowsCellularAccess = false
        config.tlsMinimumSupportedProtocolVersion = .TLSv12
        config.timeoutIntervalForRequest = 40
        config.timeoutIntervalForResource = 50
        session = URLSession(configuration: config, delegate: GigaTrust(certificate: pin), delegateQueue: nil)
    }

    deinit { session?.invalidateAndCancel() }

    // An actor alone allows reentry while awaiting TLS. Keep each cookie/CSRF exchange atomic.
    func call(_ action: String, _ parameters: [String: String] = [:]) async throws -> Data {
        if busy { await withCheckedContinuation { waiting.append($0) } }
        busy = true
        defer {
            if waiting.isEmpty { busy = false }
            else { waiting.removeFirst().resume() }
        }
        try Task.checkCancellation()
        guard Self.reads.contains(action) || Self.writes.contains(action),
              parameters.keys.allSatisfy({ !["action", "csrf", "files[]"].contains($0) }) else {
            throw GigaFailure.request
        }
        guard let session else { throw GigaFailure.certificate }
        if !loaded {
            if let value = try credentials.read(), Self.valid(value, count: 64) { cookies[Self.device] = value }
            loaded = true
        }
        if Self.writes.contains(action), csrf.isEmpty {
            let initial = try await exchange(session, "session", [:])
            if initial.status != "ready" && !(initial.status == "pair-required" && action.hasPrefix("family-pair-")) {
                return initial.data
            }
        }
        return try await exchange(session, action, parameters).data
    }

    private static func valid(_ value: String, count: Int) -> Bool {
        value.utf8.count == count && value.utf8.allSatisfy { (48...57).contains($0) || (97...102).contains($0) }
    }

    private func request(_ action: String, _ parameters: [String: String]) throws -> URLRequest {
        let post = Self.writes.contains(action)
        var fields = [("action", action)]
        if post { fields.append(("csrf", csrf)) }
        for (key, value) in parameters {
            if key == "files" {
                let indices = value.split(separator: ",", omittingEmptySubsequences: false)
                guard !indices.isEmpty, indices.allSatisfy({ UInt($0) != nil }) else { throw GigaFailure.request }
                fields += indices.map { ("files[]", String($0)) }
            } else {
                fields.append((key, value))
            }
        }
        let allowed = CharacterSet(charactersIn: "ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789-._~")
        func encode(_ s: String) throws -> String {
            guard let encoded = s.addingPercentEncoding(withAllowedCharacters: allowed) else { throw GigaFailure.request }
            return encoded
        }
        let payload = try fields.map { try encode($0.0) + "=" + encode($0.1) }.joined(separator: "&")
        var request = URLRequest(url: Self.endpoint)
        if post {
            request.httpMethod = "POST"
            request.setValue("application/x-www-form-urlencoded", forHTTPHeaderField: "Content-Type")
            request.httpBody = Data(payload.utf8)
        } else {
            guard let url = URL(string: Self.endpoint.absoluteString + "?" + payload) else { throw GigaFailure.request }
            request.url = url
        }
        request.setValue("3", forHTTPHeaderField: "X-Giga-Native")
        request.setValue("application/json", forHTTPHeaderField: "Accept")
        if !cookies.isEmpty {
            request.setValue(cookies.map { "\($0.key)=\($0.value)" }.joined(separator: "; "), forHTTPHeaderField: "Cookie")
        }
        return request
    }

    private func exchange(_ session: URLSession, _ action: String,
                          _ parameters: [String: String]) async throws -> (data: Data, status: String) {
        let outgoing = try request(action, parameters)
        let data: Data
        let response: URLResponse
        do {
            (data, response) = try await session.data(for: outgoing)
        } catch {
            if Task.isCancelled { throw CancellationError() }
            if let network = error as? URLError, (-1206 ... -1200).contains(network.errorCode)
                || network.code == .userCancelledAuthentication || network.code == .cancelled {
                throw GigaFailure.certificate
            }
            if ["catalog-download", "catalog-download-whole", "download-files", "confirm-removal"].contains(action) {
                throw GigaFailure.uncertain
            }
            throw GigaFailure.network
        }
        guard let http = response as? HTTPURLResponse,
              http.url == outgoing.url, [200, 400, 401].contains(http.statusCode),
              http.value(forHTTPHeaderField: "X-Giga-Native") == "3",
              http.mimeType == "application/json", data.count <= 4 * 1024 * 1024,
              let body = try? JSONSerialization.jsonObject(with: data) as? [String: Any],
              let status = body["status"] as? String, let updated = body["csrf"] as? String,
              Self.valid(updated, count: 48),
              http.statusCode == 200 || status == "error" || status == "pair-required" else {
            throw GigaFailure.response
        }
        var next = cookies
        if let headers = http.value(forHTTPHeaderField: "Set-Cookie") {
            // HTTPURLResponse can join several Set-Cookie fields. Preserve the comma in Expires.
            let parts = headers.replacingOccurrences(of: #",\s*(?=giganative\w*=)"#, with: "\n",
                                                       options: .regularExpression).components(separatedBy: "\n")
            for part in parts {
                let parsed = HTTPCookie.cookies(withResponseHeaderFields: ["Set-Cookie": part], for: Self.endpoint)
                guard parsed.count == 1, let cookie = parsed.first, let count = Self.lengths[cookie.name],
                      cookie.domain == GigaTrust.host, cookie.path == Self.endpoint.path,
                      cookie.isSecure, cookie.isHTTPOnly,
                      !part.lowercased().contains("domain=") else { continue }
                if (cookie.expiresDate ?? .distantFuture) <= Date() || cookie.value == "deleted" || cookie.value.isEmpty {
                    next[cookie.name] = nil
                } else if Self.valid(cookie.value, count: count) {
                    next[cookie.name] = cookie.value
                }
            }
        }
        if status == "pair-required" {
            next[Self.device] = nil
            next["giganative"] = nil
        }
        if status == "ready" && next[Self.device] == nil { throw GigaFailure.response }
        if cookies[Self.device] != next[Self.device] { try credentials.save(next[Self.device]) }
        cookies = next
        csrf = updated
        return (data, status)
    }
}
