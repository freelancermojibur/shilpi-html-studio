<?php
/**
 * The tabbed HTML Studio screen.
 *
 * Tabs: Packages, Import, Staging, AI instructions, Audit, History. Every
 * button calls the same service functions as the MCP tools, so a person and
 * an agent always see the same result.
 *
 * @package Shilpi_HTML_Studio
 * @since   1.1.0
 */

defined( 'ABSPATH' ) || exit;

/** Admin screen and its privileged form handlers. */
final class Shilpi_HTML_Studio_Admin {

	const NONCE = 'shilpi_html_studio';

	const ACTIONS = array(
		'shilpi_html_stage'           => 'handle_stage',
		'shilpi_html_stage_configure' => 'handle_stage_configure',
		'shilpi_html_stage_commit'    => 'handle_stage_commit',
		'shilpi_html_stage_discard'   => 'handle_stage_discard',
		'shilpi_html_stage_revert'    => 'handle_stage_revert',
		'shilpi_html_ai_save'         => 'handle_ai_save',
		'shilpi_html_ai_default'      => 'handle_ai_default',
		'shilpi_html_rollback'        => 'handle_rollback',
		'shilpi_html_restore_file'    => 'handle_restore_file',
		'shilpi_html_page_route'      => 'handle_page_route',
		'shilpi_html_skill_download'  => 'handle_skill_download',
		'shilpi_html_release_chrome'  => 'handle_release_chrome',
		'shilpi_html_disconnect_form' => 'handle_disconnect_form',
		'shilpi_html_site_chrome'     => 'handle_site_chrome',
		'shilpi_html_unbind_menu'     => 'handle_unbind_menu',
	);

	/** Register handlers. */
	public static function register() {
		foreach ( self::ACTIONS as $action => $method ) {
			add_action( 'admin_post_' . $action, array( __CLASS__, $method ) );
		}
	}

	/** The tabs, in order. */
	private static function tabs() {
		return array(
			'packages' => __( 'Packages', 'shilpi-html-studio' ),
			'import'   => __( 'Import', 'shilpi-html-studio' ),
			'staging'  => __( 'Staging', 'shilpi-html-studio' ),
			'ai'       => __( 'AI instructions', 'shilpi-html-studio' ),
			'audit'    => __( 'Audit', 'shilpi-html-studio' ),
			'history'  => __( 'History', 'shilpi-html-studio' ),
		);
	}

	/** URL of one tab. */
	public static function tab_url( $tab, array $args = array() ) {
		return add_query_arg( array_merge( array( 'page' => Shilpi_HTML_Packages::PAGE_SLUG, 'tab' => $tab ), $args ), admin_url( 'admin.php' ) );
	}

	/** Render the screen. */
	public static function render() {
		$tab  = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'packages'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- navigation only.
		$tabs = self::tabs();
		if ( ! isset( $tabs[ $tab ] ) ) {
			$tab = 'packages';
		}

		$notice = get_transient( 'shilpi_html_package_notice_' . get_current_user_id() );
		delete_transient( 'shilpi_html_package_notice_' . get_current_user_id() );
		$staged = count( Shilpi_HTML_Studio_Staging::all() );
		?>
		<div class="wrap shilpi-html-packages">
			<header class="shilpi-html-packages__hero">
				<p class="shilpi-html-packages__eyebrow"><?php esc_html_e( 'Portable static projects', 'shilpi-html-studio' ); ?></p>
				<h1><?php esc_html_e( 'HTML Studio', 'shilpi-html-studio' ); ?></h1>
				<p><?php esc_html_e( 'Import a complete HTML, CSS, JavaScript, image and font project and edit every page visually. Uploaded files are never changed; edits live in page working copies, overrides and staging.', 'shilpi-html-studio' ); ?></p>
			</header>

			<nav class="shilpi-html-studio__tabs" aria-label="<?php esc_attr_e( 'HTML Studio sections', 'shilpi-html-studio' ); ?>">
				<?php foreach ( $tabs as $key => $label ) : ?>
					<a href="<?php echo esc_url( self::tab_url( $key ) ); ?>" class="shilpi-html-studio__tab<?php echo $key === $tab ? ' is-active' : ''; ?>"<?php echo $key === $tab ? ' aria-current="page"' : ''; ?>>
						<?php echo esc_html( $label ); ?>
						<?php if ( 'staging' === $key && $staged ) : ?><span class="shilpi-html-studio__badge"><?php echo esc_html( number_format_i18n( $staged ) ); ?></span><?php endif; ?>
					</a>
				<?php endforeach; ?>
			</nav>

			<?php if ( is_array( $notice ) && ! empty( $notice['message'] ) ) : ?>
				<div class="notice notice-<?php echo 'error' === $notice['type'] ? 'error' : 'success'; ?> is-dismissible"><p><?php echo esc_html( $notice['message'] ); ?></p></div>
			<?php endif; ?>

			<div class="shilpi-html-studio__panel">
				<?php call_user_func( array( __CLASS__, 'tab_' . $tab ) ); ?>
			</div>
		</div>
		<script>
		document.addEventListener( 'click', function ( event ) {
			var button = event.target.closest( '[data-shilpi-copy]' );
			if ( ! button ) { return; }
			var source = document.getElementById( button.getAttribute( 'data-shilpi-copy' ) );
			if ( ! source || ! navigator.clipboard ) { return; }
			navigator.clipboard.writeText( source.value || source.textContent ).then( function () {
				var label = button.textContent;
				button.textContent = button.getAttribute( 'data-copied' ) || 'Copied';
				setTimeout( function () { button.textContent = label; }, 1500 );
			} );
		} );
		</script>
		<?php
	}

	/** Hidden fields every form carries. */
	private static function form_fields( $action ) {
		echo '<input type="hidden" name="action" value="' . esc_attr( $action ) . '">';
		wp_nonce_field( self::NONCE );
	}

