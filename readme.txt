=== Shilpi HTML Studio ===
Contributors: shilpibuilder
Tags: html, static site, importer, visual builder
Requires at least: 6.4
Tested up to: 7.1
Requires PHP: 8.0
Stable tag: 1.4.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Import a static HTML project and edit its pages visually or through AI. The uploaded files are never changed.

== Description ==

Shilpi HTML Studio preserves an existing project's HTML, CSS, JavaScript, images, fonts and folder layout. It creates a WordPress page for each HTML document, keeps relative asset paths working, and exports Builder edits back to a portable ZIP.

The Shilpi theme must be active. Existing packages imported by Shilpi 1.10–1.12 continue to use the same post types, metadata and upload directory.

== Installation ==

1. Install and activate the Shilpi theme.
2. Upload and activate this plugin.
3. Open Shilpi > HTML Studio.

== Security ==

Only administrators with unfiltered HTML access can manage packages. Import only trusted projects because their JavaScript runs for visitors.

== AI and MCP ==

With the Shilpi MCP server switched on, connected AI assistants get seven tools (manage_html_packages, html_package_staging, html_package_audit, html_package_page, html_package_files, html_package_structure, html_package_dynamic) and the shilpi-html-studio skill. Set a project brief, locked files and elements, and the AI permission level for each package under Shilpi > HTML Studio > AI instructions.

== Changelog ==

= 1.4.1 =

* Updates: the plugin now updates from the WordPress Plugins screen. It carried the Update URI header but nothing asked the update server.
* Plugin Check clean-up: form input is unslashed and sanitised, the readme has "Tested up to" and a short description that fits, and the checks that do not apply to this plugin say why.

= 1.4.0 =

* A new look for the HTML Studio screen in the Shilpi colours: a teal header, a quiet tab rail, soft cards, tables without boxes, filled fields and one clear main button per row.

= 1.3.0 =

* Menus: a template's navigation can follow a WordPress menu. The list keeps its own markup and its current-page class on every page of the package; the owner edits the links under Appearance > Menus. A menu can be created from the links already in the template.
* Header and footer: a newly imported package now keeps its own header and footer even when the site has a default Shilpi header. Choose the site's instead per package, on the Packages tab or through the AI tool. Packages imported earlier on a site with a default header keep showing it.
* Pagination: the template's page links on the posts archive design can be replaced by WordPress's real ones.
* AI tool `html_package_dynamic`: new actions bind_menu, unbind_menu and site_chrome, and a `pagination` field.

= 1.2.0 =

* New MCP tool `html_package_dynamic`: finds repeated blocks of sample content (blog cards, product tiles) and turns one into a live list of posts or any content type; puts the current post's fields into a single-post design. A field map says where the title, link, image, date and custom fields go, so an AI agent no longer rewrites the page body by hand.
* A page used as the design of every post or of the blog now gets that post's or archive's document title instead of the template's sample title.
* When the site's Shilpi header or footer template takes the place of the package's own, its CSS is printed too.
* Fixed: importing or staging a ZIP through an AI tool failed with "Call to undefined function wp_tempnam()".

= 1.1.0 =

* Tabbed screen: Packages, Import, Staging, AI instructions, Audit, History.
* Private staging with audit, diff and import choices; untouched uploads import byte for byte.
* Uploaded files are never edited: overrides, page working copies and staging hold every change.
* Six MCP tools and the shilpi-html-studio skill.
* Per-package AI brief, locks and permission level, enforced by the tools.
* Shared header/footer templates, form bridges by selector, page title/description, 404 route.
* Change history with one-click rollback.
* Fixed duplicate title tags and the plugin text domain.

= 1.0.0 =

* Extracted HTML Packages from the Shilpi theme into a companion plugin.
