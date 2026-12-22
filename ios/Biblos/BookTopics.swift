import SwiftUI

extension ShopCategory {
    // Put the home shortcuts first and preserve catalogue order for the remaining subjects.
    static func bookTopics(in categories: [ShopCategory]) -> [ShopCategory] {
        let priority = ["knjizevnost", "povijest", "filozofija", "umjetnost",
                        "psihologija", "slikovnice", "strip", "glazba"]
        let roots = categories.filter { item in
            let parts = item.path.split(separator: "/")
            return parts.count == 2 && parts.first == "knjige"
        }
        let featured = priority.compactMap { slug in roots.first { $0.path == "knjige/" + slug } }
        let paths = Set(featured.map(\.path))
        return featured + roots.filter { !paths.contains($0.path) }
    }
}

struct BookTopics: View {
    let categories: [ShopCategory]
    @Environment(ShopModel.self) private var model
    @ScaledMetric(relativeTo: .caption) private var columnWidth: CGFloat = 85
    @ScaledMetric(relativeTo: .caption) private var captionHeight: CGFloat = 52
    @ScaledMetric(relativeTo: .body) private var diameter: CGFloat = 54

    var body: some View {
        let items = ShopCategory.bookTopics(in: categories)
        if !items.isEmpty {
            let row = GridItem(.fixed(diameter + 7 + captionHeight), spacing: 3, alignment: .top)
            ScrollView(.horizontal) {
                LazyHGrid(rows: Array(repeating: row, count: min(2, items.count)), spacing: 6) {
                    ForEach(items) { item in
                        topic(item)
                    }
                }
                .scrollTargetLayout()
            }
            .contentMargins(.horizontal, 18, for: .scrollContent)
            .scrollTargetBehavior(.viewAligned)
            .scrollIndicators(.hidden)
        }
    }

    private func topic(_ item: ShopCategory) -> some View {
        let symbol = icon(for: item)
        return Button {
            model.path.append(.catalog(item))
        } label: {
            VStack(spacing: 7) {
                Image(systemName: symbol)
                    .font(.system(size: diameter * 0.43, weight: .medium))
                    .foregroundStyle(Color.pine)
                    .frame(width: diameter, height: diameter)
                    .background(Color.brass.opacity(0.20), in: Circle())
                    .overlay { Circle().strokeBorder(Color.brass.opacity(0.6), lineWidth: 0.8) }
                    .accessibilityHidden(true)
                Text(item.title)
                    .font(.biblosCaption)
                    .foregroundStyle(Color.pine)
                    .multilineTextAlignment(.center)
                    .lineLimit(3)
                    .minimumScaleFactor(0.9)
            }
            .frame(width: columnWidth, alignment: .top)
            .contentShape(Rectangle())
        }
        .buttonStyle(.plain)
        .accessibilityLabel(item.title)
        .accessibilityHint("Prikaži knjige u kategoriji")
    }

    private func icon(for item: ShopCategory) -> String {
        let title = item.title.folding(options: [.caseInsensitive, .diacriticInsensitive],
                                       locale: Locale(identifier: "hr_HR"))
        switch title {
        case "alternativa": return "leaf"
        case "antropozofija": return "sparkles"
        case "arheologija": return "building.columns"
        case "ekonomija": return "chart.line.uptrend.xyaxis"
        case "enciklopedija": return "books.vertical"
        case "enologija": return "wineglass"
        case "etnologija i antropologija": return "person.2"
        case "filatelija i numizmatika": return "envelope"
        case "filozofija": return "lightbulb"
        case "geografija": return "globe.europe.africa"
        case "glazba": return "music.note"
        case "gramatika i pravopis": return "textformat.abc"
        case "hrvatska rara": return "scroll"
        case "kazaliste i film": return "theatermasks"
        case "knjizevnost": return "book"
        case "kuharstvo": return "fork.knife"
        case "lingvistika": return "character.bubble"
        case "matematika i fizika": return "function"
        case "medicina i zdravlje": return "stethoscope"
        case "monografija": return "photo.on.rectangle"
        case "nogomet": return "soccerball"
        case "ostalo": return "square.grid.2x2"
        case "pedagogija": return "graduationcap"
        case "periodika": return "newspaper"
        case "politologija": return "person.2.wave.2"
        case "povijest": return "hourglass"
        case "pravo": return "building.columns"
        case "priroda": return "bird"
        case "psihologija": return "brain.head.profile"
        case "religija": return "sun.max"
        case "rjecnici": return "character.book.closed"
        case "sah": return "crown"
        case "serbica": return "book.closed"
        case "slikovnice": return "photo"
        case "sociologija": return "person.3"
        case "sport": return "figure.run"
        case "strip": return "text.bubble"
        case "tehnika": return "gearshape"
        case "teorija i povijest knjizevnosti": return "text.quote"
        case "umjetnost": return "paintpalette"
        case "zagreb": return "building.2"
        default: return "book.closed"
        }
    }
}
