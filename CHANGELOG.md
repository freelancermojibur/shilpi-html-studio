# Shilpi HTML Studio changelog

## 1.2.0

- New MCP tool `html_package_dynamic` and `Shilpi_HTML_Studio_Dynamic`:
  `detect` finds repeated blocks of sample content with a suggested field map;
  `bind_loop` keeps the first copy as the design of every entry, removes the
  other copies and lists real posts or any public content type
  (`query: { inherit: true }` on the posts archive design follows whatever
  WordPress is showing); `bind_fields` puts the current post's fields into a
  single-post design. A map names where each field goes, with `@attribute` for
  attributes, and takes any Shilpi token in braces for custom fields. Saves go
  through the normal body update, so locks, the AI permission level, the diff
  and the rollback receipt apply.
- Dynamic routes: the posts archive design now also serves category, tag, date
  and author archives and post search results. The check compared the
  `post_type` query variable with "post"; it is an empty string on those
  pages, so they fell through to the theme's fallback.
- Dynamic routes: a page standing in for a post or an archive gets that
  post's or archive's document title, not the template's sample `<title>`.
- When the site's Shilpi header or footer template replaces the package's
  own, that template's Page CSS is printed in the head.
- Fixed: staging or importing a ZIP through the MCP tools (base64, or any
  request outside wp-admin) died with "Call to undefined function
  wp_tempnam()".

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
