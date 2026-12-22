import SwiftUI

enum CatalogSort: String, CaseIterable {
    case newest, popular, priceAsc, priceDesc

    var title: String {
        switch self {
        case .newest: "Najnovije"
        case .popular: "Najgledanije"
        case .priceAsc: "Najniža cijena"
        case .priceDesc: "Najviša cijena"
        }
    }
}

struct CatalogFilters: Hashable {
    var minPrice: Int?
    var maxPrice: Int?
    var yearFrom: Int?
    var yearTo: Int?
    var subcategory: ShopCategory?

    var count: Int {
        [minPrice, maxPrice, yearFrom, yearTo].compactMap { $0 }.count + (subcategory == nil ? 0 : 1)
    }

    var queryItems: [URLQueryItem] {
        [("minPrice", minPrice), ("maxPrice", maxPrice), ("yearFrom", yearFrom), ("yearTo", yearTo)]
            .compactMap { name, amount in
                guard let amount else { return nil }
                return URLQueryItem(name: name, value: String(amount))
            }
    }
}

struct CatalogFilterSheet: View {
    @Environment(\.dismiss) private var dismiss
    @Environment(\.dynamicTypeSize) private var typeSize
    @Binding var filters: CatalogFilters
    let children: [ShopCategory]
    @State private var minimum = ""
    @State private var maximum = ""
    @State private var fromYear = ""
    @State private var toYear = ""
    @State private var child: ShopCategory?
    @State private var message: String?
    @FocusState private var focused: Field?
    private let currentYear = Calendar(identifier: .gregorian).component(.year, from: Date())

    private enum Field { case minimum, maximum, fromYear, toYear }

    private var hasInput: Bool {
        child != nil || [minimum, maximum, fromYear, toYear].contains { !$0.isEmpty }
    }

    var body: some View {
        NavigationStack {
            ScrollView {
                VStack(alignment: .leading, spacing: 26) {
                    if !children.isEmpty {
                        VStack(alignment: .leading, spacing: 12) {
                            heading("Potkategorija")
                            Menu {
                                Picker("Potkategorija", selection: $child) {
                                    Text("Sve potkategorije").tag(nil as ShopCategory?)
                                    ForEach(children) { item in
                                        Text(item.title).tag(item as ShopCategory?)
                                    }
                                }
                            } label: {
                                HStack {
                                    Text(child?.title ?? "Sve potkategorije")
                                        .multilineTextAlignment(.leading)
                                    Spacer()
                                    Image(systemName: "chevron.up.chevron.down").font(.footnote.weight(.medium))
                                }
                                .padding(.horizontal, 15).padding(.vertical, 12)
                                .frame(minHeight: 50)
                                .background(Color.pine.opacity(0.055), in: RoundedRectangle(cornerRadius: 13))
                            }
                            .accessibilityLabel("Potkategorija")
                            .accessibilityValue(child?.title ?? "Sve potkategorije")
                        }
                    }
                    VStack(alignment: .leading, spacing: 12) {
                        heading("Cijena u eurima")
                        rangeLayout {
                            field("Od", input: $minimum, id: .minimum)
                            field("Do", input: $maximum, id: .maximum)
                        }
                    }
                    VStack(alignment: .leading, spacing: 12) {
                        heading("Godina izdanja")
                        rangeLayout {
                            field("Od", input: $fromYear, id: .fromYear)
                            field("Do", input: $toYear, id: .toYear)
                        }
                    }
                }
                .padding(22)
            }
            .scrollDismissesKeyboard(.immediately)
            .safeAreaInset(edge: .bottom, spacing: 0) {
                VStack(spacing: 10) {
                    if let message {
                        Text(message).foregroundStyle(.red).font(.biblosNote)
                            .frame(maxWidth: .infinity, alignment: .leading)
                    }
                    Button {
                        focused = nil
                        apply()
                    } label: {
                        Text("Prikaži rezultate").font(.biblosHeadline)
                            .foregroundStyle(Color.paper)
                            .padding(.vertical, 12)
                            .frame(maxWidth: .infinity, minHeight: 50)
                            .background(Color.pine, in: Capsule())
                    }
                }
                .padding(.horizontal, 22).padding(.vertical, 12)
                .background(Color.paper)
            }
            .foregroundStyle(Color.pine)
            .background(Color.paper.ignoresSafeArea())
            .navigationTitle("Filtri").navigationBarTitleDisplayMode(.inline)
            .toolbar {
                ToolbarItem(placement: .cancellationAction) {
                    Button("Odustani", systemImage: "xmark") { dismiss() }
                        .labelStyle(.iconOnly)
                }
                ToolbarItem(placement: .principal) {
                    Text("Filtri").font(.biblosSubheading)
                        .accessibilityAddTraits(.isHeader)
                }
                ToolbarItem(placement: .topBarTrailing) {
                    Button("Očisti") {
                        focused = nil
                        reset()
                    }
                    .disabled(!hasInput)
                    .accessibilityLabel("Očisti sva polja")
                }
                ToolbarItemGroup(placement: .keyboard) {
                    Spacer()
                    Button("Sakrij tipkovnicu", systemImage: "keyboard.chevron.compact.down") { focused = nil }
                        .labelStyle(.iconOnly)
                }
            }
        }
        .tint(Color.pine)
        .onAppear {
            minimum = displayPrice(filters.minPrice)
            maximum = displayPrice(filters.maxPrice)
            fromYear = filters.yearFrom.map(String.init) ?? ""
            toYear = filters.yearTo.map(String.init) ?? ""
            child = filters.subcategory
        }
    }