	/** Package picker for tabs that work on one package. */
	private static function package_picker( $tab ) {
		$packages = Shilpi_HTML_Studio_Store::packages();
		if ( ! $packages ) {
			echo '<div class="shilpi-html-packages__empty"><p>' . esc_html__( 'No HTML packages have been imported yet.', 'shilpi-html-studio' ) . '</p></div>';
			return 0;
		}

		$current = isset( $_GET['package'] ) ? absint( $_GET['package'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- navigation only.
		$ids     = wp_list_pluck( $packages, 'ID' );
		if ( ! in_array( $current, $ids, true ) ) {
			$current = (int) $ids[0];
		}

		if ( count( $packages ) > 1 ) {
			?>
			<form method="get" class="shilpi-html-studio__picker">
				<input type="hidden" name="page" value="<?php echo esc_attr( Shilpi_HTML_Packages::PAGE_SLUG ); ?>">
				<input type="hidden" name="tab" value="<?php echo esc_attr( $tab ); ?>">
				<label><?php esc_html_e( 'Package', 'shilpi-html-studio' ); ?>
					<select name="package" onchange="this.form.submit()">
						<?php foreach ( $packages as $package ) : ?>
							<option value="<?php echo esc_attr( $package->ID ); ?>" <?php selected( $current, $package->ID ); ?>><?php echo esc_html( $package->post_title ); ?></option>
						<?php endforeach; ?>
					</select>
				</label>
			</form>
			<?php
		}

		return $current;
	}

	/* ------------------------------------------------------------------
	 * Tabs
	 * ---------------------------------------------------------------- */

	/** Packages: library with pages and routes. */
	private static function tab_packages() {
		$packages = Shilpi_HTML_Studio_Store::packages();
		$routes   = array(
			''             => __( 'Normal page', 'shilpi-html-studio' ),
			'front'        => __( 'Homepage', 'shilpi-html-studio' ),
			'notfound'     => __( '404 page', 'shilpi-html-studio' ),
			'archive-post' => __( 'Posts archive', 'shilpi-html-studio' ),
			'single-post'  => __( 'Single post', 'shilpi-html-studio' ),
		);
		?>
		<section class="shilpi-html-packages__library">
			<div class="shilpi-html-packages__library-head"><h2><?php esc_html_e( 'Imported packages', 'shilpi-html-studio' ); ?></h2><span><?php echo esc_html( number_format_i18n( count( $packages ) ) ); ?></span></div>
			<?php if ( ! $packages ) : ?>
				<div class="shilpi-html-packages__empty"><p><?php esc_html_e( 'No HTML packages have been imported yet.', 'shilpi-html-studio' ); ?> <a href="<?php echo esc_url( self::tab_url( 'import' ) ); ?>"><?php esc_html_e( 'Import one', 'shilpi-html-studio' ); ?></a></p></div>
			<?php else : ?>
				<div class="shilpi-html-packages__rows">
					<?php foreach ( $packages as $package ) :
						$summary  = Shilpi_HTML_Studio_Service::package_summary( $package->ID, true );
						$entry    = $summary['entry'];
						$entry_id = 0;
						foreach ( $summary['pages'] as $page ) {
							if ( $page['file'] === $entry ) {
								$entry_id = $page['page_id'];
							}
						}
						$export   = wp_nonce_url( add_query_arg( array( 'action' => Shilpi_HTML_Packages::EXPORT_ACTION, 'package' => $package->ID ), admin_url( 'admin-post.php' ) ), Shilpi_HTML_Packages::EXPORT_ACTION . '_' . $package->ID );
						$original = add_query_arg( 'original', 1, $export );
						?>
						<article class="shilpi-html-packages__row">
							<div><strong><?php echo esc_html( $package->post_title ); ?></strong><small><?php
								echo esc_html(
									sprintf(
										/* translators: 1: pages, 2: files, 3: entry file, 4: AI permission. */
										__( '%1$d pages · %2$d files · entry %3$s · AI: %4$s', 'shilpi-html-studio' ),
										$summary['page_count'],
										$summary['files'],
										$entry,
										$summary['ai']['ai_permission']
									)
								);
								if ( $summary['overrides'] ) {
									echo ' · ' . esc_html( sprintf( /* translators: %d: overrides. */ _n( '%d override', '%d overrides', count( $summary['overrides'] ), 'shilpi-html-studio' ), count( $summary['overrides'] ) ) );
								}
							?></small></div>
							<div class="shilpi-html-packages__actions">
								<?php if ( $entry_id ) : ?><a class="button button-primary" href="<?php echo esc_url( Shilpi_Builder::url( $entry_id ) ); ?>"><?php esc_html_e( 'Edit entry page', 'shilpi-html-studio' ); ?></a><?php endif; ?>
								<?php if ( $entry_id ) : ?><a class="button" href="<?php echo esc_url( get_preview_post_link( $entry_id ) ?: get_permalink( $entry_id ) ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Open', 'shilpi-html-studio' ); ?></a><?php endif; ?>
								<a class="button" href="<?php echo esc_url( self::tab_url( 'audit', array( 'package' => $package->ID ) ) ); ?>"><?php esc_html_e( 'Audit', 'shilpi-html-studio' ); ?></a>
								<a class="button" href="<?php echo esc_url( $export ); ?>"><?php esc_html_e( 'Export ZIP', 'shilpi-html-studio' ); ?></a>
								<?php if ( $summary['overrides'] ) : ?><a class="button" href="<?php echo esc_url( $original ); ?>" title="<?php esc_attr_e( 'Uploaded files without overrides', 'shilpi-html-studio' ); ?>"><?php esc_html_e( 'Export original', 'shilpi-html-studio' ); ?></a><?php endif; ?>
								<form action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="post" onsubmit="return confirm('<?php echo esc_js( __( 'Remove the package files and move all of its generated pages to Trash?', 'shilpi-html-studio' ) ); ?>');">
									<input type="hidden" name="action" value="<?php echo esc_attr( Shilpi_HTML_Packages::DELETE_ACTION ); ?>"><input type="hidden" name="package" value="<?php echo esc_attr( $package->ID ); ?>"><?php wp_nonce_field( Shilpi_HTML_Packages::DELETE_ACTION . '_' . $package->ID ); ?><button class="button button-link-delete" type="submit"><?php esc_html_e( 'Remove', 'shilpi-html-studio' ); ?></button>
								</form>
							</div>
							<details class="shilpi-html-packages__page-list">
								<summary><?php esc_html_e( 'Pages and routes', 'shilpi-html-studio' ); ?></summary>
								<table class="widefat striped shilpi-html-studio__table">
									<thead><tr><th><?php esc_html_e( 'Page', 'shilpi-html-studio' ); ?></th><th><?php esc_html_e( 'File', 'shilpi-html-studio' ); ?></th><th><?php esc_html_e( 'Status', 'shilpi-html-studio' ); ?></th><th><?php esc_html_e( 'Used for', 'shilpi-html-studio' ); ?></th><th></th></tr></thead>
									<tbody>
									<?php foreach ( $summary['pages'] as $page ) :
										$current_route = $page['front'] ? 'front' : $page['route'];
										?>
										<tr>
											<td><strong><?php echo esc_html( $page['title'] ); ?></strong></td>
											<td><code><?php echo esc_html( $page['file'] ); ?></code></td>
											<td><?php echo esc_html( $page['status'] ); ?></td>
											<td>
												<form action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="post" class="shilpi-html-studio__inline">
													<?php self::form_fields( 'shilpi_html_page_route' ); ?>
													<input type="hidden" name="page_id" value="<?php echo esc_attr( $page['page_id'] ); ?>">
													<select name="route" onchange="this.form.submit()">
														<?php foreach ( $routes as $value => $label ) : ?>
															<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $current_route, $value ); ?>><?php echo esc_html( $label ); ?></option>
														<?php endforeach; ?>
													</select>
												</form>
											</td>
											<td class="shilpi-html-studio__nowrap">
												<a class="button button-small" href="<?php echo esc_url( Shilpi_Builder::url( $page['page_id'] ) ); ?>"><?php esc_html_e( 'Edit with Shilpi', 'shilpi-html-studio' ); ?></a>
												<a class="button button-small" href="<?php echo esc_url( get_preview_post_link( $page['page_id'] ) ?: $page['url'] ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Open', 'shilpi-html-studio' ); ?></a>
											</td>
										</tr>
									<?php endforeach; ?>
									</tbody>
								</table>
								<?php self::render_structure( $package->ID, $summary ); ?>
							</details>
						</article>
					<?php endforeach; ?>
				</div>
			<?php endif; ?>
		</section>
		<?php
	}

	/** Shared chrome and form bridges for one package. */
	private static function render_structure( $package_id, array $summary ) {
		$site_chrome = ! empty( $summary['site_chrome'] );
		$menus       = isset( $summary['menus'] ) ? (array) $summary['menus'] : array();
		?>
		<div class="shilpi-html-studio__structure">
			<div class="shilpi-html-studio__line">
				<?php echo esc_html( $site_chrome ? __( 'Header and footer: the site\'s Shilpi templates', 'shilpi-html-studio' ) : __( 'Header and footer: the package\'s own', 'shilpi-html-studio' ) ); ?>
				<form action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="post" class="shilpi-html-studio__inline">
					<?php self::form_fields( 'shilpi_html_site_chrome' ); ?>
					<input type="hidden" name="package" value="<?php echo esc_attr( $package_id ); ?>"><input type="hidden" name="enabled" value="<?php echo esc_attr( $site_chrome ? '0' : '1' ); ?>">
					<button class="button-link" type="submit"><?php echo esc_html( $site_chrome ? __( 'Use the package\'s own', 'shilpi-html-studio' ) : __( 'Use the site\'s', 'shilpi-html-studio' ) ); ?></button>
				</form>
			</div>
			<?php foreach ( $menus as $binding ) : ?>
				<?php $menu = wp_get_nav_menu_object( (int) $binding['menu'] ); ?>
				<div class="shilpi-html-studio__line">
					<?php echo esc_html( sprintf( /* translators: 1: selector, 2: menu name. */ __( 'Navigation %1$s → menu "%2$s"', 'shilpi-html-studio' ), $binding['selector'], $menu ? $menu->name : __( 'deleted', 'shilpi-html-studio' ) ) ); ?>
					<?php if ( $menu ) : ?>
						<a href="<?php echo esc_url( admin_url( 'nav-menus.php?action=edit&menu=' . (int) $menu->term_id ) ); ?>"><?php esc_html_e( 'Edit menu', 'shilpi-html-studio' ); ?></a>
					<?php endif; ?>
					<form action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="post" class="shilpi-html-studio__inline">
						<?php self::form_fields( 'shilpi_html_unbind_menu' ); ?>
						<input type="hidden" name="package" value="<?php echo esc_attr( $package_id ); ?>"><input type="hidden" name="selector" value="<?php echo esc_attr( $binding['selector'] ); ?>">
						<button class="button-link" type="submit"><?php esc_html_e( 'Disconnect', 'shilpi-html-studio' ); ?></button>
					</form>
				</div>
			<?php endforeach; ?>
			<?php foreach ( $summary['chrome'] as $part => $config ) : ?>
				<div class="shilpi-html-studio__line">
					<?php echo esc_html( sprintf( /* translators: 1: part, 2: selector. */ __( 'Shared %1$s: %2$s → template', 'shilpi-html-studio' ), $part, $config['selector'] ) ); ?>
					<a href="<?php echo esc_url( Shilpi_Builder::url( (int) $config['template_id'] ) ); ?>">#<?php echo esc_html( (int) $config['template_id'] ); ?></a>
					<form action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="post" class="shilpi-html-studio__inline">
						<?php self::form_fields( 'shilpi_html_release_chrome' ); ?>
						<input type="hidden" name="package" value="<?php echo esc_attr( $package_id ); ?>"><input type="hidden" name="part" value="<?php echo esc_attr( $part ); ?>">
						<button class="button-link" type="submit"><?php esc_html_e( 'Stop sharing', 'shilpi-html-studio' ); ?></button>
					</form>
				</div>
			<?php endforeach; ?>
			<?php foreach ( $summary['form_bridges'] as $bridge ) : ?>
				<div class="shilpi-html-studio__line">
					<?php echo esc_html( sprintf( /* translators: 1: selector, 2: file, 3: name. */ __( 'Form %1$s on %2$s → Shilpi Forms "%3$s"', 'shilpi-html-studio' ), $bridge['selector'], $bridge['file'], $bridge['name'] ) ); ?>
					<form action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="post" class="shilpi-html-studio__inline">
						<?php self::form_fields( 'shilpi_html_disconnect_form' ); ?>
						<input type="hidden" name="package" value="<?php echo esc_attr( $package_id ); ?>"><input type="hidden" name="selector" value="<?php echo esc_attr( $bridge['selector'] ); ?>"><input type="hidden" name="file" value="<?php echo esc_attr( $bridge['file'] ); ?>">
						<button class="button-link" type="submit"><?php esc_html_e( 'Disconnect', 'shilpi-html-studio' ); ?></button>
					</form>
				</div>
			<?php endforeach; ?>
		</div>
		<?php
	}

	/** Import: direct or to staging. */
	private static function tab_import() {
		?>
		<div class="shilpi-html-packages__grid">
			<section class="shilpi-html-packages__card">
				<h2><?php esc_html_e( 'Import a project', 'shilpi-html-studio' ); ?></h2>
				<p><?php esc_html_e( 'ZIP the project folder itself. index.html is preferred but not required. Server-side PHP and unsafe archive paths are rejected.', 'shilpi-html-studio' ); ?></p>
				<form action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="post" enctype="multipart/form-data">
					<input type="hidden" name="action" value="<?php echo esc_attr( Shilpi_HTML_Packages::IMPORT_ACTION ); ?>">
					<?php wp_nonce_field( Shilpi_HTML_Packages::NONCE ); ?>
					<label><span><?php esc_html_e( 'Project ZIP', 'shilpi-html-studio' ); ?></span><input type="file" name="html_package" accept=".zip,application/zip" required></label>
					<label><span><?php esc_html_e( 'Package name', 'shilpi-html-studio' ); ?></span><input type="text" name="package_name" placeholder="<?php esc_attr_e( 'Taken from the ZIP when empty', 'shilpi-html-studio' ); ?>"></label>
					<label><span><?php esc_html_e( 'Created pages', 'shilpi-html-studio' ); ?></span><select name="page_status"><option value="draft"><?php esc_html_e( 'Draft (review first)', 'shilpi-html-studio' ); ?></option><option value="publish"><?php esc_html_e( 'Publish immediately', 'shilpi-html-studio' ); ?></option></select></label>
					<label class="shilpi-html-packages__check"><input type="checkbox" name="auto_forms" value="1" checked><span><?php esc_html_e( 'Connect local POST forms to Shilpi Forms at render time', 'shilpi-html-studio' ); ?></span></label>
					<label class="shilpi-html-packages__check"><input type="checkbox" name="front_page" value="1"><span><?php esc_html_e( 'Use the entry page as the site homepage (published imports only)', 'shilpi-html-studio' ); ?></span></label>
					<p class="shilpi-html-packages__warning"><strong><?php esc_html_e( 'Trusted code only.', 'shilpi-html-studio' ); ?></strong> <?php esc_html_e( 'Imported JavaScript runs for visitors exactly as supplied.', 'shilpi-html-studio' ); ?></p>
					<div class="shilpi-html-studio__buttons">
						<button class="button button-primary button-hero" type="submit"><?php esc_html_e( 'Import as is', 'shilpi-html-studio' ); ?></button>
						<button class="button button-hero" type="submit" name="shilpi_to_staging" value="1"><?php esc_html_e( 'Send to staging', 'shilpi-html-studio' ); ?></button>
					</div>
				</form>
			</section>
			<section class="shilpi-html-packages__card shilpi-html-packages__card--how">
				<h2><?php esc_html_e( 'Two ways in', 'shilpi-html-studio' ); ?></h2>
				<ol>
					<li><?php esc_html_e( 'Import as is: the files are stored byte for byte and every HTML file becomes a page.', 'shilpi-html-studio' ); ?></li>
					<li><?php esc_html_e( 'Send to staging: nothing is public yet. Review the audit, choose which files become pages, set routes, and let your AI assistant propose changes through MCP. You see the diff and import when ready.', 'shilpi-html-studio' ); ?></li>
					<li><?php esc_html_e( 'Either way, the uploaded files are never edited afterwards. Page edits live in WordPress, file changes in overrides you can remove.', 'shilpi-html-studio' ); ?></li>
				</ol>
			</section>
		</div>
		<?php
	}

	/** Staging list and one staged upload in detail. */
	private static function tab_staging() {
		$all     = Shilpi_HTML_Studio_Staging::all();
		$current = isset( $_GET['stage'] ) ? absint( $_GET['stage'] ) : ( $all ? (int) $all[0]->ID : 0 ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- navigation only.

		if ( ! $all ) {
			echo '<div class="shilpi-html-packages__empty"><p>' . esc_html__( 'Nothing is staged. Use "Send to staging" on the Import tab, or ask your AI assistant to stage a ZIP.', 'shilpi-html-studio' ) . '</p></div>';
			return;
		}
		?>
		<div class="shilpi-html-studio__stages">
			<?php foreach ( $all as $stage ) : ?>
				<a class="<?php echo (int) $stage->ID === $current ? 'is-active' : ''; ?>" href="<?php echo esc_url( self::tab_url( 'staging', array( 'stage' => $stage->ID ) ) ); ?>"><?php echo esc_html( $stage->post_title ); ?></a>
			<?php endforeach; ?>
		</div>
		<?php
		$summary = Shilpi_HTML_Studio_Staging::summary( $current );
		if ( is_wp_error( $summary ) ) {
			echo '<p>' . esc_html( $summary->get_error_message() ) . '</p>';
			return;
		}

		$config = $summary['config'];
		$audit  = Shilpi_HTML_Studio_Audit::staged( Shilpi_HTML_Studio_Staging::work_directory( $current ), $config );
		$diff   = Shilpi_HTML_Studio_Staging::diff( $current );
		$routes = array( '' => __( 'Normal page', 'shilpi-html-studio' ), 'notfound' => __( '404 page', 'shilpi-html-studio' ), 'archive-post' => __( 'Posts archive', 'shilpi-html-studio' ), 'single-post' => __( 'Single post', 'shilpi-html-studio' ) );
		?>
		<section class="shilpi-html-packages__card">
			<h2><?php echo esc_html( $summary['name'] ); ?></h2>
			<p><?php
				echo esc_html(
					sprintf(
						/* translators: 1: file name, 2: files, 3: size, 4: expiry. */
						__( '%1$s · %2$d files · %3$s · private until imported · expires %4$s', 'shilpi-html-studio' ),
						$summary['source']['name'] ?? '',
						$summary['files'],
						size_format( $summary['bytes'] ),
						$summary['expires'] ? wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), strtotime( $summary['expires'] ) ) : ''
					)
				);
			?></p>

			<h3><?php esc_html_e( 'Changes compared with the upload', 'shilpi-html-studio' ); ?></h3>
			<?php if ( $diff['unchanged'] ) : ?>
				<p class="shilpi-html-studio__ok"><?php esc_html_e( 'No file has been changed. Importing now stores the original ZIP byte for byte.', 'shilpi-html-studio' ); ?></p>
			<?php else : ?>
				<?php foreach ( $diff['diffs'] as $file => $text ) : ?>
					<details class="shilpi-html-studio__diff">
						<summary><code><?php echo esc_html( $file ); ?></code>
							<form action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="post" class="shilpi-html-studio__inline">
								<?php self::form_fields( 'shilpi_html_stage_revert' ); ?>
								<input type="hidden" name="stage" value="<?php echo esc_attr( $current ); ?>"><input type="hidden" name="path" value="<?php echo esc_attr( $file ); ?>">
								<button class="button-link" type="submit"><?php esc_html_e( 'Undo this file', 'shilpi-html-studio' ); ?></button>
							</form>
						</summary>
						<pre><?php echo esc_html( $text ); ?></pre>
					</details>
				<?php endforeach; ?>
				<?php if ( $diff['added'] ) : ?><p><?php echo esc_html( __( 'Added:', 'shilpi-html-studio' ) . ' ' . implode( ', ', $diff['added'] ) ); ?></p><?php endif; ?>
			<?php endif; ?>

			<h3><?php esc_html_e( 'Audit', 'shilpi-html-studio' ); ?></h3>
			<?php self::render_issues( $audit['issues'], 'stage', $current, $summary['name'] ); ?>

			<h3><?php esc_html_e( 'Import choices', 'shilpi-html-studio' ); ?></h3>
			<form action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="post">
				<?php self::form_fields( 'shilpi_html_stage_configure' ); ?>
				<input type="hidden" name="stage" value="<?php echo esc_attr( $current ); ?>">
				<table class="widefat striped shilpi-html-studio__table">
					<thead><tr><th><?php esc_html_e( 'Make page', 'shilpi-html-studio' ); ?></th><th><?php esc_html_e( 'File', 'shilpi-html-studio' ); ?></th><th><?php esc_html_e( 'Page title', 'shilpi-html-studio' ); ?></th><th><?php esc_html_e( 'Used for', 'shilpi-html-studio' ); ?></th></tr></thead>
					<tbody>
					<?php foreach ( $summary['html'] as $file ) :
						$page_config = $config['page_config'][ $file ] ?? array();
						?>
						<tr>
							<td><input type="checkbox" name="pages[]" value="<?php echo esc_attr( $file ); ?>" <?php checked( in_array( $file, $config['pages'], true ) ); ?>> <?php if ( $file === $config['entry'] ) : ?><em><?php esc_html_e( 'entry', 'shilpi-html-studio' ); ?></em><?php endif; ?></td>
							<td><code><?php echo esc_html( $file ); ?></code></td>
							<td><input type="text" name="titles[<?php echo esc_attr( $file ); ?>]" value="<?php echo esc_attr( $page_config['title'] ?? '' ); ?>" placeholder="<?php esc_attr_e( 'From the file', 'shilpi-html-studio' ); ?>"></td>
							<td><select name="routes[<?php echo esc_attr( $file ); ?>]"><?php foreach ( $routes as $value => $label ) : ?><option value="<?php echo esc_attr( $value ); ?>" <?php selected( $page_config['route'] ?? '', $value ); ?>><?php echo esc_html( $label ); ?></option><?php endforeach; ?></select></td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
				<p class="description"><?php esc_html_e( 'Unticked HTML files are still stored in the package; they just do not become WordPress pages.', 'shilpi-html-studio' ); ?></p>
				<label class="shilpi-html-packages__check"><input type="checkbox" name="auto_forms" value="1" <?php checked( ! empty( $config['auto_forms'] ) ); ?>><span><?php esc_html_e( 'Connect local POST forms to Shilpi Forms', 'shilpi-html-studio' ); ?></span></label>
				<label class="shilpi-html-packages__check"><input type="checkbox" name="publish" value="1" <?php checked( 'publish', $config['status'] ); ?>><span><?php esc_html_e( 'Publish the pages immediately', 'shilpi-html-studio' ); ?></span></label>
				<label class="shilpi-html-packages__check"><input type="checkbox" name="front_page" value="1" <?php checked( ! empty( $config['front_page'] ) ); ?>><span><?php esc_html_e( 'Use the entry page as the homepage (published only)', 'shilpi-html-studio' ); ?></span></label>
				<?php if ( $config['form_bridges'] ) : ?>
					<p><?php echo esc_html( __( 'Form bridges prepared:', 'shilpi-html-studio' ) . ' ' . implode( ', ', wp_list_pluck( $config['form_bridges'], 'selector' ) ) ); ?></p>
				<?php endif; ?>
				<p><button class="button" type="submit"><?php esc_html_e( 'Save choices', 'shilpi-html-studio' ); ?></button></p>
			</form>

			<div class="shilpi-html-studio__buttons">
				<form action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="post">
					<?php self::form_fields( 'shilpi_html_stage_commit' ); ?>
					<input type="hidden" name="stage" value="<?php echo esc_attr( $current ); ?>">
					<button class="button button-primary button-hero" type="submit"><?php echo esc_html( $diff['unchanged'] ? __( 'Import unchanged', 'shilpi-html-studio' ) : __( 'Import with these changes', 'shilpi-html-studio' ) ); ?></button>
				</form>
				<form action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="post" onsubmit="return confirm('<?php echo esc_js( __( 'Discard this staged upload?', 'shilpi-html-studio' ) ); ?>');">
					<?php self::form_fields( 'shilpi_html_stage_discard' ); ?>
					<input type="hidden" name="stage" value="<?php echo esc_attr( $current ); ?>">
					<button class="button button-link-delete" type="submit"><?php esc_html_e( 'Discard', 'shilpi-html-studio' ); ?></button>
				</form>
			</div>
		</section>
		<?php
		self::render_prompt( 'staging-prompt', sprintf( 'Use the shilpi-html-studio skill. Review the staged HTML upload "%s" (html_package_staging stage_id %d): run the audit, explain each finding to me in simple words, and propose fixes. Do not change any file until I agree; show me the diff before committing.', $summary['name'], $current ) );
	}

