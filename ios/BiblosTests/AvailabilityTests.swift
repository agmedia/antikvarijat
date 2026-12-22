import XCTest
@testable import Biblos

final class AvailabilityTests: XCTestCase {
    private let suite = "hr.biblos.availability.tests." + UUID().uuidString

    override func tearDown() {
        UserDefaults(suiteName: suite)?.removePersistentDomain(forName: suite)
        super.tearDown()
    }

    private func book(_ id: Int, cents: Int = 1000) -> Book {
        Book(id: id, title: "Test", author: "", image: "", price: nil, oldPrice: nil, priceCents: cents)
    }

    @MainActor
    func testRepriceAndReduceQuantityAfterStockChange() async throws {
        let defaults = try XCTUnwrap(UserDefaults(suiteName: suite))
        let model = ShopModel(defaults: defaults)
        let before = book(1)
        let after = book(1, cents: 850)
        model.addToCart(before, limit: 3)
        model.setQuantity(3, for: before)
        let changed = try await model.checkCart { ids in
            XCTAssertEqual(ids, [1])
            return [1: Availability(book: after, quantity: 2)]
        }
        XCTAssertTrue(changed)
        XCTAssertEqual(model.cartCount, 2)
        XCTAssertEqual(model.cartTotalCents, 1700)
        XCTAssertEqual(ShopModel(defaults: defaults).cartTotalCents, 1700)
    }

    @MainActor
    func testSoldOutBookStaysVisibleButIsExcludedFromTotal() async throws {
        let model = ShopModel(defaults: try XCTUnwrap(UserDefaults(suiteName: suite)))
        let first = book(1), other = book(2, cents: 650)
        model.addToCart(first, limit: 1)
        model.addToCart(other, limit: 1)
        let changed = try await model.checkCart { _ in [2: Availability(book: other, quantity: 1)] }
        XCTAssertTrue(changed)
        XCTAssertEqual(model.cart.count, 2)
        XCTAssertEqual(model.cartCount(for: first), 0)
        XCTAssertEqual(model.cartTotalCents, 650)
        let restored = try await model.checkCart { _ in
            [1: Availability(book: first, quantity: 1), 2: Availability(book: other, quantity: 1)]
        }
        XCTAssertTrue(restored)
        XCTAssertEqual(model.cartTotalCents, 1650)
    }

    @MainActor
    func testChangesWhileRefreshingSurviveResponse() async throws {
        let model = ShopModel(defaults: try XCTUnwrap(UserDefaults(suiteName: suite)))
        let first = book(1), second = book(2)
        model.addToCart(first, limit: 1)
        let changed = try await model.checkCart { _ in
            model.setQuantity(0, for: first)
            model.addToCart(second, limit: 1)
            return [1: Availability(book: first, quantity: 1)]
        }
        XCTAssertFalse(changed)
        XCTAssertEqual(model.cart.map(\.id), [2])
        XCTAssertEqual(model.cartTotalCents, 1000)
    }

    @MainActor
    func testFailedRequestPreservesSavedCart() async throws {
        let defaults = try XCTUnwrap(UserDefaults(suiteName: suite))
        let model = ShopModel(defaults: defaults)
        model.addToCart(book(1), limit: 2)
        do {
            _ = try await model.checkCart { _ in throw StoreError.unavailable }
            XCTFail("Expected an unavailable catalogue")
        } catch StoreError.unavailable {
            XCTAssertEqual(ShopModel(defaults: defaults).cartTotalCents, 1000)
        }
    }

    @MainActor
    func testDetailsUpdatePricesOnPersonalShelvesWithoutChangingOrder() async throws {
        let defaults = try XCTUnwrap(UserDefaults(suiteName: suite))
        let model = ShopModel(defaults: defaults)
        model.toggle(book(1))
        model.remember(book(1))
        model.remember(book(2))
        model.refreshBook(book(1, cents: 1240))
        let restored = ShopModel(defaults: defaults)
        XCTAssertEqual(restored.recent.map(\.id), [2, 1])
        XCTAssertEqual(restored.saved.first?.priceCents, 1240)
        XCTAssertEqual(restored.recent.last?.priceCents, 1240)
    }
}
