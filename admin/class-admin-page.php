<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Abstrengin_YT_Admin_Page {

	public function __construct() {
		add_action( 'admin_menu',                                          array( $this, 'add_menu' ) );
		add_action( 'admin_post_abstrengin_yt_save_settings',              array( $this, 'save_settings' ) );
		add_action( 'admin_post_abstrengin_yt_sync_now',                   array( $this, 'handle_sync_now' ) );
		add_action( 'admin_post_abstrengin_yt_clear_log',                  array( $this, 'clear_log' ) );
		add_action( 'admin_post_abstrengin_yt_preview',                    array( $this, 'handle_preview' ) );
		add_action( 'admin_post_abstrengin_yt_rebuild_game_titles',        array( $this, 'handle_rebuild_game_titles' ) );
		add_action( 'admin_post_abstrengin_yt_repair_descriptions',        array( $this, 'handle_repair_descriptions' ) );
	}

	// ---------------------------------------------------------------------------
	// Menu
	// ---------------------------------------------------------------------------

	public function add_menu() {
		add_menu_page(
			'YouTube Sync',
			'YouTube Sync',
			'manage_options',
			'abstrengin-yt-sync',
			array( $this, 'render_page' ),
			'dashicons-video-alt3',
			30
		);
	}

	// ---------------------------------------------------------------------------
	// Form handlers
	// ---------------------------------------------------------------------------

	public function save_settings() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Unauthorized', 403 );
		}
		check_admin_referer( 'abstrengin_yt_save_settings' );

		// API key.
		update_option( 'abstrengin_yt_api_key', sanitize_text_field( $_POST['abstrengin_yt_api_key'] ?? '' ) );

		// Sync frequency.
		$allowed_frequencies = array( 'abstrengin_30min', 'hourly', 'abstrengin_6hours', 'twicedaily', 'daily' );
		$frequency = sanitize_text_field( $_POST['abstrengin_yt_sync_frequency'] ?? 'hourly' );
		if ( ! in_array( $frequency, $allowed_frequencies, true ) ) {
			$frequency = 'hourly';
		}
		update_option( 'abstrengin_yt_sync_frequency', $frequency );

		// Batch size.
		$batch_size = absint( $_POST['abstrengin_yt_batch_size'] ?? 20 );
		update_option( 'abstrengin_yt_batch_size', max( 1, min( 50, $batch_size ) ) );

		// Playlist mappings.
		$mappings       = array();
		$playlist_ids   = (array) ( $_POST['abstrengin_playlist_id']   ?? array() );
		$taxonomies     = (array) ( $_POST['abstrengin_taxonomy']       ?? array() );
		$term_ids       = (array) ( $_POST['abstrengin_term_id']        ?? array() );
		$post_types     = (array) ( $_POST['abstrengin_post_type']      ?? array() );
		$last_syncs     = (array) ( $_POST['abstrengin_last_sync']      ?? array() );
		$last_counts    = (array) ( $_POST['abstrengin_last_count']     ?? array() );

		foreach ( $playlist_ids as $i => $playlist_id ) {
			$playlist_id = sanitize_text_field( $playlist_id );
			if ( empty( $playlist_id ) ) {
				continue;
			}
			$mappings[] = array(
				'playlist_id' => $playlist_id,
				'taxonomy'    => sanitize_text_field( $taxonomies[ $i ] ?? 'video_categories' ),
				'term_id'     => absint( $term_ids[ $i ] ?? 0 ),
				'post_type'   => sanitize_text_field( $post_types[ $i ] ?? 'ae_video_post_type' ),
				'last_sync'   => sanitize_text_field( $last_syncs[ $i ] ?? '' ),
				'last_count'  => absint( $last_counts[ $i ] ?? 0 ),
			);
		}

		update_option( 'abstrengin_yt_mappings', $mappings );

		wp_safe_redirect( admin_url( 'admin.php?page=abstrengin-yt-sync&saved=1' ) );
		exit;
	}

	public function handle_sync_now() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Unauthorized', 403 );
		}
		check_admin_referer( 'abstrengin_yt_sync_now' );

		$syncer = new Abstrengin_YT_Syncer();

		if ( isset( $_POST['mapping_index'] ) && $_POST['mapping_index'] !== '' ) {
			$index    = absint( $_POST['mapping_index'] );
			$mappings = get_option( 'abstrengin_yt_mappings', array() );
			if ( isset( $mappings[ $index ] ) ) {
				$syncer->sync_mapping( $mappings[ $index ], $index );
			}
		} else {
			$syncer->sync_all();
		}

		wp_safe_redirect( admin_url( 'admin.php?page=abstrengin-yt-sync&synced=1' ) );
		exit;
	}

	public function clear_log() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Unauthorized', 403 );
		}
		check_admin_referer( 'abstrengin_yt_clear_log' );
		update_option( 'abstrengin_yt_sync_log', array() );
		wp_safe_redirect( admin_url( 'admin.php?page=abstrengin-yt-sync&cleared=1' ) );
		exit;
	}

	public function handle_repair_descriptions() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Unauthorized', 403 );
		}
		check_admin_referer( 'abstrengin_yt_repair_descriptions' );

		$syncer  = new Abstrengin_YT_Syncer();
		$updated = $syncer->repair_descriptions();

		wp_safe_redirect( admin_url( 'admin.php?page=abstrengin-yt-sync&repaired=' . $updated ) );
		exit;
	}

	public function handle_rebuild_game_titles() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Unauthorized', 403 );
		}
		check_admin_referer( 'abstrengin_yt_rebuild_game_titles' );

		$post_ids = get_posts( array(
			'post_type'      => 'ae_video_post_type',
			'post_status'    => 'publish',
			'posts_per_page' => -1,
			'fields'         => 'ids',
			'meta_query'     => array(
				array( 'key' => '_abstrengin_youtube_id', 'compare' => 'EXISTS' ),
			),
		) );

		$updated = 0;
		foreach ( $post_ids as $post_id ) {
			$game = Abstrengin_YT_Syncer::extract_game_title( get_the_title( $post_id ) );
			update_post_meta( $post_id, '_abstrengin_game_title', $game );
			$updated++;
		}

		wp_safe_redirect( admin_url( 'admin.php?page=abstrengin-yt-sync&rebuilt=' . $updated ) );
		exit;
	}

	public function handle_preview() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Unauthorized', 403 );
		}
		check_admin_referer( 'abstrengin_yt_preview' );

		$index    = absint( $_POST['mapping_index'] ?? 0 );
		$mappings = get_option( 'abstrengin_yt_mappings', array() );
		$api_key  = get_option( 'abstrengin_yt_api_key', '' );

		if ( ! isset( $mappings[ $index ] ) || ! $api_key ) {
			wp_safe_redirect( admin_url( 'admin.php?page=abstrengin-yt-sync&preview_error=1' ) );
			exit;
		}

		set_time_limit( 0 );

		$api   = new Abstrengin_YouTube_API( $api_key );
		$items = $api->get_playlist_items( $mappings[ $index ]['playlist_id'] );

		if ( is_wp_error( $items ) ) {
			wp_safe_redirect( admin_url( 'admin.php?page=abstrengin-yt-sync&preview_error=1' ) );
			exit;
		}

		$syncer  = new Abstrengin_YT_Syncer();
		$preview = array();
		foreach ( $items as $item ) {
			$preview[] = array(
				'video_id'  => $item['video_id'],
				'title'     => $item['title'],
				'published' => $item['published'],
				'imported'  => $syncer->post_exists( $item['video_id'] ),
			);
		}

		set_transient( 'abstrengin_yt_preview_' . $index, $preview, 15 * MINUTE_IN_SECONDS );
		wp_safe_redirect( admin_url( 'admin.php?page=abstrengin-yt-sync&preview_mapping=' . $index ) );
		exit;
	}

	// ---------------------------------------------------------------------------
	// Admin page render
	// ---------------------------------------------------------------------------

	public function render_page() {
		$api_key    = get_option( 'abstrengin_yt_api_key', '' );
		$frequency  = get_option( 'abstrengin_yt_sync_frequency', 'hourly' );
		$batch_size = (int) get_option( 'abstrengin_yt_batch_size', 20 );
		$mappings   = get_option( 'abstrengin_yt_mappings', array() );
		$log        = get_option( 'abstrengin_yt_sync_log', array() );
		$next_sync  = wp_next_scheduled( ABSTRENGIN_YT_SYNC_CRON_HOOK );
		$syncer     = new Abstrengin_YT_Syncer();

		$tax_term_map = $this->get_taxonomy_term_map();
		$post_types   = get_post_types( array( 'public' => true ), 'objects' );
		?>
		<div class="wrap">
			<h1 style="display:flex;align-items:center;gap:8px;">
				<span class="dashicons dashicons-video-alt3" style="font-size:28px;height:28px;line-height:1;"></span>
				YouTube Sync
			</h1>

			<?php if ( isset( $_GET['saved'] ) ) : ?>
				<div class="notice notice-success is-dismissible"><p><strong>Settings saved.</strong></p></div>
			<?php endif; ?>
			<?php if ( isset( $_GET['synced'] ) ) : ?>
				<div class="notice notice-success is-dismissible"><p><strong>Sync complete.</strong> See the log below for details.</p></div>
			<?php endif; ?>
			<?php if ( isset( $_GET['cleared'] ) ) : ?>
				<div class="notice notice-success is-dismissible"><p><strong>Log cleared.</strong></p></div>
			<?php endif; ?>
			<?php if ( isset( $_GET['rebuilt'] ) ) : ?>
				<div class="notice notice-success is-dismissible"><p><strong>Game titles rebuilt</strong> for <?php echo (int) $_GET['rebuilt']; ?> post(s). The Game filter on the front end will now be populated.</p></div>
			<?php endif; ?>
			<?php if ( isset( $_GET['repaired'] ) ) : ?>
				<div class="notice notice-success is-dismissible"><p><strong>Descriptions repaired</strong> for <?php echo (int) $_GET['repaired']; ?> post(s). See the log for details.</p></div>
			<?php endif; ?>
			<?php if ( isset( $_GET['preview_error'] ) ) : ?>
				<div class="notice notice-error is-dismissible"><p><strong>Preview failed.</strong> Check your API key and playlist ID, then try again.</p></div>
			<?php endif; ?>

			<?php // ----------------------------------------------------------------
			// PLAYLIST PREVIEW (shown when ?preview_mapping=N is in the URL)
			// ---------------------------------------------------------------- ?>
			<?php if ( isset( $_GET['preview_mapping'] ) ) :
				$this->render_preview_table( (int) $_GET['preview_mapping'], $mappings, $batch_size );
			endif; ?>

			<?php // ----------------------------------------------------------------
			// SETTINGS + MAPPINGS FORM
			// ---------------------------------------------------------------- ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php wp_nonce_field( 'abstrengin_yt_save_settings' ); ?>
				<input type="hidden" name="action" value="abstrengin_yt_save_settings">

				<h2>Settings</h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row">
							<label for="abstrengin_yt_api_key">YouTube API Key</label>
						</th>
						<td>
							<input type="password" id="abstrengin_yt_api_key" name="abstrengin_yt_api_key"
								value="<?php echo esc_attr( $api_key ); ?>"
								class="regular-text" autocomplete="new-password">
							<p class="description">
								Your YouTube Data API v3 key from Google Cloud Console.
								In the Console, restrict this key to the <em>YouTube Data API v3</em> only.
							</p>
						</td>
					</tr>
					<tr>
						<th scope="row">
							<label for="abstrengin_yt_sync_frequency">Sync Frequency</label>
						</th>
						<td>
							<select id="abstrengin_yt_sync_frequency" name="abstrengin_yt_sync_frequency">
								<option value="abstrengin_30min"  <?php selected( $frequency, 'abstrengin_30min' ); ?>>Every 30 Minutes</option>
								<option value="hourly"            <?php selected( $frequency, 'hourly' ); ?>>Hourly</option>
								<option value="abstrengin_6hours" <?php selected( $frequency, 'abstrengin_6hours' ); ?>>Every 6 Hours</option>
								<option value="twicedaily"        <?php selected( $frequency, 'twicedaily' ); ?>>Twice Daily</option>
								<option value="daily"             <?php selected( $frequency, 'daily' ); ?>>Daily</option>
							</select>
							<?php if ( $next_sync ) : ?>
								<p class="description">
									Next automatic sync: <strong><?php echo esc_html( get_date_from_gmt( gmdate( 'Y-m-d H:i:s', $next_sync ), 'M j, Y g:i a' ) ); ?></strong>
								</p>
							<?php else : ?>
								<p class="description" style="color:#d63638;">⚠ No sync scheduled. Save settings to activate.</p>
							<?php endif; ?>
						</td>
					</tr>
					<tr>
						<th scope="row">
							<label for="abstrengin_yt_batch_size">Batch Size</label>
						</th>
						<td>
							<select id="abstrengin_yt_batch_size" name="abstrengin_yt_batch_size">
								<option value="5"  <?php selected( $batch_size, 5 ); ?>>5 per sync</option>
								<option value="10" <?php selected( $batch_size, 10 ); ?>>10 per sync</option>
								<option value="20" <?php selected( $batch_size, 20 ); ?>>20 per sync</option>
								<option value="30" <?php selected( $batch_size, 30 ); ?>>30 per sync</option>
								<option value="50" <?php selected( $batch_size, 50 ); ?>>50 per sync</option>
							</select>
							<p class="description">
								How many videos to import per sync run. Set lower (5–10) for large playlists to avoid timeouts.
								Click <strong>Sync Now</strong> or <strong>Continue</strong> repeatedly to work through the full playlist.
							</p>
						</td>
					</tr>
				</table>

				<h2>Playlist Mappings</h2>
				<p class="description">
					Each row maps a YouTube playlist to a WordPress taxonomy term.
					When the sync runs, new videos are created as posts and assigned to that term automatically.
				</p>

				<table class="wp-list-table widefat fixed striped" id="abstrengin-mappings-table" style="margin-bottom:12px;">
					<thead>
						<tr>
							<th style="width:30%;">YouTube Playlist ID</th>
							<th style="width:15%;">Taxonomy</th>
							<th style="width:20%;">Assign to Term</th>
							<th style="width:15%;">Post Type</th>
							<th style="width:12%;">Last Sync</th>
							<th style="width:8%;"></th>
						</tr>
					</thead>
					<tbody id="abstrengin-mappings-body">
						<?php if ( empty( $mappings ) ) : ?>
							<tr id="abstrengin-empty-row">
								<td colspan="6" style="text-align:center;color:#777;padding:20px;">
									No mappings yet — click <strong>Add Mapping</strong> to get started.
								</td>
							</tr>
						<?php else : ?>
							<?php foreach ( $mappings as $i => $mapping ) : ?>
								<?php $this->render_mapping_row( $i, $mapping, $tax_term_map, $post_types ); ?>
							<?php endforeach; ?>
						<?php endif; ?>
					</tbody>
				</table>

				<p>
					<button type="button" id="abstrengin-add-mapping" class="button">&#43; Add Mapping</button>
				</p>

				<?php submit_button( 'Save Settings' ); ?>
			</form>

			<?php // ----------------------------------------------------------------
			// MANUAL SYNC TABLE (separate forms — cannot nest forms in HTML)
			// ---------------------------------------------------------------- ?>
			<?php if ( ! empty( $mappings ) ) : ?>
				<h2>Manual Sync</h2>
				<table class="wp-list-table widefat fixed striped">
					<thead>
						<tr>
							<th>Playlist ID</th>
							<th>Assigned Term</th>
							<th>Last Sync</th>
							<th>Queue / Last Import</th>
							<th style="width:200px;">Actions</th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $mappings as $i => $mapping ) :
							$term        = get_term( (int) $mapping['term_id'], $mapping['taxonomy'] );
							$term_name   = ( $term && ! is_wp_error( $term ) ) ? $term->name : '— unknown —';
							$pending_cnt = $syncer->get_pending_count( $i );
							?>
							<tr>
								<td><code><?php echo esc_html( $mapping['playlist_id'] ); ?></code></td>
								<td><?php echo esc_html( $term_name ); ?> <small style="color:#777;">(<?php echo esc_html( $mapping['taxonomy'] ); ?>)</small></td>
								<td><?php echo esc_html( $mapping['last_sync'] ?: 'Never' ); ?></td>
								<td>
									<?php if ( $pending_cnt > 0 ) : ?>
										<span style="color:#dba617;font-weight:600;">&#9203; <?php echo $pending_cnt; ?> in queue</span>
									<?php else : ?>
										<?php echo (int) ( $mapping['last_count'] ?? 0 ); ?> imported last run
									<?php endif; ?>
								</td>
								<td style="white-space:nowrap;">
									<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline;">
										<?php wp_nonce_field( 'abstrengin_yt_preview' ); ?>
										<input type="hidden" name="action" value="abstrengin_yt_preview">
										<input type="hidden" name="mapping_index" value="<?php echo (int) $i; ?>">
										<button type="submit" class="button button-small">Preview</button>
									</form>
									<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline;margin-left:4px;">
										<?php wp_nonce_field( 'abstrengin_yt_sync_now' ); ?>
										<input type="hidden" name="action" value="abstrengin_yt_sync_now">
										<input type="hidden" name="mapping_index" value="<?php echo (int) $i; ?>">
										<button type="submit" class="button <?php echo $pending_cnt > 0 ? 'button-secondary' : 'button-primary'; ?>">
											<?php echo $pending_cnt > 0 ? 'Continue (' . $pending_cnt . ')' : 'Sync Now'; ?>
										</button>
									</form>
								</td>
							</tr>
						<?php endforeach; ?>
						<tr>
							<td colspan="4"><strong>Sync every playlist at once</strong></td>
							<td>
								<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
									<?php wp_nonce_field( 'abstrengin_yt_sync_now' ); ?>
									<input type="hidden" name="action" value="abstrengin_yt_sync_now">
									<button type="submit" class="button button-secondary">Sync All</button>
								</form>
							</td>
						</tr>
					</tbody>
				</table>
			<?php endif; ?>

			<?php // ----------------------------------------------------------------
			// UTILITIES
			// ---------------------------------------------------------------- ?>
			<h2 style="margin-top:30px;">Utilities</h2>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row">Rebuild Game Titles</th>
					<td>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
							<?php wp_nonce_field( 'abstrengin_yt_rebuild_game_titles' ); ?>
							<input type="hidden" name="action" value="abstrengin_yt_rebuild_game_titles">
							<button type="submit" class="button">Run Rebuild</button>
						</form>
						<p class="description">
							Scans every imported video post and extracts the game name from the title
							(splits on <code> | </code>, <code> - </code>, <code> – </code> etc.).
							Run this once to populate the <strong>Game</strong> filter on the front end.
							New imports are tagged automatically.
						</p>
					</td>
				</tr>
				<tr>
					<th scope="row">Repair Descriptions</th>
					<td>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
							<?php wp_nonce_field( 'abstrengin_yt_repair_descriptions' ); ?>
							<input type="hidden" name="action" value="abstrengin_yt_repair_descriptions">
							<button type="submit" class="button">Run Repair</button>
						</form>
						<p class="description">
							Re-fetches the YouTube description for every imported post and rebuilds the
							formatted paragraph blocks. Use this to fix posts with missing descriptions
							or descriptions that appeared as one giant unformatted paragraph.
						</p>
					</td>
				</tr>
			</table>

			<?php // ----------------------------------------------------------------
			// SYNC LOG
			// ---------------------------------------------------------------- ?>
			<h2 style="display:flex;align-items:center;gap:12px;margin-top:30px;">
				Sync Log
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline;margin:0;">
					<?php wp_nonce_field( 'abstrengin_yt_clear_log' ); ?>
					<input type="hidden" name="action" value="abstrengin_yt_clear_log">
					<button type="submit" class="button button-small">Clear Log</button>
				</form>
			</h2>

			<?php if ( empty( $log ) ) : ?>
				<p style="color:#777;">No log entries yet.</p>
			<?php else : ?>
				<table class="wp-list-table widefat fixed striped">
					<thead>
						<tr>
							<th style="width:155px;">Time</th>
							<th style="width:75px;">Level</th>
							<th>Message</th>
						</tr>
					</thead>
					<tbody>
						<?php
						$type_colors = array(
							'success' => '#00a32a',
							'error'   => '#d63638',
							'warning' => '#dba617',
							'info'    => '#2271b1',
						);
						foreach ( array_reverse( $log ) as $entry ) :
							$color = $type_colors[ $entry['type'] ] ?? '#666';
							?>
							<tr>
								<td style="font-size:12px;"><?php echo esc_html( $entry['time'] ); ?></td>
								<td>
									<span style="color:<?php echo esc_attr( $color ); ?>;font-weight:700;text-transform:uppercase;font-size:11px;">
										<?php echo esc_html( $entry['type'] ); ?>
									</span>
								</td>
								<td><?php echo esc_html( $entry['message'] ); ?></td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			<?php endif; ?>
		</div><!-- .wrap -->

		<?php $this->render_inline_js( $mappings, $tax_term_map, $post_types ); ?>
		<?php
	}

	// ---------------------------------------------------------------------------
	// Helpers
	// ---------------------------------------------------------------------------

	/**
	 * Render a single mapping table row (server-side, for existing mappings).
	 */
	private function render_mapping_row( $index, $mapping, $tax_term_map, $post_types ) {
		$sel_taxonomy  = $mapping['taxonomy'] ?? 'video_categories';
		$sel_term_id   = (int) ( $mapping['term_id'] ?? 0 );
		$sel_post_type = $mapping['post_type'] ?? 'ae_video_post_type';
		?>
		<tr>
			<td>
				<input type="text"
					name="abstrengin_playlist_id[<?php echo (int) $index; ?>]"
					value="<?php echo esc_attr( $mapping['playlist_id'] ?? '' ); ?>"
					class="widefat" placeholder="PLxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx">
				<input type="hidden" name="abstrengin_last_sync[<?php echo (int) $index; ?>]"  value="<?php echo esc_attr( $mapping['last_sync'] ?? '' ); ?>">
				<input type="hidden" name="abstrengin_last_count[<?php echo (int) $index; ?>]" value="<?php echo esc_attr( $mapping['last_count'] ?? 0 ); ?>">
			</td>
			<td>
				<select name="abstrengin_taxonomy[<?php echo (int) $index; ?>]"
					class="abstrengin-tax-select" data-index="<?php echo (int) $index; ?>">
					<?php foreach ( $tax_term_map as $tax_slug => $terms ) : ?>
						<option value="<?php echo esc_attr( $tax_slug ); ?>"
							<?php selected( $sel_taxonomy, $tax_slug ); ?>>
							<?php echo esc_html( $tax_slug ); ?>
						</option>
					<?php endforeach; ?>
				</select>
			</td>
			<td>
				<select name="abstrengin_term_id[<?php echo (int) $index; ?>]" class="abstrengin-term-select">
					<?php
					$terms = $tax_term_map[ $sel_taxonomy ] ?? array();
					foreach ( $terms as $t ) :
						?>
						<option value="<?php echo esc_attr( $t['id'] ); ?>"
							<?php selected( $sel_term_id, (int) $t['id'] ); ?>>
							<?php echo esc_html( $t['name'] ); ?>
						</option>
					<?php endforeach; ?>
				</select>
			</td>
			<td>
				<select name="abstrengin_post_type[<?php echo (int) $index; ?>]">
					<?php foreach ( $post_types as $slug => $pt ) : ?>
						<option value="<?php echo esc_attr( $slug ); ?>"
							<?php selected( $sel_post_type, $slug ); ?>>
							<?php echo esc_html( $pt->label ); ?>
						</option>
					<?php endforeach; ?>
				</select>
			</td>
			<td style="font-size:12px;"><?php echo esc_html( $mapping['last_sync'] ?: 'Never' ); ?></td>
			<td>
				<button type="button" class="button button-small abstrengin-remove-row"
					style="color:#d63638;border-color:#d63638;">Remove</button>
			</td>
		</tr>
		<?php
	}

	/**
	 * Render the playlist preview panel.
	 */
	private function render_preview_table( $index, $mappings, $batch_size ) {
		$preview = get_transient( 'abstrengin_yt_preview_' . $index );
		if ( ! is_array( $preview ) ) {
			return;
		}

		$mapping    = $mappings[ $index ] ?? array();
		$total      = count( $preview );
		$new_count  = count( array_filter( $preview, function ( $v ) { return ! $v['imported']; } ) );
		$done_count = $total - $new_count;
		?>
		<div style="background:#fff;border:1px solid #c3c4c7;box-shadow:0 1px 1px rgba(0,0,0,.04);padding:16px 20px;margin-bottom:20px;">
			<h2 style="margin-top:0;display:flex;align-items:baseline;gap:12px;">
				Playlist Preview
				<span style="font-size:13px;font-weight:400;color:#777;"><?php echo esc_html( $mapping['playlist_id'] ?? '' ); ?></span>
			</h2>
			<p style="margin-top:0;">
				<strong><?php echo $total; ?></strong> total &nbsp;·&nbsp;
				<strong style="color:#00a32a;"><?php echo $new_count; ?></strong> new &nbsp;·&nbsp;
				<span style="color:#777;"><?php echo $done_count; ?> already imported</span>
			</p>
			<div style="max-height:400px;overflow-y:auto;border:1px solid #ddd;">
				<table class="wp-list-table widefat fixed striped" style="margin:0;">
					<thead style="position:sticky;top:0;background:#fff;z-index:1;">
						<tr>
							<th style="width:40px;">#</th>
							<th>Title</th>
							<th style="width:120px;">Upload Date</th>
							<th style="width:110px;">Status</th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $preview as $pos => $v ) : ?>
							<tr>
								<td style="color:#777;"><?php echo ( $pos + 1 ); ?></td>
								<td>
									<a href="https://www.youtube.com/watch?v=<?php echo esc_attr( $v['video_id'] ); ?>"
										target="_blank" rel="noopener noreferrer">
										<?php echo esc_html( $v['title'] ); ?>
									</a>
								</td>
								<td style="font-size:12px;">
									<?php echo $v['published'] ? esc_html( date( 'M j, Y', strtotime( $v['published'] ) ) ) : '—'; ?>
								</td>
								<td>
									<?php if ( $v['imported'] ) : ?>
										<span style="color:#777;font-size:12px;">&#10003; Imported</span>
									<?php else : ?>
										<span style="color:#00a32a;font-weight:600;font-size:12px;">New</span>
									<?php endif; ?>
								</td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			</div>
			<?php if ( $new_count > 0 ) : ?>
				<p style="margin-bottom:0;margin-top:12px;">
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline;">
						<?php wp_nonce_field( 'abstrengin_yt_sync_now' ); ?>
						<input type="hidden" name="action" value="abstrengin_yt_sync_now">
						<input type="hidden" name="mapping_index" value="<?php echo (int) $index; ?>">
						<button type="submit" class="button button-primary">
							Import next <?php echo $batch_size; ?> of <?php echo $new_count; ?> new video<?php echo $new_count !== 1 ? 's' : ''; ?>
						</button>
					</form>
					<span style="color:#777;font-size:12px;margin-left:8px;">Repeat until the queue is empty.</span>
				</p>
			<?php else : ?>
				<p style="color:#00a32a;margin-bottom:0;margin-top:12px;"><strong>&#10003; All videos in this playlist are already imported.</strong></p>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Build a map of public taxonomy slugs → array of {id, name} term objects.
	 */
	private function get_taxonomy_term_map() {
		$map = array();

		$public_taxonomies = get_taxonomies( array( 'public' => true ), 'names' );

		foreach ( $public_taxonomies as $tax_slug ) {
			$terms = get_terms( array(
				'taxonomy'   => $tax_slug,
				'hide_empty' => false,
				'number'     => 500,
			) );

			if ( is_wp_error( $terms ) || empty( $terms ) ) {
				continue;
			}

			$map[ $tax_slug ] = array();
			foreach ( $terms as $term ) {
				$map[ $tax_slug ][] = array(
					'id'   => $term->term_id,
					'name' => $term->name,
				);
			}
		}

		return $map;
	}

	/**
	 * Output the inline JS that powers the dynamic mapping rows.
	 */
	private function render_inline_js( $mappings, $tax_term_map, $post_types ) {
		$row_count = count( $mappings );
		?>
		<script>
		(function () {
			var rowCount    = <?php echo (int) $row_count; ?>;
			var taxTermMap  = <?php echo wp_json_encode( $tax_term_map ); ?>;
			var postTypeSlugs = <?php echo wp_json_encode( array_keys( (array) $post_types ) ); ?>;
			var postTypeLabels = <?php echo wp_json_encode( array_map( function( $pt ) { return $pt->label; }, (array) $post_types ) ); ?>;

			function buildRow( index ) {
				var firstTax   = Object.keys( taxTermMap )[0] || '';
				var terms      = taxTermMap[ firstTax ] || [];

				var taxSel = document.createElement( 'select' );
				taxSel.name = 'abstrengin_taxonomy[' + index + ']';
				taxSel.className = 'abstrengin-tax-select';
				taxSel.setAttribute( 'data-index', index );
				for ( var ts in taxTermMap ) {
					var o = document.createElement( 'option' );
					o.value = ts;
					o.textContent = ts;
					if ( ts === 'video_categories' ) o.selected = true;
					taxSel.appendChild( o );
				}

				var termSel = document.createElement( 'select' );
				termSel.name = 'abstrengin_term_id[' + index + ']';
				termSel.className = 'abstrengin-term-select';
				var initialTerms = taxTermMap['video_categories'] || terms;
				initialTerms.forEach( function ( t ) {
					var o = document.createElement( 'option' );
					o.value = t.id;
					o.textContent = t.name;
					termSel.appendChild( o );
				} );

				var ptSel = document.createElement( 'select' );
				ptSel.name = 'abstrengin_post_type[' + index + ']';
				postTypeSlugs.forEach( function ( slug, i ) {
					var o = document.createElement( 'option' );
					o.value = slug;
					o.textContent = postTypeLabels[ i ] || slug;
					if ( slug === 'ae_video_post_type' ) o.selected = true;
					ptSel.appendChild( o );
				} );

				var removeBtn = document.createElement( 'button' );
				removeBtn.type = 'button';
				removeBtn.className = 'button button-small abstrengin-remove-row';
				removeBtn.textContent = 'Remove';
				removeBtn.style.cssText = 'color:#d63638;border-color:#d63638;';

				var hiddenSync  = '<input type="hidden" name="abstrengin_last_sync['  + index + ']" value="">';
				var hiddenCount = '<input type="hidden" name="abstrengin_last_count[' + index + ']" value="0">';

				var tr = document.createElement( 'tr' );
				tr.innerHTML = '<td>'
					+ '<input type="text" name="abstrengin_playlist_id[' + index + ']" class="widefat" placeholder="PLxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx">'
					+ hiddenSync + hiddenCount
					+ '</td>'
					+ '<td></td>'
					+ '<td></td>'
					+ '<td></td>'
					+ '<td style="font-size:12px;color:#777;">Never</td>'
					+ '<td></td>';

				tr.cells[1].appendChild( taxSel );
				tr.cells[2].appendChild( termSel );
				tr.cells[3].appendChild( ptSel );
				tr.cells[5].appendChild( removeBtn );

				return tr;
			}

			document.addEventListener( 'change', function ( e ) {
				if ( ! e.target.classList.contains( 'abstrengin-tax-select' ) ) { return; }
				var idx      = e.target.getAttribute( 'data-index' );
				var tax      = e.target.value;
				var terms    = taxTermMap[ tax ] || [];
				var termSel  = e.target.closest( 'tr' ).querySelector( '.abstrengin-term-select' );
				termSel.innerHTML = '';
				termSel.name = 'abstrengin_term_id[' + idx + ']';
				terms.forEach( function ( t ) {
					var o = document.createElement( 'option' );
					o.value = t.id;
					o.textContent = t.name;
					termSel.appendChild( o );
				} );
			} );

			document.addEventListener( 'click', function ( e ) {
				if ( ! e.target.classList.contains( 'abstrengin-remove-row' ) ) { return; }
				e.target.closest( 'tr' ).remove();
			} );

			document.getElementById( 'abstrengin-add-mapping' ).addEventListener( 'click', function () {
				var emptyRow = document.getElementById( 'abstrengin-empty-row' );
				if ( emptyRow ) { emptyRow.remove(); }
				var tbody = document.getElementById( 'abstrengin-mappings-body' );
				tbody.appendChild( buildRow( rowCount ) );
				rowCount++;
			} );
		}());
		</script>
		<?php
	}
}
