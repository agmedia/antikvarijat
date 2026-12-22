import XCTest
@testable import Biblos

final class EditionTests: XCTestCase {
    func testEditionHighlightsUseAvailableFieldsAndPreservePageRanges() {
        let facts = BookSpec.highlights(in: [
            BookSpec(label: "ISBN", value: "123"),
            BookSpec(label: "Broj stranica", value: "224"),
            BookSpec(label: "Uvez", value: "-"),
            BookSpec(label: "Godina izdanja", value: "1925")
        ])
        XCTAssertEqual(facts.map(\.shortValue), ["1925", "224 str."])
        XCTAssertEqual(BookSpec(label: "Broj stranica", value: "III + 120 str.").shortValue, "III + 120 str.")
        XCTAssertTrue(BookSpec.highlights(in: []).isEmpty)
    }

    func testDescriptionPicturesAndRelatedBooks() throws {
        let data = Data(#"""
        {
          "book":{"id":12,"title":"Glavna knjiga","author":"Autor","image":"/media/a.jpg"},
          "description":"Prvi odlomak","authorId":1,"publisherId":2,"specs":[],
          "quantity":1,"images":["/media/a.jpg","/media/b.jpg"],
          "content":[{"type":"paragraph","text":"Prvi odlomak"},
                     {"type":"table","hasHeader":true,"rows":[["Izdanje","Godina"],["Prvo","2020"]]}],
          "linkedBooks":[{"id":21,"title":"Knjiga iz opisa","author":"","image":"/media/c.jpg"}],
          "moreByAuthor":[{"id":31,"title":"Druga knjiga","author":"Autor","image":"/media/d.jpg"}]
        }
        """#.utf8)
        let detail = try JSONDecoder().decode(BookDetail.self, from: data)
        XCTAssertEqual(detail.images.count, 2)
        XCTAssertEqual(detail.content?.first?.text, "Prvi odlomak")
        XCTAssertEqual(detail.content?.last?.rows?.last, ["Prvo", "2020"])
        XCTAssertTrue(detail.content?.last?.hasHeader == true)
        XCTAssertEqual(detail.linkedBooks?.first?.id, 21)
        XCTAssertEqual(detail.moreByAuthor?.first?.id, 31)
    }

    @MainActor
    func testRecentShelfExcludesCurrentBookAndPreservesHistory() async throws {
        let suite = "hr.biblos.editions.tests." + UUID().uuidString
        let defaults = try XCTUnwrap(UserDefaults(suiteName: suite))
        defer { defaults.removePersistentDomain(forName: suite) }
        let model = ShopModel(defaults: defaults)
        for book in Book.preview { model.remember(book) }
        let current = try XCTUnwrap(model.recent.first)
        let shelf = model.recentBooks(excluding: current.id, limit: 3)
        XCTAssertEqual(shelf, Array(Book.preview.reversed().dropFirst().prefix(3)))
        XCTAssertEqual(model.recent.first, current)
        XCTAssertEqual(model.recent.count, Book.preview.count)
    }

    func testReviewPayloadAndModerationResponse() throws {
        let page = try JSONDecoder().decode(ReviewPage.self, from: Data(#"""
        {"count":1,"average":5,"distribution":[1,0,0,0,0],"hasMore":false,"canSubmit":true,
         "reviews":[{"id":1,"name":"Čitatelj","rating":5,"title":null,"body":"Sve u redu.","verified":true,"date":"20.12.2026."}]}
        """#.utf8))
        XCTAssertEqual(page.reviews.first?.verified, true)
        XCTAssertEqual(page.average, 5)
        var draft = ReviewDraft()
        draft.rating = 4
        draft.body = "Moj komentar"
        let data = try JSONEncoder().encode(draft)
        let fields = try XCTUnwrap(JSONSerialization.jsonObject(with: data) as? [String: Any])
        XCTAssertNil(fields["code"])
        XCTAssertNil(fields["status"])
        XCTAssertNil(fields["is_verified_purchase"])
        XCTAssertEqual(fields["rating"] as? Int, 4)
    }
}
