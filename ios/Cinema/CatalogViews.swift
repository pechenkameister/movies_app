import SwiftUI

// The standalone Swift toolchain ships the State wrapper but lacks SwiftUI macro plugins.
private typealias CatalogState<Value> = SwiftUI.State<Value>

struct CatalogView: View {
    @ObservedObject var model: CinemaModel
    @FocusState private var searching: Bool
    @Environment(\.dynamicTypeSize) private var textSize

    private var movies: [Movie] { model.hasSearched ? model.results : model.favorites }

    var body: some View {
        ScrollView {
            VStack(alignment: .leading, spacing: 22) {
                CinemaBanner()
                searchBar
                if !model.hasSearched && !model.history.isEmpty { history }
                if model.busy && model.selected == nil {
                    ProgressView("Ищем в каталоге…")
                        .tint(.cinemaMint).frame(maxWidth: .infinity).padding(.top, 24)
                } else if movies.isEmpty {
                    if model.error == nil { emptyState }
                } else {
                    gallery
                }
            }
            .padding(.horizontal, 18)
            .padding(.top, 12)
            .padding(.bottom, 32)
            .frame(maxWidth: 820)
            .frame(maxWidth: .infinity)
        }
        .scrollDismissesKeyboard(.immediately)
        .background(Color.cinemaBG.ignoresSafeArea())
        .sheet(isPresented: Binding(
            get: { model.selected != nil },
            set: { if !$0 && model.selected != nil { model.closeDetails() } }
        )) {
            FilmSheet(model: model)
                .presentationDragIndicator(.visible)
                .presentationDetents([.large])
                .presentationBackground(Color.cinemaBG)
                .interactiveDismissDisabled(model.busy)
        }
    }

    private func submit(_ text: String) {
        let term = text.trimmingCharacters(in: .whitespacesAndNewlines)
        guard !term.isEmpty, !model.busy else { return }
        searching = false
        model.query = term
        model.search()
    }

    private var searchBar: some View {
        HStack(spacing: 8) {
            HStack(spacing: 0) {
                Image(systemName: "magnifyingglass").foregroundStyle(.secondary)
                    .padding(.leading, 17).padding(.trailing, 10)
                TextField("Фильм или сериал", text: $model.query)
                    .textFieldStyle(.plain)
                    .focused($searching)
                    .autocorrectionDisabled()
                    .submitLabel(.search)
                    .onSubmit { submit(model.query) }
                    .onChange(of: model.query) { _, value in
                        if value.count > 120 { model.query = String(value.prefix(120)) }
                    }
                    .frame(minHeight: 52)
                    .padding(.trailing, 4)
                if !model.query.isEmpty || model.hasSearched {
                    Button {
                        model.clearSearch()
                        searching = true
                    } label: {
                        Image(systemName: "xmark.circle.fill")
                            .foregroundStyle(.secondary).frame(width: 44, height: 48)
                    }
                    .buttonStyle(.plain)
                    .accessibilityLabel("Очистить поиск")
                }
            }
            .glassEffect(.regular, in: .capsule)
            Button { submit(model.query) } label: {
                Image(systemName: "arrow.right").font(.title3.bold())
                    .frame(width: 50, height: 50).contentShape(Circle())
            }
            .buttonStyle(.plain)
            .foregroundStyle(Color.cinemaBG)
            .glassEffect(.regular.tint(Color.cinemaMint).interactive(), in: .circle)
            .accessibilityLabel("Найти")
            .disabled(model.query.trimmingCharacters(in: .whitespacesAndNewlines).isEmpty)
        }
        .disabled(model.busy)
    }

    private var history: some View {
        VStack(alignment: .leading, spacing: 6) {
            HStack {
                Text("Недавние запросы").font(.headline)
                Spacer()
                Button("Очистить") { model.clearHistory() }
                    .font(.subheadline).tint(.cinemaMint).frame(minHeight: 44)
            }
            ScrollView(.horizontal) {
                HStack(spacing: 8) {
                    ForEach(model.history, id: \.self) { term in
                        Button { submit(term) } label: {
                            Label(term, systemImage: "clock")
                                .lineLimit(1).font(.subheadline.weight(.medium))
                                .padding(.horizontal, 15).frame(minHeight: 44)
                                .background(Color.cinemaCard, in: Capsule())
                        }
                        .buttonStyle(.plain).disabled(model.busy)
                    }
                }
            }
            .scrollIndicators(.hidden)
        }
    }

