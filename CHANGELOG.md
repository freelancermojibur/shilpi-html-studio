# Shilpi HTML Studio changelog

## 1.1.0

- New principle: uploaded files are never edited. Changes live in staging,
  page working copies or removable overrides.
- Tabbed screen under **Shilpi → HTML Studio**: Packages, Import, Staging,
  AI instructions, Audit and History.
- Staging: upload privately, audit, change files with a visible diff, choose
  which HTML files become pages, set titles and routes, then import. An
  untouched staging imports the original ZIP byte for byte.
- AI instructions per package: project brief, locked files, locked elements
  and an AI permission level (read, stage, edit). The tools enforce locks
  and levels; exported packages carry the instructions.
- Six MCP tools through the theme's `shilpi_mcp_tools` filter:
  `manage_html_packages`, `html_package_staging`, `html_package_audit`,
  `html_package_page`, `html_package_files` and `html_package_structure`.
- The `shilpi-html-studio` skill (Shilpi → Skills) and an agent routing rule.
- Audit: missing files, broken links, unconnected forms, demo/vendor HTML
  published as pages, unrouted 404 design, placeholder content, external
  CDNs, missing alt text, titles and descriptions, repeated header/footer,
  script markers, file names with spaces, large images.
- Override layer: `css/style.css` changes are written to
  `css/style.shilpi-override.css` and pages are pointed at it.
- Shared header/footer: move a repeated block into one Shilpi template.
- Form bridges by selector, whatever the form's method.
- Page title, description and noindex without editing the file.
- New `notfound` route: a package page can be the site's 404 design (status
  404, may be private).
- Every change records a receipt; History can roll any of them back,
  including a whole import.
- Fix: package pages printed two `<title>` elements.
- Fix: translations use the plugin's own `shilpi-html-studio` text domain.
- Package folders get an `index.php` guard; staging is denied to the web.

## 1.0.0

- Extract the portable HTML project importer, renderer, Builder bridge and ZIP exporter from the Shilpi theme.
- Preserve the original post type, metadata keys, upload paths and hooks so existing imports continue to work.
- Keep the manager under **Shilpi → HTML Studio** while the plugin is active.
