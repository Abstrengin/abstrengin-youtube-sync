<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Abstrengin_YouTube_API {

	private $api_key;
	private $base_url = 'https://www.googleapis.com/youtube/v3/';

	public function __construct( $api_key ) {
		$this->api_key = $api_key;
	}

	/**
	 * Get all video items from a playlist, handling API pagination.
	 *
	 * @param  string $playlist_id YouTube playlist ID.
	 * @return array|WP_Error      Array of video data arrays, or WP_Error on failure.
	 */
	public function get_playlist_items( $playlist_id ) {
		$items      = array();
		$page_token = '';

		do {
			$params = array(
				'part'       => 'contentDetails,snippet',
				'playlistId' => $playlist_id,
				'maxResults' => 50,
				'key'        => $this->api_key,
			);

			if ( $page_token ) {
				$params['pageToken'] = $page_token;
			}

			$response = $this->request( 'playlistItems', $params );

			if ( is_wp_error( $response ) ) {
				return $response;
			}

			if ( empty( $response['items'] ) ) {
				break;
			}

			foreach ( $response['items'] as $item ) {
				$video_id = $item['contentDetails']['videoId'] ?? '';
				$title    = $item['snippet']['title'] ?? '';

				// Skip deleted/private placeholder entries.
				if ( ! $video_id || in_array( $title, array( 'Deleted video', 'Private video' ), true ) ) {
					continue;
				}

				$items[] = array(
					'video_id'    => $video_id,
					'title'       => $title,
					'description' => $item['snippet']['description'] ?? '',
					'published'   => $item['contentDetails']['videoPublishedAt'] ?? ( $item['snippet']['publishedAt'] ?? '' ),
					'thumbnail'   => $this->best_thumbnail( $item['snippet']['thumbnails'] ?? array() ),
					'position'    => $item['snippet']['position'] ?? 0,
				);
			}

			$page_token = $response['nextPageToken'] ?? '';
		} while ( $page_token );

		return $items;
	}

	/**
	 * Get full video details (including ISO 8601 duration) for up to N video IDs.
	 * Batches requests in groups of 50 (API limit).
	 *
	 * @param  array $video_ids Array of YouTube video ID strings.
	 * @return array            Associative array keyed by video ID.
	 */
	public function get_video_details( array $video_ids ) {
		$details = array();

		foreach ( array_chunk( $video_ids, 50 ) as $chunk ) {
			$params = array(
				'part' => 'contentDetails,snippet',
				'id'   => implode( ',', $chunk ),
				'key'  => $this->api_key,
			);

			$response = $this->request( 'videos', $params );

			if ( is_wp_error( $response ) || empty( $response['items'] ) ) {
				continue;
			}

			foreach ( $response['items'] as $item ) {
				$details[ $item['id'] ] = array(
					'duration'    => $item['contentDetails']['duration'] ?? '',
					'title'       => $item['snippet']['title'] ?? '',
					'description' => $item['snippet']['description'] ?? '',
					'published'   => $item['snippet']['publishedAt'] ?? '',
					'thumbnail'   => $this->best_thumbnail( $item['snippet']['thumbnails'] ?? array() ),
				);
			}
		}

		return $details;
	}

	/**
	 * Return the URL of the highest-quality available thumbnail.
	 *
	 * @param  array  $thumbnails Thumbnails object from YouTube API response.
	 * @return string
	 */
	private function best_thumbnail( array $thumbnails ) {
		foreach ( array( 'maxres', 'standard', 'high', 'medium', 'default' ) as $size ) {
			if ( ! empty( $thumbnails[ $size ]['url'] ) ) {
				return $thumbnails[ $size ]['url'];
			}
		}
		return '';
	}

	/**
	 * Make a GET request to the YouTube Data API v3.
	 *
	 * @param  string $endpoint API endpoint (e.g. 'playlistItems').
	 * @param  array  $params   Query parameters.
	 * @return array|WP_Error   Decoded JSON body or WP_Error.
	 */
	private function request( $endpoint, array $params ) {
		$url = $this->base_url . $endpoint . '?' . http_build_query( $params );

		$response = wp_remote_get( $url, array(
			'timeout' => 20,
			'headers' => array(
				'Referer' => home_url( '/' ),
			),
		) );

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = wp_remote_retrieve_response_code( $response );
		$body = wp_remote_retrieve_body( $response );
		$data = json_decode( $body, true );

		if ( $code !== 200 ) {
			$message = $data['error']['message'] ?? 'Unknown YouTube API error';
			return new WP_Error( 'abstrengin_youtube_api_error', $message, array( 'status' => $code ) );
		}

		return $data;
	}
}
