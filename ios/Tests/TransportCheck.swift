// Build together with Cinema/GigaClient.swift and Local/RouterPolicy.swift as a separate macOS executable.
// The only optional argument is the location of the public certificate (DER).
import Foundation
import Security

private struct NoCredentials: GigaCredentialStore {
    func read() throws -> String? { nil }
    func save(_ value: String?) throws { fatalError("Anonymous test attempted to persist credentials") }
}

@main
struct TransportCheck {
    private struct Reply: Decodable {
        let status: String
        let csrf: String
    }

    private static func check(_ client: GigaClient, _ action: String) async throws -> String {
        let data = try await client.call(action)
        let reply = try JSONDecoder().decode(Reply.self, from: data)
        precondition(reply.status == "pair-required" && reply.csrf.count == 48, "Unexpected anonymous response")
        return reply.csrf
    }

    static func main() async throws {
        let path = CommandLine.arguments.dropFirst().first ?? "android/.tooling/public-res/raw/giga_router.der"
        let pin = try Data(contentsOf: URL(fileURLWithPath: path))
        let client = GigaClient(certificate: pin, credentials: NoCredentials())
        let csrf = try await check(client, "session")
        let protected = try await check(client, "downloads")
        let refreshed = try await check(client, "session")
        precondition(csrf == protected && csrf == refreshed, "Login cookie lost")
        print("Giga authenticated by pinned TLS; anonymous session preserved and downloads protected.")

        // A syntactically valid but different DER leaf must fail before an HTTP request.
        var other = pin
        other[other.count - 1] ^= 1
        precondition(SecCertificateCreateWithData(nil, other as CFData) != nil)
        let wrong = GigaClient(certificate: other, credentials: NoCredentials())
        do {
            _ = try await wrong.call("session")
            fatalError("Wrong certificate accepted")
        } catch {
            guard error.localizedDescription.contains("сертификат") else { throw error }
        }
        print("Wrong router certificate rejected.")
    }
}
