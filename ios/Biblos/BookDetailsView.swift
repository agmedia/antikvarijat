import SwiftUI

struct BookDetailsView: View {
    let book: Book
    var reviewID: Int? = nil
    @Environment(ShopModel.self) private var model
    @Environment(\.accessibilityReduceMotion) private var reducedMotion
    @State private var reviews = BookReviewsModel()
    @State private var openedReview = false
    @State private var detail: BookDetail?
    @State private var failed = false
    @State private var unavailable = false
    @State private var attempt = 0

    private enum Section: Hashable { case description, linked, specs, comments, author }
    private var current: Book { detail?.book ?? book }
    private var hasDescription: Bool {
        guard let detail else { return false }
        return !detail.description.isEmpty || detail.content?.isEmpty == false
    }

    var body: some View {
        ScrollViewReader { reader in
            ScrollView {
                VStack(alignment: .leading, spacing: 20) {
                    BookGallery(book: current, images: detail?.images ?? [])
                        .padding(.horizontal, 18)
                    title
                        .padding(.horizontal, 20)
                    if let detail {
                        sections(detail, reader: reader)
                    } else if unavailable {
                        Text("Ovo izdanje trenutačno nije dostupno.")
                            .foregroundStyle(.secondary).padding(.horizontal, 20)
                    } else if failed {
                        RetryView(message: "Ne mogu učitati podatke o izdanju.") {
                            failed = false
                            attempt += 1
                        }
                    } else {
                        ProgressView("Učitavanje podataka…")
                            .font(.biblosNote).frame(maxWidth: .infinity)
                    }
                }
                .padding(.top, 6)
                .padding(.bottom, 32)
            }
            .onChange(of: reviews.page?.reviews.map(\.id), initial: true) { _, ids in
                guard let reviewID, let ids, !openedReview else { return }
                openedReview = true
                if ids.contains(reviewID) {
                    reader.scrollTo("review-\(reviewID)", anchor: .top)
                } else {
                    reader.scrollTo(Section.comments, anchor: .top)
                }
            }
            .onChange(of: reviews.message) { _, message in
                if reviewID != nil, !openedReview, message != nil {
                    reader.scrollTo(Section.comments, anchor: .top)
                }
            }
        }
        .background(Color.paper.ignoresSafeArea())
        .foregroundStyle(Color.pine)
        .navigationBarTitleDisplayMode(.inline)
        .toolbar {
            if #available(iOS 26.0, *) {
                ToolbarItem(placement: .topBarLeading) { HomeLogo(height: 37) }
                    .sharedBackgroundVisibility(.hidden)
            } else {
                ToolbarItem(placement: .topBarLeading) { HomeLogo(height: 37) }
            }
            ToolbarItemGroup(placement: .topBarTrailing) {
                FavoriteButton(book: current)
                CartButton()
            }
        }
        .safeAreaInset(edge: .bottom, spacing: 0) {
            if let detail, detail.quantity > 0, (detail.book.priceCents ?? 0) > 0,
               let price = detail.book.displayPrice, !price.isEmpty {
                purchaseBar(detail, price: price)
            }
        }
        .onChange(of: model.page) { previous, next in
            guard previous == .cart, next == nil, let detail,
                  let line = model.cart.first(where: { $0.id == book.id }),
                  line.limit != detail.quantity || line.book.priceCents != detail.book.priceCents
            else { return }
            self.detail = nil
            attempt += 1
        }
        .task(id: attempt) {
            failed = false
            unavailable = false
            do {
                let result = try await HomeClient.detail(id: book.id)
                try Task.checkCancellation()
                guard result.book.id == book.id else { throw URLError(.badServerResponse) }
                detail = result
                model.refreshBook(result.book)
                await reviews.load(bookID: book.id)
            } catch StoreError.notFound {
                if !Task.isCancelled {
                    detail = nil
                    unavailable = true
                }
            } catch {
                if !Task.isCancelled {
                    detail = nil
                    failed = true
                }
            }
        }
    }

    private var title: some View {
        VStack(alignment: .leading, spacing: 10) {
            Text(verbatim: current.title)
                .font(.biblosTitle)
                .lineSpacing(3)
                .lineLimit(nil)
                .fixedSize(horizontal: false, vertical: true)
                .accessibilityAddTraits(.isHeader)
            if let authorId = detail?.authorId, !current.author.isEmpty {
                Button {
                    model.path.append(.contributorBooks(.authors, Contributor(id: authorId, title: current.author)))
                } label: {
                    HStack(spacing: 7) {
                        Text(verbatim: current.author)
                            .font(.biblosByline)
                            .fixedSize(horizontal: false, vertical: true)
                            .multilineTextAlignment(.leading)
                        Image(systemName: "chevron.right").font(.caption2.weight(.bold))
                    }
                    .foregroundStyle(Color.pine.opacity(0.82))
                    .padding(.vertical, 8).contentShape(Rectangle())
                }
                .padding(.vertical, -6)
                .accessibilityHint("Pregledaj sva izdanja autora")
            } else if !current.author.isEmpty {
                Text(verbatim: current.author)
                    .font(.biblosByline).foregroundStyle(Color.pine.opacity(0.8))
            }

            if let detail {
                let facts = BookSpec.highlights(in: detail.specs)
                if !facts.isEmpty {
                    ViewThatFits(in: .horizontal) {
                        HStack(spacing: 18) { factLabels(facts) }.fixedSize()
                        VStack(alignment: .leading, spacing: 8) { factLabels(facts) }
                    }
                    .font(.biblosSecondary)
                    .foregroundStyle(Color.pine.opacity(0.8))
                    .padding(.top, 4)
                }
            }
        }
        .frame(maxWidth: .infinity, alignment: .leading)
    }

    private func factLabels(_ facts: [BookSpec]) -> some View {
        ForEach(facts, id: \.label) { fact in
            HStack(spacing: 6) {
                Image(systemName: fact.symbol).font(.footnote.weight(.medium))
                Text(verbatim: fact.shortValue).fixedSize(horizontal: false, vertical: true)
            }
            .accessibilityElement(children: .ignore)
            .accessibilityLabel(fact.label)
            .accessibilityValue(fact.value)
        }
    }

    @ViewBuilder private func sections(_ item: BookDetail, reader: ScrollViewProxy) -> some View {
        if item.quantity <= 0 || (item.book.priceCents ?? 0) <= 0 {
            Text("Trenutačno nije dostupno").font(.biblosSecondary).padding(.horizontal, 20)
        }
        ScrollView(.horizontal) {
            HStack(spacing: 10) {
                if hasDescription { shortcut("Opis", .description, reader: reader) }
                if item.linkedBooks?.isEmpty == false { shortcut("Izdanja", .linked, reader: reader) }
                if !item.specs.isEmpty { shortcut("Podaci", .specs, reader: reader) }
                shortcut("Komentari", .comments, reader: reader)
                if item.moreByAuthor?.isEmpty == false { shortcut("Isti autor", .author, reader: reader) }
            }
            .padding(.horizontal, 18)
        }
        .scrollIndicators(.hidden)
        .padding(.vertical, -7)

        if hasDescription {
            EditionDescription(item: item)
                .padding(.horizontal, 20).id(Section.description)
        }
        if let linked = item.linkedBooks, !linked.isEmpty {
            VStack(alignment: .leading, spacing: 4) {
                EditionHeading(title: "Izdanja iz opisa").padding(.bottom, 5)
                ForEach(linked) { linkedBook in
                    BookRow(book: linkedBook)
                    Divider()
                }
            }
            .padding(.horizontal, 20).id(Section.linked)
        }
        if !item.specs.isEmpty {
            EditionSpecs(detail: item)
                .padding(.horizontal, 20).padding(.top, 6).id(Section.specs)
        }
        BookReviews(model: reviews, bookID: book.id)
            .padding(.horizontal, 20).id(Section.comments)
        if let more = item.moreByAuthor, !more.isEmpty, let authorID = item.authorId {
            Shelf(title: "Još knjiga autora", books: more,
                  destination: .contributorBooks(.authors, Contributor(id: authorID, title: current.author)))
                .id(Section.author)
        }
        let history = model.recentBooks(excluding: book.id)
        if !history.isEmpty {
            Shelf(title: "Nedavno pregledano", books: history, destination: .recent)
        }
    }

    private func shortcut(_ text: String, _ section: Section, reader: ScrollViewProxy) -> some View {
        Button {
            withAnimation(reducedMotion ? nil : .easeInOut(duration: 0.32)) {
                reader.scrollTo(section, anchor: .top)
            }
        } label: {
            HStack(spacing: 5) {
                if section == .comments, let page = reviews.page, page.count > 0 {
                    Image(systemName: "star.fill").foregroundStyle(Color(red: 0.62, green: 0.44, blue: 0.13))
                    Text(page.average.formatted(.number.locale(Locale(identifier: "hr_HR")).precision(.fractionLength(1))))
                    Text("(\(page.count))")
                } else {
                    Text(text)
                }
            }
            .font(.biblosCaption)
            .padding(.horizontal, 14)
            .frame(minHeight: 34)
            .background(Color.pine.opacity(0.065), in: Capsule())
            .frame(minHeight: 44).contentShape(Rectangle())
        }
        .buttonStyle(.plain)
        .accessibilityHint("Idi na odjeljak " + text)
    }

    private func purchaseBar(_ item: BookDetail, price: String) -> some View {
        let count = model.cartCount(for: item.book)
        let full = count >= item.quantity
        return VStack(spacing: 8) {
            if count > 0 && !full {
                Button { model.page = .cart } label: {
                    HStack {
                        Text("U košarici: \(count)").monospacedDigit()
                        Spacer()
                        Text("Pogledaj košaricu")
                        Image(systemName: "chevron.right")
                    }
                    .font(.biblosNote)
                }
            }
            HStack(spacing: 14) {
                VStack(alignment: .leading, spacing: 2) {
                    if let old = item.book.displayOldPrice, old != price, !old.isEmpty {
                        Text(old).font(.biblosNote).strikethrough().foregroundStyle(.secondary)
                    }
                    Text(price).font(.biblosPrice).monospacedDigit()
                    if item.book.displayOldPrice == nil {
                        Text(item.quantity == 1 ? "1 primjerak" : "Na zalihi")
                            .font(.biblosNote).foregroundStyle(Color.pine.opacity(0.74))
                    }
                }
                .lineLimit(1).minimumScaleFactor(0.75)
                Button {
                    if full {
                        model.page = .cart
                    } else {
                        model.addToCart(item.book, limit: item.quantity)
                    }
                } label: {
                    Label(full ? "Otvori košaricu" : "Dodaj u košaricu",
                          systemImage: full ? "checkmark" : "bag")
                        .font(.biblosAction)
                        .multilineTextAlignment(.center)
                        .padding(.horizontal, 10).padding(.vertical, 11)
                        .frame(maxWidth: .infinity, minHeight: 50)
                        .foregroundStyle(.white).background(Color.pine, in: Capsule())
                }
            }
        }
        .buttonStyle(.plain)
        .foregroundStyle(Color.pine)
        .padding(.horizontal, 20).padding(.vertical, 12)
        .background(.white.shadow(.drop(color: .black.opacity(0.07), radius: 8, y: -3)))
        .sensoryFeedback(.success, trigger: count) { old, new in new > old }
    }
}

