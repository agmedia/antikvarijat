import SwiftUI

struct CollectionBanners: View {
    @Environment(ShopModel.self) private var model
    @Environment(\.accessibilityReduceMotion) private var reducedMotion
    @State private var active: Slide? = .rare

    private enum Slide: CaseIterable, Identifiable {
        case rare, maps, books
        var id: Self { self }

        var title: String {
            category.title.split(separator: " ", maxSplits: 1).joined(separator: "\n")
        }

        var category: ShopCategory {
            switch self {
            case .rare: .rare
            case .maps: .maps
            case .books: .books
            }
        }

        var caption: String {
            switch self {
            case .rare: "Rijetka izdanja"
            case .maps: "Kartografija"
            case .books: "Cijeli katalog"
            }
        }

        var photo: String {
            switch self {
            case .rare: "knjige_rara_shape_left"
            case .maps: "karta_kapljica"
            case .books: "BannerKnjige"
            }
        }
    }

    var body: some View {
        VStack(spacing: 0) {
            ScrollView(.horizontal) {
                HStack(spacing: 12) {
                    ForEach(Slide.allCases) { slide in
                        banner(slide)
                            .containerRelativeFrame(.horizontal) { width, _ in
                                min(360, max(246, width * 0.755))
                            }
                            .id(slide)
                    }
                }
                .scrollTargetLayout()
            }
            .contentMargins(.horizontal, 18, for: .scrollContent)
            .scrollIndicators(.hidden)
            .scrollTargetBehavior(.viewAligned(limitBehavior: .always))
            .scrollPosition(id: $active, anchor: .center)
            .accessibilityLabel("Izdvojene zbirke")
            indicators
        }
    }

    private func banner(_ slide: Slide) -> some View {
        Button {
            model.path.append(.catalog(slide.category))
        } label: {
            Color.pine.aspectRatio(1, contentMode: .fit)
                .overlay {
                    GeometryReader { proxy in
                        let side = proxy.size.width
                        // Frame the printed detail inside the original site artwork.
                        Image(slide.photo)
                            .resizable().scaledToFill()
                            .frame(width: side, height: side)
                            .scaleEffect(slide == .books ? 1.55 : 1.60)
                            .position(x: side * (slide == .rare ? 0.65 : 0.50),
                                      y: side * (slide == .rare ? 0.22 : 0.27))
                    }
                }
                .overlay {
                    LinearGradient(stops: [
                        .init(color: .clear, location: 0.30),
                        .init(color: Color.pine.opacity(0.32), location: 0.49),
                        .init(color: Color.pine.opacity(0.95), location: 0.63),
                        .init(color: .pine, location: 0.81)
                    ], startPoint: .top, endPoint: .bottom)
                }
                .overlay(alignment: .bottomLeading) {
                    VStack(alignment: .leading, spacing: 3) {
                        HStack(spacing: 9) {
                            Rectangle().frame(width: 21, height: 1)
                            Text(slide.caption.uppercased())
                                .font(.custom("AvenirNext-DemiBold", size: 11, relativeTo: .caption))
                                .tracking(1.4)
                        }
                        .foregroundStyle(Color.brass)
                        HStack(alignment: .center, spacing: 6) {
                            Text(verbatim: slide.title)
                                .font(.custom("AvenirNext-Bold", size: 24, relativeTo: .title2))
                                .minimumScaleFactor(0.80)
                                .lineLimit(2, reservesSpace: true)
                                .multilineTextAlignment(.leading)
                                .foregroundStyle(Color.paper)
                            Spacer(minLength: 0)
                            Image(systemName: "arrow.right")
                                .font(.body.weight(.medium))
                                .frame(width: 33, height: 33)
                                .foregroundStyle(Color.pine)
                                .background(Color.paper, in: Circle())
                        }
                    }
                    .dynamicTypeSize(...DynamicTypeSize.xxLarge)
                    .padding(18)
                }
                .clipShape(RoundedRectangle(cornerRadius: 21, style: .continuous))
                .contentShape(Rectangle())
        }
        .buttonStyle(.plain)
        .accessibilityLabel(slide.category.title)
        .accessibilityHint("Otvori ponudu")
    }

    private var indicators: some View {
        HStack(spacing: 0) {
            ForEach(Slide.allCases) { slide in
                let selected = active == slide
                Button {
                    withAnimation(reducedMotion ? nil : .easeInOut(duration: 0.32)) {
                        active = slide
                    }
                } label: {
                    Capsule()
                        .fill(selected ? Color.pine : Color.brass.opacity(0.60))
                        .frame(width: 36, height: 4)
                        .frame(width: 44, height: 44)
                        .contentShape(Rectangle())
                }
                .buttonStyle(.plain)
                .accessibilityLabel(slide.category.title)
                .accessibilityHint("Prikaži banner")
                .accessibilityAddTraits(selected ? .isSelected : [])
            }
        }
    }
}
