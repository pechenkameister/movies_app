import SwiftUI

extension Color {
    static let cinemaBG = Color(red: 0.045, green: 0.075, blue: 0.096)
    static let cinemaCard = Color(red: 0.092, green: 0.148, blue: 0.178)
    static let cinemaMint = Color(red: 0.51, green: 0.93, blue: 0.82)
    static let cinemaPeach = Color(red: 1.0, green: 0.83, blue: 0.62)
}

private typealias LocalState<Value> = SwiftUI.State<Value>

struct CinemaRoot: View {
    @ObservedObject var model: CinemaModel
    @Environment(\.scenePhase) private var phase
    var body: some View {
        Group {
            if model.paired {
                TabView(selection: Binding(get: { model.tab }, set: { tab in
                    guard !model.busy, model.tab != tab, model.removal == nil else { return }
                    model.tab = tab
                    model.notice = nil
                    model.refresh()
                })) {
                    Tab("Поиск", systemImage: "magnifyingglass", value: CinemaTab.search) {
                        CatalogView(model: model)
                    }
                    Tab("Загрузки", systemImage: "arrow.down.circle", value: CinemaTab.downloads) {
                        LibraryView(model: model, files: false)
                    }
                    Tab("Файлы", systemImage: "folder", value: CinemaTab.files) {
                        LibraryView(model: model, files: true)
                    }
                }
            } else {
                PairView(model: model)
            }
        }
        .overlay {
            if phase == .background { Color.cinemaBG.ignoresSafeArea() }
        }
        .alert("Кинотеатр", isPresented: Binding(get: {
            model.paired && model.selected == nil && model.error != nil
        }, set: { if !$0 { model.error = nil } })) {
            Button("Понятно", role: .cancel) {}
        } message: { Text(model.error ?? "") }
        .alert(model.removal?.title ?? "", isPresented: Binding(get: {
            model.removal != nil
        }, set: { if !$0 { model.cancelRemoval() } }), presenting: model.removal) { item in
            Button(item.kind == "torrent" ? "Убрать" : "Удалить", role: .destructive) {
                model.confirmRemoval(item)
            }
            Button("Отмена", role: .cancel) { model.cancelRemoval() }
        } message: { item in Text(item.name + "\n\n" + item.consequence) }
    }
}

struct PairView: View {
    @ObservedObject var model: CinemaModel
    var body: some View {
        ScrollView {
            VStack(alignment: .leading, spacing: 20) {
                ZStack(alignment: .bottomLeading) {
                    Color.cinemaCard.frame(height: 300)
                        .overlay { Image("FamilyCat").resizable().scaledToFill() }
                        .clipped()
                    LinearGradient(colors: [.clear, .black.opacity(0.86)], startPoint: .center, endPoint: .bottom)
                    VStack(alignment: .leading, spacing: 0) {
                        Text("Кинотеатр")
                        Text("Печеневых").foregroundStyle(Color.cinemaPeach)
                    }
                    .font(.system(.largeTitle, design: .rounded, weight: .bold)).padding(22)
                }
                .clipShape(RoundedRectangle(cornerRadius: 34))
                Label(model.connected ? "Домашний Giga" : "Подключение к Giga", systemImage: "wifi")
                    .font(.title2.bold())
                if !model.code.isEmpty {
                    Text(model.code).tracking(6).monospacedDigit().font(.largeTitle.bold())
                        .frame(maxWidth: .infinity).padding(.vertical, 16)
                        .glassEffect(.regular, in: .rect(cornerRadius: 20)).privacySensitive()
                    Text("Откройте на Mac файл pair.command из папки ios и введите там этот код. Затем проверьте подключение.")
                } else {
                    Text("Подключите iPhone к домашнему Wi-Fi и разрешите доступ к локальной сети. Привязка сохранится в Связке ключей.")
                }
                if let error = model.error { Text(error).foregroundStyle(Color.cinemaPeach) }
                if model.busy {
                    ProgressView("Проверяем связь…").frame(maxWidth: .infinity)
                } else {
                    Button {
                        if model.connected { model.pair() } else { model.connect() }
                    } label: {
                        Text(!model.connected ? "Повторить" : model.code.isEmpty ? "Подключить устройство" : "Проверить подключение")
                            .font(.headline).frame(maxWidth: .infinity).padding(.vertical, 8)
                    }.buttonStyle(.glassProminent).tint(.cinemaMint).foregroundStyle(Color.cinemaBG)
                    if !model.code.isEmpty {
                        Button("Обновить статус кода") { model.connect() }.frame(maxWidth: .infinity)
                    }
                }
            }
            .padding(22).frame(maxWidth: 520).frame(maxWidth: .infinity)
        }.background(Color.cinemaBG.ignoresSafeArea())
    }
}

