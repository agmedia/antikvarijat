import SwiftUI

extension Color {
    static let pine = Color("DeepGreen")
    static let paper = Color(red: 0.988, green: 0.984, blue: 0.966)
    static let brass = Color(red: 0.83, green: 0.73, blue: 0.48)
}

@main
struct BiblosApp: App {
    var body: some Scene {
        WindowGroup {
            #if DEBUG
            if ProcessInfo.processInfo.environment["XCTestConfigurationFilePath"] != nil {
                Color.clear
            } else {
                storefront
            }
            #else
            storefront
            #endif
        }
    }

    private var storefront: some View {
        RootView()
            .font(.biblosBody)
            .tint(Color.pine)
            .preferredColorScheme(.light)
    }
}

struct RootView: View {
    @State private var model = ShopModel()
    @State private var starting = true
    @Environment(\.accessibilityReduceMotion) private var reduceMotion

    var body: some View {
        ZStack {
            Storefront()
                .environment(model)
                .accessibilityHidden(starting)
            if starting {
                WelcomeView()
                    .transition(.opacity)
                    .zIndex(1)
            }
        }
        .task { await model.reload() }
        .task {
            if !reduceMotion {
                try? await Task.sleep(for: .seconds(1.05))
            }
            guard !Task.isCancelled else { return }
            withAnimation(.easeOut(duration: reduceMotion ? 0.12 : 0.32)) { starting = false }
        }
    }
}

struct WelcomeView: View {
    @State private var appear = false
    @Environment(\.accessibilityReduceMotion) private var reduceMotion

    var body: some View {
        ZStack {
            Color.pine.ignoresSafeArea()
            Image("LogoWhite")
                .resizable().scaledToFit()
                .frame(width: 205)
                .scaleEffect(appear ? 1.035 : 1)
                .ignoresSafeArea()
                .accessibilityLabel("Antikvarijat Biblos")
            VStack(spacing: 16) {
                Spacer()
                Capsule().fill(Color.brass).frame(width: appear ? 44 : 0, height: 1.5)
                Text("ZAGREB").tracking(4).font(.system(size: 11, weight: .medium))
                    .foregroundStyle(.white.opacity(0.82))
                    .opacity(appear ? 1 : 0)
            }
            .padding(.bottom, 45)
        }
        .onAppear {
            withAnimation(reduceMotion ? nil : .easeOut(duration: 0.65)) { appear = true }
        }
    }
}

private extension SectionTab {
    var icon: String {
        switch self {
        case .home: "house"
        case .categories: "square.grid.2x2"
        case .saved: "heart"
        case .account: "person"
        }
    }
}

struct Storefront: View {
    @Environment(ShopModel.self) private var model

    var body: some View {
        @Bindable var model = model
        NavigationStack(path: $model.path) {
            VStack(spacing: 0) {
                header
                Group {
                    switch model.tab {
                    case .home: HomeView().id(model.homeID)
                    case .categories: CategoryView()
                    case .saved: PersonalShelf(favorites: true)
                    case .account: MyBiblosView()
                    }
                }
                .frame(maxWidth: .infinity, maxHeight: .infinity)
                navigation
            }
            .background(Color.paper.ignoresSafeArea())
            .foregroundStyle(Color.pine)
            .toolbar(.hidden, for: .navigationBar)
            .navigationDestination(for: ShopRoute.self) { destination in
                switch destination {
                case .search:
                    CatalogView()
                case let .catalog(category, popular):
                    CatalogView(category: category, popular: popular)
                case .contributors(let kind):
                    ContributorsView(kind: kind)
                case let .contributorBooks(kind, item):
                    CatalogView(contributor: CatalogContributor(kind: kind, item: item))
                case .detail(let book):
                    BookDetailsView(book: book)
                        .onAppear { model.remember(book) }
                case let .reviewedBook(book, reviewID):
                    BookDetailsView(book: book, reviewID: reviewID)
                        .onAppear { model.remember(book) }
                case let .information(slug, title):
                    InformationView(slug: slug, title: title)
                case .allReviews:
                    AllReviewsView()
                case .blog:
                    BlogView()
                case .post(let post):
                    InformationView(slug: "blog", title: "Blog", post: post)
                case .visit:
                    ContactView()
                case .recent:
                    PersonalShelf(favorites: false)
                case .favorites:
                    PersonalShelf(favorites: true)
                }
            }
        }
        .sheet(item: $model.page) { _ in
            CartView().environment(model)
        }
    }