	/** AI instructions: brief, locks, permission, prompts, skill. */
	private static function tab_ai() {
		?>
		<section class="shilpi-html-packages__card">
			<h2><?php esc_html_e( 'Default AI permission', 'shilpi-html-studio' ); ?></h2>
			<p><?php esc_html_e( 'Applies to new uploads and to packages without their own setting. Uploaded files are never edited at any level.', 'shilpi-html-studio' ); ?></p>
			<form action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="post" class="shilpi-html-studio__inline">
				<?php self::form_fields( 'shilpi_html_ai_default' ); ?>
				<?php self::level_select( 'level', Shilpi_HTML_Studio_Store::default_level() ); ?>
				<button class="button" type="submit"><?php esc_html_e( 'Save', 'shilpi-html-studio' ); ?></button>
			</form>
			<?php self::connection_status(); ?>
		</section>
		<?php
		$package_id = self::package_picker( 'ai' );
		if ( $package_id ) {
			$package = get_post( $package_id );
			?>
			<section class="shilpi-html-packages__card">
				<h2><?php echo esc_html( sprintf( /* translators: %s: package. */ __( 'Instructions for "%s"', 'shilpi-html-studio' ), $package->post_title ) ); ?></h2>
				<p><?php esc_html_e( 'Every HTML Studio tool returns these to the AI assistant, and the tools enforce the locks. Exported packages carry them along.', 'shilpi-html-studio' ); ?></p>
				<form action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="post">
					<?php self::form_fields( 'shilpi_html_ai_save' ); ?>
					<input type="hidden" name="package" value="<?php echo esc_attr( $package_id ); ?>">
					<label><span><?php esc_html_e( 'Project brief', 'shilpi-html-studio' ); ?></span>
						<textarea name="brief" rows="7" class="large-text" placeholder="<?php esc_attr_e( 'Business name, real contact details, language and tone, what must not change, which pages matter most…', 'shilpi-html-studio' ); ?>"><?php echo esc_textarea( Shilpi_HTML_Studio_Store::brief( $package_id ) ); ?></textarea></label>
					<div class="shilpi-html-packages__grid">
						<label><span><?php esc_html_e( 'Locked files (one per line)', 'shilpi-html-studio' ); ?></span>
							<textarea name="lock_files" rows="4" class="large-text code" placeholder="js/main.js"><?php echo esc_textarea( implode( "\n", Shilpi_HTML_Studio_Store::locked_files( $package_id ) ) ); ?></textarea></label>
						<label><span><?php esc_html_e( 'Locked elements (selectors, one per line)', 'shilpi-html-studio' ); ?></span>
							<textarea name="lock_selectors" rows="4" class="large-text code" placeholder="#header&#10;.marquee-container"><?php echo esc_textarea( implode( "\n", Shilpi_HTML_Studio_Store::locked_selectors( $package_id ) ) ); ?></textarea></label>
					</div>
					<label><span><?php esc_html_e( 'AI permission for this package', 'shilpi-html-studio' ); ?></span><?php self::level_select( 'level', Shilpi_HTML_Studio_Store::ai_level( $package_id ) ); ?></label>
					<p><button class="button button-primary" type="submit"><?php esc_html_e( 'Save instructions', 'shilpi-html-studio' ); ?></button></p>
				</form>
			</section>
			<section class="shilpi-html-packages__card">
				<h2><?php esc_html_e( 'Ready-made requests', 'shilpi-html-studio' ); ?></h2>
				<p><?php esc_html_e( 'Copy one into Claude or another assistant connected to this site.', 'shilpi-html-studio' ); ?></p>
				<?php
				$name    = $package->post_title;
				$prompts = array(
					'audit'   => sprintf( 'Use the shilpi-html-studio skill. Audit the HTML Studio package "%s" (package_id %d) and explain every finding to me in simple words. Do not change anything yet.', $name, $package_id ),
					'content' => sprintf( 'Use the shilpi-html-studio skill. In package "%s" (package_id %d), find all demo content (Lorem ipsum, placeholder e-mails, phone numbers, template credits) and replace it with the details in my project brief. Show me each diff before saving.', $name, $package_id ),
					'forms'   => sprintf( 'Use the shilpi-html-studio skill. Make every contact form in package "%s" (package_id %d) send to Shilpi Forms, then tell me how to test it.', $name, $package_id ),
					'chrome'  => sprintf( 'Use the shilpi-html-studio skill. The header and footer of package "%s" (package_id %d) are copied into every page. Show me a dry run of moving them into shared templates, then do it if I agree.', $name, $package_id ),
					'seo'     => sprintf( 'Use the shilpi-html-studio skill. Give every page of package "%s" (package_id %d) a unique title and meta description based on my project brief, set the 404 page route, and mark demo pages noindex. Ask me before applying.', $name, $package_id ),
				);
				foreach ( $prompts as $key => $prompt ) :
					self::render_prompt( 'prompt-' . $key, $prompt );
				endforeach;
				?>
			</section>
		<?php } ?>
		<section class="shilpi-html-packages__card">
			<h2><?php esc_html_e( 'The shilpi-html-studio skill', 'shilpi-html-studio' ); ?></h2>
			<p><?php esc_html_e( 'Connected assistants load this automatically through get_skill. It also appears on Shilpi → Skills.', 'shilpi-html-studio' ); ?></p>
			<p><a class="button" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=shilpi_html_skill_download' ), self::NONCE ) ); ?>"><?php esc_html_e( 'Download SKILL.md', 'shilpi-html-studio' ); ?></a></p>
			<details><summary><?php esc_html_e( 'View instructions', 'shilpi-html-studio' ); ?></summary><pre class="shilpi-html-studio__skill"><?php echo esc_html( Shilpi_HTML_Studio_Skill::instructions() ); ?></pre></details>
		</section>
		<?php
	}