struct LibraryView: View {
    @ObservedObject var model: CinemaModel
    let files: Bool
    @LocalState private var signingOut = false
    var body: some View {
        ScrollView {
            LazyVStack(alignment: .leading, spacing: 16) {
                HStack {
                    Text(files ? "Файлы" : "Загрузки").font(.largeTitle.bold())
                    Spacer()
                    if model.busy { ProgressView() }
                    Button { model.refresh() } label: {
                        Image(systemName: "arrow.clockwise").frame(width: 34, height: 34)
                    }.buttonStyle(.glass).accessibilityLabel("Обновить")
                }
                if let text = model.notice {
                    Button { model.notice = nil } label: {
                        Label(text, systemImage: "checkmark.circle.fill").multilineTextAlignment(.leading)
                    }
                }
                if model.refreshFailed { Text("Данные могли устареть. Обновите список.").foregroundStyle(Color.cinemaPeach) }
                if files {
                    ForEach(model.videos) { video in
                        HStack(spacing: 14) {
                            Image(systemName: "film").font(.title2).foregroundStyle(Color.cinemaMint)
                            VStack(alignment: .leading, spacing: 5) {
                                Text(video.name).font(.headline)
                                Text(video.size.cinemaSize).font(.subheadline).foregroundStyle(.secondary)
                            }
                            Spacer(minLength: 0)
                            Button(role: .destructive) { model.prepareRemoval(kind: "file", target: video.name) } label: {
                                Image(systemName: "trash").frame(width: 36, height: 40)
                            }.accessibilityLabel("Удалить с SSD").buttonStyle(.glass)
                        }.padding(16).background(Color.cinemaCard, in: RoundedRectangle(cornerRadius: 22))
                    }
                } else {
                    ForEach(model.downloads) { item in
                        DownloadCard(item: item) { kind in model.prepareRemoval(kind: kind, target: item.id) }
                    }
                }
                if (files ? model.videos.isEmpty : model.downloads.isEmpty) && !model.busy && !model.refreshFailed {
                    ContentUnavailableView(files ? "Пока нет фильмов" : "Загрузок пока нет",
                                           systemImage: files ? "film.stack" : "arrow.down.circle",
                                           description: Text(files ? "Здесь появятся готовые видео с SSD." : "Выберите фильм или сериал в поиске."))
                }
                if files {
                    Divider()
                    DisclosureGroup("О кинотеатре") {
                        VStack(alignment: .leading, spacing: 14) {
                            Image("TMDB").resizable().scaledToFit().frame(width: 100).accessibilityLabel("TMDB")
                            Text("This product uses the TMDB API but is not endorsed or certified by TMDB.")
                                .font(.footnote).foregroundStyle(.secondary)
                            Button("Отключить iPhone", role: .destructive) { signingOut = true }
                        }.padding(.top, 12).frame(maxWidth: .infinity, alignment: .leading)
                    }
                }
            }.disabled(model.busy).padding(18).frame(maxWidth: 680).frame(maxWidth: .infinity)
        }
        .background(Color.cinemaBG.ignoresSafeArea())
        .refreshable {
            model.refresh()
            while model.busy && !Task.isCancelled { try? await Task.sleep(for: .milliseconds(100)) }
        }
        .alert("Отключить этот iPhone?", isPresented: $signingOut) {
            Button("Отключить", role: .destructive) { model.logout() }
            Button("Отмена", role: .cancel) {}
        } message: { Text("Для следующего входа потребуется новая привязка. Фильмы останутся на SSD.") }
    }
}

struct DownloadCard: View {
    let item: Download
    let remove: (String) -> Void
    @Environment(\.accessibilityReduceMotion) private var reduced
    var body: some View {
        VStack(alignment: .leading, spacing: 14) {
            Text(item.name).font(.headline).fixedSize(horizontal: false, vertical: true)
            HStack {
                Text(item.label + " · " + item.size).font(.subheadline).foregroundStyle(.secondary)
                Spacer()
                Text(item.percent).font(.title3.bold()).monospacedDigit().foregroundStyle(Color.cinemaMint)
                    .contentTransition(.numericText())
            }
            ProgressView(value: min(100, max(0, item.progress)), total: 100).tint(.cinemaMint)
            if item.state != "done" {
                ViewThatFits(in: .horizontal) {
                    HStack { metrics }
                    VStack(alignment: .leading, spacing: 12) { metrics }
                }
            }
            Menu {
                if item.canDelete {
                    Button("Удалить загрузку и файлы", systemImage: "trash", role: .destructive) { remove("torrent-data") }
                }
                if item.state == "done" || !item.canDelete {
                    Button("Убрать из списка, сохранив файлы", systemImage: "minus.circle") { remove("torrent") }
                }
            } label: {
                Label("Управление", systemImage: "ellipsis.circle").padding(.vertical, 5)
            }.buttonStyle(.glass)
        }
        .animation(reduced ? nil : .easeInOut(duration: 0.45), value: item.progress)
        .padding(18).background(Color.cinemaCard, in: RoundedRectangle(cornerRadius: 24))
    }
    @ViewBuilder private var metrics: some View {
        metric("Скорость", item.speed)
        metric("Осталось", item.left)
        metric("Время", item.eta)
    }
    private func metric(_ key: String, _ value: String) -> some View {
        VStack(alignment: .leading, spacing: 5) {
            Text(key).font(.caption).foregroundStyle(.secondary)
            Text(value).font(.subheadline.bold()).monospacedDigit().contentTransition(.numericText())
        }.fixedSize().frame(maxWidth: .infinity, alignment: .leading)
    }
}
