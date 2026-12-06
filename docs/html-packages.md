# Shilpi HTML Studio

HTML Packages are the zero-rewrite path for an existing static project. Use the
regular `import_site` pipeline when the whole project should be converted into
native Shilpi markup. Use **Shilpi → HTML Packages** when its existing HTML,
CSS, JavaScript and folder layout must keep working while the page body remains
visually editable.

## Import contract

Create a ZIP containing the project folder or the files inside it. An
`index.html` document is preferred as the entry page, but any `.html` or `.htm`
file works. Shilpi will:

1. validate every archive entry before writing anything;
2. preserve the full directory tree under `uploads/shilpi/html-packages/`;
3. create one WordPress page for every HTML document;
4. insert a `<base>` element only in the rendered response;
5. map links between package HTML files to the generated WordPress pages;
6. expose every generated page in Shilpi Builder; and
7. keep CSS, JavaScript, images, fonts and other package assets byte-for-byte
   unchanged.

The `<base>` element handles paths in HTML and inline `style` attributes. A
linked stylesheet is requested from its original package path, so CSS such as
`url(../img/hero.jpg)` continues to resolve relative to that CSS file. Images do
not enter the Media Library and therefore never receive dated attachment URLs.

## Visual Builder workflow

Open **Shilpi → HTML Packages** and choose **Edit entry page** or expand **Edit
individual pages**. The regular Shilpi Builder opens the real package layout:

- existing package stylesheets load unchanged;
- original scripts are kept inert in the canvas so they cannot move or rewrite
  elements while they are being edited;
- text, links, images, structure and responsive controls use the normal Builder;
- package CSS is isolated from unscoped site-wide class/global rules so common
  names such as `row`, `container`, `card` and `button` cannot collide;
- Page CSS remains the deliberate per-document override without editing the
  original stylesheet; and
- replacing an image from Media Library writes the new absolute attachment URL
  only on that element. Every untouched relative image path remains relative.

The editable body is a WordPress working copy. The package source shell remains
the reference for its doctype, `<head>`, body attributes and original scripts.
On the front end and during export, Shilpi merges the working body back into that
shell. Packages imported with Shilpi 1.10.0 are upgraded lazily the first time
they are opened and saved in Builder.

PHP, PHTML and other server-side files are intentionally rejected. Replace a
template's `contact.php` with the automatic Shilpi Forms bridge or a deliberate
WordPress integration.

## Optional manifest

Raw static-project ZIPs need no manifest. Every exported package receives a
`shilpi-package.json` file like this:

```json
{
  "format": "shilpi/html-package",
  "version": 1,
  "title": "Studio portfolio",
  "entry": "index.html",
  "auto_forms": true,
  "pages": [
    { "file": "index.html", "title": "Home", "slug": "studio", "css": "", "js": "" },
    { "file": "about.html", "title": "About", "slug": "about", "css": "", "js": "" }
  ]
}
```

The manifest controls WordPress labels and routes and carries Builder Page CSS
and Page JavaScript. Removing it still leaves a valid raw project import.

## Forms

When **Connect local POST forms** is enabled, a local `<form method="POST">`
receives `data-shilpi-form` only in the rendered response. The existing Shilpi
Forms runtime supplies the nonce, honeypot, storage, notification, webhook and
success/error behaviour. External form actions and GET forms are untouched.

This makes common contact forms functional without editing their HTML. Disable
the bridge when the project already owns a complete form submission runtime.

## Dynamic and AI integrations

### Sample content into live content

`html_package_dynamic` (MCP) and `Shilpi_HTML_Studio_Dynamic` (PHP) rewrite a
page's working copy with the theme's own dynamic syntax, so nothing new has to
run when the page is served:

- `detect` lists the repeated blocks on a page, each with a suggested map.
- `bind_loop` turns one into a list: the first copy stays as the design of an
  entry and gets `data-shilpi-loop`, the copies beside it are removed, and the
  mapped elements receive tokens such as `{post:title}` and `{post:url}`.
- `bind_fields` writes the current post's fields into a single-post design,
  with `data-shilpi-post-content` for the post body.

A map is `field => target`: `{ "title": "h3 a", "url": "a@href", "image":
"img@src", "{post:meta:price}": ".price" }`. The uploaded file is untouched;
`reset_to_source` or the receipt's rollback restores the static page.

### Navigation and the site's header

