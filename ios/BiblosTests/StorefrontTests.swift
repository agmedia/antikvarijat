import XCTest
import UIKit
import CoreText
@testable import Biblos

final class StorefrontTests: XCTestCase {
    func testStorefrontTypefacesHaveCroatianLettersAndEuro() throws {
        for weight in ["Regular", "Medium", "DemiBold", "Bold"] {
            let font = try XCTUnwrap(UIFont(name: "AvenirNext-" + weight, size: 17))
            let supported = CTFontCopyCharacterSet(font) as CharacterSet
            XCTAssertTrue("ČĆĐŠŽčćđšž€".unicodeScalars.allSatisfy(supported.contains), weight)
        }
    }

    func testHomeTopicsKeepAllBookRootsAndTheirNavigation() {
        let child = ShopCategory(title: "Roman", path: "knjige/knjizevnost/roman")
        let fiction = ShopCategory(title: "Književnost", path: "knjige/knjizevnost", children: [child])
        let unknown = ShopCategory(title: "Nova tema", path: "knjige/nova-tema")
        let map = ShopCategory(title: "Europa", path: "zemljovidi-i-vedute/europa")
        let topics = ShopCategory.bookTopics(in: [unknown, .rare, map, .books, fiction, child])
        XCTAssertEqual(topics.map(\.path), [fiction.path, unknown.path, ShopCategory.rare.path])
        XCTAssertEqual(topics.first?.children?.first?.path, child.path)
        XCTAssertTrue(ShopCategory.bookTopics(in: [map, .maps]).isEmpty)
    }

    func testMediaPathsAreRestrictedToTheShop() {
        let expected = URL(string: "https://www.antikvarijat-biblos.hr/media/cover%201.jpg")
        XCTAssertEqual(Shop.imageURL("/media/cover%201.jpg"), expected)
        XCTAssertEqual(Shop.imageURL("http://antlaravel.test/media/cover%201.jpg"), expected)
        XCTAssertNil(Shop.imageURL("file:///media/cover.jpg"))
        XCTAssertNil(Shop.imageURL("/media/%2E%2E/knjige/roman"))
        XCTAssertNil(Shop.imageURL("https://www.antikvarijat-biblos.hr/knjige/roman"))
    }

    func testPriceFiltersUseCentsAndOmitEmptyFields() {
        let filters = CatalogFilters(minPrice: 850, maxPrice: 1200, yearFrom: 2000)
        XCTAssertEqual(filters.count, 3)
        XCTAssertEqual(filters.queryItems, [
            URLQueryItem(name: "minPrice", value: "850"),
            URLQueryItem(name: "maxPrice", value: "1200"),
            URLQueryItem(name: "yearFrom", value: "2000")
        ])
        XCTAssertTrue(CatalogFilters().queryItems.isEmpty)
    }

    func testCategorySearchIncludesSubcategoriesAndKeepsTheirFullPaths() {
        let french = ShopCategory(title: "Francuska književnost", path: "knjige/knjizevnost/francuska")
        let fiction = ShopCategory(title: "Književnost", path: "knjige/knjizevnost", children: [french])
        let roots: [ShopCategory] = [fiction, .rare]
        XCTAssertEqual(ShopCategory.matching(" ", in: roots), roots)
        XCTAssertEqual(ShopCategory.matching(" francuska ", in: roots), [french])
        XCTAssertEqual(ShopCategory.matching("KNJIŽEVNOST", in: roots), [fiction, french])
        XCTAssertTrue(ShopCategory.matching("Matematika", in: roots).isEmpty)
    }

    func testPersonalShelvesAreIndependent() async throws {
        try await MainActor.run {
            let suite = "hr.biblos.shelves.tests." + UUID().uuidString
            let defaults = try XCTUnwrap(UserDefaults(suiteName: suite))
            defer { defaults.removePersistentDomain(forName: suite) }
            let model = ShopModel(defaults: defaults)
            let book = try XCTUnwrap(Book.preview.first)
            model.remember(book)
            model.toggle(book)
            model.clearRecent()
            let restored = ShopModel(defaults: defaults)
            XCTAssertTrue(restored.recent.isEmpty)
            XCTAssertEqual(restored.saved, [book])
        }
    }
}
