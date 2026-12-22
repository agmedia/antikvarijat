import SwiftUI

struct ShopInfoItem: Identifiable {
    let title: String
    let icon: String
    let id: String
    var route: ShopRoute { .information(id, title) }

    static let all = [
        ShopInfoItem(title: "O nama", icon: "books.vertical", id: "o-nama"),
        ShopInfoItem(title: "Otkup knjiga", icon: "book.closed", id: "otkup-knjiga"),
        ShopInfoItem(title: "Dostava", icon: "shippingbox", id: "dostava"),
        ShopInfoItem(title: "Česta pitanja", icon: "questionmark.circle", id: "faq"),
        ShopInfoItem(title: "Uvjeti kupnje", icon: "doc.text", id: "uvjeti-kupnje")
    ]
}

struct MyBiblosView: View {
    @Environment(ShopModel.self) private var model

    var body: some View {
        ScrollView {
            VStack(alignment: .leading, spacing: 0) {
                Text("Moj Biblos").font(.biblosTitle)
                    .padding(.top, 14)
                Text("Spremljeno na ovom uređaju")
                    .font(.biblosSecondary).foregroundStyle(.secondary).padding(.top, 5).padding(.bottom, 16)

                HStack(spacing: 10) {
                    summary("Favoriti", "heart", count: model.saved.count) { model.path.append(.favorites) }
                    summary("Košarica", "bag", count: model.cartCount) { model.page = .cart }
                }
                .padding(.bottom, 12)

                row("Nedavno pregledano", icon: "clock", route: .recent)

                if !model.recent.isEmpty {
                    ScrollView(.horizontal) {
                        HStack(alignment: .top, spacing: 15) {
                            ForEach(model.recentBooks()) { book in
                                BookCard(book: book).frame(width: 132)
                            }
                        }
                    }
                    .scrollIndicators(.hidden)
                    .padding(.top, 12)
                }

                Text("Antikvarijat").font(.biblosSubheading)
                    .padding(.top, 27).padding(.bottom, 6)
                row("Kontakt i radno vrijeme", icon: "mappin.and.ellipse", route: .visit)
                row("Blog", icon: "newspaper", route: .blog)
                ForEach(ShopInfoItem.all) { item in
                    row(item.title, icon: item.icon, route: item.route)
                }
            }
            .padding(.horizontal, 20).padding(.bottom, 24)
        }
    }

    private func summary(_ text: String, _ symbol: String, count: Int, action: @escaping () -> Void) -> some View {
        Button(action: action) {
            VStack(alignment: .leading, spacing: 11) {
                HStack {
                    Image(systemName: symbol).font(.title3)
                    Spacer()
                    Text(String(count)).font(.biblosSubheading)
                }
                Text(text).font(.biblosAction)
            }
            .padding(16).background(Color.brass.opacity(0.15), in: RoundedRectangle(cornerRadius: 14))
        }
    }

    private func row(_ title: String, icon: String, route: ShopRoute) -> some View {
        VStack(spacing: 0) {
            Button { model.path.append(route) } label: {
                HStack(spacing: 13) {
                    Image(systemName: icon).frame(width: 23)
                    Text(title).multilineTextAlignment(.leading)
                    Spacer()
                    Image(systemName: "chevron.right").foregroundStyle(.secondary).font(.footnote)
                }
                .padding(.vertical, 16).contentShape(Rectangle())
            }
            Divider()
        }
    }
}

struct ContactView: View {
    var body: some View {
        ScrollView {
            VStack(alignment: .leading, spacing: 23) {
                HomeLogo(height: 71, inverted: true)
                    .frame(maxWidth: .infinity).frame(height: 154)
                    .background { Image("indexslika").resizable().scaledToFill().opacity(0.54) }
                    .background(Color.pine)
                    .clipShape(RoundedRectangle(cornerRadius: 18))
                contact("Adresa", icon: "mappin.and.ellipse", value: "Palmotićeva 28, 10000 Zagreb")
                contact("Radno vrijeme", icon: "clock", value: "Ponedjeljak – petak   09 – 20 h\nSubota   09 – 14 h")
                contact("Telefon", icon: "phone", value: "+385 1 48 16 574")
                contact("E-mail", icon: "envelope", value: "info@antikvarijat-biblos.hr")
            }.padding(20)
        }
        .background(Color.paper.ignoresSafeArea())
        .foregroundStyle(Color.pine)
        .navigationTitle("Posjeti Biblos")
        .navigationBarTitleDisplayMode(.inline)
    }

    private func contact(_ title: String, icon: String, value: String) -> some View {
        VStack(alignment: .leading, spacing: 7) {
            Label(title, systemImage: icon).font(.biblosHeadline)
            Text(verbatim: value).textSelection(.enabled).lineSpacing(6)
        }
    }
}

struct InformationView: View {
    let slug: String
    let title: String
    var post: BlogPost?
    @State private var content: Information?
    @State private var failed = false
    @State private var attempt = 0

    var body: some View {
        ScrollView {
            if let content {
                VStack(alignment: .leading, spacing: 20) {
                    if let post {
                        PostImage(post: post)
                        if let date = post.date { Text(date).font(.biblosNote).foregroundStyle(.secondary) }
                    }
                    Text(content.title).font(.biblosTitle)
                        .fixedSize(horizontal: false, vertical: true)
                    ForEach(content.sections.indices, id: \.self) { i in
                        let section = content.sections[i]
                        if slug == "faq" && !section.heading.isEmpty {
                            DisclosureGroup {
                                paragraph(section.text).padding(.top, 10)
                            } label: {
                                Text(section.heading).font(.biblosHeadline).multilineTextAlignment(.leading)
                            }
                            Divider()
                        } else {
                            if !section.heading.isEmpty && section.heading != content.title {
                                Text(section.heading).font(.biblosSubheading)
                            }
                            paragraph(section.text)
                        }
                    }
                }
                .frame(maxWidth: .infinity, alignment: .leading).padding(20)
            } else if failed {
                RetryView(message: "Sadržaj trenutačno nije dostupan.") { attempt += 1 }
            } else {
                ProgressView().padding(40)
            }
        }
        .foregroundStyle(Color.pine)
        .background(Color.paper.ignoresSafeArea())
        .navigationTitle(title).navigationBarTitleDisplayMode(.inline)
        .task(id: attempt) {
            guard content == nil else { return }
            failed = false
            do {
                if let post { content = try await HomeClient.post(id: post.id) }
                else { content = try await HomeClient.information(slug: slug) }
            }
            catch { failed = !Task.isCancelled }
        }
    }

    private func paragraph(_ value: String) -> some View {
        Text(verbatim: value)
            .lineSpacing(6).textSelection(.enabled)
            .frame(maxWidth: .infinity, alignment: .leading)
            .fixedSize(horizontal: false, vertical: true)
    }
}
