import SwiftUI

struct CategoryView: View {
    @Environment(ShopModel.self) private var model
    @State private var filter = ""
    @State private var failed = false
    @State private var attempt = 0

    private var categories: [ShopCategory] {
        ShopCategory.matching(filter, in: model.categories ?? [])
    }

    var body: some View {
        ScrollView {
            LazyVStack(alignment: .leading, spacing: 0) {
                Text("Kategorije").font(.biblosTitle)
                    .padding(.top, 12).padding(.bottom, 15)
                QueryField(text: $filter, prompt: "Pronađi kategoriju")
                    .padding(.bottom, 14)
                if filter.trimmingCharacters(in: .whitespacesAndNewlines).isEmpty {
                    link(.books, icon: "books.vertical")
                    link(.maps, icon: "map")
                    link(.discounts, icon: "tag")
                    ForEach(ContributorKind.allCases, id: \.self) { kind in
                        Button { model.path.append(.contributors(kind)) } label: {
                            HStack(spacing: 12) {
                                Image(systemName: kind.symbol).frame(width: 25)
                                Text(kind.title).fontWeight(.semibold)
                                Spacer()
                                Image(systemName: "chevron.right").font(.footnote).foregroundStyle(.secondary)
                            }.padding(.vertical, 15).contentShape(Rectangle())
                        }
                        Divider()
                    }
                }
                if failed {
                    RetryView { attempt += 1 }
                } else if model.categories == nil {
                    ProgressView().frame(maxWidth: .infinity).padding(28)
                } else if categories.isEmpty {
                    ContentUnavailableView("Nema takve kategorije", systemImage: "magnifyingglass")
                } else {
                    section("Knjige", prefix: "knjige/")
                    section("Zemljovidi i vedute", prefix: "zemljovidi-i-vedute/")
                }
            }
            .padding(.horizontal, 20).padding(.bottom, 24)
        }
        .scrollDismissesKeyboard(.immediately)
        .task(id: attempt) {
            guard model.categories == nil else { return }
            failed = false
            do { try await model.loadCategories() }
            catch { failed = !Task.isCancelled }
        }
        .refreshable { try? await model.loadCategories() }
    }

    @ViewBuilder private func section(_ title: String, prefix: String) -> some View {
        let results = categories.filter { $0.path.hasPrefix(prefix) }
        if !results.isEmpty {
            Text(title).font(.biblosSubheading)
                .padding(.top, 24).padding(.bottom, 8)
            ForEach(results) { item in link(item) }
        }
    }

    private func link(_ category: ShopCategory, icon: String? = nil) -> some View {
        VStack(spacing: 0) {
            Button { model.path.append(.catalog(category)) } label: {
                HStack(spacing: 12) {
                    if let icon {
                        Image(systemName: icon).frame(width: 25)
                    }
                    Text(category.title).fontWeight(icon == nil ? .regular : .semibold)
                        .multilineTextAlignment(.leading)
                    Spacer()
                    Image(systemName: "chevron.right").font(.footnote).foregroundStyle(.secondary)
                }.padding(.vertical, 15).contentShape(Rectangle())
            }
            Divider()
        }
    }
}

struct PersonalShelf: View {
    let favorites: Bool
    @Environment(ShopModel.self) private var model
    @State private var confirming = false
    private var books: [Book] { favorites ? model.saved : model.recent }

    var body: some View {
        Group {
            if books.isEmpty {
                ContentUnavailableView(
                    favorites ? "Nema spremljenih knjiga" : "Nema nedavno pregledanih knjiga",
                    systemImage: favorites ? "heart" : "clock",
                    description: Text(favorites ? "Dodirni srce uz knjigu da je spremiš u favorite." : "Ovdje ćeš pronaći zadnjih 20 naslova koje otvoriš.")
                )
            } else {
                ScrollView {
                    VStack(alignment: .leading, spacing: 18) {
                        HStack {
                            Text(favorites ? "Favoriti" : "Nedavno pregledano")
                                .font(.biblosTitle)
                            Spacer()
                            if !favorites {
                                Button { confirming = true } label: {
                                    Image(systemName: "trash").frame(width: 44, height: 44)
                                }
                                .accessibilityLabel("Očisti povijest")
                            }
                        }
                        BookGrid(books: books)
                    }.padding(18)
                }
            }
        }
        .frame(maxWidth: .infinity, maxHeight: .infinity)
        .background(Color.paper.ignoresSafeArea())
        .foregroundStyle(Color.pine)
        .navigationBarTitleDisplayMode(.inline)
        .confirmationDialog("Očistiti nedavno pregledane knjige?", isPresented: $confirming, titleVisibility: .visible) {
            Button("Očisti povijest", role: .destructive) { model.clearRecent() }
            Button("Odustani", role: .cancel) {}
        }
    }
}

struct QueryField: View {
    @Binding var text: String
    let prompt: String

    var body: some View {
        HStack(spacing: 11) {
            Image(systemName: "magnifyingglass").font(.system(size: 18))
            TextField(prompt, text: $text)
                .textInputAutocapitalization(.never).autocorrectionDisabled().submitLabel(.search)
                .font(.biblosSecondary)
            if !text.isEmpty {
                Button { text = "" } label: {
                    Image(systemName: "xmark.circle.fill").foregroundStyle(.secondary)
                        .frame(width: 32, height: 42)
                }
                .accessibilityLabel("Obriši upit")
            }
        }
        .padding(.leading, 14).padding(.trailing, 7)
        .frame(minHeight: 46)
        .background(Color.pine.opacity(0.055), in: RoundedRectangle(cornerRadius: 13))
    }
}

struct RetryView: View {
    var message = "Katalog trenutačno nije dostupan."
    let retry: () -> Void
    var body: some View {
        VStack(spacing: 15) {
            Text(message).multilineTextAlignment(.center).foregroundStyle(.secondary)
            Button("Pokušaj ponovno", action: retry).buttonStyle(.bordered)
        }
        .frame(maxWidth: .infinity)
        .padding(.vertical, 36)
    }
}

struct BookGrid: View {
    let books: [Book]
    var columns = 2

    var body: some View {
        if columns == 1 {
            LazyVStack(spacing: 0) {
                ForEach(books) { book in
                    BookRow(book: book, large: true)
                    Divider()
                }
            }
        } else {
            let item = GridItem(.flexible(minimum: 0), spacing: 16, alignment: .top)
            LazyVGrid(columns: [item, item], alignment: .leading, spacing: 24) {
                ForEach(books) { book in BookCard(book: book) }
            }
        }
    }
}
