import SwiftUI
import UIKit

enum PhotoZoom {
    static let maximum: CGFloat = 8

    static func clamped(_ scale: CGFloat) -> CGFloat {
        min(maximum, max(1, scale))
    }

    static func fittedSize(_ image: CGSize, in viewport: CGSize) -> CGSize {
        guard image.width > 0, image.height > 0 else { return .zero }
        let factor = min(viewport.width / image.width, viewport.height / image.height)
        return CGSize(width: image.width * factor, height: image.height * factor)
    }

    static func insets(for content: CGSize, in viewport: CGSize) -> UIEdgeInsets {
        let x = max(0, (viewport.width - content.width) / 2)
        let y = max(0, (viewport.height - content.height) / 2)
        return UIEdgeInsets(top: y, left: x, bottom: y, right: x)
    }
}

struct PhotoViewer: View {
    let photos: [URL?]
    let book: Book
    @Binding var page: Int
    @Environment(\.dismiss) private var dismiss
    @State private var image: UIImage?
    @State private var failed = false
    @State private var controls = PhotoControls()
    @State private var attempt = 0

    private struct RequestKey: Hashable {
        let url: URL?
        let attempt: Int
    }

    private var currentURL: URL? {
        guard photos.indices.contains(page) else { return nil }
        return photos[page] ?? Shop.imageURL(book.image)
    }

    var body: some View {
        VStack(spacing: 0) {
            HStack {
                Text("\(page + 1) / \(photos.count)").font(.biblosSecondary).monospacedDigit()
                Spacer()
                Button { dismiss() } label: {
                    Image(systemName: "xmark").frame(width: 44, height: 44)
                }
                .accessibilityLabel("Zatvori galeriju")
            }
            .padding(.horizontal, 16)

            canvas
            toolbarButtons
        }
        .foregroundStyle(.white).tint(.white)
        .background(Color.black.ignoresSafeArea())
        .task(id: RequestKey(url: currentURL, attempt: attempt)) { await load() }
    }

    private var canvas: some View {
        Group {
            if let image {
                ZoomSurface(image: image, controls: controls, move: move)
                    .id(ObjectIdentifier(image))
                    .accessibilityLabel("Fotografija \(page + 1), \(book.title)")
                    .accessibilityHint("Dvostrukim dodirom povećaj ili vrati fotografiju")
            } else if failed {
                RetryView(message: "Fotografija nije dostupna.") { attempt += 1 }
            } else {
                ProgressView("Učitavam fotografiju…").tint(.white)
            }
        }
        .frame(maxWidth: .infinity, maxHeight: .infinity)
    }

    private var toolbarButtons: some View {
        HStack(spacing: 2) {
            if photos.count > 1 {
                tool("chevron.left", "Prethodna fotografija", disabled: page == 0) { move(-1) }
                Spacer(minLength: 0)
            }
            zoomButtons
            if photos.count > 1 {
                Spacer(minLength: 0)
                tool("chevron.right", "Sljedeća fotografija", disabled: page >= photos.count - 1) { move(1) }
            }
        }
        .font(.body.weight(.medium))
        .padding(.horizontal, 16).padding(.vertical, 8)
    }

    private var zoomButtons: some View {
        HStack(spacing: 0) {
            tool("minus", "Smanji", disabled: controls.scale <= 1) { controls.set(controls.scale / 2) }
            Button { controls.set(1) } label: {
                Text(verbatim: controls.scaleLabel)
                    .font(.biblosHeadline).monospacedDigit()
                    .frame(minWidth: 62, minHeight: 44)
            }
            .accessibilityLabel("Vrati izvornu veličinu")
            .accessibilityValue("\(Int((controls.scale * 100).rounded())) posto")
            tool("plus", "Povećaj", disabled: controls.scale >= PhotoZoom.maximum) {
                controls.set(controls.scale * 2)
            }
        }
        .disabled(image == nil)
        .background(.white.opacity(0.15), in: Capsule())
    }

    private func tool(_ symbol: String, _ label: String, disabled: Bool, action: @escaping () -> Void) -> some View {
        Button(action: action) {
            Image(systemName: symbol).frame(width: 46, height: 46).contentShape(Rectangle())
        }
        .accessibilityLabel(Text(label)).disabled(disabled).opacity(disabled ? 0.35 : 1)
    }

    private func move(_ step: Int) {
        guard photos.indices.contains(page + step) else { return }
        page += step
    }

    private func load() async {
        let url = currentURL
        image = nil
        failed = false
        controls = PhotoControls()
        guard let url else {
            if Book.preview.contains(where: { $0.image == book.image }) { image = UIImage(named: book.image) }
            failed = image == nil
            return
        }
        do {
            // Use the original photograph, never the shelf thumbnail.
            let (data, response) = try await URLSession.shared.data(from: url)
            guard (response as? HTTPURLResponse)?.statusCode == 200,
                  let original = UIImage(data: data) else { throw URLError(.cannotDecodeContentData) }
            let ready = await original.byPreparingForDisplay()
            try Task.checkCancellation()
            guard currentURL == url else { return }
            image = ready ?? original
        } catch {
            if !Task.isCancelled, currentURL == url { failed = true }
        }
    }
}

