# Home articles and information

The home section now reads the `articles` collection in the managed public
snapshot (`GET /api/v2/app-content/managed?catalog=2`). The first two visible
records appear on Home; “View all” opens a searchable list and each record opens
its full text. Order follows the managed collection.

## Administration

- Web: **مقالات ومعلومات** in the superadmin sidebar, `/ar/admin/home-articles`.
- App: **مقالات ومعلومات** in the application content workspace.
- App permissions: `catalogs.manage` edits, `catalogs.review` approves, and
  `catalogs.publish` publishes. Locale-scoped grants cannot edit global content.
- Save a draft, approve the current record, then publish that record. Other
  drafts remain unchanged. Turning off visibility also requires approval and
  publication. Revision checks reject stale writes.
- Fields: title, article/information type, summary, full plain text, author,
  category, cover, optional HTTPS cover/source URLs, demo flag, order and visibility.
- Web administration uses the existing superadmin access rules and the same
  managed store as the API. It does not maintain a second articles database.

## Initial content and persistence

`resources/haq-admin/articles.json` contains six original Arabic demo records.
They populate new stores and older stores that lack the articles collection,
preserving existing drafts, published content, and revision numbers. An existing
empty articles collection stays empty. Content is persisted through the existing
locked, atomically replaced `storage/app/haq-admin/content.json` store.
No database migration or general database seeder is required.

The app includes the same six records in `assets/home/articles.json` for first
use before a successful managed refresh. Once a server snapshot arrives, that
snapshot is authoritative, including an empty collection. The app validates its
checksum, saves the snapshot locally, and restores it after a restart without
connectivity. A failed refresh retains the last valid snapshot. Built-in cover
images work offline; an unavailable optional remote cover falls back to the
selected built-in cover. Remote image bytes are not persisted by this feature.

Deploy the backend changes and update the app separately; local changes do not
update production or an installed APK. Existing content storage must be retained.

## Validation

- Backend: `php artisan test --filter=HaqAppWorkspaceTest`
- App: `flutter test test/home_articles_test.dart test/home_design_test.dart test/admin_workspace_test.dart`

Coverage includes editable demo records, review/publication, ordering, hiding,
permissions, stale revisions, unsafe URLs, old-store compatibility, web editing,
cached server content after restart, empty snapshots, full article navigation,
search and small screens with enlarged text.
