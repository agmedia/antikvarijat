import SwiftUI

struct HomeCommunity: View {
    let posts: [BlogPost]
    let comments: [RecentReview]
    @Environment(ShopModel.self) private var model
    @Environment(\.dynamicTypeSize) private var typeSize

    var body: some View {
        VStack(alignment: .leading, spacing: 24) {
            if !comments.isEmpty {
                VStack(alignment: .leading, spacing: 10) {
                    ShelfHeading(title: "Zadnji komentari", linkTitle: "Svi komentari") {
                        model.path.append(.allReviews)
                    }
                    row {
                        ForEach(comments) { item in
                            Button { model.path.append(.reviewedBook(item.book, item.id)) } label: {
                                ReviewCard(item: item, preview: true)
                                    .padding(16)
                                    .containerRelativeFrame(.horizontal) { width, _ in
                                        min(410, width * (typeSize.isAccessibilitySize ? 1 : 0.89))
                                    }
                                    .background(Color.pine.opacity(0.055), in: RoundedRectangle(cornerRadius: 16))
                            }
                        }
                    }
                }
            }
            if !posts.isEmpty {
                VStack(alignment: .leading, spacing: 10) {
                    ShelfHeading(title: "Blog", linkTitle: "Svi članci") { model.path.append(.blog) }
                    row {
                        ForEach(posts) { post in
                            Button { model.path.append(.post(post)) } label: {
                                article(post)
                            }
                        }
                    }
                }
            }
        }
        .foregroundStyle(Color.pine)
        .buttonStyle(.plain)
        .multilineTextAlignment(.leading)
    }

    private func row<Cards: View>(@ViewBuilder cards: () -> Cards) -> some View {
        ScrollView(.horizontal) {
            // Let the tallest card determine the row height at each Dynamic Type size.
            HStack(alignment: .top, spacing: 15) { cards() }
                .fixedSize(horizontal: false, vertical: true)
                .scrollTargetLayout()
        }
        .contentMargins(.horizontal, 18, for: .scrollContent)
        .scrollTargetBehavior(.viewAligned)
        .scrollIndicators(.hidden)
    }

    private func article(_ post: BlogPost) -> some View {
        VStack(alignment: .leading, spacing: 8) {
            PostThumbnail(post: post)
            if let date = post.date, !date.isEmpty {
                Text(date).font(.biblosNote).foregroundStyle(.secondary)
            }
            Text(verbatim: post.title)
                .font(.biblosHeadline)
                .lineLimit(typeSize.isAccessibilitySize ? nil : 3)
                .fixedSize(horizontal: false, vertical: true)
            if post.image == nil, !post.excerpt.isEmpty {
                Text(verbatim: post.excerpt).font(.biblosSecondary).lineLimit(3)
            }
            Spacer(minLength: 0)
            Label("Pročitaj članak", systemImage: "arrow.right").font(.biblosAction)
        }
        .containerRelativeFrame(.horizontal, alignment: .leading) { length, _ in
            min(390, length * (typeSize.isAccessibilitySize ? 1 : 0.81))
        }
        .contentShape(Rectangle())
    }
}
