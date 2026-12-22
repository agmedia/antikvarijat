import SwiftUI

struct EditionHeading: View {
    let title: String

    var body: some View {
        Text(title)
            .font(.biblosSection)
            .fixedSize(horizontal: false, vertical: true)
            .accessibilityAddTraits(.isHeader)
    }
}

struct EditionDescription: View {
    let item: BookDetail
    @AppStorage("biblos.readingSize") private var readingSize = 17
    @State private var reading = false

    private var textSize: CGFloat { CGFloat(min(23, max(17, readingSize))) }

    private var readingFont: Font {
        .custom("AvenirNext-Regular", size: textSize, relativeTo: .body)
    }

    private var headingFont: Font {
        .custom("AvenirNext-DemiBold", size: textSize + 3, relativeTo: .title3)
    }

    var body: some View {
        VStack(alignment: .leading, spacing: 14) {
            HStack(spacing: 10) {
                EditionHeading(title: "Opis")
                Spacer()
                Button { reading = true } label: {
                    Image(systemName: "book").frame(width: 44, height: 44)
                }
                .accessibilityLabel("Čitaj opis preko cijelog zaslona")
                fontMenu
            }
            bodyText
        }
        .frame(maxWidth: .infinity, alignment: .leading)
        .fullScreenCover(isPresented: $reading) {
            NavigationStack {
                ScrollView {
                    VStack(alignment: .leading, spacing: 20) {
                        Text(verbatim: item.book.title)
                            .font(.biblosTitle)
                            .fixedSize(horizontal: false, vertical: true)
                            .accessibilityAddTraits(.isHeader)
                        if !item.book.author.isEmpty {
                            Text(verbatim: item.book.author).font(.biblosHeadline)
                        }
                        Divider()
                        bodyText
                    }
                    .frame(maxWidth: .infinity, alignment: .leading)
                    .padding(24)
                }
                .background(Color.paper.ignoresSafeArea())
                .foregroundStyle(Color.pine)
                .navigationTitle("Opis izdanja")
                .navigationBarTitleDisplayMode(.inline)
                .toolbar {
                    ToolbarItem(placement: .principal) {
                        Text("Opis izdanja").font(.biblosHeadline)
                    }
                    ToolbarItem(placement: .cancellationAction) {
                        Button("Zatvori", systemImage: "xmark") { reading = false }
                    }
                    ToolbarItem(placement: .topBarTrailing) { fontMenu }
                }
            }
            .tint(Color.pine)
        }
    }

    private var fontMenu: some View {
        Menu {
            Picker("Veličina teksta", selection: $readingSize) {
                Text("Uobičajeno").tag(17)
                Text("Veće").tag(20)
                Text("Najveće").tag(23)
            }
        } label: {
            Image(systemName: "textformat.size")
                .font(.body.weight(.medium))
                .frame(width: 46, height: 34)
                .background(Color.pine.opacity(0.06), in: Capsule())
                .frame(height: 44)
                .contentShape(Rectangle())
        }
        .accessibilityLabel("Veličina teksta opisa")
    }

    private var bodyText: some View {
        VStack(alignment: .leading, spacing: 14) {
            if let blocks = item.content, !blocks.isEmpty {
                ForEach(blocks.indices, id: \.self) { i in
                    block(blocks[i])
                }
            } else {
                paragraph(item.description)
            }
        }
        .frame(maxWidth: .infinity, alignment: .leading)
    }

    private func paragraph(_ text: String) -> some View {
        Text(verbatim: text)
            .font(readingFont)
            .lineSpacing(readingSize >= 20 ? 7 : 5)
            .foregroundStyle(Color.pine.opacity(0.92))
            .fixedSize(horizontal: false, vertical: true)
            .textSelection(.enabled)
    }

    @ViewBuilder private func block(_ block: BookContentBlock) -> some View {
        let text = block.text ?? ""
        switch block.type {
        case "heading":
            Text(verbatim: text)
                .font(headingFont)
                .lineSpacing(3)
                .fixedSize(horizontal: false, vertical: true)
                .accessibilityAddTraits(.isHeader)
                .padding(.top, 4)
        case "quote":
            paragraph(text).italic().padding(.leading, 14)
                .overlay(alignment: .leading) { Capsule().fill(Color.brass).frame(width: 3) }
        case "listItem":
            HStack(alignment: .firstTextBaseline, spacing: 10) {
                Text("•").font(readingFont).foregroundStyle(Color.pine).accessibilityHidden(true)
                paragraph(text)
            }
        case "table":
            if let rows = block.rows, rows.contains(where: { !$0.isEmpty }) {
                EditionTable(rows: rows, hasHeader: block.hasHeader == true, size: textSize)
            }
        default: paragraph(text)
        }
    }
}

private struct EditionTable: View {
    let rows: [[String]]
    let hasHeader: Bool
    let size: CGFloat
    @Environment(\.dynamicTypeSize) private var typeSize
    @ScaledMetric(relativeTo: .body) private var columnWidth: CGFloat = 154

    var body: some View {
        let count = rows.map(\.count).max() ?? 0
        let numeric = (0..<count).map { column in
            let values = rows.dropFirst(hasHeader ? 1 : 0).compactMap { row -> String? in
                guard row.indices.contains(column), !row[column].isEmpty else { return nil }
                return row[column]
            }
            return !values.isEmpty && values.allSatisfy {
                $0.contains(where: \.isNumber) && !$0.contains(where: \.isLetter)
            }
        }
        let wide = count > 2 || (count > 1 && typeSize.isAccessibilitySize)
        if wide {
            ScrollView(.horizontal) {
                table(numeric: numeric, wide: true).padding(.bottom, 8)
            }
            .scrollIndicators(.visible)
            .accessibilityHint("Pomiči tablicu vodoravno za ostale stupce")
        } else {
            table(numeric: numeric, wide: false)
        }
    }