`bind_menu` binds a navigation list (`nav ul`, `ul.navbar-nav`) to a WordPress
menu. Nothing is rewritten: when a page is served, the list's first item is
used as the pattern for each menu item and the template's own current-page
class is applied. The owner then manages the links under Appearance → Menus.

A package shows its own header and footer. `site_chrome` (or the switch on the
Packages tab) replaces them with the site's default Shilpi header and footer
templates, for a package that should match the rest of the site.

### Hooks

Static content needs no variables. Keep dynamic work explicit and narrow. Three
hooks allow an integration or AI-authored snippet to add only the behaviour it
owns:

```php
add_action( 'shilpi_html_package_head', function ( array $context ) {
    // Print page-specific metadata or a small runtime dependency.
} );

add_action( 'shilpi_html_package_footer', function ( array $context ) {
    // Print a narrowly scoped runtime at the end of the document.
} );

add_filter( 'shilpi_html_package_document', function ( string $html, array $context ) {
    // Replace a deliberate marker in the rendered copy. Never edit package files.
    return $html;
}, 10, 2 );
```

`$context` contains `package_id`, `page_id`, `file`, `base_url` and `canvas`.
Prefer a
recognisable marker such as `data-project-feed` over broad text replacement.
Runtime integrations do not alter the export; deliberate Builder edits do.

## Security limits

Only administrators who have both `manage_options` and `unfiltered_html` may
manage packages. Imported JavaScript runs unchanged, so packages must be treated
like theme or plugin code and accepted only from a trusted source.

The importer accepts up to 64 MB compressed, 256 MB expanded, 3,000 files, 32 MB
per file and 100 HTML pages. It rejects absolute/traversal paths, symlinks,
duplicate case-insensitive paths, server-executable extensions and suspicious
compression ratios. Removing a package deletes its managed files and moves its
generated pages to WordPress Trash.

## Uploaded files stay untouched (1.1.0)

HTML Studio never edits a file that came out of an uploaded ZIP. Every change
lives in one of three places:

| Where | What changes there | How to undo |
| --- | --- | --- |
| Staging (before import) | Any HTML, CSS, JS, JSON, SVG or text file of the private copy | Undo per file, or discard; the original ZIP is kept |
| Page working copy | The body of one page (Builder or `html_package_page`) | History rollback, or `reset_to_source` |
| Override | A CSS/JS/JSON/SVG/text file, written as `name.shilpi-override.ext` beside the original | Remove the override (History tab or `html_package_files restore`) |

Title, description and noindex are stored per page and injected when the page
is served. Form bridges and shared header/footer templates are also applied at
render time. Exports contain what visitors see; "Export original" leaves out
the overrides.

## Staging

**Import → Send to staging** (or `html_package_staging stage`) keeps the upload
private: nothing is served and no page exists. The Staging tab shows the audit,
every change as a diff, and the import choices: which HTML files become pages
(the others are still stored), titles, routes (`notfound` for a 404 design,
`archive-post`, `single-post`), form bridges, draft or publish, homepage.
Committing an untouched staging imports the original ZIP byte for byte.
Staged uploads expire after three days.

## AI instructions

Per package: a project brief, locked files, locked elements (simple selectors
such as `#header` or `.hero`), and the AI permission level:

- `read`: agents may look and report;
- `stage`: they may also prepare staged uploads;
- `edit`: they may also change pages, overrides and settings.

The tools return the brief and locks with every result and refuse changes that
touch a locked file or element. The tab also offers ready-made requests to copy
into an assistant and a download of the skill.

## MCP tools

| Tool | Actions |
| --- | --- |
| `manage_html_packages` | list, get, history, import, export, rollback, delete |
| `html_package_staging` | stage, list, get, tree, read, audit, edit, revert, diff, configure, commit, discard |
| `html_package_audit` | package_id or stage_id, optional minimum severity |
| `html_package_page` | get, update_body, set_meta, set_route, reset_to_source |
| `html_package_files` | tree, read, write (override), restore, overrides |
| `html_package_structure` | detect_chrome, extract_chrome, release_chrome, list_forms, connect_form, disconnect_form |

All tools require `manage_options` and `unfiltered_html`. Every write returns a
receipt; `manage_html_packages rollback` undoes it.

## Shared header and footer

`extract_chrome` copies one page's block (for example `#header`) into a Shilpi
template of type Part and records the selector. When a page is served, the
first element matching the selector is replaced by the template, so the block
is edited once. The page files and working copies keep their own copy, so an
export is still a complete static site. `release_chrome` goes back.
