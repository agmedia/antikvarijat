import XCTest
@testable import Biblos

final class CommunityTests: XCTestCase {
    private let suite = "BiblosCommunityTests." + UUID().uuidString
    private let book = Book(id: 12, title: "Pjesme", author: "Autor", image: "/media/pjesme.jpg",
                            price: nil, oldPrice: nil)
    private let posts = (1...7).map {
        BlogPost(id: $0, title: "Članak \($0)", image: nil, excerpt: "", date: nil)
    }

    override func tearDown() {
        UserDefaults(suiteName: suite)?.removePersistentDomain(forName: suite)
        super.tearDown()
    }

    private func comment(_ id: Int) -> RecentReview {
        RecentReview(book: book, review: BookReview(id: id, name: "Čitatelj", rating: 5, title: nil,
                                                  body: "Preporučujem.", verified: true, date: nil))
    }

    func testLatestCommentUsesReviewIdentityAndLinksToItsBook() throws {
        let data = Data("""
        {"items":[{
            "book":{"id":12,"title":"Pjesme","author":"Autor","image":"/media/pjesme.jpg"},
            "review":{"id":94,"name":"Čitatelj","rating":5,"body":"Preporučujem.","verified":true}
        }]}
        """.utf8)
        let payload = try JSONDecoder().decode([String: [RecentReview]].self, from: data)
        let item = try XCTUnwrap(payload["items"]?.first)
        XCTAssertEqual(item.id, 94)
        XCTAssertEqual(item.book, book)
        XCTAssertEqual(ShopRoute.reviewedBook(item.book, item.id), .reviewedBook(book, 94))
    }

    @MainActor
    func testAllReviewsDeduplicatesByReviewRatherThanBookAndStopsAfterLastPage() async throws {
        var pages: [Int] = []
        let model = AllReviewsModel { page in
            pages.append(page)
            let ids = page == 1 ? Array(1...15) : [15, 16, 16, 17]
            return AllReviewsPage(items: ids.map(self.comment), hasMore: page == 1)
        }
        await model.loadNext()
        XCTAssertTrue(model.hasMore)
        await model.loadNext()
        await model.loadNext()
        XCTAssertEqual(pages, [1, 2])
        XCTAssertEqual(model.items.map(\.id), Array(1...17))
        XCTAssertFalse(model.hasMore)
        XCTAssertFalse(model.loading)
        XCTAssertFalse(model.failed)
    }

    @MainActor
    func testAllReviewsRetriesTheSamePageAndOnlyReplacesItemsOnSuccessfulRefresh() async {
        var pages: [Int] = []
        let model = AllReviewsModel { page in
            pages.append(page)
            switch pages.count {
            case 1: return AllReviewsPage(items: [self.comment(1)], hasMore: true)
            case 3: return AllReviewsPage(items: [self.comment(2)], hasMore: false)
            case 5: return AllReviewsPage(items: [self.comment(3), self.comment(1)], hasMore: false)
            default: throw StoreError.unavailable
            }
        }
        await model.loadNext()
        await model.loadNext()
        XCTAssertTrue(model.failed)
        XCTAssertEqual(model.items.map(\.id), [1])
        await model.loadNext()
        XCTAssertFalse(model.failed)
        XCTAssertEqual(model.items.map(\.id), [1, 2])
        await model.refresh()
        XCTAssertTrue(model.failed)
        XCTAssertEqual(model.items.map(\.id), [1, 2])
        await model.loadNext()
        XCTAssertFalse(model.failed)
        XCTAssertEqual(model.items.map(\.id), [3, 1])
        XCTAssertEqual(pages, [1, 2, 2, 1, 1])
    }

    @MainActor
    func testAllReviewsIgnoresDuplicateLoadsAndStaleResultsAfterRefresh() async {
        var pages: [Int] = []
        weak var active: AllReviewsModel?
        let model = AllReviewsModel { page in
            pages.append(page)
            if pages.count == 1 {
                await active?.loadNext()
                await active?.refresh()
                return AllReviewsPage(items: [self.comment(1)], hasMore: true)
            }
            return AllReviewsPage(items: [self.comment(2)], hasMore: false)
        }
        active = model
        await model.loadNext()
        XCTAssertEqual(pages, [1, 1])
        XCTAssertEqual(model.items.map(\.id), [2])
        XCTAssertFalse(model.hasMore)
        XCTAssertFalse(model.loading)
    }