    private var rangeLayout: AnyLayout {
        typeSize >= .xxLarge ? AnyLayout(VStackLayout(spacing: 10)) : AnyLayout(HStackLayout(spacing: 12))
    }

    private func heading(_ title: String) -> some View {
        HStack(spacing: 10) {
            Capsule().fill(Color.brass).frame(width: 3, height: 18)
            Text(title).font(.biblosHeadline)
                .accessibilityAddTraits(.isHeader)
        }
    }

    private func field(_ label: String, input: Binding<String>, id: Field) -> some View {
        let price = id == .minimum || id == .maximum
        return HStack(spacing: 8) {
            Text(label).font(.biblosSecondary).foregroundStyle(.secondary)
                .fixedSize(horizontal: true, vertical: false)
                .accessibilityHidden(true)
            TextField(price ? "0,00" : "Godina", text: input)
                .focused($focused, equals: id)
                .keyboardType(price ? .decimalPad : .numberPad)
                .multilineTextAlignment(.trailing)
                .accessibilityLabel((price ? "Cijena " : "Godina ") + label.lowercased())
                .onChange(of: input.wrappedValue) { message = nil }
        }
        .padding(.horizontal, 14).padding(.vertical, 12)
        .frame(maxWidth: .infinity, minHeight: 50)
        .background(Color.pine.opacity(0.055), in: RoundedRectangle(cornerRadius: 13))
        .overlay {
            RoundedRectangle(cornerRadius: 13)
                .stroke(focused == id ? Color.pine : Color.clear, lineWidth: 1.5)
        }
        .contentShape(Rectangle())
        .onTapGesture { focused = id }
    }

    private func reset() {
        minimum = ""
        maximum = ""
        fromYear = ""
        toYear = ""
        child = nil
        message = nil
    }

    private func displayPrice(_ cents: Int?) -> String {
        guard let cents else { return "" }
        return String(format: "%d,%02d", cents / 100, cents % 100)
    }

    private func cents(_ input: String) -> Int? {
        let text = input.replacingOccurrences(of: ",", with: ".")
        guard text.range(of: #"^[0-9]{1,7}(\.[0-9]{1,2})?$"#, options: .regularExpression) != nil,
              let value = Decimal(string: text, locale: Locale(identifier: "en_US_POSIX")),
              value <= 1_000_000 else { return nil }
        return NSDecimalNumber(decimal: value * 100).intValue
    }

    private func apply() {
        let low = cents(minimum)
        let high = cents(maximum)
        guard (minimum.isEmpty || low != nil) && (maximum.isEmpty || high != nil) else {
            message = "Cijenu upiši u eurima s najviše dvije decimale."
            return
        }
        if let low, let high, low > high {
            message = "Donja cijena mora biti manja ili jednaka gornjoj."
            return
        }
        for year in [fromYear, toYear] where !year.isEmpty {
            guard let number = Int(year), (1000...currentYear).contains(number) else {
                message = "Godina mora biti između 1000 i \(currentYear)."
                return
            }
        }
        if let from = Int(fromYear), let to = Int(toYear), from > to {
            message = "Početna godina ne može biti veća od završne."
            return
        }
        filters = CatalogFilters(minPrice: low, maxPrice: high, yearFrom: Int(fromYear),
                                 yearTo: Int(toYear), subcategory: child)
        dismiss()
    }
}

struct CatalogFilterTags: View {
    @Binding var filters: CatalogFilters

