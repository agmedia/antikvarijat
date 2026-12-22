import SwiftUI

private struct CatalogQuery: Hashable {
    let term: String
    let category: String?
    let contributor: CatalogContributor?
    let sort: CatalogSort
    let filters: CatalogFilters
}

// Keep loaded pages in the navigation stack while a reader inspects a book.
@MainActor @Observable private final class CatalogResults {
    private(set) var books: [Book] = []
    private(set) var loading = false
    private(set) var message: String?
    private(set) var hasMore = false
    private var loaded: CatalogQuery?
    private var next = 1
    private var generation = 0

    func search(_ query: CatalogQuery, refresh: Bool = false) async {
        if loaded == query && !refresh { return }
        generation += 1
        let token = generation
        next = 1
        loaded = nil
        books = []
        message = nil
        hasMore = false
        loading = false
        guard query.category != nil || query.contributor != nil || query.term.count >= 2 else { return }
        guard query.term.count <= 120 else {
            message = "Upiši najviše 120 znakova."
            return
        }
        loading = true
        if !query.term.isEmpty && !refresh {
            try? await Task.sleep(for: .milliseconds(420))
        }
        guard generation == token, !Task.isCancelled else { return }
        await load(query, token: token)
    }

    func more() async {
        guard let loaded, hasMore, !loading else { return }
        loading = true
        await load(loaded, token: generation)
    }

    private func load(_ query: CatalogQuery, token: Int) async {
        defer { if token == generation { loading = false } }
        message = nil
        do {
            let response = try await HomeClient.books(term: query.term, category: query.category,
                                                      contributor: query.contributor,
                                                      sort: query.sort, filters: query.filters, page: next)
            guard !Task.isCancelled, token == generation else { return }
            var ids = Set(books.map(\.id))
            books.append(contentsOf: response.books.filter { ids.insert($0.id).inserted })
            loaded = query
            next += 1
            hasMore = response.hasMore
        } catch {
            guard !Task.isCancelled, token == generation else { return }
            message = error as? StoreError == .tooManyRequests
                ? "Previše upita. Pokušaj ponovno za minutu."
                : "Ne mogu učitati knjige. Provjeri vezu."
        }
    }
}

struct CatalogView: View {
    let category: ShopCategory?
    let contributor: CatalogContributor?
    @Environment(ShopModel.self) private var model
    @AppStorage("biblos.catalogColumns") private var columns = 2
    @State private var results = CatalogResults()
    @State private var input = ""
    @State private var sort: CatalogSort
    @State private var filters = CatalogFilters()
    @State private var showingFilters = false
    @State private var firstFocus = true
    @FocusState private var focused: Bool

    init(category: ShopCategory? = nil, popular: Bool = false, contributor: CatalogContributor? = nil) {
        self.contributor = contributor
        self.category = category
        self._sort = State(initialValue: popular ? .popular : .newest)
    }

    private var query: CatalogQuery {
        CatalogQuery(term: input.trimmingCharacters(in: .whitespacesAndNewlines),
                     category: filters.subcategory?.path ?? category?.path,
                     contributor: contributor, sort: sort, filters: filters)
    }

    private var children: [ShopCategory] {
        guard let category else { return [] }
        return category.children ?? model.categories?.first(where: { $0.path == category.path })?.children ?? []
    }

    var body: some View {
        VStack(spacing: 0) {
            QueryField(text: $input, prompt: "Naslov, autor ili ISBN")
                .focused($focused)
                .onSubmit { focused = false }
                .padding(.horizontal, 18)
                .padding(.top, 8)
            ScrollView {
                VStack(alignment: .leading, spacing: 18) {
                    if category == nil && contributor == nil && query.term.count < 2 {
                        searchStart
                    } else {
                        filterBar
                        if !results.books.isEmpty { BookGrid(books: results.books, columns: columns) }
                        if results.loading {
                            ProgressView().frame(maxWidth: .infinity).padding(22)
                        } else if let message = results.message {
                            RetryView(message: message) {
                                Task {
                                    if results.books.isEmpty { await results.search(query, refresh: true) }
                                    else { await results.more() }
                                }
                            }
                        } else if results.books.isEmpty {
                            emptyResults
                        } else if results.hasMore {
                            Button { Task { await results.more() } } label: {
                                Label("Učitaj još", systemImage: "plus").font(.biblosAction)
                                    .frame(maxWidth: .infinity, minHeight: 45)
                                    .background(Color.pine.opacity(0.06), in: Capsule())
                            }
                        }
                    }
                }
                .padding(18)
            }
            .id(query)
            .scrollDismissesKeyboard(.immediately)
            .refreshable { await results.search(query, refresh: true) }
        }
        .foregroundStyle(Color.pine)
        .background(Color.paper.ignoresSafeArea())
        .navigationTitle(category?.title ?? contributor?.item.title ?? "Pretraživanje")
        .navigationBarTitleDisplayMode(.inline)
        .toolbar {
            ToolbarItem(placement: .topBarTrailing) { CartButton() }
        }
        .sheet(isPresented: $showingFilters) {
            CatalogFilterSheet(filters: $filters, children: children)
        }
        .task {
            if category != nil && model.categories == nil { try? await model.loadCategories() }
        }
        .task(id: query) { await results.search(query) }
        .onAppear {
            if firstFocus && category == nil && contributor == nil { focused = true }
            firstFocus = false
        }
    }