    @MainActor
    func testAllReviewsCancelledResponseDoesNotChangeItemsOrAdvancePage() async {
        var pages: [Int] = []
        let model = AllReviewsModel { page in
            pages.append(page)
            if pages.count == 1 { withUnsafeCurrentTask { $0?.cancel() } }
            return AllReviewsPage(items: [self.comment(pages.count)], hasMore: false)
        }
        await Task { @MainActor in await model.loadNext() }.value
        XCTAssertTrue(model.items.isEmpty)
        XCTAssertFalse(model.loading)
        XCTAssertFalse(model.failed)
        await model.loadNext()
        XCTAssertEqual(pages, [1, 1])
        XCTAssertEqual(model.items.map(\.id), [2])
    }

    @MainActor
    func testSectionsFailIndependentlyAndRefreshDropsUnavailableComments() async throws {
        let model = ShopModel(defaults: try XCTUnwrap(UserDefaults(suiteName: suite)))
        let feed = HomeFeed(newest: [book], featured: [])
        await model.reload(fetch: { feed }, blog: { _ in throw StoreError.unavailable },
                           reviews: { [self.comment(1)] })
        XCTAssertEqual(model.homeComments.map(\.id), [1])
        XCTAssertTrue(model.homePosts.isEmpty)
        XCTAssertEqual(model.feed?.newest, [book])
        XCTAssertFalse(model.offline)

        await model.reload(fetch: { feed }, blog: { page in
            XCTAssertEqual(page, 1)
            return BlogPage(posts: self.posts, hasMore: true)
        }, reviews: { throw StoreError.unavailable })
        XCTAssertTrue(model.homeComments.isEmpty)
        XCTAssertEqual(model.homePosts, Array(posts.prefix(5)))
        XCTAssertFalse(model.offline)

        await model.reload(fetch: { throw StoreError.unavailable },
                           blog: { _ in BlogPage(posts: [], hasMore: false) },
                           reviews: { [self.comment(2)] })
        XCTAssertTrue(model.offline)
        XCTAssertTrue(model.homePosts.isEmpty)
        XCTAssertEqual(model.homeComments.map(\.id), [2])
    }

    @MainActor
    func testARefreshThatFinishesLateCannotRestoreOldComments() async throws {
        let model = ShopModel(defaults: try XCTUnwrap(UserDefaults(suiteName: suite)))
        let feed = HomeFeed(newest: [book], featured: [])
        let page = BlogPage(posts: posts, hasMore: true)

        await model.reload(fetch: { feed }, blog: { _ in page }, reviews: {
            await model.reload(fetch: { feed }, blog: { _ in page }, reviews: { [] })
            return [self.comment(1)]
        })

        XCTAssertTrue(model.homeComments.isEmpty)
        XCTAssertEqual(model.homePosts, Array(posts.prefix(5)))
        XCTAssertFalse(model.offline)
    }

    @MainActor
    func testCancelledLoadLeavesHomeAvailableForRetry() async throws {
        let model = ShopModel(defaults: try XCTUnwrap(UserDefaults(suiteName: suite)))
        let feed = HomeFeed(newest: [book], featured: [])
        let task = Task { @MainActor in
            await model.reload(fetch: { feed }, blog: { _ in throw CancellationError() },
                               reviews: { [self.comment(1)] })
        }
        task.cancel()
        await task.value
        XCTAssertNil(model.feed)
        XCTAssertTrue(model.homeComments.isEmpty)
        XCTAssertFalse(model.offline)

        await model.reload(fetch: { feed }, blog: { _ in BlogPage(posts: [], hasMore: false) },
                           reviews: { [self.comment(2)] })
        XCTAssertEqual(model.homeComments.map(\.id), [2])
        XCTAssertEqual(model.feed?.newest, [book])
    }
}
