<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Abstrengin_YT_Syncer {

	/** @var Abstrengin_YouTube_API */
	private $api;

	// ---------------------------------------------------------------------------
	// Public entry points
	// ---------------------------------------------------------------------------

	/**
	 * Sync every configured playlist mapping.
	 */
	public function sync_all() {
		$api_key = get_option( 'abstrengin_yt_api_key', '' );
		if ( ! $api_key ) {
			$this->log( 'Sync skipped: no API key configured.', 'warning' );
			return;
		}

		$mappings = get_option( 'abstrengin_yt_mappings', array() );
		if ( empty( $mappings ) ) {
			$this->log( 'Sync skipped: no playlist mappings configured.', 'warning' );
			return;
		}

		$this->api = new Abstrengin_YouTube_API( $api_key );

		foreach ( $mappings as $index => $mapping ) {
			$this->sync_mapping( $mapping, $index );
		}
	}

	/**
	 * Sync a single mapping.
	 *
	 * @param array    $mapping Mapping config array.
	 * @param int      $index   Index within the stored mappings array (used to update last-sync meta).
	 */
	public function sync_mapping( array $mapping, $index ) {
		$api_key = get_option( 'abstrengin_yt_api_key', '' );
		if ( ! $api_key ) {
			$this->log( 'Sync skipped: no API key configured.', 'error' );
			return;
		}

		if ( ! $this->api ) {
			$this->api = new Abstrengin_YouTube_API( $api_key );
		}

		// Allow long-running sync without PHP timeout.
		set_time_limit( 0 );

		$playlist_id = sanitize_text_field( $mapping['playlist_id'] ?? '' );
		$term_id     = absint( $mapping['term_id'] ?? 0 );
		$taxonomy    = sanitize_text_field( $mapping['taxonomy'] ?? 'video_categories' );
		$post_type   = sanitize_text_field( $mapping['post_type'] ?? 'ae_video_post_type' );

		if ( ! $playlist_id || ! $term_id ) {
			$this->log( "Mapping #{$index}: missing playlist ID or term ID — skipped.", 'warning' );
			return;
		}

		$this->log( "Syncing playlist {$playlist_id} …", 'info' );

		// 1. Fetch all playlist items.
		$items = $this->api->get_playlist_items( $playlist_id );

		if ( is_wp_error( $items ) ) {
			$this->log( "Playlist {$playlist_id} error: " . $items->get_error_message(), 'error' );
			return;
		}

		if ( empty( $items ) ) {
			$this->log( "Playlist {$playlist_id}: no items found.", 'info' );
			$this->update_mapping_meta( $index, 0 );
			return;
		}

		// 2. Filter out already-synced videos.
		$new_items = array_filter( $items, function ( $item ) {
			return ! $this->post_exists( $item['video_id'] );
		} );

		if ( empty( $new_items ) ) {
			$this->log( "Playlist {$playlist_id}: all " . count( $items ) . " video(s) already imported.", 'info' );
			$this->update_mapping_meta( $index, 0 );
			return;
		}

		// 3. Fetch full details (duration, etc.) for new videos only.
		$video_ids = array_column( array_values( $new_items ), 'video_id' );
		$details   = $this->api->get_video_details( $video_ids );

		// 4. Create posts.
		$created = 0;
		foreach ( $new_items as $item ) {
			$vid    = $item['video_id'];
			$detail = $details[ $vid ] ?? array();

			$post_id = $this->create_post( array(
				'video_id'    => $vid,
				'title'       => ( $detail['title'] ?: $item['title'] ),
				'description' => ( $detail['description'] ?: $item['description'] ),
				'published'   => ( $detail['published'] ?: $item['published'] ),
				'thumbnail'   => ( $detail['thumbnail'] ?: $item['thumbnail'] ),
				'duration'    => $detail['duration'] ?? '',
			), $term_id, $taxonomy, $post_type );

			if ( $post_id && ! is_wp_error( $post_id ) ) {
				$created++;
			}
		}

		$this->update_mapping_meta( $index, $created );
		$this->log( "Playlist {$playlist_id}: {$created} new post(s) created.", $created > 0 ? 'success' : 'info' );
	}

	// ---------------------------------------------------------------------------
	// Private helpers
	// ---------------------------------------------------------------------------

	/**
	 * Check whether a post already exists for a given YouTube video ID.
	 * Public so the admin preview handler can call it directly.
	 */
	public function post_exists( $youtube_id ) {
		$q = new WP_Query( array(
			'post_type'      => 'any',
			'post_status'    => 'any',
			'posts_per_page' => 1,
			'fields'         => 'ids',
			'no_found_rows'  => true,
			'meta_query'     => array(
				array(
					'key'   => '_abstrengin_youtube_id',
					'value' => $youtube_id,
				),
			),
		) );
		return $q->have_posts();
	}

	/**
	 * Create a WordPress post for a YouTube video.
	 *
	 * @param  array  $video     Video data from API.
	 * @param  int    $term_id   Taxonomy term to assign.
	 * @param  string $taxonomy  Taxonomy slug.
	 * @param  string $post_type Post type slug.
	 * @return int|WP_Error      New post ID or WP_Error.
	 */
	private function create_post( array $video, $term_id, $taxonomy, $post_type ) {
		// Parse publish date.
		$post_date = $post_date_gmt = '';
		if ( ! empty( $video['published'] ) ) {
			$ts            = strtotime( $video['published'] );
			$post_date     = date( 'Y-m-d H:i:s', $ts );
			$post_date_gmt = gmdate( 'Y-m-d H:i:s', $ts );
		}

		// Build Gutenberg YouTube embed block.
		$yt_url     = 'https://www.youtube.com/watch?v=' . rawurlencode( $video['video_id'] );
		$block_json = wp_json_encode( array(
			'url'              => $yt_url,
			'type'             => 'video',
			'providerNameSlug' => 'youtube',
			'responsive'       => true,
			'className'        => 'wp-embed-aspect-16-9 wp-has-aspect-ratio',
		) );
		$embed = "<!-- wp:embed {$block_json} -->\n"
			. '<figure class="wp-block-embed is-type-video is-provider-youtube wp-block-embed-youtube wp-embed-aspect-16-9 wp-has-aspect-ratio"><div class="wp-block-embed__wrapper">' . "\n"
			. esc_url( $yt_url ) . "\n"
			. "</div></figure>\n"
			. '<!-- /wp:embed -->';

		$desc_blocks = $this->build_description_blocks( $video['description'] );

		$post_data = array(
			'post_title'   => sanitize_text_field( $video['title'] ),
			'post_content' => $embed . $desc_blocks,
			'post_excerpt' => wp_trim_words( sanitize_text_field( $video['description'] ), 55 ),
			'post_status'  => 'publish',
			'post_type'    => $post_type,
		);

		if ( $post_date ) {
			$post_data['post_date']     = $post_date;
			$post_data['post_date_gmt'] = $post_date_gmt;
		}

		$post_id = wp_insert_post( $post_data, true );

		if ( is_wp_error( $post_id ) ) {
			$this->log(
				'Failed to create post for video ' . $video['video_id'] . ': ' . $post_id->get_error_message(),
				'error'
			);
			return $post_id;
		}

		// Assign taxonomy term.
		wp_set_object_terms( $post_id, (int) $term_id, $taxonomy );

		// Store YouTube meta for schema injection and deduplication.
		update_post_meta( $post_id, '_abstrengin_youtube_id',            sanitize_text_field( $video['video_id'] ) );
		update_post_meta( $post_id, '_abstrengin_youtube_duration',      sanitize_text_field( $video['duration'] ) );
		update_post_meta( $post_id, '_abstrengin_youtube_published',     sanitize_text_field( $video['published'] ) );
		update_post_meta( $post_id, '_abstrengin_youtube_description',   sanitize_textarea_field( $video['description'] ) );
		update_post_meta( $post_id, '_abstrengin_youtube_thumbnail_url', esc_url_raw( $video['thumbnail'] ) );
		update_post_meta( $post_id, '_abstrengin_game_title',            self::extract_game_title( $video['title'] ) );

		// Sideload featured image from YouTube thumbnail.
		if ( ! empty( $video['thumbnail'] ) ) {
			$this->set_featured_image( $post_id, $video['thumbnail'], $video['title'] );
		}

		return $post_id;
	}

	/**
	 * Download a remote image and set it as the post's featured image.
	 */
	private function set_featured_image( $post_id, $image_url, $title ) {
		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';

		$attachment_id = media_sideload_image( $image_url, $post_id, sanitize_text_field( $title ), 'id' );

		if ( is_wp_error( $attachment_id ) ) {
			$this->log(
				"Could not sideload thumbnail for post {$post_id}: " . $attachment_id->get_error_message(),
				'warning'
			);
			return;
		}

		set_post_thumbnail( $post_id, $attachment_id );
	}

	/**
	 * Extract a game name from a YouTube video title.
	 * Splits on common separators ( | , - , – , — ) and returns the first part.
	 * Falls back to the full title if no separator is found.
	 *
	 * @param  string $title
	 * @return string
	 */
	public static function extract_game_title( $title ) {
		foreach ( array( ' | ', ' - ', ' – ', ' — ', ': ' ) as $sep ) {
			if ( strpos( $title, $sep ) !== false ) {
				$part = trim( explode( $sep, $title )[0] );
				if ( $part ) {
					return sanitize_text_field( $part );
				}
			}
		}
		// No separator — strip trailing episode/number indicators.
		$clean = preg_replace( '/\s*[\(\[#\d].*$/u', '', $title );
		return sanitize_text_field( trim( $clean ) ?: $title );
	}

	/**
	 * Number of videos queued in the pending batch queue for a mapping.
	 *
	 * @param  int $index Mapping index.
	 * @return int
	 */
	public function get_pending_count( $index ) {
		$pending = get_transient( 'abstrengin_yt_sync_pending_' . (int) $index );
		return ( false !== $pending && is_array( $pending ) ) ? count( $pending ) : 0;
	}

	/**
	 * Clear any pending batch queue for a mapping (e.g. when reassigning playlist).
	 *
	 * @param  int $index Mapping index.
	 */
	public function clear_pending( $index ) {
		delete_transient( 'abstrengin_yt_sync_pending_' . (int) $index );
	}

	/**
	 * Re-fetch YouTube descriptions for all imported posts and rebuild their
	 * paragraph blocks with correct formatting. Fixes both missing descriptions
	 * and posts that were imported with garbled (single-paragraph) content.
	 *
	 * @return int Number of posts updated.
	 */
	public function repair_descriptions() {
		$api_key = get_option( 'abstrengin_yt_api_key', '' );
		if ( ! $api_key ) {
			$this->log( 'Repair skipped: no API key configured.', 'warning' );
			return 0;
		}

		if ( ! $this->api ) {
			$this->api = new Abstrengin_YouTube_API( $api_key );
		}

		set_time_limit( 0 );

		$posts = get_posts( array(
			'post_type'      => 'ae_video_post_type',
			'post_status'    => 'any',
			'posts_per_page' => -1,
			'fields'         => 'ids',
			'meta_query'     => array(
				array( 'key' => '_abstrengin_youtube_id', 'compare' => 'EXISTS' ),
			),
		) );

		if ( empty( $posts ) ) {
			$this->log( 'Repair: no synced posts found.', 'info' );
			return 0;
		}

		// Build video_id → post_id map.
		$video_map = array();
		foreach ( $posts as $post_id ) {
			$vid = get_post_meta( $post_id, '_abstrengin_youtube_id', true );
			if ( $vid ) {
				$video_map[ $vid ] = $post_id;
			}
		}

		$updated = 0;
		foreach ( array_chunk( array_keys( $video_map ), 50 ) as $chunk ) {
			$details = $this->api->get_video_details( $chunk );
			foreach ( $details as $vid => $detail ) {
				if ( empty( $detail['description'] ) ) {
					continue;
				}
				$post_id = $video_map[ $vid ] ?? 0;
				if ( ! $post_id ) {
					continue;
				}

				$desc_blocks     = $this->build_description_blocks( $detail['description'] );
				$current_content = get_post_field( 'post_content', $post_id, 'raw' );

				// Preserve the embed block; replace everything after it.
				preg_match( '/^.*?<!--\s*\/wp:embed\s*-->/s', $current_content, $m );
				$embed_part = $m[0] ?? $current_content;

				wp_update_post( array(
					'ID'           => $post_id,
					'post_content' => $embed_part . $desc_blocks,
					'post_excerpt' => wp_trim_words( sanitize_text_field( $detail['description'] ), 55 ),
				) );
				$updated++;
			}
		}

		$this->log( "Repair: updated descriptions for {$updated} post(s).", $updated > 0 ? 'success' : 'info' );
		return $updated;
	}

	/**
	 * Build Gutenberg paragraph blocks from a raw YouTube description string.
	 * Strips hashtags, normalises line endings, and splits on double newlines
	 * so each section becomes its own paragraph block.
	 *
	 * @param  string $description Raw description from YouTube API.
	 * @return string              Block markup (empty string if nothing to add).
	 */
	private function build_description_blocks( $description ) {
		// Strip hashtags.
		$clean = preg_replace( '/(^|\s)#\S+/u', ' ', $description );

		// Normalise line endings.
		$clean = str_replace( array( "\r\n", "\r" ), "\n", $clean );

		// Collapse horizontal whitespace only — preserve newlines so paragraph
		// splits remain intact.
		$clean = preg_replace( '/[^\S\n]+/', ' ', $clean );

		// Cap runs of 3+ newlines at 2 (a single paragraph separator).
		$clean = preg_replace( '/\n{3,}/', "\n\n", $clean );
		$clean = trim( $clean );

		$blocks = '';
		if ( $clean ) {
			foreach ( preg_split( '/\n{2,}/', $clean ) as $para ) {
				$para = trim( $para );
				if ( $para ) {
					$blocks .= "\n\n<!-- wp:paragraph -->\n<p>" . nl2br( esc_html( $para ) ) . "</p>\n<!-- /wp:paragraph -->";
				}
			}
		}
		return $blocks;
	}

	/**
	 * Update last-sync timestamp and new-post count for a mapping.
	 */
	private function update_mapping_meta( $index, $created ) {
		$mappings = get_option( 'abstrengin_yt_mappings', array() );
		if ( isset( $mappings[ $index ] ) ) {
			$mappings[ $index ]['last_sync']  = current_time( 'mysql' );
			$mappings[ $index ]['last_count'] = (int) $created;
			update_option( 'abstrengin_yt_mappings', $mappings );
		}
	}

	/**
	 * Append an entry to the sync log (capped at 100 entries).
	 *
	 * @param string $message
	 * @param string $type    'info' | 'success' | 'warning' | 'error'
	 */
	private function log( $message, $type = 'info' ) {
		$log   = get_option( 'abstrengin_yt_sync_log', array() );
		$log[] = array(
			'time'    => current_time( 'mysql' ),
			'message' => $message,
			'type'    => $type,
		);
		if ( count( $log ) > 100 ) {
			$log = array_slice( $log, -100 );
		}
		update_option( 'abstrengin_yt_sync_log', $log );
	}
}