    private var filterBar: some View {
        VStack(alignment: .leading, spacing: 2) {
            ViewThatFits(in: .horizontal) {
                HStack(spacing: 14) {
                    filterButton
                    Spacer(minLength: 0)
                    sortMenu
                    columnPicker
                }
                VStack(alignment: .leading, spacing: 0) {
                    HStack {
                        filterButton
                        Spacer(minLength: 8)
                        columnPicker
                    }
                    sortMenu
                }
            }
            if filters.count > 0 { CatalogFilterTags(filters: $filters) }
        }
        .padding(.vertical, -6)
    }

    private var filterButton: some View {
        Button {
            focused = false
            showingFilters = true
        } label: {
            Label("Filtri", systemImage: filters.count == 0 ? "line.3.horizontal.decrease.circle" : "line.3.horizontal.decrease.circle.fill")
                .font(.biblosAction)
                .frame(minHeight: 44)
        }
    }

    private var sortMenu: some View {
        Menu {
            Picker("Poredaj", selection: $sort) {
                ForEach(CatalogSort.allCases, id: \.self) { option in
                    Text(option.title).tag(option)
                }
            }
        } label: {
            Label(sort.title, systemImage: "arrow.up.arrow.down")
                .font(.biblosSecondary)
                .frame(minHeight: 44)
        }
        .accessibilityLabel("Poredaj")
        .accessibilityValue(sort.title)
    }

    private var columnPicker: some View {
        HStack(spacing: 0) {
            ForEach(1...2, id: \.self) { count in
                let selected = columns == count
                Button {
                    columns = count
                } label: {
                    Image(systemName: count == 1 ? "rectangle.grid.1x2.fill" : "square.grid.2x2.fill")
                        .font(.system(size: 16, weight: .medium))
                        .foregroundStyle(selected ? Color.paper : Color.pine)
                        .frame(width: 40, height: 32)
                        .background(selected ? Color.pine : Color.clear, in: Capsule())
                        .frame(width: 44, height: 44)
                        .contentShape(Rectangle())
                }
                .accessibilityLabel(count == 1 ? "Jedna knjiga u redu" : "Dvije knjige u redu")
                .accessibilityAddTraits(selected ? .isSelected : [])
            }
        }
        .buttonStyle(.plain)
        .background { Capsule().fill(Color.pine.opacity(0.07)).frame(height: 36) }
    }

    private var emptyResults: some View {
        ContentUnavailableView {
            Label("Nema pronađenih knjiga", systemImage: "books.vertical")
        } description: {
            Text(filters.count > 0 ? "Pokušaj proširiti raspon ili ukloniti filtar." : "Pokušaj s drugim naslovom ili imenom autora.")
        } actions: {
            if filters.count > 0 {
                Button("Prikaži bez filtara") {
                    focused = false
                    filters = CatalogFilters()
                }
                .buttonStyle(.borderedProminent).tint(Color.pine)
            } else if !input.isEmpty {
                Button("Obriši upit") {
                    focused = false
                    input = ""
                }
                .buttonStyle(.bordered)
            }
        }
    }

    private var searchStart: some View {
        VStack(alignment: .leading, spacing: 15) {
            if !query.term.isEmpty { Text("Upiši barem dva znaka.").font(.biblosNote) }
            if query.term.isEmpty && !model.recent.isEmpty {
                Text("Nedavno pregledano")
                    .font(.biblosSection)
                VStack(spacing: 0) {
                    ForEach(model.recent.prefix(3)) { book in
                        BookRow(book: book)
                    }
                }
                .padding(.bottom, 8)
            }
            Text("Istraži ponudu").font(.biblosSection)
            ForEach([ShopCategory.books, .rare, .maps, .discounts]) { item in
                Button {
                    focused = false
                    model.path.append(.catalog(item))
                } label: {
                    HStack {
                        Text(item.title)
                        Spacer()
                        Image(systemName: "arrow.up.right").font(.footnote)
                    }.frame(minHeight: 40).contentShape(Rectangle())
                }
                Divider()
            }
        }
    }
}
