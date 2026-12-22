import Foundation

enum StoreError: Error {
    case notFound, tooManyRequests, unavailable
}

// The mobile API never navigates to the storefront or forwards requests on a redirect.
enum HomeClient {
    #if DEBUG && targetEnvironment(simulator)
    private static let base = URL(string: "http://127.0.0.1:60/api/mobile/")!
    #else
    private static let base = URL(string: "https://www.antikvarijat-biblos.hr/api/mobile/")!
    #endif

    static func fetch() async throws -> HomeFeed { try await get("home") }

    static func detail(id: Int) async throws -> BookDetail {
        try await get("books/\(id)")
    }

    static func reviews(bookID: Int, page: Int) async throws -> ReviewPage {
        try await get("books/\(bookID)/reviews", query: [.init(name: "page", value: String(page))])
    }

    static func latestReviews() async throws -> [RecentReview] {
        struct Response: Decodable { let items: [RecentReview] }
        let response: Response = try await get("reviews/latest")
        return response.items
    }

    static func allReviews(page: Int) async throws -> AllReviewsPage {
        try await get("reviews", query: [.init(name: "page", value: String(page))])
    }

    static func submitReview(bookID: Int, review: ReviewDraft) async throws -> ReviewReceipt {
        var request = makeRequest(base.appending(path: "books/\(bookID)/reviews"))
        request.httpMethod = "POST"
        request.setValue("application/json", forHTTPHeaderField: "Content-Type")
        request.httpBody = try JSONEncoder().encode(review)
        // Never repeat a submission or an e-mail code request automatically.
        let (data, status) = try await send(request)
        switch status {
        case 201, 202:
            let result = try JSONDecoder().decode(ReviewReceipt.self, from: data)
            guard (status == 201 && result.status == "pending") ||
                  (status == 202 && result.status == "code_required") else { throw StoreError.unavailable }
            return result
        case 422:
            struct Fields: Decodable { let errors: [String: [String]] }
            let errors = try JSONDecoder().decode(Fields.self, from: data).errors
            let order = ["code", "reviewer_name", "reviewer_email", "rating", "title", "body"]
            throw ReviewValidationError(message: order.compactMap { errors[$0]?.first }.first
                                        ?? "Provjeri podatke i pokušaj ponovno.")
        default: throw StoreError.unavailable
        }
    }

    static func categories() async throws -> [ShopCategory] {
        struct Response: Decodable { let categories: [ShopCategory] }
        let response: Response = try await get("categories")
        return response.categories
    }

    static func contributors(kind: ContributorKind, term: String, page: Int) async throws -> ContributorPage {
        var query = [URLQueryItem(name: "kind", value: kind.rawValue),
                     URLQueryItem(name: "page", value: String(page))]
        if !term.isEmpty { query.append(.init(name: "q", value: term)) }
        return try await get("contributors", query: query)
    }

    static func books(term: String, category: String?, contributor: CatalogContributor?,
                      sort: CatalogSort, filters: CatalogFilters, page: Int) async throws -> CatalogPage {
        var query = [
            URLQueryItem(name: "page", value: String(page)),
            URLQueryItem(name: "sort", value: sort.rawValue)
        ]
        query += filters.queryItems
        if let contributor {
            query.append(.init(name: contributor.kind.parameter, value: String(contributor.item.id)))
        }
        if !term.isEmpty { query.append(.init(name: "q", value: term)) }
        if let category { query.append(.init(name: "category", value: category)) }
        return try await get("books", query: query)
    }

    static func information(slug: String) async throws -> Information {
        try await get("information/\(slug)")
    }

    static func availability(ids: [Int]) async throws -> [Int: Availability] {
        struct Response: Decodable { let items: [Availability] }
        var result: [Int: Availability] = [:]
        for offset in stride(from: 0, to: ids.count, by: 60) {
            let batch = ids.dropFirst(offset).prefix(60).map(String.init).joined(separator: ",")
            let response: Response = try await get("availability", query: [.init(name: "ids", value: batch)])
            for item in response.items { result[item.book.id] = item }
        }
        return result
    }

    static func blog(page: Int) async throws -> BlogPage {
        try await get("blog", query: [.init(name: "page", value: String(page))])
    }

    static func post(id: Int) async throws -> Information {
        try await get("blog/\(id)")
    }

    private static let session: URLSession = {
        let configuration = URLSessionConfiguration.ephemeral
        configuration.httpShouldSetCookies = false
        configuration.timeoutIntervalForRequest = 12
        return URLSession(configuration: configuration, delegate: NoRedirect(), delegateQueue: nil)
    }()

    private static func get<T: Decodable>(_ path: String, query: [URLQueryItem] = []) async throws -> T {
        var components = URLComponents(url: base.appending(path: path), resolvingAgainstBaseURL: false)!
        if !query.isEmpty {
            components.queryItems = query
            components.percentEncodedQuery = components.percentEncodedQuery?.replacingOccurrences(of: "+", with: "%2B")
        }
        guard let endpoint = components.url else { throw URLError(.badURL) }
        let request = makeRequest(endpoint)
        #if DEBUG && targetEnvironment(simulator)
        do {
            return try await load(request)
        } catch {
            // A cold simulator or Herd can take a moment to finish starting.
            if let error = error as? StoreError, error != .unavailable { throw error }
            try Task.checkCancellation()
            try await Task.sleep(for: .milliseconds(350))
        }
        #endif
        return try await load(request)
    }

    private static func makeRequest(_ url: URL) -> URLRequest {
        var request = URLRequest(url: url)
        request.setValue("application/json", forHTTPHeaderField: "Accept")
        #if DEBUG && targetEnvironment(simulator)
        request.setValue("antlaravel.test", forHTTPHeaderField: "Host")
        #endif
        return request
    }

    private static func send(_ request: URLRequest) async throws -> (Data, Int) {
        let (data, response) = try await session.data(for: request)
        guard let http = response as? HTTPURLResponse, http.url == request.url else {
            throw StoreError.unavailable
        }
        if http.statusCode == 404 { throw StoreError.notFound }
        if http.statusCode == 429 { throw StoreError.tooManyRequests }
        return (data, http.statusCode)
    }

    private static func load<T: Decodable>(_ request: URLRequest) async throws -> T {
        let (data, status) = try await send(request)
        guard status == 200 else { throw StoreError.unavailable }
        return try JSONDecoder().decode(T.self, from: data)
    }

    private final class NoRedirect: NSObject, URLSessionTaskDelegate {
        func urlSession(_ session: URLSession, task: URLSessionTask,
                        willPerformHTTPRedirection response: HTTPURLResponse,
                        newRequest request: URLRequest) async -> URLRequest? {
            nil
        }
    }
}
