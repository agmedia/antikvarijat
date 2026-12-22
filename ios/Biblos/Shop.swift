import SwiftUI

struct Book: Codable, Identifiable, Hashable {
    let id: Int
    let title: String
    let author: String
    let image: String
    let price: String?
    let oldPrice: String?
    var priceCents: Int?
    var displayPrice: String? { priceCents.map(Shop.euros) ?? price }
    var displayOldPrice: String? {
        guard let oldPrice, oldPrice.hasPrefix("€") else { return oldPrice }
        return oldPrice.dropFirst().trimmingCharacters(in: .whitespaces) + " €"
    }
}

struct ShopCategory: Decodable, Hashable, Identifiable {
    let title: String
    let path: String
    var children: [ShopCategory]?
    var id: String { path }

    static let books = ShopCategory(title: "Sve knjige", path: "knjige")
    static let maps = ShopCategory(title: "Zemljovidi i vedute", path: "zemljovidi-i-vedute")
    static let rare = ShopCategory(title: "Hrvatska RARA", path: "knjige/hrvatska-rara")
    static let discounts = ShopCategory(title: "Sniženja", path: "snizenja")

    static func matching(_ term: String, in roots: [ShopCategory]) -> [ShopCategory] {
        let query = term.trimmingCharacters(in: .whitespacesAndNewlines)
        guard !query.isEmpty else { return roots }
        return roots.flatMap { [$0] + ($0.children ?? []) }
            .filter { $0.title.localizedStandardContains(query) }
    }
}

enum ContributorKind: String, Hashable, CaseIterable {
    case authors, publishers
    var title: String { self == .authors ? "Autori" : "Nakladnici" }
    var symbol: String { self == .authors ? "person.2" : "building.columns" }
    var parameter: String { self == .authors ? "authorId" : "publisherId" }
}

struct Contributor: Identifiable, Decodable, Hashable {
    let id: Int
    let title: String
}

struct ContributorPage: Decodable {
    let items: [Contributor]
    let hasMore: Bool
}

struct CatalogContributor: Hashable {
    let kind: ContributorKind
    let item: Contributor
}

struct HomeFeed: Decodable {
    let newest: [Book]
    let featured: [Book]
}

struct CatalogPage: Decodable {
    let books: [Book]
    let hasMore: Bool
}

struct BookSpec: Decodable {
    let label: String
    let value: String
}

struct BookDetail: Decodable {
    let authorId: Int?
    let publisherId: Int?
    let book: Book
    let description: String
    let content: [BookContentBlock]?
    let linkedBooks: [Book]?
    let moreByAuthor: [Book]?
    let specs: [BookSpec]
    let images: [String]
    let quantity: Int
}

struct BookContentBlock: Decodable {
    let type: String
    let text: String?
    let rows: [[String]]?
    let hasHeader: Bool?
}

struct ReviewPage: Decodable {
    let count: Int
    let average: Double
    let distribution: [Int]
    let reviews: [BookReview]
    let hasMore: Bool
    let canSubmit: Bool
}

struct BookReview: Decodable, Identifiable {
    let id: Int
    let name: String
    let rating: Int
    let title: String?
    let body: String
    let verified: Bool
    let date: String?
}

struct RecentReview: Decodable, Identifiable {
    let book: Book
    let review: BookReview
    var id: Int { review.id }
}

struct AllReviewsPage: Decodable {
    let items: [RecentReview]
    let hasMore: Bool
}

@MainActor @Observable
final class AllReviewsModel {
    private(set) var items: [RecentReview] = []
    private(set) var hasMore = true
    private(set) var loading = false
    private(set) var failed = false

    private let fetch: @MainActor (Int) async throws -> AllReviewsPage
    private var nextPage = 1
    private var generation = 0
    private var seen = Set<Int>()

    init(fetch: @escaping @MainActor (Int) async throws -> AllReviewsPage = HomeClient.allReviews(page:)) {
        self.fetch = fetch
    }

    func loadNext() async {
        guard !loading, hasMore || nextPage == 1 else { return }
        await load(page: nextPage)
    }

    func refresh() async {
        await load(page: 1)
    }

    private func load(page: Int) async {
        guard !Task.isCancelled else { return }
        generation += 1
        let token = generation
        loading = true
        failed = false
        defer { if token == generation { loading = false } }
        do {
            let result = try await fetch(page)
            guard token == generation, !Task.isCancelled else { return }
            // Replace the visible list only after a successful refresh.
            if page == 1 {
                items.removeAll()
                seen.removeAll()
            }
            items.append(contentsOf: result.items.filter { seen.insert($0.id).inserted })
            nextPage = page + 1
            hasMore = result.hasMore
        } catch {
            guard token == generation, !Task.isCancelled, !(error is CancellationError),
                  (error as? URLError)?.code != .cancelled else { return }
            nextPage = page
            failed = true
        }
    }
}

