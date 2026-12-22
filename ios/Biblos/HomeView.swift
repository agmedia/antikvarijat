import SwiftUI

struct HomeView: View {
    @Environment(ShopModel.self) private var model
    @State private var categoriesFailed = false

    var body: some View {
        ScrollView {
            VStack(spacing: 0) {
                search
                CollectionBanners()
                    .padding(.top, 16)

                topicSection

                if let feed = model.feed {
                    if !feed.newest.isEmpty {
                        Shelf(title: "Novo u ponudi", books: feed.newest)
                    }
                    if feed.newest.isEmpty && feed.featured.isEmpty {
                        Text("Trenutačno nema dostupnih naslova.").font(.biblosSecondary)
                    }
                } else if model.offline {
                    Shelf(title: "Izdvojene knjige", books: Book.preview)
                } else {
                    ProgressView("Učitavam ponudu…")
                        .frame(maxWidth: .infinity, minHeight: 180)
                }

                if model.offline {
                    Button { Task { await refresh() } } label: {
                        Label("Katalog nije dostupan. Pokušaj ponovno", systemImage: "arrow.clockwise")
                            .font(.biblosSecondary)
                            .foregroundStyle(.secondary)
                            .padding(.vertical, 16)
                    }
                }
                if !model.recent.isEmpty {
                    Shelf(title: "Nedavno pregledano", books: model.recentBooks(), destination: .recent)
                        .padding(.top, 24)
                }
                if let feed = model.feed, !feed.featured.isEmpty {
                    Shelf(title: "Najgledanije", books: feed.featured, destination: .catalog(.books, popular: true))
                        .padding(.top, 24)
                }
                if !model.homePosts.isEmpty || !model.homeComments.isEmpty {
                    HomeCommunity(posts: model.homePosts, comments: model.homeComments)
                        .padding(.top, 24)
                }
            }
            .padding(.bottom, 26)
        }
        .scrollIndicators(.hidden)
        .task {
            if model.categories == nil { await loadTopics() }
        }
        .refreshable { await refresh() }
        .buttonStyle(.plain)
    }

    private func refresh() async {
        async let topics: Void = loadTopics()
        await model.reload()
        await topics
    }

    private func loadTopics() async {
        categoriesFailed = false
        do { try await model.loadCategories() }
        catch { categoriesFailed = !Task.isCancelled }
    }

    private var search: some View {
        Button { model.path.append(.search) } label: {
            HStack(spacing: 11) {
                Image(systemName: "magnifyingglass").font(.body.weight(.medium))
                Text("Pretraži naslov, autora ili ISBN")
                    .font(.biblosSecondary)
                    .foregroundStyle(Color.pine.opacity(0.75))
                Spacer(minLength: 0)
            }
            .padding(.horizontal, 15).padding(.vertical, 10)
            .frame(minHeight: 48)
            .background(.white, in: RoundedRectangle(cornerRadius: 14))
            .overlay { RoundedRectangle(cornerRadius: 14).stroke(Color.pine.opacity(0.15)) }
        }
        .padding(.horizontal, 18)
        .padding(.top, 5)
    }

    @ViewBuilder private var topicSection: some View {
        if let categories = model.categories {
            if !categories.isEmpty {
                ShelfHeading(title: "Kategorije knjiga") { model.tab = .categories }
                    .padding(.bottom, 8)
                BookTopics(categories: categories)
            }
        } else if categoriesFailed {
            Button { Task { await loadTopics() } } label: {
                Label("Ponovno učitaj kategorije", systemImage: "arrow.clockwise")
                    .frame(minHeight: 48)
            }
        } else {
            ProgressView("Učitavam kategorije…").frame(minHeight: 100)
        }
    }
}