extension BookSpec {
    // Use real values only. Keep the full set of fields in the edition table.
    static func highlights(in specs: [BookSpec]) -> [BookSpec] {
        ["Godina izdanja", "Broj stranica", "Uvez"].compactMap { key in
            specs.first { $0.label == key && !$0.value.isEmpty && $0.value != "-" && $0.value != "0" }
        }
    }

    fileprivate var symbol: String {
        switch label {
        case "Godina izdanja": "calendar"
        case "Broj stranica": "doc.on.doc"
        default: "book.closed"
        }
    }

    var shortValue: String {
        if label == "Broj stranica", value.allSatisfy(\.isNumber), !value.isEmpty {
            return value + " str."
        }
        return value
    }
}

private struct BookGallery: View {
    let book: Book
    let images: [String]
    @State private var page = 0
    @State private var showingPhotos = false

    private var photos: [URL?] {
        let valid = images.compactMap { Shop.imageURL($0) }
        return valid.isEmpty ? [nil] : valid
    }

    @Environment(\.accessibilityReduceMotion) private var reducedMotion

    var body: some View {
        VStack(spacing: 10) {
            mainPhoto
            if photos.count > 1 { thumbnails }
        }
        .onChange(of: photos) { _, updated in
            if !updated.indices.contains(page) { page = 0 }
        }
    }