    var body: some View {
        FilterTagLayout {
            if let child = filters.subcategory {
                tag(child.title, name: "potkategoriju") { filters.subcategory = nil }
            }
            if let price = range(filters.minPrice, filters.maxPrice, format: priceText) {
                tag(price + " €", name: "raspon cijena") {
                    filters.minPrice = nil
                    filters.maxPrice = nil
                }
            }
            if let years = range(filters.yearFrom, filters.yearTo, format: String.init) {
                tag(years, name: "godine izdanja", icon: "calendar") {
                    filters.yearFrom = nil
                    filters.yearTo = nil
                }
            }
            Button("Očisti sve") { filters = CatalogFilters() }
                .font(.biblosCaption)
                .frame(minHeight: 44)
                .padding(.horizontal, 4)
                .accessibilityLabel("Očisti sve filtre")
        }
        .buttonStyle(.plain)
        .foregroundStyle(Color.pine)
    }

    private func tag(_ text: String, name: String, icon: String? = nil,
                     remove: @escaping () -> Void) -> some View {
        Button(action: remove) {
            HStack(spacing: 7) {
                if let icon { Image(systemName: icon) }
                Text(text).multilineTextAlignment(.leading).fixedSize(horizontal: false, vertical: true)
                Image(systemName: "xmark").font(.caption2.weight(.bold))
            }
            .font(.biblosNote)
            .padding(.horizontal, 12).padding(.vertical, 8)
            .background(Color.brass.opacity(0.19), in: RoundedRectangle(cornerRadius: 16))
            .frame(minHeight: 44)
            .contentShape(Rectangle())
        }
        .accessibilityLabel("Ukloni \(name), \(text)")
    }

    private func priceText(_ cents: Int) -> String {
        cents % 100 == 0 ? String(cents / 100) : String(format: "%d,%02d", cents / 100, cents % 100)
    }

    private func range(_ low: Int?, _ high: Int?, format: (Int) -> String) -> String? {
        switch (low, high) {
        case let (a?, b?): a == b ? format(a) : "\(format(a))–\(format(b))"
        case let (a?, nil): "Od \(format(a))"
        case let (nil, b?): "Do \(format(b))"
        case (nil, nil): nil
        }
    }
}

// Wrap rather than hide active filters off the right edge, even at accessibility sizes.
private struct FilterTagLayout: Layout {
    func sizeThatFits(proposal: ProposedViewSize, subviews: Subviews, cache: inout ()) -> CGSize {
        arrange(width: proposal.width ?? .infinity, subviews: subviews).size
    }

    func placeSubviews(in bounds: CGRect, proposal: ProposedViewSize, subviews: Subviews, cache: inout ()) {
        let frames = arrange(width: bounds.width, subviews: subviews).frames
        for (view, frame) in zip(subviews, frames) {
            view.place(at: CGPoint(x: bounds.minX + frame.minX, y: bounds.minY + frame.minY),
                       anchor: .topLeading, proposal: ProposedViewSize(frame.size))
        }
    }

    private func arrange(width: CGFloat, subviews: Subviews) -> (size: CGSize, frames: [CGRect]) {
        var frames: [CGRect] = []
        var x: CGFloat = 0
        var y: CGFloat = 0
        var size = CGSize.zero
        for view in subviews {
            let ideal = view.sizeThatFits(.unspecified)
            let item = ideal.width > width ? view.sizeThatFits(.init(width: width, height: nil)) : ideal
            if x > 0, x + item.width > width {
                x = 0
                y = size.height + 2
            }
            let frame = CGRect(origin: CGPoint(x: x, y: y), size: item)
            frames.append(frame)
            x = frame.maxX + 8
            size.width = max(size.width, frame.maxX)
            size.height = max(size.height, frame.maxY)
        }
        return (size, frames)
    }
}
