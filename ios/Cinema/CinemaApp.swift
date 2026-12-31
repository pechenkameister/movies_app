import SwiftUI

@main
struct CinemaApp: App {
    @StateObject private var model = CinemaModel()
    @Environment(\.scenePhase) private var phase

    var body: some Scene {
        WindowGroup {
            CinemaRoot(model: model)
                .preferredColorScheme(.dark)
                .tint(.cinemaMint)
                .onChange(of: phase, initial: true) { _, value in model.foreground(value == .active) }
        }
    }
}