struct ReviewDraft: Encodable {
    var reviewer_name = ""
    var reviewer_email = ""
    var rating = 0
    var title = ""
    var body = ""
    var code: String?
}

struct ReviewReceipt: Decodable {
    let status: String
}

struct ReviewValidationError: Error {
    let message: String
}

struct Availability: Decodable {
    let book: Book
    let quantity: Int
}

struct BlogPost: Decodable, Identifiable, Hashable {
    let id: Int
    let title: String
    let image: String?
    let excerpt: String
    let date: String?
}

struct BlogPage: Decodable {
    let posts: [BlogPost]
    let hasMore: Bool
}

struct Information: Decodable {
    struct SectionText: Decodable {
        let heading: String
        let text: String
    }
    let title: String
    let sections: [SectionText]
}

enum Shop {
    static func euros(_ cents: Int) -> String {
        (Decimal(cents) / 100).formatted(.currency(code: "EUR").locale(Locale(identifier: "hr_HR")))
    }

    static func imageURL(_ value: String) -> URL? {
        guard let source = URLComponents(string: value),
              source.scheme == nil || ["https", "http"].contains(source.scheme?.lowercased() ?? ""),
              source.user == nil, source.password == nil,
              source.path.hasPrefix("/media/"),
              !source.path.split(separator: "/").contains(".."),
              source.host == nil || ["antlaravel.test", "www.antikvarijat-biblos.hr", "antikvarijat-biblos.hr"].contains(source.host)
        else { return nil }
        var target = URLComponents()
        target.scheme = "https"
        target.host = "www.antikvarijat-biblos.hr"
        target.percentEncodedPath = source.percentEncodedPath
        return target.url
    }
}

enum SectionTab: String, CaseIterable {
    case home = "Početna", categories = "Kategorije", saved = "Favoriti", account = "Moj Biblos"
}

enum ShopRoute: Hashable {
    case search
    case contributors(ContributorKind)
    case contributorBooks(ContributorKind, Contributor)
    case catalog(ShopCategory, popular: Bool = false)
    case detail(Book)
    case reviewedBook(Book, Int)
    case allReviews
    case information(String, String)
    case blog
    case post(BlogPost)
    case visit
    case recent
    case favorites
}

enum ShopPage: String, Identifiable {
    case cart
    var id: String { rawValue }
}

struct CartLine: Codable, Identifiable {
    let book: Book
    var quantity: Int
    let limit: Int
    var id: Int { book.id }
}

@Observable @MainActor
final class ShopModel {
    var tab = SectionTab.home
    private(set) var homeID = UUID()
    var page: ShopPage?
    var path: [ShopRoute] = []
    private(set) var feed: HomeFeed?
    private(set) var homePosts: [BlogPost] = []
    private(set) var homeComments: [RecentReview] = []
    private(set) var offline = false
    private(set) var saved: [Book]
    private(set) var cart: [CartLine]
    private(set) var recent: [Book]
    private(set) var categories: [ShopCategory]?
    private var refreshID = UUID()
    private let defaults: UserDefaults

    private enum Key {
        static let favorites = "biblos.savedBooks"
        static let cart = "biblos.cart"
        static let recent = "biblos.recent"
    }

    init(defaults: UserDefaults = .standard) {
        self.defaults = defaults
        func read<T: Decodable>(_ key: String) -> [T] {
            guard let data = defaults.data(forKey: key) else { return [] }
            return (try? JSONDecoder().decode([T].self, from: data)) ?? []
        }
        saved = read(Key.favorites)
        cart = read(Key.cart)
        recent = read(Key.recent)
    }

    func goHome() {
        page = nil
        path.removeAll()
        tab = .home
        homeID = UUID()
    }

    private func persist<T: Encodable>(_ items: [T], key: String) {
        if let data = try? JSONEncoder().encode(items) {
            defaults.set(data, forKey: key)
        }
    }

    func reload(
        fetch: @MainActor () async throws -> HomeFeed = HomeClient.fetch,
        blog: @MainActor (Int) async throws -> BlogPage = HomeClient.blog(page:),
        reviews: @MainActor () async throws -> [RecentReview] = HomeClient.latestReviews
    ) async {
        guard !Task.isCancelled else { return }
        let id = UUID()
        refreshID = id
        // Each section appears independently, and only the latest refresh can update it.
        async let posts: Void = loadHomePosts(id: id, fetch: blog)
        async let comments: Void = loadHomeComments(id: id, fetch: reviews)
        do {
            let result = try await fetch()
            guard !Task.isCancelled, id == refreshID else { return }
            feed = result
            offline = false
            updateSaved(with: result.newest + result.featured)
        } catch {
            if !Task.isCancelled, id == refreshID { offline = true }
        }
        _ = await (posts, comments)
    }