	/** Whether an assistant can reach this site. */
	private static function connection_status() {
		if ( ! class_exists( 'Shilpi_Connect' ) ) {
			return;
		}
		$enabled = Shilpi_Connect::is_enabled();
		?>
		<p class="<?php echo $enabled ? 'shilpi-html-studio__ok' : 'shilpi-html-studio__warn'; ?>">
			<?php echo esc_html( $enabled ? __( 'The Shilpi MCP server is on, so connected AI assistants can use the HTML Studio tools.', 'shilpi-html-studio' ) : __( 'The Shilpi MCP server is off; AI assistants cannot reach these tools until it is switched on.', 'shilpi-html-studio' ) ); ?>
			<?php if ( ! $enabled ) : ?><a href="<?php echo esc_url( admin_url( 'admin.php?page=shilpi' ) ); ?>"><?php esc_html_e( 'Open Shilpi', 'shilpi-html-studio' ); ?></a><?php endif; ?>
		</p>
		<?php
	}

	/** AI permission select. */
	private static function level_select( $name, $current ) {
		$labels = array(
			'read'  => __( 'Read: look and report only', 'shilpi-html-studio' ),
			'stage' => __( 'Stage: may also prepare staged uploads', 'shilpi-html-studio' ),
			'edit'  => __( 'Edit: may also change pages, overrides and settings (always reversible)', 'shilpi-html-studio' ),
		);
		echo '<select name="' . esc_attr( $name ) . '">';
		foreach ( $labels as $value => $label ) {
			echo '<option value="' . esc_attr( $value ) . '" ' . selected( $current, $value, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select>';
	}

	/** A copyable request. */
	private static function render_prompt( $id, $text ) {
		?>
		<div class="shilpi-html-studio__prompt">
			<textarea id="<?php echo esc_attr( $id ); ?>" readonly rows="3"><?php echo esc_textarea( $text ); ?></textarea>
			<button type="button" class="button" data-shilpi-copy="<?php echo esc_attr( $id ); ?>" data-copied="<?php esc_attr_e( 'Copied', 'shilpi-html-studio' ); ?>"><?php esc_html_e( 'Copy', 'shilpi-html-studio' ); ?></button>
		</div>
		<?php
	}

	/** Audit tab. */
	private static function tab_audit() {
		$package_id = self::package_picker( 'audit' );
		if ( ! $package_id ) {
			return;
		}
		$report = Shilpi_HTML_Studio_Audit::package( $package_id );
		if ( is_wp_error( $report ) ) {
			echo '<p>' . esc_html( $report->get_error_message() ) . '</p>';
			return;
		}
		?>
		<section class="shilpi-html-packages__card">
			<h2><?php echo esc_html( sprintf( /* translators: %s: package. */ __( 'Audit of "%s"', 'shilpi-html-studio' ), $report['package']['title'] ) ); ?></h2>
			<p><?php echo esc_html( sprintf( /* translators: 1: errors, 2: warnings, 3: notes, 4: files. */ __( '%1$d errors · %2$d warnings · %3$d notes · %4$d files checked. Nothing here changes the site.', 'shilpi-html-studio' ), $report['counts']['error'], $report['counts']['warning'], $report['counts']['info'], $report['checked']['files'] ) ); ?></p>
			<?php self::render_issues( $report['issues'], 'package', $package_id, $report['package']['title'] ); ?>
		</section>
		<?php
	}

	/** Issues table with a copyable AI request per issue. */
	private static function render_issues( array $issues, $kind, $id, $name ) {
		if ( ! $issues ) {
			echo '<p class="shilpi-html-studio__ok">' . esc_html__( 'No issues found.', 'shilpi-html-studio' ) . '</p>';
			return;
		}
		?>
		<table class="widefat striped shilpi-html-studio__table">
			<thead><tr><th><?php esc_html_e( 'Level', 'shilpi-html-studio' ); ?></th><th><?php esc_html_e( 'Where', 'shilpi-html-studio' ); ?></th><th><?php esc_html_e( 'Finding', 'shilpi-html-studio' ); ?></th><th><?php esc_html_e( 'Ask AI', 'shilpi-html-studio' ); ?></th></tr></thead>
			<tbody>
			<?php foreach ( $issues as $index => $issue ) :
				$prompt = sprintf(
					'Use the shilpi-html-studio skill. In HTML Studio %s "%s" (%s %d), fix the audit finding "%s"%s: %s Suggested fix: %s Show me the diff before saving.',
					'stage' === $kind ? 'staged upload' : 'package',
					$name,
					'stage' === $kind ? 'stage_id' : 'package_id',
					$id,
					$issue['code'],
					$issue['file'] ? ' in ' . $issue['file'] : '',
					$issue['message'],
					$issue['fix']
				);
				$prompt_id = 'issue-' . $kind . '-' . $index;
				?>
				<tr>
					<td><span class="shilpi-html-studio__sev shilpi-html-studio__sev--<?php echo esc_attr( $issue['severity'] ); ?>"><?php echo esc_html( $issue['severity'] ); ?></span></td>
					<td><code><?php echo esc_html( $issue['file'] ); ?></code></td>
					<td><?php echo esc_html( $issue['message'] ); ?><br><small><?php echo esc_html( $issue['fix'] ); ?></small></td>
					<td><textarea id="<?php echo esc_attr( $prompt_id ); ?>" hidden><?php echo esc_textarea( $prompt ); ?></textarea><button type="button" class="button button-small" data-shilpi-copy="<?php echo esc_attr( $prompt_id ); ?>" data-copied="<?php esc_attr_e( 'Copied', 'shilpi-html-studio' ); ?>"><?php esc_html_e( 'Copy request', 'shilpi-html-studio' ); ?></button></td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}

	/** History: overrides and receipts. */
	private static function tab_history() {
		$package_id = self::package_picker( 'history' );
		if ( ! $package_id ) {
			return;
		}
		$overrides = Shilpi_HTML_Studio_Store::overrides( $package_id );
		$history   = Shilpi_HTML_Studio_Store::history( $package_id );
		?>
		<section class="shilpi-html-packages__card">
			<h2><?php esc_html_e( 'File overrides', 'shilpi-html-studio' ); ?></h2>
			<p><?php esc_html_e( 'The uploaded originals are untouched. Removing an override makes every page use the original file again.', 'shilpi-html-studio' ); ?></p>
			<?php if ( ! $overrides ) : ?>
				<p class="shilpi-html-studio__ok"><?php esc_html_e( 'No overrides. Every file is exactly as uploaded.', 'shilpi-html-studio' ); ?></p>
			<?php endif; ?>
			<?php foreach ( $overrides as $path => $record ) :
				$original = Shilpi_HTML_Studio_Store::read_file( $package_id, $path, true );
				$current  = Shilpi_HTML_Studio_Store::read_file( $package_id, $path );
				?>
				<details class="shilpi-html-studio__diff">
					<summary><code><?php echo esc_html( $path ); ?></code> <small><?php echo esc_html( sprintf( '%s · %s', $record['via'], wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $record['updated'] ) ) ); ?></small>
						<form action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="post" class="shilpi-html-studio__inline">
							<?php self::form_fields( 'shilpi_html_restore_file' ); ?>
							<input type="hidden" name="package" value="<?php echo esc_attr( $package_id ); ?>"><input type="hidden" name="path" value="<?php echo esc_attr( $path ); ?>">
							<button class="button-link" type="submit"><?php esc_html_e( 'Use original', 'shilpi-html-studio' ); ?></button>
						</form>
					</summary>
					<pre><?php echo esc_html( is_string( $original ) && is_string( $current ) ? Shilpi_HTML_Studio_Util::unified_diff( $original, $current, $path, 300 ) : '' ); ?></pre>
				</details>
			<?php endforeach; ?>
		</section>
		<section class="shilpi-html-packages__card">
			<h2><?php esc_html_e( 'Change history', 'shilpi-html-studio' ); ?></h2>
			<?php if ( ! $history ) : ?>
				<p><?php esc_html_e( 'No changes recorded yet.', 'shilpi-html-studio' ); ?></p>
			<?php else : ?>
				<table class="widefat striped shilpi-html-studio__table">
					<thead><tr><th><?php esc_html_e( 'When', 'shilpi-html-studio' ); ?></th><th><?php esc_html_e( 'Who', 'shilpi-html-studio' ); ?></th><th><?php esc_html_e( 'Change', 'shilpi-html-studio' ); ?></th><th><?php esc_html_e( 'Receipt', 'shilpi-html-studio' ); ?></th><th></th></tr></thead>
					<tbody>
					<?php foreach ( $history as $entry ) :
						$can_undo = ! $entry['undone'] && '' !== (string) get_post_meta( $package_id, Shilpi_HTML_Studio_Store::META_UNDO_PREFIX . $entry['id'], true );
						?>
						<tr class="<?php echo $entry['undone'] ? 'is-undone' : ''; ?>">
							<td class="shilpi-html-studio__nowrap"><?php echo esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $entry['time'] ) ); ?></td>
							<td><?php echo esc_html( $entry['user'] . ( 'mcp' === $entry['via'] ? ' (AI)' : '' ) ); ?></td>
							<td><?php echo esc_html( $entry['summary'] ); ?><?php if ( $entry['undone'] ) : ?> <em><?php esc_html_e( '(rolled back)', 'shilpi-html-studio' ); ?></em><?php endif; ?></td>
							<td><code><?php echo esc_html( $entry['id'] ); ?></code></td>
							<td>
								<?php if ( $can_undo ) : ?>
									<form action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="post" onsubmit="return confirm('<?php echo esc_js( 'import' === $entry['action'] ? __( 'Rolling back an import removes the package files and trashes its pages. Continue?', 'shilpi-html-studio' ) : __( 'Roll back this change?', 'shilpi-html-studio' ) ); ?>');">
										<?php self::form_fields( 'shilpi_html_rollback' ); ?>
										<input type="hidden" name="package" value="<?php echo esc_attr( $package_id ); ?>"><input type="hidden" name="receipt" value="<?php echo esc_attr( $entry['id'] ); ?>">
										<button class="button button-small" type="submit"><?php esc_html_e( 'Roll back', 'shilpi-html-studio' ); ?></button>
									</form>
								<?php endif; ?>
							</td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
			<?php endif; ?>
		</section>
		<?php
	}

	/* ------------------------------------------------------------------
	 * Handlers
	 * ---------------------------------------------------------------- */

	/** Capability + nonce for every handler. */
	private static function guard() {
		Shilpi_HTML_Packages::require_manager();
		check_admin_referer( self::NONCE );
	}

	/** Finish a handler with a notice. */
	private static function done( $result, $success, $tab, array $args = array() ) {
		if ( is_wp_error( $result ) ) {
			Shilpi_HTML_Packages::redirect_notice( 'error', $result->get_error_message(), $tab, $args );
		}
		Shilpi_HTML_Packages::redirect_notice( 'success', $success, $tab, $args );
	}

	// phpcs:disable WordPress.Security.NonceVerification.Missing -- every handler below starts with self::guard(), which checks the capability and runs check_admin_referer().

	/** Upload to staging (the Import form's second button). */
	public static function handle_stage() {
		Shilpi_HTML_Packages::require_manager();
		check_admin_referer( Shilpi_HTML_Packages::NONCE );

		$upload = isset( $_FILES['html_package'] ) && is_array( $_FILES['html_package'] ) ? $_FILES['html_package'] : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- temp upload validated below.
		if ( empty( $upload['tmp_name'] ) || UPLOAD_ERR_OK !== (int) ( $upload['error'] ?? UPLOAD_ERR_NO_FILE ) || ! is_uploaded_file( $upload['tmp_name'] ) ) {
			Shilpi_HTML_Packages::redirect_notice( 'error', __( 'Choose a valid ZIP package and try again.', 'shilpi-html-studio' ), 'import' );
		}

		$result = Shilpi_HTML_Studio_Staging::stage(
			$upload['tmp_name'],
			sanitize_text_field( wp_unslash( $_POST['package_name'] ?? '' ) ),
			sanitize_file_name( (string) ( $upload['name'] ?? 'package.zip' ) )
		);
		if ( ! is_wp_error( $result ) ) {
			Shilpi_HTML_Studio_Staging::configure(
				$result['stage_id'],
				array(
					'auto_forms' => ! empty( $_POST['auto_forms'] ),
					'status'     => 'publish' === sanitize_key( wp_unslash( $_POST['page_status'] ?? '' ) ) ? 'publish' : 'draft',
					'front_page' => ! empty( $_POST['front_page'] ),
				)
			);
		}

		self::done( $result, __( 'Staged privately. Review the audit, then import when ready.', 'shilpi-html-studio' ), 'staging', is_wp_error( $result ) ? array() : array( 'stage' => $result['stage_id'] ) );
	}

	/** Save staging import choices. */
	public static function handle_stage_configure() {
		self::guard();
		$stage_id = absint( $_POST['stage'] ?? 0 );
		$titles   = isset( $_POST['titles'] ) ? (array) wp_unslash( $_POST['titles'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized in configure().
		$routes   = isset( $_POST['routes'] ) ? (array) wp_unslash( $_POST['routes'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized in configure().
		$config   = array();
		foreach ( $titles as $file => $title ) {
			$config[ $file ]['title'] = $title;
		}
		foreach ( $routes as $file => $route ) {
			$config[ $file ]['route'] = $route;
		}

		$result = Shilpi_HTML_Studio_Staging::configure(
			$stage_id,
			array(
				'pages'       => isset( $_POST['pages'] ) ? array_map( 'sanitize_text_field', (array) wp_unslash( $_POST['pages'] ) ) : array(),
				'page_config' => $config,
				'auto_forms'  => ! empty( $_POST['auto_forms'] ),
				'status'      => ! empty( $_POST['publish'] ) ? 'publish' : 'draft',
				'front_page'  => ! empty( $_POST['front_page'] ),
			)
		);
		self::done( $result, __( 'Import choices saved.', 'shilpi-html-studio' ), 'staging', array( 'stage' => $stage_id ) );
	}

	/** Import a staged upload. */
	public static function handle_stage_commit() {
		self::guard();
		$result = Shilpi_HTML_Studio_Staging::commit( absint( $_POST['stage'] ?? 0 ) );
		self::done(
			$result,
			is_wp_error( $result ) ? '' : sprintf( /* translators: 1: title, 2: pages. */ __( 'Imported "%1$s" with %2$d pages.', 'shilpi-html-studio' ), $result['title'], count( $result['pages'] ) ),
			is_wp_error( $result ) ? 'staging' : 'packages'
		);
	}

	/** Discard a staged upload. */
	public static function handle_stage_discard() {
		self::guard();
		self::done( Shilpi_HTML_Studio_Staging::discard( absint( $_POST['stage'] ?? 0 ) ), __( 'The staged upload was discarded.', 'shilpi-html-studio' ), 'staging' );
	}

	/** Undo staged edits to one file. */
	public static function handle_stage_revert() {
		self::guard();
		$stage_id = absint( $_POST['stage'] ?? 0 );
		self::done( Shilpi_HTML_Studio_Staging::revert( $stage_id, sanitize_text_field( wp_unslash( $_POST['path'] ?? '' ) ) ), __( 'The file is back to the uploaded version.', 'shilpi-html-studio' ), 'staging', array( 'stage' => $stage_id ) );
	}

	/** Save one package's AI instructions. */
	public static function handle_ai_save() {
		self::guard();
		$package_id = absint( $_POST['package'] ?? 0 );
		$package    = Shilpi_HTML_Studio_Store::package( $package_id );
		if ( ! is_wp_error( $package ) ) {
			Shilpi_HTML_Studio_Store::save_ai_settings(
				$package_id,
				wp_unslash( $_POST['brief'] ?? '' ), // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized in save_ai_settings().
				preg_split( '/\r\n|\r|\n/', (string) wp_unslash( $_POST['lock_files'] ?? '' ) ), // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- normalized per line.
				preg_split( '/\r\n|\r|\n/', (string) wp_unslash( $_POST['lock_selectors'] ?? '' ) ), // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- validated per line.
				sanitize_key( wp_unslash( $_POST['level'] ?? '' ) )
			);
		}
		self::done( $package, __( 'AI instructions saved.', 'shilpi-html-studio' ), 'ai', array( 'package' => $package_id ) );
	}

	/** Save the site-wide default AI permission. */
	public static function handle_ai_default() {
		self::guard();
		$level = sanitize_key( wp_unslash( $_POST['level'] ?? '' ) );
		if ( in_array( $level, Shilpi_HTML_Studio_Store::LEVELS, true ) ) {
			update_option( Shilpi_HTML_Studio_Store::OPTION_DEFAULT_LEVEL, $level, false );
		}
		self::done( true, __( 'Default AI permission saved.', 'shilpi-html-studio' ), 'ai' );
	}

	/** Roll back one receipt. */
	public static function handle_rollback() {
		self::guard();
		$package_id = absint( $_POST['package'] ?? 0 );
		$result     = Shilpi_HTML_Studio_Store::rollback( $package_id, sanitize_key( wp_unslash( $_POST['receipt'] ?? '' ) ) );
		self::done( $result, __( 'The change was rolled back.', 'shilpi-html-studio' ), get_post( $package_id ) ? 'history' : 'packages', get_post( $package_id ) ? array( 'package' => $package_id ) : array() );
	}

	/** Remove one override. */
	public static function handle_restore_file() {
		self::guard();
		$package_id = absint( $_POST['package'] ?? 0 );
		self::done( Shilpi_HTML_Studio_Store::remove_override( $package_id, sanitize_text_field( wp_unslash( $_POST['path'] ?? '' ) ) ), __( 'The original file is in use again.', 'shilpi-html-studio' ), 'history', array( 'package' => $package_id ) );
	}

	/** Route a package page from the Packages tab. */
	public static function handle_page_route() {
		self::guard();
		$route = sanitize_key( wp_unslash( $_POST['route'] ?? '' ) );
		self::done( Shilpi_HTML_Studio_Service::page_set_route( absint( $_POST['page_id'] ?? 0 ), '' === $route ? 'normal' : $route ), __( 'Page route saved.', 'shilpi-html-studio' ), 'packages' );
	}

	/** Stop sharing a header/footer. */
	public static function handle_release_chrome() {
		self::guard();
		self::done( Shilpi_HTML_Studio_Service::release_chrome( absint( $_POST['package'] ?? 0 ), sanitize_key( wp_unslash( $_POST['part'] ?? '' ) ) ), __( 'Pages show their own copy again.', 'shilpi-html-studio' ), 'packages' );
	}

	/** Choose whose header and footer a package shows. */
	public static function handle_site_chrome() {
		self::guard();
		$enabled = ! empty( $_POST['enabled'] );
		self::done(
			Shilpi_HTML_Studio_Dynamic::set_site_chrome( absint( $_POST['package'] ?? 0 ), $enabled ),
			$enabled ? __( 'Pages now show the site\'s header and footer.', 'shilpi-html-studio' ) : __( 'Pages show the package\'s own header and footer.', 'shilpi-html-studio' ),
			'packages'
		);
	}

	/** Stop a navigation list following a WordPress menu. */
	public static function handle_unbind_menu() {
		self::guard();
		self::done(
			Shilpi_HTML_Studio_Dynamic::unbind_menu( absint( $_POST['package'] ?? 0 ), sanitize_text_field( wp_unslash( $_POST['selector'] ?? '' ) ) ),
			__( 'The navigation shows the template\'s own links again.', 'shilpi-html-studio' ),
			'packages'
		);
	}

	/** Remove a form bridge. */
	public static function handle_disconnect_form() {
		self::guard();
		self::done( Shilpi_HTML_Studio_Service::disconnect_form( absint( $_POST['package'] ?? 0 ), sanitize_text_field( wp_unslash( $_POST['selector'] ?? '' ) ), sanitize_text_field( wp_unslash( $_POST['file'] ?? '*' ) ) ), __( 'Form disconnected.', 'shilpi-html-studio' ), 'packages' );
	}

	/** Download the skill as a portable SKILL.md. */
	public static function handle_skill_download() {
		Shilpi_HTML_Packages::require_manager();
		check_admin_referer( self::NONCE );

		$markdown = "---\nname: Shilpi HTML Studio\nslug: shilpi-html-studio\ndescription: Read for every imported static HTML project: staging before import, package pages, overrides, shared header/footer, forms, routes, audits and exports.\n---\n\n" . Shilpi_HTML_Studio_Skill::instructions();
		nocache_headers();
		header( 'Content-Type: text/markdown; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="shilpi-html-studio-SKILL.md"' );
		echo $markdown; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- downloaded Markdown file.
		exit;
	}

	// phpcs:enable WordPress.Security.NonceVerification.Missing
}
