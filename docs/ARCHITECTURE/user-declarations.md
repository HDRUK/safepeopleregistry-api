# User declarations

A Custodian can require every User (researcher) to sign a **User declaration** before they are given access to that Custodian's projects. Users can also pre-sign the declarations of Custodians they expect to work with.

The feature is behind the Pennant flag **`UserDeclarationsEnabled`**. All routes below sit behind the `feature:UserDeclarationsEnabled` middleware.

## Declaration types

| Type | Custodian provides | User signs by | Evidence kept |
|---|---|---|---|
| `embedded` | Declaration text (pasted into the configuration form) | Typing their full name in the e-form | Sealed signature record, plus a generated certificate-of-signing PDF |
| `pdf` | A PDF file (uploaded, virus-scanned) | Downloading, printing, signing, scanning and uploading it | The uploaded scan (virus-scanned) |

An `embedded` declaration can also be downloaded as a PDF. That PDF is generated on demand from the declaration text with `barryvdh/laravel-dompdf` (template: `resources/views/pdf/user-declaration.blade.php`).

## Data model

```
custodians 1──1 custodian_declarations 1──* custodian_declaration_versions 1──* user_declaration_signatures *──1 registries
                     │ validation_check_id ──> validation_checks (manual check)
```

- **`custodian_declarations`**: one row per Custodian. Holds the settings: `validity_months` (`null` = indefinite, or 6/12/24/36), `requires_manual_check`, `validation_check_id`, and `current_version_id`.
- **`custodian_declaration_versions`**: immutable once written. `version` (1, 2, 3 …), `type`, `body` (embedded), `file_id` (pdf), `content_hash` (SHA-256 of the type and the body, or of the PDF's stored bytes), `created_by`.
  A save only creates a new version when the type, body or PDF changes. Changing the validity period or the manual check does not create a version.
- **`user_declaration_signatures`**: one row per signing. Rows are never updated except for the reminder timestamps.
  Columns: `custodian_declaration_version_id`, `custodian_id` (denormalised for querying), `registry_id`, `user_id`, `method` (`typed`/`upload`), `signed_name`, `file_id` (the scan), `certificate_file_id` (the generated certificate), `signed_at`, `expires_at` (`null` = never), `content_hash`, `seal`, `ip_address`, `user_agent`, `expiry_warning_sent_at`, `expired_notified_at`.

### Signature status

A User's status for a Custodian is worked out from their **most recent** signature for that Custodian, whatever its version:

| Status | Meaning |
|---|---|
| `signed` | `expires_at` is `null` or in the future |
| `expired` | `expires_at` has passed |
| `not_signed` | No signature exists |

When a Custodian publishes a new version, existing signatures **stay valid until they expire**. New signers always sign the current version. `expires_at` is fixed when the User signs: `signed_at + validity_months` as it was at that moment.

## Digital signature (embedded)

The User types their name. The API then:

1. Checks that the typed name matches the User's profile name (`first_name last_name`). The comparison ignores case and collapses whitespace. A mismatch returns 400 with `field: signed_name`.
2. Records the signer (`user_id`, `registry_id`), `signed_at`, the `content_hash` of the exact version signed, `ip_address` and `user_agent`.
3. Seals the record. `seal = HMAC-SHA256(canonical JSON of the evidence fields, DECLARATION_SEAL_KEY)`. The key falls back to `APP_KEY`, but a dedicated key should be set in every deployed environment. If any sealed field is later changed, `seal_valid` becomes `false` on the Custodian's view.
4. Generates a **certificate of signing** PDF. It contains the declaration text, the typed name, the date, the evidence fields and the seal. The PDF is stored on the scanned disk as a `File` (type `user_declaration_certificate`).

This is a simple electronic signature with a tamper-evident audit trail. It is not an advanced or qualified signature, as there is no third-party certificate authority.

> **Data protection.** Signatures store IP addresses, user agents and (for `pdf`) scans of handwritten signatures. These are personal data. Retention and lawful basis should be confirmed with the DPO.

## Manual validation check

When `requires_manual_check` is turned on, the API creates (or re-enables) a Custodian `ValidationCheck`:

- `name = user_declaration_signed`
- `applies_to = ProjectHasUser`
- description: *Has the User signed your User declaration and is it still in date?*

The existing `ValidationCheckObserver` creates the per-project validation logs, so the check shows in the Custodian's validation checklist like any other manual check. Turning the setting off disables the check (`enabled = false`). It is never deleted, so history survives.

## API

All responses use the standard `{ "message": "success", "data": … }` envelope. Downloads stream `application/pdf` (or the scan's own type) with `Content-Disposition` exposed.

### Shared shapes

```jsonc
// DeclarationVersion
{ "id": 3, "version": 3, "type": "embedded" | "pdf", "body": "…" | null,
  "file": { "id": 9, "name": "declaration.pdf" } | null, "created_at": "ISO-8601" }

// Signature
{ "id": 7, "custodian_id": 1, "registry_id": 4, "method": "typed" | "upload",
  "signed_name": "Jane Doe" | null, "signed_at": "ISO-8601", "expires_at": "ISO-8601" | null,
  "status": "signed" | "expired",
  "version": DeclarationVersion,
  "file": { "id": 12, "name": "scan.pdf" } | null }   // the uploaded scan (upload method)
```

### Custodian endpoints

| Method | Path | Who | Notes |
|---|---|---|---|
| GET | `/api/v1/custodians/{custodianId}/declaration` | Any role in that Custodian | `data` is `null` if not configured, otherwise `{ id, custodian_id, validity_months, requires_manual_check, current_version: DeclarationVersion, updated_at }` |
| PUT | `/api/v1/custodians/{custodianId}/declaration` | `CUSTODIAN_ADMIN` of that Custodian (read-only refused) | Body: `{ type, body?, file_id?, validity_months, requires_manual_check }`. `body` is required for `embedded` (max 50,000 chars). `file_id` is required for `pdf` and must be a `processed` file of type `custodian_declaration`. Returns the same shape as GET. |
| GET | `/api/v1/custodians/{custodianId}/registries/{registryId}/declaration` | Any role in that Custodian; the User must be on one of its projects or have signed its declaration | `{ status, declaration: DeclarationVersion \| null, signature: Signature \| null, seal_valid: bool \| null }` |
| GET | `/api/v1/custodians/{custodianId}/declaration_signatures/{signatureId}/download` | As above | Certificate (typed) or scan (upload) |

A Custodian uploads its PDF through the existing `POST /api/v1/files`: `file`, `file_type=custodian_declaration`, `entity_type=custodian`, `custodian_id`. Only a `CUSTODIAN_ADMIN` of that Custodian may do this. The upload is recorded in `custodian_has_files`, and a save only accepts the Custodian's own files (or the PDF it has already published), so one Custodian can't publish another's file. Saving refuses a file it can't use with a 400 on `file_id`:

| Problem | Message |
|---|---|
| Not a `custodian_declaration` file, or not this Custodian's | "Choose a PDF declaration uploaded by this Custodian." |
| This Custodian's, but still `pending` or `failed` its scan | "This PDF declaration has not passed its virus scan. Wait for the scan to finish, or upload it again." |
| Missing from the scanned disk | "The uploaded declaration could not be found." |

Ownership is checked before scan status, so the reply never reveals anything about another Custodian's file.

### User endpoints

| Method | Path | Who | Notes |
|---|---|---|---|
| GET | `/api/v1/declarations/available` | Any signed-in user | `[{ custodian_id, custodian_name, type }]`: every enabled Custodian with a declaration |
| GET | `/api/v1/declarations/{custodianId}/download` | Any signed-in user | The blank declaration. Generated PDF (`embedded`) or the Custodian's PDF (`pdf`) |
| GET | `/api/v1/registries/{registryId}/declarations` | That User (or admin) | Rows: `[{ custodian: {id,name}, projects: [{id,title}], declaration: DeclarationVersion (no body), signature: Signature \| null, status }]`. Includes Custodians the User has projects with **and** Custodians they pre-signed. Ordered by Custodian name. |
| GET | `/api/v1/registries/{registryId}/declarations/{custodianId}` | That User (or admin) | `{ custodian, projects, declaration: DeclarationVersion, signature: Signature \| null, status }` |
| POST | `/api/v1/registries/{registryId}/declarations/{custodianId}/sign` | That User | `embedded`: `{ signed_name }`. `pdf`: `{ file_id }`, a `processed` `user_declaration` file linked to the registry. Returns 201 with `Signature`. |
| GET | `/api/v1/registries/{registryId}/declaration_signatures/{signatureId}/download` | That User (or admin) | Their certificate or scan |

The User uploads a scan through the existing `POST /api/v1/files`: `file`, `file_type=user_declaration`, `entity_type=researcher`, `registry_id`.

### Read-only Custodian users

| Controller method | Read-only Custodian user |
|---|---|
| `CustodianDeclarationController@update` | Refused (policy) |
| `UserDeclarationController@sign` | Unavailable to Custodian users (only the registry owner can sign) |

## Expiry reminders

`app:checking-user-declarations` runs from the scheduler route `GET /checking_user_declarations` (see `routes/api.scheduler.php`).

- It warns Users `speedi.system.declaration_expire_days` days before a signature expires (default 30).
- It notifies them again once the signature has expired.
- Each notice is sent once, tracked by `expiry_warning_sent_at` and `expired_notified_at`.
- A signature that has been replaced by a newer signature for the same Custodian is skipped.

Reminders are in-app (database) notifications only. There is no email template for them yet.

## Deploying

1. Set `DECLARATION_SEAL_KEY` in every deployed environment, for example from `php -r 'echo bin2hex(random_bytes(32));'`.
   - Keep the key stable. Rotating it makes every existing seal report `seal_valid: false`.
   - If a key ever has to be rotated, keep the old key available for verifying existing signatures.
2. Run the migrations and deployment steps. The deployment step `2026_12_09_120000_add_user_declarations_feature_flag` adds the flag as **off**. It never overwrites a value an environment has already set.
3. Add a scheduler job, next to the existing `checking_*` jobs, that calls `GET /api/scheduler/checking_user_declarations` daily.
4. Turn on `UserDeclarationsEnabled` when ready.

## Design notes

- **Seal scope.** The seal covers everything that proves the signing (see `UserDeclarationSignature::sealPayload`).
  - The model refuses to change sealed fields once written. Only the reminder timestamps and `certificate_file_id` may change.
  - A direct database edit is caught by `seal_valid`.
- **Generated PDFs.** Blade escapes all Custodian and User text, and dompdf runs with remote resources, PHP and JavaScript disabled. Fonts are subset to keep files small, at roughly 20–35 KB.
- **The certificate needs no virus scan.** It is generated by the Registry, so it is written straight to the scanned disk with status `processed`.
- **No scan upload for embedded declarations.** The design signs embedded declarations online only. The downloadable PDF is for reading or keeping a paper copy.
- **Known gap, out of scope here.** The generic `GET /api/v1/files/{id}` and `GET /api/v1/files/{id}/download` routes do not check ownership. Declaration downloads deliberately use the scoped routes above instead.

## Tests

- `tests/Feature/CustodianDeclarationTest.php`: configuration, versioning, the manual check, authorisation.
- `tests/Feature/UserDeclarationTest.php`: listing, signing, sealing, downloads, authorisation.
- `tests/Feature/CheckingUserDeclarationsTest.php`: expiry reminders.
- `tests/Unit/DeclarationSealTest.php`: seal and verify, tamper detection.
