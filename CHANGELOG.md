# Shilpi HTML Studio changelog

## 1.4.1

- `Shilpi_HTML_Studio_Updater`: the update client the other Shilpi plugins
  use. The `Update URI` header alone only told WordPress not to ask
  WordPress.org; nothing asked shilpibuilder.com.
- Plugin Check: `page_status` is unslashed and sanitised in both import
  handlers; the readme gains `Tested up to` and a short description under 150
  characters. Findings that do not apply (script tags written into the
  package document the plugin serves itself, atomic `rename()`, streams
  closed after extraction, route look-ups by meta, nonces verified in
  `guard()`) are annotated with the reason.

## 1.4.0

- Admin screen redesigned in the Shilpi palette (teal and marigold): cards are
  told apart by tone and a soft shadow instead of outlines, tables lose their
  box and stripes and keep one hairline between rows, fields are filled with a
  ring only while focused, the main action in a row is the only filled
  button, and the tabs sit in a rail with the current one as a white pill.
  CSS only; no markup or behaviour changed.

## 1.3.0

- Menus: `Shilpi_HTML_Studio_Dynamic::bind_menu()` and the MCP action
  `html_package_dynamic bind_menu` bind a navigation list to a WordPress menu.
  The first item of the list is the pattern for every menu item, a nested
  list in the template is the pattern for sub-menus, and the class the
  template used for the current page goes on the current item. Items are put
  in when a page is served, so the files and the working copies do not change
  and every page of the package follows. Without a menu, one is created from
  the list's own links, with links to package pages stored as page items.
  Only a `<ul>`, `<ol>` or an element whose children are all links can be
  bound.
- Header and footer: a package keeps its own unless the owner chooses the
  site's Shilpi templates for it (`site_chrome`, or the Packages tab), or
  picks a template for one page. Before, a site-wide default header silently
  replaced the header of every imported design. Packages that existed on a
  site with a default header or footer are marked to keep that behaviour.
- Pagination: the map field `pagination` marks the element that holds the
  template's page links; the theme prints WordPress's pagination there.
- Packages tab: lines for the header and footer choice and for each bound
  menu, each with its switch.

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
