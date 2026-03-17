<?php
/**
 * Plugin Name: Abstrengin YouTube Sync
 * Description: Automatically syncs YouTube playlist videos to WordPress custom post types with VideoObject schema for SEO.
 * Version:     1.0.0
 * Author:      Abstract Engineer
 * License:     GPL-2.0+
 * Text Domain: abstrengin-youtube-sync
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'ABSTRENGIN_YT_SYNC_VERSION', '1.0.0' );
define( 'ABSTRENGIN_YT_SYNC_DIR', plugin_dir_path( __FILE__ ) );
define( 'ABSTRENGIN_YT_SYNC_CRON_HOOK', 'abstrengin_yt_sync_run' );

require_once ABSTRENGIN_YT_SYNC_DIR . 'includes/class-youtube-api.php';
require_once ABSTRENGIN_YT_SYNC_DIR . 'includes/class-syncer.php';
require_once ABSTRENGIN_YT_SYNC_DIR . 'admin/class-admin-page.php';

// ---------------------------------------------------------------------------
// Activation / Deactivation
// ---------------------------------------------------------------------------

register_activation_hook( __FILE__, 'abstrengin_yt_sync_activate' );
register_deactivation_hook( __FILE__, 'abstrengin_yt_sync_deactivate' );

function abstrengin_yt_sync_activate() {
	abstrengin_yt_sync_migrate_from_ttbg();
	abstrengin_yt_sync_reschedule();
}

function abstrengin_yt_sync_deactivate() {
	$timestamp = wp_next_scheduled( ABSTRENGIN_YT_SYNC_CRON_HOOK );
	if ( $timestamp ) {
		wp_unschedule_event( $timestamp, ABSTRENGIN_YT_SYNC_CRON_HOOK );
	}
}

// ---------------------------------------------------------------------------
// Data migration from old ttbg-youtube-sync plugin
// ---------------------------------------------------------------------------

function abstrengin_yt_sync_migrate_from_ttbg() {
	if ( get_option( 'abstrengin_yt_migrated_from_ttbg' ) ) {
		return;
	}

	// Migrate options.
	$option_map = array(
		'ttbg_yt_api_key'        => 'abstrengin_yt_api_key',
		'ttbg_yt_sync_frequency' => 'abstrengin_yt_sync_frequency',
		'ttbg_yt_batch_size'     => 'abstrengin_yt_batch_size',
		'ttbg_yt_mappings'       => 'abstrengin_yt_mappings',
		'ttbg_yt_sync_log'       => 'abstrengin_yt_sync_log',
	);

	foreach ( $option_map as $old_key => $new_key ) {
		$old_value = get_option( $old_key );
		if ( false !== $old_value && false === get_option( $new_key ) ) {
			update_option( $new_key, $old_value );
		}
	}

	// Migrate cron schedule names stored in the frequency option.
	$freq = get_option( 'abstrengin_yt_sync_frequency', '' );
	$freq_map = array( 'ttbg_30min' => 'abstrengin_30min', 'ttbg_6hours' => 'abstrengin_6hours' );
	if ( isset( $freq_map[ $freq ] ) ) {
		update_option( 'abstrengin_yt_sync_frequency', $freq_map[ $freq ] );
	}

	// Migrate post meta keys.
	global $wpdb;
	$meta_map = array(
		'_ttbg_youtube_id'            => '_abstrengin_youtube_id',
		'_ttbg_youtube_duration'      => '_abstrengin_youtube_duration',
		'_ttbg_youtube_published'     => '_abstrengin_youtube_published',
		'_ttbg_youtube_description'   => '_abstrengin_youtube_description',
		'_ttbg_youtube_thumbnail_url' => '_abstrengin_youtube_thumbnail_url',
		'_ttbg_game_title'            => '_abstrengin_game_title',
	);

	foreach ( $meta_map as $old_meta => $new_meta ) {
		$wpdb->query( $wpdb->prepare(
			"UPDATE {$wpdb->postmeta} SET meta_key = %s WHERE meta_key = %s AND NOT EXISTS (
				SELECT 1 FROM (SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s) AS existing
				WHERE existing.post_id = {$wpdb->postmeta}.post_id
			)",
			$new_meta,
			$old_meta,
			$new_meta
		) );
	}

	// Unschedule old cron hook.
	$old_timestamp = wp_next_scheduled( 'ttbg_yt_sync_run' );
	if ( $old_timestamp ) {
		wp_unschedule_event( $old_timestamp, 'ttbg_yt_sync_run' );
	}

	update_option( 'abstrengin_yt_migrated_from_ttbg', true );
}

// ---------------------------------------------------------------------------
// Custom cron intervals
// ---------------------------------------------------------------------------

add_filter( 'cron_schedules', function ( $schedules ) {
	$schedules['abstrengin_30min'] = array(
		'interval' => 1800,
		'display'  => 'Every 30 Minutes',
	);
	$schedules['abstrengin_6hours'] = array(
		'interval' => 21600,
		'display'  => 'Every 6 Hours',
	);
	return $schedules;
} );

// ---------------------------------------------------------------------------
// Scheduling helpers
// ---------------------------------------------------------------------------

function abstrengin_yt_sync_reschedule() {
	$timestamp = wp_next_scheduled( ABSTRENGIN_YT_SYNC_CRON_HOOK );
	if ( $timestamp ) {
		wp_unschedule_event( $timestamp, ABSTRENGIN_YT_SYNC_CRON_HOOK );
	}
	$frequency = get_option( 'abstrengin_yt_sync_frequency', 'hourly' );
	wp_schedule_event( time(), $frequency, ABSTRENGIN_YT_SYNC_CRON_HOOK );
}

// Reschedule when frequency setting changes.
add_action( 'update_option_abstrengin_yt_sync_frequency', 'abstrengin_yt_sync_reschedule' );

// Ensure the cron event is registered on every load (guards against it being lost).
add_action( 'init', function () {
	if ( ! wp_next_scheduled( ABSTRENGIN_YT_SYNC_CRON_HOOK ) ) {
		abstrengin_yt_sync_reschedule();
	}
} );

// ---------------------------------------------------------------------------
// Register default video post type & taxonomy (only if not already defined)
// ---------------------------------------------------------------------------

add_action( 'init', function () {
	if ( ! post_type_exists( 'ae_video_post_type' ) ) {
		register_post_type( 'ae_video_post_type', array(
			'labels'       => array(
				'name'               => 'Video Posts',
				'singular_name'      => 'Video Post',
				'add_new'            => 'Add New Video',
				'add_new_item'       => 'Add New Video Post',
				'edit_item'          => 'Edit Video Post',
				'new_item'           => 'New Video Post',
				'view_item'          => 'View Video Post',
				'search_items'       => 'Search Video Posts',
				'not_found'          => 'No video posts found',
				'not_found_in_trash' => 'No video posts found in Trash',
			),
			'public'       => true,
			'show_in_rest' => true,
			'menu_icon'    => 'dashicons-video-alt3',
			'supports'     => array( 'title', 'editor', 'thumbnail', 'excerpt' ),
			'has_archive'  => true,
			'rewrite'      => array( 'slug' => 'videos' ),
		) );
	}

	if ( ! taxonomy_exists( 'video_categories' ) ) {
		register_taxonomy( 'video_categories', 'ae_video_post_type', array(
			'labels'       => array(
				'name'          => 'Video Categories',
				'singular_name' => 'Video Category',
				'search_items'  => 'Search Video Categories',
				'all_items'     => 'All Video Categories',
				'edit_item'     => 'Edit Video Category',
				'add_new_item'  => 'Add New Video Category',
			),
			'public'       => true,
			'hierarchical' => true,
			'show_in_rest' => true,
			'rewrite'      => array( 'slug' => 'video-category' ),
		) );
	}
} );

// ---------------------------------------------------------------------------
// Cron handler
// ---------------------------------------------------------------------------

add_action( ABSTRENGIN_YT_SYNC_CRON_HOOK, function () {
	$syncer = new Abstrengin_YT_Syncer();
	$syncer->sync_all();
} );

// ---------------------------------------------------------------------------
// VideoObject JSON-LD schema (injected on single video posts)
// ---------------------------------------------------------------------------

add_action( 'wp_head', function () {
	global $post;

	if ( ! is_singular() || ! $post ) {
		return;
	}

	$youtube_id = get_post_meta( $post->ID, '_abstrengin_youtube_id', true );
	if ( ! $youtube_id ) {
		return;
	}

	$duration    = get_post_meta( $post->ID, '_abstrengin_youtube_duration', true );
	$published   = get_post_meta( $post->ID, '_abstrengin_youtube_published', true );
	$description = get_post_meta( $post->ID, '_abstrengin_youtube_description', true );
	$thumb_url   = get_post_meta( $post->ID, '_abstrengin_youtube_thumbnail_url', true );

	if ( ! $thumb_url ) {
		$thumb_url = get_the_post_thumbnail_url( $post->ID, 'full' );
	}

	// Build only non-empty fields.
	$schema = array_filter( array(
		'@context'     => 'https://schema.org',
		'@type'        => 'VideoObject',
		'name'         => get_the_title( $post->ID ),
		'description'  => $description ?: wp_strip_all_tags( $post->post_excerpt ?: wp_trim_words( $post->post_content, 55 ) ),
		'thumbnailUrl' => $thumb_url ?: null,
		'uploadDate'   => $published ? gmdate( 'c', strtotime( $published ) ) : get_the_date( 'c', $post->ID ),
		'duration'     => $duration ?: null,
		'embedUrl'     => 'https://www.youtube.com/embed/' . $youtube_id,
		'contentUrl'   => 'https://www.youtube.com/watch?v=' . $youtube_id,
		'url'          => get_permalink( $post->ID ),
	) );

	echo '<script type="application/ld+json">'
		. wp_json_encode( $schema, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE )
		. '</script>' . "\n";
} );

// ---------------------------------------------------------------------------
// Boot admin
// ---------------------------------------------------------------------------

if ( is_admin() ) {
	new Abstrengin_YT_Admin_Page();
}
