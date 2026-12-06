=== Shilpi HTML Studio ===
Contributors: shilpibuilder
Tags: html, static site, importer, visual builder
Requires at least: 6.4
Requires PHP: 8.0
Stable tag: 1.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Import a complete static HTML project, review it in private staging, and edit its pages visually or through AI, without ever editing the uploaded files.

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

With the Shilpi MCP server switched on, connected AI assistants get six tools (manage_html_packages, html_package_staging, html_package_audit, html_package_page, html_package_files, html_package_structure) and the shilpi-html-studio skill. Set a project brief, locked files and elements, and the AI permission level for each package under Shilpi > HTML Studio > AI instructions.

== Changelog ==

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