@MainActor @Observable private final class PhotoControls {
    @ObservationIgnored weak var scroll: UIScrollView?
    var scale: CGFloat = 1

    var scaleLabel: String {
        Double(scale).formatted(.number.locale(Locale(identifier: "hr_HR")).precision(.fractionLength(0...1))) + "×"
    }

    func set(_ value: CGFloat) {
        guard let scroll else { return }
        let target = PhotoZoom.clamped(value)
        scroll.setZoomScale(target, animated: !UIAccessibility.isReduceMotionEnabled)
        scale = target
    }
}

private struct ZoomSurface: UIViewRepresentable {
    let image: UIImage
    let controls: PhotoControls
    let move: (Int) -> Void

    func makeUIView(context: Context) -> PhotoScroll {
        let view = PhotoScroll(frame: .zero)
        view.configure(image: image, controls: controls)
        view.move = move
        return view
    }

    func updateUIView(_ uiView: PhotoScroll, context: Context) {
        uiView.move = move
    }
}

private final class PhotoScroll: UIScrollView, UIScrollViewDelegate {
    private let photo = UIImageView()
    private var viewport = CGSize.zero
    private weak var controls: PhotoControls?
    var move: ((Int) -> Void)?

    func configure(image: UIImage, controls: PhotoControls) {
        self.controls = controls
        controls.scroll = self
        delegate = self
        minimumZoomScale = 1
        maximumZoomScale = PhotoZoom.maximum
        contentInsetAdjustmentBehavior = .never
        showsVerticalScrollIndicator = false
        showsHorizontalScrollIndicator = false
        photo.image = image
        photo.contentMode = .scaleAspectFit
        addSubview(photo)

        let tap = UITapGestureRecognizer(target: self, action: #selector(doubleTap(_:)))
        tap.numberOfTapsRequired = 2
        addGestureRecognizer(tap)
        for direction in [UISwipeGestureRecognizer.Direction.left, .right] {
            let swipe = UISwipeGestureRecognizer(target: self, action: #selector(swipe(_:)))
            swipe.direction = direction
            addGestureRecognizer(swipe)
        }
        // While fitted, one finger changes the page. A pinch always stays available.
        panGestureRecognizer.isEnabled = false
    }

    override func layoutSubviews() {
        super.layoutSubviews()
        guard viewport != bounds.size, bounds.width > 0, bounds.height > 0, let image = photo.image else { return }
        viewport = bounds.size
        let previous = zoomScale
        setZoomScale(1, animated: false)
        photo.frame = CGRect(origin: .zero, size: PhotoZoom.fittedSize(image.size, in: viewport))
        contentSize = photo.frame.size
        setZoomScale(previous, animated: false)
        centerPhoto()
        contentOffset = CGPoint(x: (contentSize.width - viewport.width) / 2,
                                y: (contentSize.height - viewport.height) / 2)
    }

    func viewForZooming(in scrollView: UIScrollView) -> UIView? { photo }

    func scrollViewDidZoom(_ scrollView: UIScrollView) {
        centerPhoto()
        panGestureRecognizer.isEnabled = zoomScale > 1
        for gesture in gestureRecognizers ?? [] where gesture is UISwipeGestureRecognizer {
            gesture.isEnabled = zoomScale <= 1 && !isZooming
        }
    }

    func scrollViewDidEndZooming(_ scrollView: UIScrollView, with view: UIView?, atScale scale: CGFloat) {
        controls?.scale = PhotoZoom.clamped(scale)
        for gesture in gestureRecognizers ?? [] where gesture is UISwipeGestureRecognizer {
            gesture.isEnabled = scale <= 1
        }
    }

    private func centerPhoto() {
        let insets = PhotoZoom.insets(for: photo.frame.size, in: bounds.size)
        if contentInset != insets { contentInset = insets }
    }

    @objc private func swipe(_ gesture: UISwipeGestureRecognizer) {
        guard zoomScale <= 1, !isZooming else { return }
        move?(gesture.direction == .left ? 1 : -1)
    }

    @objc private func doubleTap(_ gesture: UITapGestureRecognizer) {
        guard zoomScale <= 1 else { controls?.set(1); return }
        let point = gesture.location(in: photo)
        let size = CGSize(width: bounds.width / 3, height: bounds.height / 3)
        zoom(to: CGRect(x: point.x - size.width / 2, y: point.y - size.height / 2,
                        width: size.width, height: size.height),
             animated: !UIAccessibility.isReduceMotionEnabled)
        controls?.scale = 3
    }
}
