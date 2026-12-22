import XCTest
@testable import Biblos

final class ShopModelTests: XCTestCase {
    private func book(_ id: Int, cents: Int? = 375) -> Book {
        Book(id: id, title: "Knjiga \(id)", author: "Autor", image: "/media/\(id).jpg",
             price: nil, oldPrice: nil, priceCents: cents)
    }

    @MainActor
    private func withShop(_ test: (ShopModel, UserDefaults) -> Void) throws {
        let suite = "BiblosTests.\(UUID().uuidString)"
        let defaults = try XCTUnwrap(UserDefaults(suiteName: suite))
        defer { defaults.removePersistentDomain(forName: suite) }
        test(ShopModel(defaults: defaults), defaults)
    }

    @MainActor
    func testGoHomeFromCategoryDetailClosesCartAndPreservesBooks() async throws {
        try withShop { model, _ in
            let item = book(1)
            let previousHome = model.homeID
            model.tab = .categories
            model.path = [.catalog(.rare), .detail(item)]
            model.remember(item)
            model.addToCart(item, limit: 1)
            model.page = .cart

            model.goHome()

            XCTAssertEqual(model.tab, .home)
            XCTAssertTrue(model.path.isEmpty)
            XCTAssertNil(model.page)
            XCTAssertNotEqual(model.homeID, previousHome)
            XCTAssertEqual(model.cartCount(for: item), 1)
            XCTAssertEqual(model.recent, [item])
        }
    }

    @MainActor
    func testTappingHomeAgainResetsItsScrollIdentity() async throws {
        try withShop { model, _ in
            XCTAssertEqual(model.tab, .home)
            let initial = model.homeID
            model.goHome()
            let firstTap = model.homeID
            model.goHome()
            XCTAssertNotEqual(firstTap, initial)
            XCTAssertNotEqual(model.homeID, firstTap)
            XCTAssertEqual(model.tab, .home)
        }
    }

    @MainActor
    func testUnavailableAndUnpricedBooksAreNotAdded() async throws {
        try withShop { model, _ in
            model.addToCart(book(1), limit: 0)
            model.addToCart(book(2), limit: -1)
            model.addToCart(book(3, cents: nil), limit: 2)
            model.addToCart(book(4, cents: 0), limit: 2)
            model.addToCart(book(5, cents: -5), limit: 2)
            XCTAssertTrue(model.cart.isEmpty)
            XCTAssertEqual(model.cartTotalCents, 0)
        }
    }

    @MainActor
    func testLimitsTotalAndRemovalSurviveReload() async throws {
        try withShop { model, defaults in
            let first = book(1, cents: 199)
            let second = book(2, cents: 1105)
            for _ in 0..<3 { model.addToCart(first, limit: 2) }
            model.addToCart(second, limit: 1)
            model.setQuantity(5, for: second)
            XCTAssertEqual(model.cart.count, 2)
            XCTAssertEqual(model.cartCount(for: first), 2)
            XCTAssertEqual(model.cartCount(for: second), 1)
            XCTAssertEqual(model.cartCount, 3)
            XCTAssertEqual(model.cartTotalCents, 1503)

            let restored = ShopModel(defaults: defaults)
            XCTAssertEqual(restored.cartTotalCents, 1503)
            restored.setQuantity(1, for: first)
            XCTAssertEqual(restored.cartTotalCents, 1304)
            restored.setQuantity(0, for: second)
            let remaining = ShopModel(defaults: defaults)
            XCTAssertEqual(remaining.cart.map(\.book), [first])
            XCTAssertEqual(remaining.cartTotalCents, 199)
            remaining.setQuantity(-1, for: first)
            XCTAssertTrue(ShopModel(defaults: defaults).cart.isEmpty)
        }
    }

    @MainActor
    func testFavoritesPersistAndToggleByBookID() async throws {
        try withShop { model, defaults in
            model.toggle(book(1))
            model.toggle(book(2))
            let restored = ShopModel(defaults: defaults)
            XCTAssertEqual(restored.saved, [book(2), book(1)])
            restored.toggle(book(1, cents: 100))
            XCTAssertEqual(ShopModel(defaults: defaults).saved, [book(2)])
        }
    }

    @MainActor
    func testRecentIsUniqueCappedAndClearable() async throws {
        try withShop { model, defaults in
            for id in 1...22 { model.remember(book(id)) }
            XCTAssertEqual(model.recent.map(\.id), Array((3...22).reversed()))
            model.remember(book(8, cents: 350))
            let restored = ShopModel(defaults: defaults)
            XCTAssertEqual(restored.recent.first, book(8, cents: 350))
            XCTAssertEqual(restored.recent.count, 20)
            XCTAssertEqual(Set(restored.recent.map(\.id)).count, 20)
            restored.clearRecent()
            XCTAssertTrue(ShopModel(defaults: defaults).recent.isEmpty)
        }
    }

    func testImageURLsRequireTrustedHostAndMediaPath() {
        let expected = "https://www.antikvarijat-biblos.hr/media/cover.jpg"
        for source in ["/media/cover.jpg", "http://antlaravel.test/media/cover.jpg",
                       "https://antikvarijat-biblos.hr/media/cover.jpg?size=400", expected] {
            XCTAssertEqual(Shop.imageURL(source)?.absoluteString, expected)
        }
        for source in ["https://example.com/media/cover.jpg", "//example.com/media/x",
                       "https://www.antikvarijat-biblos.hr.example.com/media/x",
                       "https://www.antikvarijat-biblos.hr/kontakt", "/media-old/cover.jpg"] {
            XCTAssertNil(Shop.imageURL(source), source)
        }
    }

    func testHomeFeedDecodesBooksWithAndWithoutPrices() throws {
        let data = Data("""
        {
          "newest": [{"id":1,"title":"Pjesme","author":"A","image":"/media/a.jpg",
                      "price":"1,99 €","oldPrice":"2,50 €","priceCents":199}],
          "featured": [{"id":2,"title":"Priče","author":"","image":"/media/b.jpg"}]
        }
        """.utf8)
        let feed = try JSONDecoder().decode(HomeFeed.self, from: data)
        XCTAssertEqual(feed.newest.first?.priceCents, 199)
        XCTAssertEqual(feed.newest.first?.oldPrice, "2,50 €")
        XCTAssertEqual(feed.featured.first?.title, "Priče")
        XCTAssertNil(feed.featured.first?.priceCents)
        XCTAssertNil(feed.featured.first?.price)
        let encoded = try JSONEncoder().encode(feed.newest)
        XCTAssertEqual(try JSONDecoder().decode([Book].self, from: encoded), feed.newest)
    }
}
