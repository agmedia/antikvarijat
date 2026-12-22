import SwiftUI

struct CartView: View {
    @Environment(ShopModel.self) private var model
    @Environment(\.dismiss) private var dismiss
    @State private var checking = false
    @State private var changed = false
    @State private var failed = false

    var body: some View {
        NavigationStack {
            VStack(spacing: 0) {
                if model.cart.isEmpty {
                    ContentUnavailableView {
                        Label("Košarica je prazna", systemImage: "bag")
                            .font(.biblosSection)
                    } description: {
                        Text("Otvori knjigu koja te zanima i dodaj je u košaricu.")
                    }
                } else {
                    ScrollView {
                        LazyVStack(spacing: 0) {
                            if checking {
                                ProgressView("Provjeravam cijene i dostupnost…")
                                    .font(.biblosNote).padding(.top, 14)
                            } else if failed {
                                RetryView(message: "Prikazane su spremljene cijene. Nije moguće potvrditi zalihu.") {
                                    Task { await refresh() }
                                }
                            } else if changed {
                                Text("Cijene ili količine u košarici su se promijenile.")
                                    .font(.biblosSecondary).padding(14).frame(maxWidth: .infinity)
                                    .background(Color.brass.opacity(0.18), in: RoundedRectangle(cornerRadius: 12))
                            }
                            ForEach(model.cart) { line in
                                item(line)
                                Divider()
                            }
                        }
                        .padding(.horizontal, 18)
                    }
                    .refreshable { await refresh() }
                }
                footer
            }
            .background(Color.paper)
            .foregroundStyle(Color.pine)
            .navigationTitle("Košarica")
            .navigationBarTitleDisplayMode(.inline)
            .task { await refresh() }
            .toolbar {
                ToolbarItem(placement: .cancellationAction) {
                    Button("Zatvori") { dismiss() }
                }
            }
        }
    }

    private func refresh() async {
        guard !checking, !model.cart.isEmpty else { return }
        checking = true
        defer { checking = false }
        failed = false
        do { changed = try await model.checkCart() }
        catch { failed = !Task.isCancelled }
    }

    private func item(_ line: CartLine) -> some View {
        let book = line.book
        return VStack(spacing: 8) {
            Button {
                dismiss()
                if case .detail(let current) = model.path.last, current.id == book.id { return }
                if case .reviewedBook(let current, _) = model.path.last, current.id == book.id { return }
                model.path.append(.detail(book))
            } label: {
                summary(line)
            }
            .buttonStyle(.plain)
            .accessibilityHint("Otvori detalje izdanja")
            quantityControls(line)
        }
        .padding(.vertical, 16)
    }

    private func summary(_ line: CartLine) -> some View {
        let book = line.book
        return HStack(alignment: .top, spacing: 14) {
            BookArtwork(book: book)
                .frame(width: 84)
            VStack(alignment: .leading, spacing: 5) {
                Text(book.title)
                    .font(.biblosHeadline)
                if !book.author.isEmpty {
                    Text(book.author).font(.biblosSecondary).foregroundStyle(.secondary)
                }
                if line.limit == 0 {
                    Text("Nije dostupno. Nije uračunato u iznos.")
                        .font(.biblosNote).foregroundStyle(.secondary)
                } else if let cents = book.priceCents {
                    Text(Shop.euros(cents * line.quantity))
                        .font(.biblosHeadline).monospacedDigit().padding(.top, 4)
                    if line.quantity > 1 {
                        Text("\(line.quantity) × \(Shop.euros(cents))")
                            .font(.biblosNote).foregroundStyle(.secondary)
                    }
                } else {
                    Text("Cijena nije dostupna").font(.biblosNote)
                }
            }
            .frame(maxWidth: .infinity, alignment: .leading)
            Image(systemName: "chevron.right").font(.footnote.weight(.medium))
                .foregroundStyle(.secondary).padding(.top, 5)
        }
        .multilineTextAlignment(.leading)
        .contentShape(Rectangle())
    }

    private func quantityControls(_ line: CartLine) -> some View {
        let book = line.book
        return HStack(spacing: 12) {
            Text("Količina \(line.quantity)").font(.biblosSecondary).monospacedDigit()
            if line.limit > 1 {
                Stepper(value: Binding(
                    get: { line.quantity },
                    set: { model.setQuantity($0, for: book) }
                ), in: 1...line.limit) {
                    Text("Količina za \(book.title)")
                }
                .labelsHidden()
                .accessibilityValue(Text("\(line.quantity)"))
            }
            Spacer(minLength: 0)
            Button(role: .destructive) {
                model.setQuantity(0, for: book)
            } label: {
                Image(systemName: "trash").frame(width: 44, height: 44)
            }
            .accessibilityLabel("Ukloni iz košarice, \(book.title)")
        }
    }

    private var footer: some View {
        VStack(spacing: 16) {
            if !model.cart.isEmpty {
                HStack {
                    Text("Ukupno")
                    Spacer()
                    if model.cart.allSatisfy({ $0.book.priceCents != nil }) {
                        Text(Shop.euros(model.cartTotalCents)).monospacedDigit()
                    } else {
                        Text("Nedostupno")
                    }
                }
                .font(.biblosSection)
                .accessibilityElement(children: .combine)
            }
            Button { dismiss() } label: {
                Text("Nastavi pregledavati")
                    .font(.biblosHeadline).frame(maxWidth: .infinity, minHeight: 34)
            }
            .buttonStyle(.borderedProminent)
            .tint(Color.pine)
            .foregroundStyle(.white)
        }
        .padding(18)
        .background(.white.shadow(.drop(color: .black.opacity(0.05), radius: 8, y: -3)),
                    ignoresSafeAreaEdges: .bottom)
    }
}