    private var thumbnails: some View {
        ScrollViewReader { reader in
            ScrollView(.horizontal) {
                HStack(spacing: 9) {
                    ForEach(photos.indices, id: \.self) { i in
                        Button {
                            withAnimation(reducedMotion ? nil : .easeInOut(duration: 0.2)) { page = i }
                        } label: {
                            ZStack {
                                RoundedRectangle(cornerRadius: 8).fill(Color.pine.opacity(0.04))
                                if let url = photos[i] {
                                    CoverThumbnail(url: url).padding(4)
                                }
                            }
                            .frame(width: 50, height: 58)
                            .overlay {
                                RoundedRectangle(cornerRadius: 8)
                                    .strokeBorder(page == i ? Color.pine : Color.pine.opacity(0.11), lineWidth: page == i ? 2 : 1)
                            }
                        }
                        .buttonStyle(.plain)
                        .accessibilityLabel("Prikaži fotografiju \(i + 1) od \(photos.count)")
                        .accessibilityAddTraits(page == i ? .isSelected : [])
                        .id(i)
                    }
                }
                .padding(.horizontal, 3)
            }
            .defaultScrollAnchor(.center)
            .scrollIndicators(.hidden)
            .onChange(of: page) { _, value in
                withAnimation(reducedMotion ? nil : .easeInOut(duration: 0.2)) {
                    reader.scrollTo(value, anchor: .center)
                }
            }
            .onAppear { reader.scrollTo(page, anchor: .center) }
        }
    }

