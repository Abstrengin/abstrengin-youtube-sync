# Abstrengin YouTube Sync

Automatically syncs YouTube playlist videos to WordPress custom post types with proper Gutenberg blocks, featured images, and VideoObject schema for SEO — no bloat, no paywalls.

## Why This Plugin?

If you publish videos on YouTube and want them on your WordPress site, you shouldn't have to manually create a post for each one. Abstrengin YouTube Sync was purposefully built for simplicity: point it at a playlist, pick a category, and it keeps your site in sync automatically.

## Features

- **Automatic scheduled syncing** — configurable frequency from every 30 minutes to daily
- **Multiple playlist mappings** — sync different playlists to different taxonomy terms
- **Gutenberg embed blocks** — creates proper WordPress block markup, not raw iframes
- **Featured images** — sideloads YouTube thumbnails as WordPress media attachments
- **Date preservation** — posts retain the original YouTube publish date
- **Deduplication** — never imports the same video twice
- **Batch processing** — configurable batch size (5–50 videos per sync)
- **VideoObject schema** — automatic JSON-LD structured data for SEO on single video pages
- **Game title extraction** — parses game names from video titles for filtering
- **Manual sync controls** — preview, sync now, and batch continue from the admin
- **Sync log** — last 100 entries with color-coded severity levels
- **Description formatting** — YouTube descriptions converted to proper paragraph blocks

## Installation

1. Download or clone this repository
2. Upload the `abstrengin-youtube-sync` folder to `/wp-content/plugins/`
3. Activate the plugin in **Plugins → Installed Plugins**

## Setup

### 1. Get a YouTube API Key

1. Go to the [Google Cloud Console](https://console.cloud.google.com/)
2. Create a project (or select an existing one)
3. Enable the **YouTube Data API v3**
4. Create an API key and restrict it to YouTube Data API v3

### 2. Configure the Plugin

1. Go to **YouTube Sync** in your WordPress admin
2. Enter your YouTube API key
3. Set your preferred sync frequency and batch size
4. Add a playlist mapping:
   - **Playlist ID** — the YouTube playlist ID (from the playlist URL)
   - **Taxonomy** — which taxonomy to assign posts to
   - **Term** — which specific term/category
   - **Post Type** — target post type (defaults to Video Posts)
5. Save settings

### 3. Run Your First Sync

Click **Preview** to see what's in the playlist, then **Sync Now** to import. The plugin handles the rest on its configured schedule.

## Admin Tools

| Tool | Description |
|------|-------------|
| **Preview** | Shows all videos in a playlist with their import status |
| **Sync Now** | Import the next batch of new videos immediately |
| **Continue** | Resume a partial batch import |
| **Sync All** | Run all playlist mappings at once |
| **Rebuild Game Titles** | Re-parse video titles to extract game names |
| **Repair Descriptions** | Re-fetch descriptions from YouTube and rebuild post content |

## Post Structure

Each synced video becomes a WordPress post containing:

1. A Gutenberg YouTube embed block
2. Paragraph blocks with the video description
3. Featured image (sideloaded from YouTube thumbnail)
4. Post metadata: YouTube ID, duration, publish date, description, thumbnail URL, game title

## Custom Post Type & Taxonomy

The plugin registers (if not already present):

- **Post Type:** `ae_video_post_type` (Video Posts) — public, with archive at `/videos/`
- **Taxonomy:** `video_categories` (Video Categories) — hierarchical, at `/video-category/`

## Requirements

- WordPress 5.0+
- PHP 7.4+
- YouTube Data API v3 key

## License

This plugin is licensed under the [GPL-2.0+](LICENSE).

## Author

Built by [Abstract Engineer](https://abstractengineer.com)
