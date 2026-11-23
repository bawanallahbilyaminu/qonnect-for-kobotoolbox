# Qonnect for KoboToolbox

The source code of [Qonnect for KoboToolbox](https://qonnect.halalnumeriq.com.ng/), a WordPress plugin that shows KoboToolbox results on a WordPress site from only the questions the site owner chooses to share. Version 0.1.0. GPL-2.0-or-later (see `LICENSE`).

This repository holds exactly the files of the plugin as it is published, plus the tools to build and test it. `readme.txt` is the plugin's description, FAQ and changelog.

## Requirements

The plugin needs MySQL 5.7.8 or later, or MariaDB 10.2.3 or later. SQLite, which WordPress Playground uses, is not supported.

## Layout

- `qonnect-for-kobotoolbox.php`, `uninstall.php` and `src/`: the PHP code (namespace `Qonnect\Kobo`, PSR-4 under `src/`). It is not compiled.
- `assets/src/`: the human-readable JavaScript and SCSS. `npm run build` compiles them into `build/`:
  - `assets/src/blocks/<name>/` → `build/blocks/<name>/index.js` (block editor) and `view.js` (front end), for the `count`, `form`, `map` and `table` blocks, with shared code from `assets/src/blocks/shared/`;
  - `assets/src/admin/` → `build/admin/index.js` (the admin screens);
  - `assets/src/vendor/leaflet/`: Leaflet 1.9.4 (BSD-2-Clause), bundled into the map's `view.js`.
- `build/`: the compiled files as they ship, so the repository runs as a plugin as it is.
- `languages/`: the translation template.
- `tests/php/`: PHPUnit unit and contract tests (no WordPress needed); `tools/mock-kobo-server/` and `tests/fixtures/kobo/`: a mock KoboToolbox API with synthetic data for them.

## Build

Node.js 22.22.2 or later (see `engines` in `package.json`):

```
npm ci
npm run build        # assets/src -> build/
npm run lint:js
npm test             # Jest
```

PHP 8.0 or later with Composer:

```
composer install
composer lint        # PHPCS, WordPress coding standards
composer analyse     # PHPStan
composer test:unit   # PHPUnit unit and contract tests
```

To try the plugin, copy this folder (after `npm run build`) into `wp-content/plugins/qonnect-for-kobotoolbox/` of a WordPress 6.5+ site and activate it.

## Issues

Report problems in this repository's issues or on the plugin's WordPress.org support forum.
