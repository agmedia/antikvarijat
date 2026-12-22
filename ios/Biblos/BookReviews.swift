import SwiftUI

@Observable @MainActor
final class BookReviewsModel {
    private(set) var page: ReviewPage?
    private(set) var loading = false
    private(set) var message: String?
    private var currentBookID: Int?
    private var nextPage = 1
    private var generation = 0

    func load(bookID: Int) async {
        guard !Task.isCancelled else { return }
        if currentBookID != bookID {
            currentBookID = bookID
            generation += 1
            page = nil
            nextPage = 1
            loading = false
        }
        guard page == nil else { return }
        await loadNext(bookID: bookID)
    }

    func loadNext(bookID: Int) async {
        guard currentBookID == bookID, !loading, page?.hasMore != false, !Task.isCancelled else { return }
        let token = generation
        loading = true
        message = nil
        defer { if token == generation { loading = false } }
        do {
            let result = try await HomeClient.reviews(bookID: bookID, page: nextPage)
            guard token == generation else { return }
            try Task.checkCancellation()
            var reviews = page?.reviews ?? []
            var ids = Set(reviews.map(\.id))
            reviews.append(contentsOf: result.reviews.filter { ids.insert($0.id).inserted })
            page = ReviewPage(count: result.count, average: result.average, distribution: result.distribution,
                              reviews: reviews, hasMore: result.hasMore, canSubmit: result.canSubmit)
            nextPage += 1
        } catch {
            guard token == generation, !Task.isCancelled else { return }
            message = error as? StoreError == .tooManyRequests
                ? "Previše upita. Pokušaj ponovno za minutu."
                : "Komentare trenutačno nije moguće učitati."
        }
    }
}

struct BookReviews: View {
    let model: BookReviewsModel
    let bookID: Int
    @State private var writing = false

    var body: some View {
        VStack(alignment: .leading, spacing: 18) {
            Divider()
            Text("Ocjene i komentari")
                .font(.biblosSection)
                .accessibilityAddTraits(.isHeader)
            if let page = model.page {
                if page.count > 0 {
                    ReviewSummary(page: page)
                } else {
                    Text("Ovo izdanje još nema ocjena ni komentara.")
                        .font(.biblosSecondary).foregroundStyle(.secondary)
                }
                if page.canSubmit {
                    Button { writing = true } label: {
                        Label("Napiši komentar", systemImage: "square.and.pencil")
                            .font(.biblosAction)
                            .frame(maxWidth: .infinity, minHeight: 46)
                            .background(Color.pine.opacity(0.06), in: Capsule())
                    }
                }
                ForEach(page.reviews) { review in
                    Divider()
                    comment(review)
                        .id("review-\(review.id)")
                }
            }
            if model.loading {
                ProgressView("Učitavanje komentara…").font(.biblosNote).frame(maxWidth: .infinity)
            } else if let message = model.message {
                RetryView(message: message) { Task { await model.loadNext(bookID: bookID) } }
            } else if model.page?.hasMore == true {
                Button { Task { await model.loadNext(bookID: bookID) } } label: {
                    Label("Učitaj još komentara", systemImage: "plus")
                        .font(.biblosAction)
                        .frame(maxWidth: .infinity, minHeight: 45)
                }
            }
        }
        .foregroundStyle(Color.pine)
        .background(Color.paper)
        .sheet(isPresented: $writing) { ReviewForm(bookID: bookID) }
    }

    private func comment(_ review: BookReview) -> some View {
        VStack(alignment: .leading, spacing: 9) {
            ViewThatFits(in: .horizontal) {
                HStack(spacing: 10) { reviewer(review) }.fixedSize(horizontal: true, vertical: false)
                VStack(alignment: .leading, spacing: 5) { reviewer(review) }
            }
            HStack {
                ReviewStars(rating: Double(review.rating))
                Spacer()
                if let date = review.date {
                    Text(date).font(.biblosNote).foregroundStyle(.secondary)
                }
            }
            if let title = review.title, !title.isEmpty {
                Text(verbatim: title).font(.biblosHeadline)
            }
            Text(verbatim: review.body)
                .lineSpacing(4).foregroundStyle(Color.pine.opacity(0.9))
                .fixedSize(horizontal: false, vertical: true)
                .textSelection(.enabled)
        }
    }

    @ViewBuilder private func reviewer(_ review: BookReview) -> some View {
        Text(verbatim: review.name).font(.biblosAction)
        if review.verified {
            Label("Potvrđena kupnja", systemImage: "checkmark.seal.fill")
                .font(.biblosNote)
                .padding(.horizontal, 9).padding(.vertical, 4)
                .background(Color.pine.opacity(0.07), in: Capsule())
        }
    }
}

private let reviewGold = Color(red: 0.66, green: 0.49, blue: 0.17)

struct ReviewStars: View {
    let rating: Double

    var body: some View {
        HStack(spacing: 3) {
            ForEach(1...5, id: \.self) { position in
                let part = rating - Double(position - 1)
                Image(systemName: part >= 0.75 ? "star.fill" : part >= 0.25 ? "star.leadinghalf.filled" : "star")
            }
        }
        .font(.biblosSecondary)
        .foregroundStyle(reviewGold)
        .accessibilityElement(children: .ignore)
        .accessibilityLabel("Ocjena \(rating.formatted(.number.locale(Locale(identifier: "hr_HR")))) od 5")
    }
}

private struct ReviewSummary: View {
    let page: ReviewPage

    var body: some View {
        ViewThatFits(in: .horizontal) {
            HStack(spacing: 24) {
                score.fixedSize()
                distribution
            }
            VStack(spacing: 16) {
                score
                distribution
            }
        }
    }

    private var score: some View {
        let average = page.average.formatted(.number.precision(.fractionLength(1)).locale(Locale(identifier: "hr_HR")))
        let plural = (2...4).contains(page.count % 10) && !(12...14).contains(page.count % 100)
        let count = "\(page.count) \(plural ? "ocjene" : "ocjena")"
        return VStack(spacing: 6) {
            Text(average).font(.custom("AvenirNext-DemiBold", size: 34, relativeTo: .largeTitle))
            ReviewStars(rating: page.average)
            Text(count).font(.biblosNote).foregroundStyle(.secondary)
        }
        .accessibilityElement(children: .ignore)
        .accessibilityLabel("Prosjek \(average) od 5, \(count)")
    }

    private var distribution: some View {
        Grid(alignment: .trailing, horizontalSpacing: 7, verticalSpacing: 5) {
            ForEach(0..<5, id: \.self) { index in
                let count = page.distribution.indices.contains(index) ? page.distribution[index] : 0
                GridRow {
                    Text("\(5 - index)")
                    Image(systemName: "star.fill").font(.caption2).foregroundStyle(reviewGold)
                    ProgressView(value: Double(count), total: Double(page.count))
                        .tint(reviewGold).frame(minWidth: 75)
                    Text("\(count)").foregroundStyle(.secondary)
                }
                .accessibilityElement(children: .ignore)
                .accessibilityLabel("Ocjena \(5 - index) od 5")
                .accessibilityValue("\(count)")
            }
        }
        .font(.caption).monospacedDigit()
    }
}
