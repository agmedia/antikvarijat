import SwiftUI

// Use the iOS Avenir Next faces with Dynamic Type across the storefront.
extension Font {
    static let biblosTitle = Font.custom("AvenirNext-Bold", size: 27, relativeTo: .title)
    static let biblosSection = Font.custom("AvenirNext-Bold", size: 22, relativeTo: .title2)
    static let biblosSubheading = Font.custom("AvenirNext-DemiBold", size: 20, relativeTo: .title3)
    static let biblosHeadline = Font.custom("AvenirNext-DemiBold", size: 17, relativeTo: .headline)
    static let biblosByline = Font.custom("AvenirNext-Medium", size: 16, relativeTo: .callout)
    static let biblosPrice = Font.custom("AvenirNext-Bold", size: 21, relativeTo: .title2)
    static let biblosBody = Font.custom("AvenirNext-Regular", size: 17, relativeTo: .body)
    static let biblosMedium = Font.custom("AvenirNext-Medium", size: 17, relativeTo: .body)
    static let biblosSecondary = Font.custom("AvenirNext-Medium", size: 15, relativeTo: .subheadline)
    static let biblosAction = Font.custom("AvenirNext-DemiBold", size: 15, relativeTo: .subheadline)
    static let biblosCaption = Font.custom("AvenirNext-DemiBold", size: 13, relativeTo: .footnote)
    static let biblosNote = Font.custom("AvenirNext-Medium", size: 13, relativeTo: .footnote)
}
