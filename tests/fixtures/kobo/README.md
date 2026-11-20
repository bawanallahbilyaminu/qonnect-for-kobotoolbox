# Kobo API fixtures (synthetic)

Served by `tools/mock-kobo-server/` and used by unit and contract tests.
**Every value here is invented.** No real usernames, ids, names, places or
coordinates.

Key sets, value types, record key names and URL patterns follow what a real
KoboToolbox server returns; every value was written by hand.

Rules the fixtures follow:

- answers are strings, `_id` is an integer, empty answers are omitted;
- repeat items use full-path keys (`household/members/member_age`);
- `_submission_time` is `YYYY-MM-DDTHH:MM:SS` (UTC, no suffix);
- unset `_validation_status` is `[]`; every record has `meta/rootUuid`;
- no `_tags` or `_notes` keys;
- `deployment__links` has the eight recorded keys; Enketo ids are synthetic.
- `permissions` entries are `{url, user, permission, label}` with API URLs
  ending in `?format=json`, as a real server returns them. The
  grouped form grants `add_submissions` to `AnonymousUser`; the geo form grants
  it only `view_asset`; the simple form has no anonymous entry. Together with
  `me.json` (`require_auth: true`) this covers the FR-25 login warning.
- `content.settings` carries `version`, `id_string` and, for translated forms,
  `default_language`.

| File | What |
| --- | --- |
| `me.json` | `GET /me/` (includes `extra_details.require_auth`) |
| `assets/{uid}.json` | `GET /api/v2/assets/{uid}/` (detail). The list endpoint is derived from these files minus `content` and `deployment__links`, as on real Kobo. |
| `data/{uid}.json` | Records for `GET /api/v2/assets/{uid}/data/` |
| `data/{uid}.generator.json` | Spec the mock expands into N deterministic records (the 1,200-record form) |

Forms:

- `aSimpleFixture00000001`: flat survey, 1,200 generated records (paging, cursor tests)
- `aGroupedFixture0000002`: group + repeat + select_multiple, English/Hausa labels
- `aGeoFixture00000000003`: geopoint + image + sensitive-name text field
- `aDraftFixture000000004`: survey that is not deployed (FR-25)
- `aBlockFixture000000005`: library block, not a form (filtered out of FR-10 lists)