    private func table(numeric: [Bool], wide: Bool) -> some View {
        let width = min(300, columnWidth * size / 17)
        return Grid(alignment: .topLeading, horizontalSpacing: 0, verticalSpacing: 0) {
            ForEach(rows.indices, id: \.self) { row in
                let header = hasHeader && row == 0
                GridRow(alignment: .firstTextBaseline) {
                    ForEach(numeric.indices, id: \.self) { column in
                        let right = numeric[column]
                        let value = rows[row].indices.contains(column) ? rows[row][column] : ""
                        Text(verbatim: value)
                            .font(.custom(header ? "AvenirNext-DemiBold" : "AvenirNext-Regular",
                                          size: size, relativeTo: .body))
                            .monospacedDigit()
                            .lineSpacing(3)
                            .multilineTextAlignment(right ? .trailing : .leading)
                            .fixedSize(horizontal: false, vertical: true)
                            .frame(maxWidth: .infinity, alignment: right ? .trailing : .leading)
                            .padding(.horizontal, 13).padding(.vertical, 11)
                            .frame(width: wide ? (right ? width * 0.74 : width) : nil)
                            .textSelection(.enabled)
                            .accessibilityAddTraits(header ? .isHeader : [])
                    }
                }
                .background(header ? Color.pine.opacity(0.11) : rowShade(row - (hasHeader ? 1 : 0)))
            }
        }
        .foregroundStyle(Color.pine)
        .editionTableSurface()
    }
}

private func rowShade(_ index: Int) -> Color {
    index.isMultiple(of: 2) ? .clear : Color.pine.opacity(0.04)
}

private extension View {
    func editionTableSurface() -> some View {
        let shape = RoundedRectangle(cornerRadius: 14, style: .continuous)
        return background(Color.white).clipShape(shape)
            .overlay { shape.strokeBorder(Color.pine.opacity(0.075), lineWidth: 1) }
    }
}

struct EditionSpecs: View {
    let detail: BookDetail
    @Environment(ShopModel.self) private var model
    @Environment(\.dynamicTypeSize) private var typeSize
    @ScaledMetric(relativeTo: .subheadline) private var labelWidth: CGFloat = 124

    private enum Group: String, CaseIterable {
        case publication = "Izdavački podaci"
        case copy = "Primjerak"
        case purchase = "Kupnja"

        static func section(for spec: BookSpec) -> Self {
            switch spec.label {
            case "Nakladnik", "Prevoditelj", "Godina izdanja", "Mjesto izdavanja", "ISBN":
                return .publication
            case "Dostava", "Rok dostave":
                return .purchase
            default:
                return spec.label.hasPrefix("Cijena na ") ? .purchase : .copy
            }
        }
    }

    var body: some View {
        let groups = Dictionary(grouping: detail.specs, by: Group.section)
        VStack(alignment: .leading, spacing: 15) {
            EditionHeading(title: "Podaci o izdanju")
            VStack(alignment: .leading, spacing: 0) {
                ForEach(Group.allCases, id: \.self) { group in
                    if let specs = groups[group] {
                        if groups.count > 1 {
                            Text(group.rawValue)
                                .font(.biblosCaption)
                                .foregroundStyle(Color.pine.opacity(0.82))
                                .frame(maxWidth: .infinity, alignment: .leading)
                                .padding(.horizontal, 15).padding(.vertical, 10)
                                .background(Color.pine.opacity(0.085))
                                .accessibilityAddTraits(.isHeader)
                        }
                        ForEach(specs.indices, id: \.self) { index in
                            row(specs[index]).background(rowShade(index))
                        }
                    }
                }
            }
            .editionTableSurface()
        }
        .foregroundStyle(Color.pine)
    }

    @ViewBuilder private func row(_ spec: BookSpec) -> some View {
        if spec.label == "Nakladnik", let id = detail.publisherId {
            Button {
                model.path.append(.contributorBooks(.publishers, Contributor(id: id, title: spec.value)))
            } label: {
                HStack(spacing: 0) {
                    fields(spec)
                    Image(systemName: "chevron.right")
                        .font(.caption.weight(.semibold))
                        .foregroundStyle(Color.pine.opacity(0.65))
                        .padding(.trailing, 15)
                        .accessibilityHidden(true)
                }
                .contentShape(Rectangle())
            }
            .buttonStyle(.plain)
            .accessibilityHint("Otvori knjige nakladnika")
        } else {
            fields(spec)
        }
    }

    private func fields(_ spec: BookSpec) -> some View {
        let stacked = typeSize >= .xxLarge || spec.label.count > 18
        let layout = stacked
            ? AnyLayout(VStackLayout(alignment: .leading, spacing: 4))
            : AnyLayout(HStackLayout(alignment: .firstTextBaseline, spacing: 12))
        return layout {
            Text(verbatim: spec.label)
                .font(.biblosSecondary)
                .foregroundStyle(Color.pine.opacity(0.72))
                .fixedSize(horizontal: false, vertical: true)
                .frame(width: stacked ? nil : labelWidth, alignment: .leading)
            Text(verbatim: spec.value)
                .font(.biblosMedium)
                .monospacedDigit()
                .multilineTextAlignment(.leading)
                .fixedSize(horizontal: false, vertical: true)
                .frame(maxWidth: .infinity, alignment: .leading)
                .textSelection(.enabled)
        }
        .padding(.horizontal, 15).padding(.vertical, 12)
        .frame(maxWidth: .infinity, minHeight: 46, alignment: .leading)
        .accessibilityElement(children: .combine)
    }
}