    @ViewBuilder private var emptyState: some View {
        if model.hasSearched {
            ContentUnavailableView("Ничего не нашлось", systemImage: "magnifyingglass",
                                   description: Text("Проверьте название или попробуйте оригинальное."))
        } else {
            VStack(alignment: .leading, spacing: 10) {
                Image(systemName: "bookmark")
                    .font(.title2.weight(.medium)).foregroundStyle(Color.cinemaPeach)
                    .frame(width: 54, height: 54)
                    .background(Color.cinemaPeach.opacity(0.1), in: Circle())
                Text("Что посмотрим?").font(.title2.bold())
                Text("Найдите фильм и нажмите на закладку, чтобы сохранить его здесь.")
                    .foregroundStyle(.secondary).fixedSize(horizontal: false, vertical: true)
            }
            .frame(maxWidth: .infinity, alignment: .leading)
            .padding(.top, 10)
        }
    }

    private var gallery: some View {
        VStack(alignment: .leading, spacing: 16) {
            HStack(alignment: .firstTextBaseline) {
                Text(model.hasSearched ? "Результаты" : "Избранное").font(.title2.bold())
                Text(movies.count.formatted()).font(.headline).foregroundStyle(.secondary)
            }
            LazyVGrid(columns: [GridItem(.adaptive(minimum: textSize.isAccessibilitySize ? 230 : 132),
                                          spacing: 14, alignment: .top)], spacing: 22) {
                ForEach(movies) { movie in
                    Button {
                        searching = false
                        model.show(movie)
                    } label: {
                        VStack(alignment: .leading, spacing: 5) {
                            FilmPoster(movie: movie)
                                .overlay(alignment: .bottomLeading) {
                                    if !movie.rating.isEmpty {
                                        Label(movie.rating, systemImage: "star.fill")
                                            .font(.caption.bold()).foregroundStyle(Color.cinemaPeach)
                                            .padding(.horizontal, 9).padding(.vertical, 6)
                                            .background(.black.opacity(0.78), in: Capsule())
                                            .padding(9)
                                    }
                                }
                                .padding(.bottom, 5)
                            Text(movie.title).font(.headline).lineLimit(2)
                                .multilineTextAlignment(.leading)
                            Text(movie.subtitle).font(.subheadline).foregroundStyle(.secondary)
                        }
                        .frame(maxWidth: .infinity, alignment: .leading)
                        .contentShape(Rectangle())
                    }
                    .buttonStyle(.plain)
                    .overlay(alignment: .topTrailing) {
                        SaveMovieButton(movie: movie, model: model).padding(5)
                    }
                }
            }
        }
    }
}

private struct CinemaBanner: View {
    var body: some View {
        let backdrop = Color(red: 0.115, green: 0.215, blue: 0.215)
        VStack(alignment: .leading, spacing: 0) {
            Text("Кинотеатр")
            Text("Печеневых").foregroundStyle(Color.cinemaPeach)
        }
        .font(.system(.largeTitle, design: .rounded, weight: .bold))
        .tracking(-0.9).lineLimit(1).minimumScaleFactor(0.6)
        .containerRelativeFrame(.horizontal) { width, _ in max(140, min(300, width * 0.5)) }
        .padding(.leading, 20)
        .frame(maxWidth: .infinity, minHeight: 156, alignment: .leading)
        .background {
            GeometryReader { geo in
                ZStack(alignment: .trailing) {
                    backdrop
                    Image("FamilyCat").resizable().scaledToFill()
                        .frame(width: geo.size.width * 0.60, height: geo.size.height)
                        .offset(y: -geo.size.height * 0.10)
                        .accessibilityHidden(true)
                    LinearGradient(stops: [
                        .init(color: backdrop, location: 0.39),
                        .init(color: backdrop.opacity(0.86), location: 0.50),
                        .init(color: backdrop.opacity(0), location: 0.73)
                    ], startPoint: .leading, endPoint: .trailing)
                }
                .frame(width: geo.size.width, height: geo.size.height)
            }
        }
        .clipShape(RoundedRectangle(cornerRadius: 30, style: .continuous))
        .overlay { RoundedRectangle(cornerRadius: 30).stroke(.white.opacity(0.11)) }
        .accessibilityElement(children: .combine)
        .accessibilityAddTraits(.isHeader)
    }
}

