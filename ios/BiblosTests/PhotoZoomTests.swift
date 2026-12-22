import UIKit
import XCTest
@testable import Biblos

final class PhotoZoomTests: XCTestCase {
    func testLandscapeMapFitsWidthAndCentersVertically() {
        let viewport = CGSize(width: 400, height: 800)
        let fitted = PhotoZoom.fittedSize(CGSize(width: 1400, height: 700), in: viewport)

        XCTAssertEqual(fitted, CGSize(width: 400, height: 200))
        XCTAssertEqual(PhotoZoom.insets(for: fitted, in: viewport),
                       UIEdgeInsets(top: 300, left: 0, bottom: 300, right: 0))
    }

    func testPortraitFitsHeightAndCentersHorizontally() {
        let viewport = CGSize(width: 800, height: 400)
        let fitted = PhotoZoom.fittedSize(CGSize(width: 700, height: 1400), in: viewport)

        XCTAssertEqual(fitted, CGSize(width: 200, height: 400))
        XCTAssertEqual(PhotoZoom.insets(for: fitted, in: viewport),
                       UIEdgeInsets(top: 0, left: 300, bottom: 0, right: 300))
    }

    func testZoomClampsScaleAndRemovesInsetsForOversizedContent() {
        XCTAssertEqual(PhotoZoom.clamped(0.5), 1)
        XCTAssertEqual(PhotoZoom.clamped(3), 3)
        XCTAssertEqual(PhotoZoom.clamped(10), 8)

        let viewport = CGSize(width: 400, height: 800)
        let zoomed = CGSize(width: 3200, height: 1600)
        XCTAssertEqual(PhotoZoom.insets(for: zoomed, in: viewport), .zero)
    }
}
