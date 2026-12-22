import SwiftUI

struct BlogView: View {
    @Environment(ShopModel.self) private var model
    @State private var posts: [BlogPost] = []
    @State private var page = 1
    @State private var loading = false
    @State private var failed = false
    @State private var hasMore = true

    var body: some View {
        ScrollView {
            LazyVStack(alignment: .leading, spacing: 22) {
                ForEach(posts) { post in
                    Button { model.path.append(.post(post)) } label: {
                        VStack(alignment: .leading, spacing: 10) {
                            PostThumbnail(post: post)
                            if let date = post.date { Text(date).font(.biblosNote).foregroundStyle(.secondary) }
                            Text(post.title).font(.biblosSection)
                                .fixedSize(horizontal: false, vertical: true)
                            if !post.excerpt.isEmpty {
                                Text(verbatim: post.excerpt).lineLimit(3).font(.biblosSecondary)
                                    .lineSpacing(3).foregroundStyle(.secondary)
                            }
                            Label("Pročitaj članak", systemImage: "arrow.right")
                                .font(.biblosAction)
                        }.multilineTextAlignment(.leading).contentShape(Rectangle())
                    }.buttonStyle(.plain)
                    Divider()
                }
                if loading {
                    ProgressView().frame(maxWidth: .infinity)
                } else if failed {
                    RetryView(message: "Ne mogu učitati članke.") { Task { await load() } }
                } else if hasMore {
                    Button("Učitaj još članaka") { Task { await load() } }
                        .buttonStyle(.bordered).frame(maxWidth: .infinity)
                } else if posts.isEmpty {
                    ContentUnavailableView("Nema članaka", systemImage: "newspaper")
                }
            }.padding(18)
        }
        .background(Color.paper.ignoresSafeArea()).foregroundStyle(Color.pine)
        .navigationTitle("Blog").navigationBarTitleDisplayMode(.inline)
        .task { if posts.isEmpty { await load() } }
    }

    private func load() async {
        guard !loading, hasMore else { return }
        loading = true
        failed = false
        defer { loading = false }
        do {
            let result = try await HomeClient.blog(page: page)
            try Task.checkCancellation()
            var ids = Set(posts.map(\.id))
            posts.append(contentsOf: result.posts.filter { ids.insert($0.id).inserted })
            hasMore = result.hasMore
            page += 1
        } catch { failed = !Task.isCancelled }
    }
}

struct PostThumbnail: View {
    let post: BlogPost

    var body: some View {
        if let source = post.image, let url = Shop.imageURL(source) {
            Color.clear
                .aspectRatio(3.0 / 2.0, contentMode: .fit)
                .overlay {
                    AsyncImage(url: url) { phase in
                        switch phase {
                        case .success(let image): image.resizable().scaledToFill()
                        case .failure: Image(systemName: "photo").foregroundStyle(.secondary)
                        default: ProgressView()
                        }
                    }
                }
                .clipShape(RoundedRectangle(cornerRadius: 16))
                .accessibilityHidden(true)
        }
    }
}

struct PostImage: View {
    let post: BlogPost

    var body: some View {
        if let source = post.image, let url = Shop.imageURL(source) {
            AsyncImage(url: url) { phase in
                switch phase {
                case .success(let image):
                    image.resizable().scaledToFit()
                        .clipShape(RoundedRectangle(cornerRadius: 16)).accessibilityHidden(true)
                case .failure: EmptyView()
                default: ProgressView().frame(maxWidth: .infinity).frame(height: 130)
                }
            }
        }
    }
}
