# Netim registrant fields

The goal is to import Netim’s per-TLD registration requirements alongside prices and allow activation after review. Selected TLDs use the source registrar. Existing prices and activation states are preserved.

## Reference material

- [Netim field specification](https://support.netim.com/en/docs/resellers/modules/domain-additional-fields) and [version 2.14 archive](https://support.netim.com/download/additional_fields/additional_fields-2.14.zip) dated 4 June 2026.
- [FOSSBilling PR #4790](https://github.com/FOSSBilling/FOSSBilling/pull/4790) supplies configurable fields, checkout validation and the registrar handoff. Use the local integration branch for development. Confirm the released core version containing this feature before setting the final minimum version.
- [Netim SOAP TLD information](https://support.netim.com/en/docs/api-soap-2-0/api-objects/structdomaintldinfo) documents registration periods and pricing. Use the separate field package for registrant requirements.

## Package findings

Version 2.14 contains 734 entries across 181 suffixes. Counts below overlap.

| Feature | Affected suffixes |
| --- | ---: |
| Informational notices | 173 |
| Conditional requirements | 96 |
| Keys ending in `|DOM` | 34 |
| Regex or syntax hints | 32 |
| English translation references needing review | 8 |

## FOSSBilling core

Verified in local `dev/integration` at `30711467f` (feature commit `2be074dd8`) by source inspection. Checkout behaviour still needs runtime verification.

- [x] Core supports non-input `display` notices and excludes them from submitted values.
- [x] Text fields support `syntax` hints and server-side `pattern` validation with match and depth limits.

## Catalogue preparation

Local preparation found seven more suffixes with a broken nested English reference. The importer flags 15 suffixes for translation review in total. Duplicate IDs are tolerated only when no conditional rule references them. The ambiguous reference to ID 1002 on `.tw` blocks that row. All 180 remaining definitions passed core normalization and a repeated merge check.

The adapter uses `netim-domain-` as a reversible prefix for `|DOM`. Adapter support and distribution rights remain unconfirmed.

- [x] Preserve notice order and map Netim `display` entries to core notices. Runtime verification in standalone and hosting checkout remains outstanding.
- [x] Map `Syntax` to `syntax` and reviewed `Regex` values to `pattern`. Core matches the whole value and restricts pattern syntax and length (256 bytes). Flag unsupported rules for review.

- [ ] Confirm redistribution terms and choose how to supply and update the versioned catalogue. Record the source version and checksum. Parse `additional_fields.json` as data. Extract translation strings statically without executing downloaded PHP.
- [x] Match normalized suffixes exactly, including multi-label suffixes such as `.com.au`. Distinguish missing definitions from confirmed absence of requirements.
- [x] Preserve field order. Map `Key` to `key`, translated `Name` to `label`, translated `Description` to `description`, and `Options.Required` to a boolean. Map 347 text fields and 34 checkboxes directly. Convert 120 dropdowns to `select`.
- [x] Convert each item's `Value` and translated `Description` to an option value and label. Resolve `Requires` IDs to field keys within the same TLD. Reject missing or ambiguous references and duplicate keys.
- [ ] Agree a reversible encoding for `|DOM` with the adapter. Core rejects the pipe character. Preserve the destination and detect collisions before saving.
- [x] Review unresolved English strings for `.au`, `.com.au`, `.net.au`, `.org.au`, `.asn.au`, `.gal`, `.md` and `.music`. Flag missing labels and descriptions in preview. Never invent eligibility wording.
- [x] Validate converted definitions with `TldFieldDefinitions::normalize()`. Show field counts, notices and unresolved requirements before selection. Keep incomplete mappings clearly marked for review.
- [x] Recheck permissions, preview freshness, registrar identity and duplicates server-side. Pass trusted `additional_fields` and `active=false` through `servicedomain/tld_create` for selected missing TLDs only. Domain Pricing Sync validates the field definitions and passes diagnostics through.

## Netim adapter

- [ ] Trace registration and transfer separately. Verify which values belong to the contact, domain or checkout acknowledgement before changing the adapter.
- [ ] Read validated values from `Registrar_Domain::getAdditionalFields()`. Map known contact properties and domain fields to the correct Netim request structures. Exclude display text and local-only controls. Avoid logging personal data.
- [ ] Verify the adapter handles each supported mapping before enabling affected TLDs. Importing definitions alone does not establish successful registrar submission.

## Targeted verification

- [ ] Use Pest fixtures for `.fr` (agreement), `.uk` (company number), `.al` (conditional requirements), `.us` (mixed destinations) and `.com.au` (multi-label suffix and missing translation).
- [ ] Cover malformed definitions, key collisions, unknown types, missing translations and unsupported validation rules.
- [ ] Test disabled creation, existing TLD preservation and stale or tampered previews. Use fake registrar requests for adapter tests. No live calls or live data changes.
