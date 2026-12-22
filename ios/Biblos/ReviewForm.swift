import SwiftUI

struct ReviewForm: View {
    let bookID: Int

    private enum Step { case writing, verification, success }
    private enum Field { case name, email, title, comment, code }

    @Environment(\.dismiss) private var dismiss
    @FocusState private var focused: Field?
    @State private var draft = ReviewDraft()
    @State private var step = Step.writing
    @State private var code = ""
    @State private var sending = false
    @State private var message: String?

    private var commentLength: Int {
        draft.body.trimmingCharacters(in: .whitespacesAndNewlines).unicodeScalars.count
    }

    var body: some View {
        NavigationStack {
            ScrollView {
                VStack(alignment: .leading, spacing: 22) {
                    switch step {
                    case .writing: editor
                    case .verification: verification
                    case .success: success
                    }
                    if step != .success {
                        Button(action: submit) {
                            HStack {
                                if sending { ProgressView().tint(Color.paper) }
                                Text(sending ? "Slanje…" : step == .writing ? "Pošalji komentar" : "Potvrdi i pošalji")
                            }
                            .font(.biblosHeadline)
                            .foregroundStyle(Color.paper)
                            .padding(.vertical, 12)
                            .frame(maxWidth: .infinity, minHeight: 50)
                            .background(Color.pine, in: Capsule())
                        }
                    }
                }
                .disabled(sending)
                .padding(22)
            }
            .scrollDismissesKeyboard(.interactively)
            .foregroundStyle(Color.pine)
            .background(Color.paper.ignoresSafeArea())
            .navigationBarTitleDisplayMode(.inline)
            .toolbar {
                ToolbarItem(placement: .cancellationAction) {
                    Button("Zatvori", systemImage: "xmark") { dismiss() }
                        .labelStyle(.iconOnly)
                        .disabled(sending)
                }
                ToolbarItem(placement: .principal) {
                    Text(step == .writing ? "Napiši komentar" : step == .verification ? "Potvrda e-pošte" : "Tvoj komentar")
                        .font(.biblosSubheading)
                        .accessibilityAddTraits(.isHeader)
                }
                ToolbarItemGroup(placement: .keyboard) {
                    Spacer()
                    Button("Sakrij tipkovnicu", systemImage: "keyboard.chevron.compact.down") { focused = nil }
                        .labelStyle(.iconOnly)
                }
            }
            .alert("Provjeri komentar", isPresented: Binding(
                get: { message != nil }, set: { if !$0 { message = nil } }
            )) {
                Button("U redu", role: .cancel) {}
            } message: {
                Text(verbatim: message ?? "")
            }
        }
        .tint(Color.pine)
        .interactiveDismissDisabled(sending)
    }

    @ViewBuilder private var editor: some View {
        VStack(alignment: .leading, spacing: 8) {
            Text("Tvoja ocjena").font(.biblosHeadline)
            HStack(spacing: 4) {
                ForEach(1...5, id: \.self) { score in
                    Button { draft.rating = score } label: {
                        Image(systemName: score <= draft.rating ? "star.fill" : "star")
                            .font(.system(size: 28))
                            .foregroundStyle(Color(red: 0.66, green: 0.49, blue: 0.17))
                            .frame(width: 44, height: 44)
                            .contentShape(Rectangle())
                    }
                    .buttonStyle(.plain)
                    .accessibilityLabel("Ocjena \(score) od 5")
                    .accessibilityAddTraits(score == draft.rating ? .isSelected : [])
                }
            }
            .sensoryFeedback(.selection, trigger: draft.rating)
        }

        field("Ime za prikaz", hint: "Ovo će ime biti vidljivo uz komentar.") {
            TextField("Ime ili nadimak", text: $draft.reviewer_name)
                .textContentType(.nickname).textInputAutocapitalization(.words)
                .focused($focused, equals: .name)
                .submitLabel(.next).onSubmit { focused = .email }
        }
        field("E-pošta", hint: "Tvoja adresa neće biti javno prikazana.") {
            TextField("Adresa e-pošte", text: $draft.reviewer_email)
                .keyboardType(.emailAddress).textContentType(.emailAddress)
                .textInputAutocapitalization(.never).autocorrectionDisabled()
                .focused($focused, equals: .email)
                .submitLabel(.next).onSubmit { focused = .title }
        }
        field("Naslov (neobavezno)") {
            TextField("Naslov komentara", text: $draft.title)
                .focused($focused, equals: .title)
                .submitLabel(.next).onSubmit { focused = .comment }
        }
        VStack(spacing: 8) {
            field("Komentar") {
                TextField("Kakav je tvoj dojam o knjizi?", text: $draft.body, axis: .vertical)
                    .lineLimit(5...12)
                    .focused($focused, equals: .comment)
            }
            HStack {
                Text("Najmanje 10 znakova")
                Spacer()
                Text("\(commentLength) / 5.000").monospacedDigit()
            }
            .font(.biblosNote)
            .foregroundStyle(commentLength > 5000 ? Color.red : Color.secondary)
        }
        Text(submissionHint).font(.biblosSecondary).foregroundStyle(.secondary)
    }