private extension Movie {
    var subtitle: String {
        [type == "tv" ? "Сериал" : "Фильм", year].filter { !$0.isEmpty }.joined(separator: " · ")
    }
}

private struct FilmPoster: View {
    let movie: Movie

    var body: some View {
        Rectangle().fill(Color.cinemaCard)
            .aspectRatio(2.0 / 3.0, contentMode: .fit)
            .overlay {
                AsyncImage(url: movie.posterURL) { phase in
                    if let image = phase.image {
                        image.resizable().scaledToFill()
                    } else {
                        Image(systemName: movie.type == "tv" ? "tv" : "film")
                            .font(.largeTitle).foregroundStyle(Color.cinemaMint.opacity(0.65))
                    }
                }
            }
            .clipShape(RoundedRectangle(cornerRadius: 18, style: .continuous))
            .accessibilityHidden(true)
    }
}

private struct SaveMovieButton: View {
    let movie: Movie
    @ObservedObject var model: CinemaModel

    var body: some View {
        let saved = model.favorites.contains { $0.id == movie.id }
        Button { model.toggleFavorite(movie) } label: {
            Image(systemName: saved ? "bookmark.fill" : "bookmark")
                .font(.body.weight(.medium))
                .foregroundStyle(saved ? Color.cinemaPeach : .white)
                .frame(width: 36, height: 36).background(.black.opacity(0.62), in: Circle())
                .frame(width: 44, height: 44).contentShape(Circle())
        }
        .buttonStyle(.plain)
        .accessibilityLabel(saved ? "Убрать из избранного" : "В избранное")
        .accessibilityHint(movie.title)
    }
}

private struct FilmSheet: View {
    @ObservedObject var model: CinemaModel
    @CatalogState private var pending: Release?
    @CatalogState private var expanded = false

    var body: some View {
        VStack(spacing: 0) {
            if let movie = model.selected {
                HStack(spacing: 6) {
                    if model.preview != nil {
                        Button { model.cancelPreview() } label: {
                            Image(systemName: "chevron.left").frame(width: 44, height: 44)
                        }
                        .buttonStyle(.plain)
                        .accessibilityLabel("К раздачам")
                        .disabled(model.busy)
                    }
                    Text(model.preview == nil ? movie.subtitle : "Загрузка")
                        .font(.headline).foregroundStyle(.secondary)
                    Spacer()
                    if model.busy && model.preview == nil { ProgressView().tint(.cinemaMint) }
                    SaveMovieButton(movie: movie, model: model)
                    Button { model.closeDetails() } label: {
                        Image(systemName: "xmark").font(.body.bold()).frame(width: 44, height: 44)
                    }
                    .buttonStyle(.plain)
                    .glassEffect(.regular.interactive(), in: .circle)
                    .accessibilityLabel("Закрыть")
                    .disabled(model.busy)
                }
                .padding(.horizontal, 18).padding(.top, 18).padding(.bottom, 8)
                if let preview = model.preview {
                    EpisodePicker(model: model, movie: movie, preview: preview)
                } else {
                    details(movie)
                }
            }
        }
        .background(Color.cinemaBG.ignoresSafeArea())
        .alert("Запрос к Giga", isPresented: Binding(
            get: { model.error != nil && model.selected != nil },
            set: { if !$0 { model.error = nil } }
        )) {
            Button("Закрыть", role: .cancel) {}
        } message: { Text(model.error ?? "") }
    }