    private func loadHomePosts(id: UUID, fetch: @MainActor (Int) async throws -> BlogPage) async {
        let page = try? await fetch(1)
        guard !Task.isCancelled, id == refreshID else { return }
        homePosts = Array((page?.posts ?? []).prefix(5))
    }

    private func loadHomeComments(id: UUID, fetch: @MainActor () async throws -> [RecentReview]) async {
        let comments = try? await fetch()
        guard !Task.isCancelled, id == refreshID else { return }
        homeComments = comments ?? []
    }

    func loadCategories() async throws {
        let result = try await HomeClient.categories()
        try Task.checkCancellation()
        categories = result
    }

    func toggle(_ book: Book) {
        if let index = saved.firstIndex(where: { $0.id == book.id }) {
            saved.remove(at: index)
        } else {
            saved.insert(book, at: 0)
        }
        persist(saved, key: Key.favorites)
    }

    private func updateSaved(with books: [Book]) {
        guard !saved.isEmpty else { return }
        let current = Dictionary(books.map { ($0.id, $0) }, uniquingKeysWith: { first, _ in first })
        let refreshed = saved.map { current[$0.id] ?? $0 }
        if saved != refreshed {
            saved = refreshed
            persist(saved, key: Key.favorites)
        }
    }

    func refreshBook(_ book: Book) {
        updateSaved(with: [book])
        if let index = recent.firstIndex(where: { $0.id == book.id }), recent[index] != book {
            recent[index] = book
            persist(recent, key: Key.recent)
        }
    }

    func remember(_ book: Book) {
        recent.removeAll { $0.id == book.id }
        recent.insert(book, at: 0)
        recent = Array(recent.prefix(20))
        persist(recent, key: Key.recent)
    }

    func recentBooks(excluding id: Int? = nil, limit: Int = 8) -> [Book] {
        Array(recent.lazy.filter { $0.id != id }.prefix(max(0, limit)))
    }

    func clearRecent() {
        recent = []
        defaults.removeObject(forKey: Key.recent)
    }

    var cartTotalCents: Int {
        cart.filter { $0.limit > 0 }.reduce(0) { $0 + ($1.book.priceCents ?? 0) * $1.quantity }
    }

    var cartCount: Int { cart.reduce(0) { $0 + $1.quantity } }

    func cartCount(for book: Book) -> Int {
        cart.first(where: { $0.id == book.id && $0.limit > 0 })?.quantity ?? 0
    }

    func addToCart(_ book: Book, limit: Int) {
        guard limit > 0, let price = book.priceCents, price > 0 else { return }
        let line = CartLine(book: book, quantity: min(cartCount(for: book) + 1, limit), limit: limit)
        if let index = cart.firstIndex(where: { $0.id == book.id }) {
            cart[index] = line
        } else {
            cart.append(line)
        }
        persist(cart, key: Key.cart)
    }

    func setQuantity(_ quantity: Int, for book: Book) {
        guard let index = cart.firstIndex(where: { $0.id == book.id }) else { return }
        if quantity <= 0 {
            cart.remove(at: index)
        } else if cart[index].limit > 0 {
            cart[index].quantity = min(quantity, cart[index].limit)
        }
        persist(cart, key: Key.cart)
    }

    // Keep unavailable titles visible and exclude them from the subtotal.
    // Reconcile against the current cart so a line removed during the request stays removed.
    func checkCart(fetch: @MainActor ([Int]) async throws -> [Int: Availability] = HomeClient.availability(ids:)) async throws -> Bool {
        let ids = cart.map(\.id)
        guard !ids.isEmpty else { return false }
        let available = try await fetch(ids)
        try Task.checkCancellation()
        let requested = Set(ids)
        var changed = false
        cart = cart.map { line in
            guard requested.contains(line.id) else { return line }
            guard let item = available[line.id], item.quantity > 0, (item.book.priceCents ?? 0) > 0 else {
                if line.limit != 0 { changed = true }
                return CartLine(book: line.book, quantity: line.quantity, limit: 0)
            }
            if line.book.priceCents != item.book.priceCents || line.quantity > item.quantity || line.limit == 0 {
                changed = true
            }
            return CartLine(book: item.book, quantity: min(line.quantity, item.quantity), limit: item.quantity)
        }
        persist(cart, key: Key.cart)
        return changed
    }
}
