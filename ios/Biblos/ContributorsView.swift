import SwiftUI

struct ContributorsView: View {
    let kind: ContributorKind
    @Environment(ShopModel.self) private var model
    @State private var input = ""
    @FocusState private var focused: Bool

    private var term: String { input.trimmingCharacters(in: .whitespacesAndNewlines) }

    var body: some View {
        VStack(spacing: 0) {
            QueryField(text: $input, prompt: kind == .authors ? "Pronađi autora" : "Pronađi nakladnika")
                .focused($focused)
                .onSubmit { focused = false }
                .padding(.horizontal, 18)
                .padding(.vertical, 8)

            if term.count > 120 {
                ContentUnavailableView("Upiši najviše 120 znakova.", systemImage: "magnifyingglass")
            } else {
                // A new search owns its own pages and cancels the previous request.
                ContributorResults(kind: kind, term: term) { item in
                    focused = false
                    model.path.append(.contributorBooks(kind, item))
                }
                .id(term)
                .id(kind)
            }
        }
        .foregroundStyle(Color.pine)
        .background(Color.paper.ignoresSafeArea())
        .navigationTitle(kind.title)
        .navigationBarTitleDisplayMode(.inline)
        .toolbar {
            ToolbarItem(placement: .topBarTrailing) { CartButton() }
        }
    }
}

private struct ContributorResults: View {
    let kind: ContributorKind
    let term: String
    let select: (Contributor) -> Void

    private enum Phase: Equatable {
        case loading, more, finished, failed(String)
    }

    @State private var items: [Contributor] = []
    @State private var nextPage = 1
    @State private var phase = Phase.loading

    var body: some View {
        ScrollView {
            LazyVStack(alignment: .leading, spacing: 0) {
                ForEach(items) { item in
                    Button { select(item) } label: {
                        HStack(spacing: 12) {
                            Text(item.title).multilineTextAlignment(.leading)
                            Spacer()
                            Image(systemName: "chevron.right").font(.footnote)
                                .foregroundStyle(.secondary).accessibilityHidden(true)
                        }
                        .padding(.vertical, 15).contentShape(Rectangle())
                    }
                    .accessibilityHint("Prikaži knjige")
                    Divider()
                }
                switch phase {
                case .loading:
                    ProgressView().frame(maxWidth: .infinity).padding(24)
                case .more:
                    Button { phase = .loading } label: {
                        Label("Učitaj još", systemImage: "plus").font(.biblosAction)
                            .frame(maxWidth: .infinity, minHeight: 45)
                            .background(Color.pine.opacity(0.06), in: Capsule())
                    }.padding(.top, 18)
                case .failed(let message):
                    RetryView(message: message) { phase = .loading }
                case .finished:
                    if items.isEmpty {
                        ContentUnavailableView(
                            kind == .authors ? "Nema pronađenih autora" : "Nema pronađenih nakladnika",
                            systemImage: "magnifyingglass",
                            description: term.isEmpty ? nil : Text("Pokušaj s drugim upitom.")
                        )
                    }
                }
            }
            .padding(.horizontal, 18).padding(.bottom, 24)
        }
        .scrollDismissesKeyboard(.immediately)
        .task(id: phase) {
            guard phase == .loading else { return }
            do {
                if nextPage == 1 && !term.isEmpty {
                    try await Task.sleep(for: .milliseconds(400))
                }
                let page = try await HomeClient.contributors(kind: kind, term: term, page: nextPage)
                try Task.checkCancellation()
                var ids = Set(items.map(\.id))
                items.append(contentsOf: page.items.filter { ids.insert($0.id).inserted })
                nextPage += 1
                phase = page.hasMore ? .more : .finished
            } catch {
                guard !Task.isCancelled else { return }
                phase = .failed(error as? StoreError == .tooManyRequests
                    ? "Previše upita. Pokušaj ponovno za minutu."
                    : "Ne mogu učitati popis. Provjeri vezu.")
            }
        }
    }
}