    private func details(_ movie: Movie) -> some View {
        ScrollView {
            LazyVStack(alignment: .leading, spacing: 16) {
                HStack(spacing: 18) {
                    FilmPoster(movie: movie).frame(width: 98)
                    VStack(alignment: .leading, spacing: 6) {
                        Text(movie.title).font(.title2.bold()).fixedSize(horizontal: false, vertical: true)
                        if !movie.originalTitle.isEmpty && movie.originalTitle != movie.title {
                            Text(movie.originalTitle).font(.subheadline).foregroundStyle(.secondary)
                        }
                        if !movie.rating.isEmpty {
                            Label(movie.rating + "   TMDB", systemImage: "star.fill")
                                .font(.subheadline.bold()).foregroundStyle(Color.cinemaPeach)
                        }
                    }
                }
                if !movie.synopsis.isEmpty {
                    VStack(alignment: .leading, spacing: 4) {
                        Text(movie.synopsis).lineSpacing(3).foregroundStyle(.secondary)
                            .lineLimit(expanded || movie.synopsis.count <= 160 ? nil : 4)
                            .fixedSize(horizontal: false, vertical: true)
                        if movie.synopsis.count > 160 {
                            Button(expanded ? "Свернуть" : "Читать дальше") { expanded.toggle() }
                                .buttonStyle(.plain).font(.subheadline.bold()).foregroundStyle(Color.cinemaMint)
                                .frame(minHeight: 36)
                        }
                    }
                }
                HStack {
                    Text("Раздачи").font(.title2.bold())
                    if !model.releases.isEmpty {
                        Text(model.releases.count.formatted()).foregroundStyle(.secondary)
                    }

                }
                if !model.releases.isEmpty {
                    ScrollView(.horizontal) {
                        HStack(spacing: 7) {
                            sorting("seeds", "Сиды")
                            sorting("size", "Размер")
                            sorting("quality", "Качество")
                        }
                    }
                    .scrollIndicators(.hidden)
                    .disabled(model.busy)
                    ForEach(model.releases) { release in
                        ReleaseCard(release: release, isSeries: movie.type == "tv") {
                            pending = release
                        }
                        .disabled(model.busy)
                    }
                } else if !model.busy {
                    Text("Пока нет доступных раздач.").foregroundStyle(.secondary)
                    Button("Обновить") { model.show(movie) }.tint(.cinemaMint)
                }
            }
            .padding(.horizontal, 20).padding(.vertical, 16)
        }
        .alert(movie.type == "tv" ? "Открыть раздачу?" : "Скачать на Giga?", isPresented: Binding(
            get: { pending != nil },
            set: { if !$0 { pending = nil } }
        ), presenting: pending) { release in
            Button(movie.type == "tv" ? "Продолжить" : "Скачать") {
                if !model.busy { model.download(release) }
            }
            Button("Отмена", role: .cancel) {}
        } message: { release in
            let size = release.size > 0 ? "\n" + release.size.cinemaSize : ""
            let hint = movie.type == "tv" ? "\n\nЕсли есть список серий, вы сможете выбрать нужные. Единственный файл начнёт скачиваться сразу." : ""
            Text(release.title + size + hint)
        }
    }

    private func sorting(_ key: String, _ label: String) -> some View {
        let active = key == model.sort
        return Button { model.sortBy(key) } label: {
            HStack(spacing: 5) {
                Text(label)
                if active { Image(systemName: model.descending ? "arrow.down" : "arrow.up") }
            }
            .font(.subheadline.weight(.semibold))
            .padding(.horizontal, 14).frame(minHeight: 42)
            .foregroundStyle(active ? Color.cinemaBG : Color.primary)
            .background(active ? Color.cinemaMint : Color.cinemaCard, in: Capsule())
        }
        .buttonStyle(.plain)
        .accessibilityValue(active ? (model.descending ? "По убыванию" : "По возрастанию") : "")
    }
}

private struct ReleaseCard: View {
    let release: Release
    let isSeries: Bool
    let action: () -> Void

    var body: some View {
        VStack(alignment: .leading, spacing: 11) {
            ViewThatFits(in: .horizontal) {
                HStack(spacing: 12) { metrics }
                VStack(alignment: .leading, spacing: 6) { metrics }
            }
            Text(release.title).font(.subheadline).lineSpacing(2)
                .fixedSize(horizontal: false, vertical: true)
            HStack(spacing: 12) {
                Text(release.tracker).font(.footnote).foregroundStyle(.secondary)
                Spacer(minLength: 0)
                Button(action: action) {
                    Label(isSeries ? "Выбрать" : "Скачать", systemImage: isSeries ? "list.bullet" : "arrow.down")
                        .font(.subheadline.bold()).padding(.horizontal, 14).frame(minHeight: 44)
                        .foregroundStyle(Color.cinemaBG)
                        .background(Color.cinemaMint, in: Capsule())
                }
                .buttonStyle(.plain)
                .layoutPriority(1)
            }
        }
        .padding(16).background(Color.cinemaCard, in: RoundedRectangle(cornerRadius: 22))
    }