    private var header: some View {
        HStack {
            HomeLogo(height: 52)
            Spacer()
            CartButton().font(.system(size: 22))
        }
        .padding(.leading, 18)
        .padding(.trailing, 9)
        .padding(.vertical, 7)
    }

    private var navigation: some View {
        HStack(spacing: 0) {
            ForEach(SectionTab.allCases, id: \.self) { item in
                let selected = model.tab == item
                Button {
                    if item == .home {
                        model.goHome()
                    } else {
                        model.tab = item
                    }
                } label: {
                    navigationLabel(item.rawValue, icon: item.icon + (selected ? ".fill" : ""), selected: selected)
                }
                .accessibilityAddTraits(selected ? .isSelected : [])
            }
            Menu {
                Button("Pretraživanje", systemImage: "magnifyingglass") { model.path.append(.search) }
                Button("Sniženja", systemImage: "tag") { model.path.append(.catalog(.discounts)) }
                Divider()
                Button("Blog", systemImage: "newspaper") { model.path.append(.blog) }
                ForEach(ShopInfoItem.all) { item in
                    Button(item.title, systemImage: item.icon) { model.path.append(item.route) }
                }
                Button("Kontakt", systemImage: "mappin.and.ellipse") { model.path.append(.visit) }
            } label: {
                navigationLabel("Izbornik", icon: "line.3.horizontal")
            }
            .accessibilityLabel("Izbornik")
        }
        .background(.white.shadow(.drop(color: .black.opacity(0.06), radius: 8, y: -3)), ignoresSafeAreaEdges: .bottom)
    }

    private func navigationLabel(_ title: String, icon: String, selected: Bool = false) -> some View {
        VStack(spacing: 5) {
            Image(systemName: icon)
                .font(.system(size: 21)).frame(height: 25)
            Text(title).font(.custom(selected ? "AvenirNext-Bold" : "AvenirNext-Medium", size: 11, relativeTo: .caption2))
                .lineLimit(1).minimumScaleFactor(0.8)
        }
        .foregroundStyle(selected ? Color.pine : Color.secondary)
        .frame(maxWidth: .infinity).padding(.vertical, 10)
        .contentShape(Rectangle())
    }
}

struct HomeLogo: View {
    let height: CGFloat
    var inverted = false
    @Environment(ShopModel.self) private var model

    var body: some View {
        Button { model.goHome() } label: {
            Image(inverted ? "LogoWhite" : "LogoGreen")
                .resizable().scaledToFit()
                // Reserve the SVG's full width even inside a compact toolbar button.
                .frame(width: height * (148.7 / 62.4), height: height)
                .frame(minHeight: 44)
                .contentShape(Rectangle())
        }
        .buttonStyle(.plain)
        .fixedSize()
        .accessibilityLabel("Antikvarijat Biblos, početna stranica")
    }
}

struct CartButton: View {
    @Environment(ShopModel.self) private var model

    var body: some View {
        Button { model.page = .cart } label: {
            Image(systemName: "bag").frame(width: 44, height: 44)
                .overlay(alignment: .topTrailing) {
                    if model.cartCount > 0 {
                        Text(String(model.cartCount))
                            .font(.system(size: 11, weight: .bold)).foregroundStyle(.white)
                            .padding(.horizontal, 4).frame(minWidth: 18, minHeight: 18)
                            .background(Color.pine, in: Capsule())
                            .contentTransition(.numericText())
                    }
                }
        }
        .accessibilityLabel("Košarica")
        .accessibilityValue(String(model.cartCount))
    }
}