    private var submissionHint: String {
        #if DEBUG && targetEnvironment(simulator)
        "Komentar će biti vidljiv nakon odobrenja."
        #else
        "Na tvoju adresu stići će potvrdni kod. Komentar će biti vidljiv nakon odobrenja."
        #endif
    }

    private func field<Content: View>(_ label: String, hint: String? = nil,
                                      @ViewBuilder content: () -> Content) -> some View {
        VStack(alignment: .leading, spacing: 8) {
            Text(label).font(.biblosAction)
            content()
                .accessibilityLabel(label)
                .padding(.horizontal, 14).padding(.vertical, 12)
                .frame(maxWidth: .infinity, minHeight: 48, alignment: .leading)
                .background(Color.pine.opacity(0.055), in: RoundedRectangle(cornerRadius: 13))
            if let hint {
                Text(hint).font(.biblosNote).foregroundStyle(.secondary)
            }
        }
    }

    @ViewBuilder private var verification: some View {
        VStack(alignment: .leading, spacing: 8) {
            Text("Upiši šesteroznamenkasti kôd koji je poslan na adresu")
            Text(verbatim: draft.reviewer_email).fontWeight(.semibold)
            Button("Uredi podatke") {
                code = ""
                step = .writing
            }.padding(.vertical, 6)
        }
        field("Potvrdni kôd") {
            TextField("6 znamenki", text: $code)
                .keyboardType(.numberPad)
                .textContentType(.oneTimeCode)
                .font(.title2.monospacedDigit())
                .focused($focused, equals: .code)
                .onAppear { focused = .code }
        }
        Text("Kod vrijedi 10 minuta. Ako nije stigao, nakon jedne minute odaberi Uredi podatke i ponovno pošalji komentar.")
            .font(.biblosNote).foregroundStyle(.secondary)
    }

    private var success: some View {
        VStack(spacing: 18) {
            Image(systemName: "checkmark.circle").font(.system(size: 52)).accessibilityHidden(true)
            Text("Hvala na komentaru!").font(.biblosSection)
            Text("Komentar je poslan na odobrenje. Nakon odobrenja bit će vidljiv uz knjigu.")
                .foregroundStyle(.secondary)
            Button("Gotovo") { dismiss() }.buttonStyle(.borderedProminent).controlSize(.large)
        }
        .multilineTextAlignment(.center)
        .frame(maxWidth: .infinity)
        .padding(.vertical, 40)
    }

    private func submit() {
        guard !sending, step != .success else { return }
        focused = nil
        draft.reviewer_name = draft.reviewer_name.trimmingCharacters(in: .whitespacesAndNewlines)
        draft.reviewer_email = draft.reviewer_email.trimmingCharacters(in: .whitespacesAndNewlines)
        draft.title = draft.title.trimmingCharacters(in: .whitespacesAndNewlines)
        draft.body = draft.body.trimmingCharacters(in: .whitespacesAndNewlines)

        guard (1...5).contains(draft.rating) else {
            message = "Odaberi ocjenu od jedne do pet zvjezdica."
            return
        }
        guard (1...191).contains(draft.reviewer_name.unicodeScalars.count) else {
            message = "Upiši ime za prikaz do 191 znaka."
            return
        }
        guard draft.reviewer_email.unicodeScalars.count <= 191,
              draft.reviewer_email.range(of: #"^[^\s@]+@[^\s@]+\.[^\s@]+$"#, options: .regularExpression) != nil else {
            message = "Upiši ispravnu adresu e-pošte."
            return
        }
        guard draft.title.unicodeScalars.count <= 191 else {
            message = "Skrati naslov na najviše 191 znak."
            return
        }
        guard (10...5000).contains(commentLength) else {
            message = "Komentar treba imati od 10 do 5.000 znakova."
            return
        }
        var review = draft
        if step == .verification {
            let digits = code.filter { !$0.isWhitespace }
            guard digits.count == 6, digits.allSatisfy({ $0.isASCII && $0.isNumber }) else {
                message = "Upiši svih šest znamenki iz poruke."
                return
            }
            review.code = digits
        }

        sending = true
        Task {
            defer { sending = false }
            do {
                let receipt = try await HomeClient.submitReview(bookID: bookID, review: review)
                switch receipt.status {
                case "pending":
                    step = .success
                    draft = ReviewDraft()
                    code = ""
                case "code_required":
                    step = .verification
                    code = ""
                default:
                    message = "Slanje komentara nije potvrđeno. Pokušaj ponovno."
                }
            } catch let error as ReviewValidationError {
                message = error.message
            } catch StoreError.tooManyRequests {
                message = "Previše pokušaja. Pričekaj malo pa pokušaj ponovno."
            } catch {
                message = "Slanje nije potvrđeno. Provjeri internetsku vezu i pokušaj ponovno."
            }
        }
    }
}
