import SwiftUI

struct BookCover: View {
    let book: Book
    var contentMode: ContentMode = .fit

    var body: some View {
        Group {
            if let url = Shop.imageURL(book.image) {
                CoverThumbnail(url: url, contentMode: contentMode).id(url)
            } else if Book.preview.contains(where: { $0.image == book.image }) {
                Image(book.image).resizable().aspectRatio(contentMode: contentMode)
            } else {
                Image(systemName: "photo").foregroundStyle(.secondary)
            }
        }
        .accessibilityHidden(true)
    }
}

struct ShelfHeading: View {
    let title: String
    var linkTitle = "Sve"
    let showAll: () -> Void

    var body: some View {
        HStack(alignment: .center, spacing: 12) {
            Text(title)
                .font(.biblosSection)
                .fixedSize(horizontal: false, vertical: true)
                .accessibilityAddTraits(.isHeader)
            Spacer(minLength: 0)
            Button(action: showAll) {
                HStack(spacing: 5) {
                    Text(linkTitle)
                    Image(systemName: "chevron.right").font(.caption.bold())
                }
                .font(.biblosAction)
                .frame(minWidth: 48, minHeight: 44)
                .contentShape(Rectangle())
            }
            .fixedSize(horizontal: true, vertical: false)
            .accessibilityLabel(linkTitle == "Sve" ? "Prikaži sve, " + title : "Prikaži " + linkTitle.lowercased())
            .buttonStyle(.plain)
        }
        .padding(.horizontal, 18)
    }
}

struct Shelf: View {
    let title: String
    let books: [Book]
    var destination: ShopRoute = .catalog(.books)
    @Environment(ShopModel.self) private var model
    @ScaledMetric(relativeTo: .body) private var width = 148

    var body: some View {
        VStack(alignment: .leading, spacing: 10) {
            ShelfHeading(title: title) { model.path.append(destination) }
            ScrollView(.horizontal) {
                HStack(alignment: .top, spacing: 15) {
                    ForEach(books) { book in
                        BookCard(book: book)
                            .frame(width: min(250, max(144, width)))
                    }
                }
                .scrollTargetLayout()
            }
            .contentMargins(.horizontal, 18, for: .scrollContent)
            .scrollTargetBehavior(.viewAligned)
            .scrollIndicators(.hidden)
        }
    }
}

struct BookArtwork: View {
    let book: Book

    var body: some View {
        // Reserve the same space while loading. Only list thumbnails crop to fill.
        Color.clear
            .aspectRatio(3.0 / 4.0, contentMode: .fit)
            .overlay { BookCover(book: book, contentMode: .fill) }
            .clipShape(RoundedRectangle(cornerRadius: 3))
            .contentShape(Rectangle())
    }
}

private struct BookSummary: View {
    let book: Book
    let large: Bool

    var body: some View {
        VStack(alignment: .leading, spacing: large ? 7 : 4) {
            Text(verbatim: book.title)
                .font(large ? .biblosSubheading : .biblosHeadline)
                .lineSpacing(1)
                .multilineTextAlignment(.leading)
                .lineLimit(large ? nil : 3)
                .truncationMode(.tail)
                .fixedSize(horizontal: false, vertical: true)
                .accessibilityLabel(Text(verbatim: book.title))
            if !book.author.isEmpty {
                Text(verbatim: book.author)
                    .font(large ? .biblosSecondary : .biblosNote)
                    .foregroundStyle(Color.pine.opacity(0.74))
                    .fixedSize(horizontal: false, vertical: true)
            }
            if let price = book.displayPrice {
                ViewThatFits(in: .horizontal) {
                    HStack(spacing: 6) { prices(price) }.fixedSize()
                    VStack(alignment: .leading, spacing: 2) { prices(price) }
                }
                .padding(.top, 3)
            }
        }
        .multilineTextAlignment(.leading)
        .frame(maxWidth: .infinity, alignment: .leading)
        .foregroundStyle(Color.pine)
    }

    @ViewBuilder private func prices(_ price: String) -> some View {
        Text(price).font(large ? .biblosSubheading : .biblosHeadline).monospacedDigit()
        if let old = book.displayOldPrice, !old.isEmpty, old != price {
            Text(old).font(.biblosNote).strikethrough().foregroundStyle(.secondary)
        }
    }
}

struct FavoriteButton: View {
    let book: Book
    var overlay = false
    @Environment(ShopModel.self) private var model
    private var saved: Bool { model.saved.contains { $0.id == book.id } }

    var body: some View {
        Button { model.toggle(book) } label: {
            Image(systemName: saved ? "heart.fill" : "heart")
                .font(.system(size: overlay ? 15 : 19, weight: .medium))
                .foregroundStyle(Color.pine)
                .symbolEffect(.bounce, value: saved)
                .frame(width: 32, height: 32)
                .background(overlay ? Color.white : .clear, in: Circle())
                .shadow(color: .black.opacity(overlay ? 0.10 : 0), radius: 3, y: 1)
                .frame(width: 44, height: 44).contentShape(Rectangle())
        }
        .buttonStyle(.plain)
        .sensoryFeedback(.selection, trigger: saved)
        .accessibilityLabel((saved ? "Ukloni iz favorita, " : "Dodaj u favorite, ") + book.title)
    }
}

struct BookCard: View {
    let book: Book
    @Environment(ShopModel.self) private var model

    var body: some View {
        ZStack(alignment: .topTrailing) {
            Button { model.path.append(.detail(book)) } label: {
                VStack(alignment: .leading, spacing: 11) {
                    BookArtwork(book: book)
                    BookSummary(book: book, large: false)
                }
                .frame(maxWidth: .infinity, alignment: .leading)
                .contentShape(Rectangle())
            }
            FavoriteButton(book: book, overlay: true)
        }
        .buttonStyle(.plain)
    }
}

struct BookRow: View {
    let book: Book
    var large = false
    @Environment(ShopModel.self) private var model
    @Environment(\.dynamicTypeSize) private var typeSize

    var body: some View {
        ZStack(alignment: .topLeading) {
            Button { model.path.append(.detail(book)) } label: {
                HStack(alignment: .center, spacing: 14) {
                    BookArtwork(book: book)
                        .frame(width: large ? (typeSize.isAccessibilitySize ? 84 : 122) : 64)
                    if large {
                        BookSummary(book: book, large: true)
                    } else {
                        VStack(alignment: .leading, spacing: 5) {
                            Text(verbatim: book.title)
                                .font(.biblosAction)
                                .lineLimit(nil).fixedSize(horizontal: false, vertical: true)
                            if !book.author.isEmpty {
                                Text(verbatim: book.author).font(.biblosNote).foregroundStyle(.secondary)
                            }
                        }
                        .frame(maxWidth: .infinity, alignment: .leading)
                        Image(systemName: "chevron.right").font(.caption.weight(.medium))
                            .foregroundStyle(.secondary)
                    }
                }
                .multilineTextAlignment(.leading)
                .contentShape(Rectangle())
            }
            if large { FavoriteButton(book: book, overlay: true) }
        }
        .buttonStyle(.plain)
        .padding(.vertical, large ? 14 : 6)
    }
}