    private var mainPhoto: some View {
        pager
            .containerRelativeFrame(.vertical) { height, _ in
                min(530, max(335, height * 0.65))
            }
            .overlay(alignment: .bottomTrailing) {
                Button {
                    showingPhotos = true
                } label: {
                    Image(systemName: "arrow.up.left.and.arrow.down.right")
                        .font(.body).frame(width: 44, height: 44)
                        .background(.regularMaterial, in: Circle())
                }
                .accessibilityLabel("Povećaj fotografiju")
                .padding(10)
            }
            .overlay(alignment: .bottomLeading) {
                if photos.count > 1 {
                    Text("\(page + 1) / \(photos.count)")
                        .font(.caption.monospacedDigit()).padding(8)
                        .background(.regularMaterial, in: Capsule()).padding(14)
                        .allowsHitTesting(false)
                }
            }
            .fullScreenCover(isPresented: $showingPhotos) {
                PhotoViewer(photos: photos, book: book, page: $page)
            }
    }

    private var pager: some View {
        let album = photos
        return TabView(selection: $page) {
            ForEach(album.indices, id: \.self) { index in
                Button { showingPhotos = true } label: {
                    photo(album[index])
                        .shadow(color: .black.opacity(0.10), radius: 4, y: 3)
                        .padding(.vertical, 5)
                        .frame(maxWidth: .infinity, maxHeight: .infinity)
                        .contentShape(Rectangle())
                }
                .buttonStyle(.plain)
                .accessibilityLabel("Fotografija \(index + 1) od \(album.count), \(book.title)")
                .accessibilityHint("Otvori galeriju")
                .tag(index)
            }
        }
        .tabViewStyle(.page(indexDisplayMode: .never))
    }

    @ViewBuilder
    private func photo(_ url: URL?) -> some View {
        if let url {
            AsyncImage(url: url) { phase in
                switch phase {
                case .success(let image):
                    image.resizable().scaledToFit().clipShape(RoundedRectangle(cornerRadius: 3))
                case .failure:
                    Label("Fotografija nije dostupna", systemImage: "photo")
                        .font(.biblosSecondary)
                default:
                    ProgressView()
                }
            }
        } else {
            BookCover(book: book)
        }
    }
}
