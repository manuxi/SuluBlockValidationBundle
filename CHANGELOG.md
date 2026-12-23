# Changelog

All notable changes of this bundle. The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), the versions follow [Semantic Versioning](https://semver.org/).

## [1.2.3] - 2026-12-23

### Fixed

- `sulu:block-validation:schema --check` says what is wrong with the file: it does not exist or cannot be read, it is not valid JSON, or the data does not match the schema of the template. Before, a missing file caused a PHP warning and broken JSON silently became `null`; both were then validated as data, so the message only said "The data is not valid".
- The errors of `--check` name the path in the data and the field, also inside blocks. Before, the placeholders of the validator were printed (`{missing}`) and an error inside a block only said "All array items must match schema".
- A byte order mark at the start of the file is ignored. A file in another encoding is reported with the hint that it has to be UTF-8.
- Values of the template or the data that look like a console style tag (`<info>`) are printed as they are, in the errors and in the schema.

### Changed

- The error messages of `sulu:block-validation:schema` are written to stderr. Stdout only gets the schema or the success message. All errors end with exit code 1, as before.
- The version in `src/Resources/js/package.json` follows the package (1.2.3).

## [1.2.2] - 2026-12-22

### Fixed

- Conditions with brackets are understood: `(A OR B) AND C` and `!(A AND B)`. `AND` and `OR` split a condition only outside of brackets and quotes; before, `!(__parent.a AND __parent.b)` was split inside the bracket, was not understood and left the field mandatory. `AND`/`OR` inside a quoted value stay part of the value.

### Changed

- The version in `src/Resources/js/package.json` follows the package (1.2.2).

## [1.2.1] - 2026-12-15

### Changed

- `composer.json` has `homepage` and `support` (issues, source), so tools that read the package metadata can link to the repository.

## [1.2.0] - 2026-10-02

### Added

- `disabledCondition` is understood like `visibleCondition`: a mandatory field that is disabled, or sits in a disabled section, may be missing or empty, a disabled block is not checked at all. A field is only required while it is visible and enabled. A disabled condition that is not understood leaves the field required as before.
- `ConditionalSchemaMetadataProvider::activeSchema()` combines the visible and the disabled conditions of a field and the sections around it.

## [1.1.1] - 2026-10-02

### Changed

- Documentation only: the README (English and German) has an example with a before/after table and a compatibility table, and links to this changelog.

## [1.1.0] - 2026-10-02

### Added

- Admin JavaScript (optional): after a failed save, the blocks that contain an invalid field open up, so the red marks are visible. Only blocks with an error open, one nesting level after the other; a block that was collapsed again opens again with the next failed save. See `docs/expand-invalid-blocks.en.md`.
- `composer test` also runs the logic test of the JavaScript (`node`), the GitHub workflow runs it.
- README: example, compatibility table, changelog.

## [1.0.0] - 2026-10-02

### Added

- Conditional validation of the admin forms: mandatory fields and block entries are only checked where their `visibleCondition` shows them. A hidden field may be missing or empty, a hidden block is not checked at all, a field in a hidden section follows the section.
- Supported conditions: `==`, `!=`, `in [...]`, `!x`, `!(...)`, `AND`/`&&`, `OR`/`||`, `false`, and at the top level of a form names without `__parent.`. A condition that is not understood leaves the field required as before.
- Command `sulu:block-validation:schema` prints the JSON schema of a template form, or validates data against it (`--check`, needs `opis/json-schema`).