    @ViewBuilder private var metrics: some View {
        if !release.quality.isEmpty {
            Text(release.quality).foregroundStyle(Color.cinemaPeach).font(.headline)
        }
        if release.size > 0 {
            Text(release.size.cinemaSize).font(.subheadline.weight(.semibold))
        }
        Label(release.seeds.formatted(), systemImage: "person.2.fill")
            .font(.subheadline.weight(.medium)).foregroundStyle(Color.cinemaMint)
            .accessibilityLabel("Сиды \(release.seeds)")
    }
}

private struct EpisodePicker: View {
    @ObservedObject var model: CinemaModel
    let movie: Movie
    let preview: Preview
    @CatalogState private var picked: Set<Int> = []

    var body: some View {
        ScrollView {
            LazyVStack(alignment: .leading, spacing: 14) {
                Text(movie.title).font(.subheadline.bold()).foregroundStyle(Color.cinemaPeach)
                Text(preview.whole ? "Скачать всё?" : "Выберите серии").font(.title.bold())
                if preview.whole {
                    Text("Источник не передал список файлов. На SSD скачается вся раздача целиком, включая все серии.")
                        .foregroundStyle(.secondary).fixedSize(horizontal: false, vertical: true)
                } else {
                    HStack {
                        Text("Выбрано \(picked.count) из \(preview.files.count)").foregroundStyle(.secondary)
                        Spacer()
                        Button(picked.count == preview.files.count ? "Снять все" : "Выбрать все") {
                            picked = picked.count == preview.files.count ? [] : Set(preview.files.map(\.id))
                        }
                        .tint(.cinemaMint).disabled(preview.files.isEmpty)
                    }
                    ForEach(preview.files) { file in
                        let selected = picked.contains(file.id)
                        Button {
                            if selected { picked.remove(file.id) } else { picked.insert(file.id) }
                        } label: {
                            HStack(spacing: 14) {
                                Image(systemName: selected ? "checkmark.circle.fill" : "circle")
                                    .font(.title2).foregroundStyle(selected ? Color.cinemaMint : .secondary)
                                VStack(alignment: .leading, spacing: 6) {
                                    Text(file.name).font(.subheadline.weight(.medium))
                                        .multilineTextAlignment(.leading).fixedSize(horizontal: false, vertical: true)
                                    Text(file.size.cinemaSize).font(.caption).foregroundStyle(.secondary)
                                }
                            }
                            .frame(maxWidth: .infinity, alignment: .leading).padding(14)
                            .background(Color.cinemaCard, in: RoundedRectangle(cornerRadius: 18))
                        }
                        .buttonStyle(.plain)
                        .accessibilityAddTraits(selected ? .isSelected : [])
                    }
                }
            }
            .disabled(model.busy).padding(20)
        }
        .safeAreaInset(edge: .bottom) {
            VStack(spacing: 10) {
                if model.busy {
                    ProgressView("Добавляем загрузку…").tint(.cinemaMint)
                } else {
                    let bytes = preview.files.filter { picked.contains($0.id) }.reduce(Int64.zero) { total, file in
                        let sum = total.addingReportingOverflow(max(0, file.size))
                        return sum.overflow ? Int64.max : sum.partialValue
                    }
                    Button {
                        if preview.whole { model.confirmWhole() } else { model.choose(picked) }
                    } label: {
                        Text(preview.whole ? "Скачать всё" : "Скачать" + (bytes > 0 ? " · " + bytes.cinemaSize : ""))
                            .font(.headline).frame(maxWidth: .infinity, minHeight: 48)
                    }
                    .buttonStyle(.borderedProminent).tint(.cinemaMint).foregroundStyle(Color.cinemaBG)
                    .disabled(!preview.whole && picked.isEmpty)
                    Button("Отмена") { model.cancelPreview() }.tint(.primary).frame(minHeight: 40)
                }
            }
            .padding(.horizontal, 20).padding(.vertical, 10)
            .background(.regularMaterial)
        }
    }
}
