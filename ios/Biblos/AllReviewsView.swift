import SwiftUI

struct AllReviewsView: View {
    @Environment(ShopModel.self) private var model
    @State private var reviews = AllReviewsModel()

    var body: some View {
        ScrollView {
            LazyVStack(alignment: .leading, spacing: 20) {
                ForEach(reviews.items) { item in
                    Button { model.path.append(.detail(item.book)) } label: {
                        ReviewCard(item: item, preview: false)
                    }
                    .buttonStyle(.plain)
                    Divider()
                }

                if reviews.loading {
                    ProgressView("Učitavam komentare…").font(.biblosNote).frame(maxWidth: .infinity)
                } else if reviews.failed {
                    RetryView(message: "Ne mogu učitati komentare.") {
                        Task { await reviews.loadNext() }
                    }
                } else if reviews.hasMore {
                    Button { Task { await reviews.loadNext() } } label: {
                        Label("Učitaj još komentara", systemImage: "plus")
                            .font(.biblosAction).frame(maxWidth: .infinity, minHeight: 46)
                    }
                    .buttonStyle(.bordered)
                } else if reviews.items.isEmpty {
                    ContentUnavailableView("Još nema objavljenih komentara", systemImage: "text.bubble")
                }
            }
            .padding(18)
        }
        .navigationTitle("Svi komentari")
        .navigationBarTitleDisplayMode(.inline)
        .background(Color.paper.ignoresSafeArea())
        .foregroundStyle(Color.pine)
        .task { if reviews.items.isEmpty { await reviews.loadNext() } }
        .refreshable { await reviews.refresh() }
    }
}

struct ReviewCard: View {
    let item: RecentReview
    let preview: Bool
    private var review: BookReview { item.review }

    var body: some View {
        VStack(alignment: .leading, spacing: 11) {
            HStack(spacing: 12) {
                BookCover(book: item.book, contentMode: .fill)
                    .frame(width: 48, height: 64)
                    .clipShape(RoundedRectangle(cornerRadius: 4))
                VStack(alignment: .leading, spacing: 5) {
                    Text(verbatim: item.book.title)
                        .font(.biblosHeadline).lineLimit(preview ? 3 : nil)
                        .fixedSize(horizontal: false, vertical: true)
                    ReviewStars(rating: Double(review.rating))
                }
            }
            if !preview, let title = review.title, !title.isEmpty {
                Text(verbatim: title).font(.biblosHeadline)
            }
            if !review.body.isEmpty || preview {
                Text(verbatim: review.body.isEmpty ? (review.title ?? "") : review.body)
                    .font(preview ? .biblosSecondary : .biblosBody)
                    .lineSpacing(preview ? 2 : 4)
                    .lineLimit(preview ? 4 : nil)
                    .fixedSize(horizontal: false, vertical: true)
            }
            if preview { Spacer(minLength: 0) }
            ViewThatFits(in: .horizontal) {
                HStack(spacing: 10) { byline }.fixedSize(horizontal: true, vertical: false)
                VStack(alignment: .leading, spacing: 3) { byline }
            }
            Label(preview ? "Otvori komentar" : "Pogledaj knjigu", systemImage: "arrow.right")
                .font(.biblosAction)
        }
        .multilineTextAlignment(.leading)
        .frame(maxWidth: .infinity, maxHeight: preview ? .infinity : nil, alignment: .topLeading)
        .contentShape(Rectangle())
    }

    @ViewBuilder private var byline: some View {
        HStack(spacing: 4) {
            Text(verbatim: review.name).font(.biblosAction).lineLimit(preview ? 1 : nil)
            if review.verified {
                Image(systemName: "checkmark.seal.fill").font(.biblosCaption)
                    .accessibilityLabel("Potvrđena kupnja")
            }
        }
        if let date = review.date, !date.isEmpty {
            Text(date).font(.biblosNote).foregroundStyle(.secondary)
        }
    }
}
