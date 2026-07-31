<?php
/**
 * Plugin Name: Scholarship Pulse Auto Publisher
 * Plugin URI:  https://fully-fundedscholarships.com/
 * Description: Collects scholarship opportunities from trusted RSS/Atom feeds and optional X/Facebook APIs, removes duplicates, extracts deadlines, and builds a daily WordPress roundup table.
 * Version:     1.0.0
 * Author:      Fully Funded Scholarships
 * Author URI:  https://fully-fundedscholarships.com/
 * License:     GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: scholarship-pulse-auto-publisher
 * Requires at least: 6.2
 * Requires PHP: 7.4
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class FFS_Scholarship_Pulse_Auto_Publisher {
	const VERSION       = '1.0.0';
	const OPTION_KEY    = 'ffs_sp_settings';
	const SEEN_KEY      = 'ffs_sp_seen_items';
	const LOG_KEY       = 'ffs_sp_last_run';
	const CRON_HOOK     = 'ffs_sp_daily_roundup_event';
	const OPTION_GROUP  = 'ffs_sp_settings_group';
	const PAGE_SLUG     = 'scholarship-pulse';
	const META_DATE     = '_ffs_sp_roundup_date';
	const META_ITEMS    = '_ffs_sp_roundup_items';

	/** @var self|null */
	private static $instance = null;

	/** @var string[] */
	private $run_messages = array();

	/**
	 * Bootstrap the plugin.
	 *
	 * @return self
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	private function __construct() {
		add_action( 'init', array( $this, 'ensure_cron_is_scheduled' ) );
		add_action( self::CRON_HOOK, array( $this, 'run_scheduled_roundup' ) );
		add_action( 'admin_menu', array( $this, 'register_admin_page' ) );
		add_action( 'admin_init', array( $this, 'register_settings' ) );
		add_action( 'admin_post_ffs_sp_run_now', array( $this, 'handle_manual_run' ) );
		add_action( 'admin_notices', array( $this, 'show_admin_notice' ) );
		add_filter( 'wp_feed_cache_transient_lifetime', array( $this, 'feed_cache_lifetime' ), 10, 2 );

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			WP_CLI::add_command( 'scholarship-pulse run', array( $this, 'cli_run' ) );
		}
	}

	/**
	 * Plugin activation callback.
	 *
	 * @return void
	 */
	public static function activate() {
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time() + 5 * MINUTE_IN_SECONDS, 'daily', self::CRON_HOOK );
		}
	}

	/**
	 * Plugin deactivation callback.
	 *
	 * @return void
	 */
	public static function deactivate() {
		wp_clear_scheduled_hook( self::CRON_HOOK );
	}

	/**
	 * Make sure the daily event exists after migrations or cron cleanup.
	 *
	 * @return void
	 */
	public function ensure_cron_is_scheduled() {
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CRON_HOOK );
		}
	}

	/**
	 * Defaults are intentionally conservative: create drafts until an editor
	 * verifies source quality and extraction accuracy.
	 *
	 * @return array<string,mixed>
	 */
	private function defaults() {
		return array(
			'feed_urls'             => '',
			'keywords'              => 'scholarship, fellowship, studentship, grant, bursary, financial aid, fully funded, tuition waiver',
			'max_items'             => 20,
			'max_age_days'          => 7,
			'post_status'           => 'draft',
			'category_id'           => 0,
			'author_id'             => 1,
			'include_no_deadline'   => 1,
			'roundup_title_prefix'  => 'Latest Scholarships and Fellowships',
			'x_bearer_token'        => '',
			'x_query'               => '(scholarship OR fellowship OR studentship) has:links -is:retweet lang:en',
			'facebook_page_id'      => '',
			'facebook_access_token' => '',
			'show_attribution'      => 0,
		);
	}

	/**
	 * Get merged settings.
	 *
	 * @return array<string,mixed>
	 */
	private function settings() {
		$saved = get_option( self::OPTION_KEY, array() );
		return wp_parse_args( is_array( $saved ) ? $saved : array(), $this->defaults() );
	}

	/**
	 * Keep configured source feeds reasonably fresh without disabling caching.
	 *
	 * @param int    $lifetime Existing cache lifetime.
	 * @param string $url Feed URL.
	 * @return int
	 */
	public function feed_cache_lifetime( $lifetime, $url ) {
		$settings = $this->settings();
		$urls     = preg_split( '/\r\n|\r|\n/', (string) $settings['feed_urls'] );
		if ( in_array( trim( (string) $url ), array_map( 'trim', (array) $urls ), true ) ) {
			return 15 * MINUTE_IN_SECONDS;
		}
		return (int) $lifetime;
	}

	/**
	 * Register the single settings array.
	 *
	 * @return void
	 */
	public function register_settings() {
		register_setting(
			self::OPTION_GROUP,
			self::OPTION_KEY,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( $this, 'sanitize_settings' ),
				'default'           => $this->defaults(),
			)
		);
	}

	/**
	 * Sanitize administrator settings.
	 *
	 * @param mixed $input Raw settings.
	 * @return array<string,mixed>
	 */
	public function sanitize_settings( $input ) {
		$input = is_array( $input ) ? $input : array();
		$out   = $this->defaults();

		$feed_lines = preg_split( '/\r\n|\r|\n/', (string) ( $input['feed_urls'] ?? '' ) );
		$valid_urls = array();
		foreach ( array_slice( (array) $feed_lines, 0, 50 ) as $url ) {
			$url = trim( $url );
			if ( '' === $url ) {
				continue;
			}
			$url = esc_url_raw( $url, array( 'http', 'https' ) );
			if ( $url && wp_http_validate_url( $url ) ) {
				$valid_urls[] = $url;
			}
		}
		$out['feed_urls'] = implode( "\n", array_values( array_unique( $valid_urls ) ) );

		$keywords       = preg_split( '/[,\r\n]+/', (string) ( $input['keywords'] ?? '' ) );
		$keywords       = array_filter( array_map( 'sanitize_text_field', array_map( 'trim', (array) $keywords ) ) );
		$out['keywords'] = implode( ', ', array_slice( array_values( array_unique( $keywords ) ), 0, 50 ) );

		$out['max_items']            = min( 100, max( 1, absint( $input['max_items'] ?? 20 ) ) );
		$out['max_age_days']         = min( 30, max( 1, absint( $input['max_age_days'] ?? 7 ) ) );
		$out['post_status']          = in_array( ( $input['post_status'] ?? 'draft' ), array( 'draft', 'publish' ), true ) ? $input['post_status'] : 'draft';
		$out['category_id']          = absint( $input['category_id'] ?? 0 );
		$out['author_id']            = absint( $input['author_id'] ?? get_current_user_id() );
		$out['include_no_deadline']  = empty( $input['include_no_deadline'] ) ? 0 : 1;
		$out['show_attribution']     = empty( $input['show_attribution'] ) ? 0 : 1;
		$out['roundup_title_prefix'] = sanitize_text_field( $input['roundup_title_prefix'] ?? $out['roundup_title_prefix'] );

		$out['x_bearer_token'] = sanitize_text_field( $input['x_bearer_token'] ?? '' );
		$out['x_query']        = sanitize_text_field( $input['x_query'] ?? $out['x_query'] );

		$page_id = preg_replace( '/\D+/', '', (string) ( $input['facebook_page_id'] ?? '' ) );
		$out['facebook_page_id']      = substr( $page_id, 0, 40 );
		$out['facebook_access_token'] = sanitize_text_field( $input['facebook_access_token'] ?? '' );

		if ( ! get_user_by( 'id', $out['author_id'] ) ) {
			$out['author_id'] = get_current_user_id();
		}

		return $out;
	}

	/**
	 * Add the settings screen.
	 *
	 * @return void
	 */
	public function register_admin_page() {
		add_options_page(
			__( 'Scholarship Pulse', 'scholarship-pulse-auto-publisher' ),
			__( 'Scholarship Pulse', 'scholarship-pulse-auto-publisher' ),
			'manage_options',
			self::PAGE_SLUG,
			array( $this, 'render_admin_page' )
		);
	}

	/**
	 * Render settings UI.
	 *
	 * @return void
	 */
	public function render_admin_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$s   = $this->settings();
		$log = get_option( self::LOG_KEY, array() );
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Scholarship Pulse Auto Publisher', 'scholarship-pulse-auto-publisher' ); ?></h1>
			<p><?php esc_html_e( 'Build one daily scholarship roundup from trusted feeds and optional authenticated social APIs. Start with drafts, review the results, and publish only after your sources and filters are reliable.', 'scholarship-pulse-auto-publisher' ); ?></p>

			<form method="post" action="options.php">
				<?php settings_fields( self::OPTION_GROUP ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="ffs-sp-feeds"><?php esc_html_e( 'RSS/Atom feed URLs', 'scholarship-pulse-auto-publisher' ); ?></label></th>
						<td>
							<textarea id="ffs-sp-feeds" name="<?php echo esc_attr( self::OPTION_KEY ); ?>[feed_urls]" rows="8" class="large-text code" placeholder="https://example.edu/news/feed/\nhttps://example.org/opportunities.atom"><?php echo esc_textarea( $s['feed_urls'] ); ?></textarea>
							<p class="description"><?php esc_html_e( 'One trusted public feed per line. Do not add private, local-network, paywalled, or unauthorized scraping endpoints.', 'scholarship-pulse-auto-publisher' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="ffs-sp-keywords"><?php esc_html_e( 'Required keywords', 'scholarship-pulse-auto-publisher' ); ?></label></th>
						<td><input id="ffs-sp-keywords" type="text" class="large-text" name="<?php echo esc_attr( self::OPTION_KEY ); ?>[keywords]" value="<?php echo esc_attr( $s['keywords'] ); ?>"><p class="description"><?php esc_html_e( 'Comma-separated. An item is accepted when at least one keyword appears. Leave blank to accept every item from dedicated scholarship feeds.', 'scholarship-pulse-auto-publisher' ); ?></p></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Roundup controls', 'scholarship-pulse-auto-publisher' ); ?></th>
						<td>
							<label><?php esc_html_e( 'Maximum items', 'scholarship-pulse-auto-publisher' ); ?> <input type="number" min="1" max="100" name="<?php echo esc_attr( self::OPTION_KEY ); ?>[max_items]" value="<?php echo esc_attr( $s['max_items'] ); ?>"></label><br><br>
							<label><?php esc_html_e( 'Maximum source age (days)', 'scholarship-pulse-auto-publisher' ); ?> <input type="number" min="1" max="30" name="<?php echo esc_attr( self::OPTION_KEY ); ?>[max_age_days]" value="<?php echo esc_attr( $s['max_age_days'] ); ?>"></label><br><br>
							<label><input type="checkbox" name="<?php echo esc_attr( self::OPTION_KEY ); ?>[include_no_deadline]" value="1" <?php checked( $s['include_no_deadline'], 1 ); ?>> <?php esc_html_e( 'Include opportunities whose deadline is not stated', 'scholarship-pulse-auto-publisher' ); ?></label>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="ffs-sp-title"><?php esc_html_e( 'Article title prefix', 'scholarship-pulse-auto-publisher' ); ?></label></th>
						<td><input id="ffs-sp-title" type="text" class="regular-text" name="<?php echo esc_attr( self::OPTION_KEY ); ?>[roundup_title_prefix]" value="<?php echo esc_attr( $s['roundup_title_prefix'] ); ?>"></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'WordPress article', 'scholarship-pulse-auto-publisher' ); ?></th>
						<td>
							<label><?php esc_html_e( 'Status', 'scholarship-pulse-auto-publisher' ); ?>
								<select name="<?php echo esc_attr( self::OPTION_KEY ); ?>[post_status]">
									<option value="draft" <?php selected( $s['post_status'], 'draft' ); ?>><?php esc_html_e( 'Draft (recommended)', 'scholarship-pulse-auto-publisher' ); ?></option>
									<option value="publish" <?php selected( $s['post_status'], 'publish' ); ?>><?php esc_html_e( 'Publish automatically', 'scholarship-pulse-auto-publisher' ); ?></option>
								</select>
							</label><br><br>
							<label><?php esc_html_e( 'Category', 'scholarship-pulse-auto-publisher' ); ?> <?php wp_dropdown_categories( array( 'show_option_none' => __( 'No category override', 'scholarship-pulse-auto-publisher' ), 'hide_empty' => 0, 'name' => self::OPTION_KEY . '[category_id]', 'selected' => $s['category_id'] ) ); ?></label><br><br>
							<label><?php esc_html_e( 'Author user ID', 'scholarship-pulse-auto-publisher' ); ?> <input type="number" min="1" name="<?php echo esc_attr( self::OPTION_KEY ); ?>[author_id]" value="<?php echo esc_attr( $s['author_id'] ); ?>"></label><br><br>
							<label><input type="checkbox" name="<?php echo esc_attr( self::OPTION_KEY ); ?>[show_attribution]" value="1" <?php checked( $s['show_attribution'], 1 ); ?>> <?php esc_html_e( 'Show optional “Powered by Scholarship Pulse” attribution', 'scholarship-pulse-auto-publisher' ); ?></label>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="ffs-sp-x-token"><?php esc_html_e( 'X API bearer token', 'scholarship-pulse-auto-publisher' ); ?></label></th>
						<td><input id="ffs-sp-x-token" type="password" autocomplete="new-password" class="large-text" name="<?php echo esc_attr( self::OPTION_KEY ); ?>[x_bearer_token]" value="<?php echo esc_attr( $s['x_bearer_token'] ); ?>"><p class="description"><?php esc_html_e( 'Optional. Requires your own X developer credentials and may incur API charges. Never commit this token to GitHub.', 'scholarship-pulse-auto-publisher' ); ?></p></td>
					</tr>
					<tr>
						<th scope="row"><label for="ffs-sp-x-query"><?php esc_html_e( 'X recent-search query', 'scholarship-pulse-auto-publisher' ); ?></label></th>
						<td><input id="ffs-sp-x-query" type="text" class="large-text code" name="<?php echo esc_attr( self::OPTION_KEY ); ?>[x_query]" value="<?php echo esc_attr( $s['x_query'] ); ?>"></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Facebook Page API', 'scholarship-pulse-auto-publisher' ); ?></th>
						<td>
							<label><?php esc_html_e( 'Page ID', 'scholarship-pulse-auto-publisher' ); ?> <input type="text" name="<?php echo esc_attr( self::OPTION_KEY ); ?>[facebook_page_id]" value="<?php echo esc_attr( $s['facebook_page_id'] ); ?>"></label><br><br>
							<label><?php esc_html_e( 'Page access token', 'scholarship-pulse-auto-publisher' ); ?> <input type="password" autocomplete="new-password" class="large-text" name="<?php echo esc_attr( self::OPTION_KEY ); ?>[facebook_access_token]" value="<?php echo esc_attr( $s['facebook_access_token'] ); ?>"></label>
							<p class="description"><?php esc_html_e( 'Optional. Intended for a Page you are authorized to read through Meta’s Pages API.', 'scholarship-pulse-auto-publisher' ); ?></p>
						</td>
					</tr>
				</table>
				<?php submit_button(); ?>
			</form>

			<hr>
			<h2><?php esc_html_e( 'Run now', 'scholarship-pulse-auto-publisher' ); ?></h2>
			<p><?php esc_html_e( 'The manual run uses the same deduplication database as the scheduled run. Running twice will update today’s existing roundup only when new opportunities are found.', 'scholarship-pulse-auto-publisher' ); ?></p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="ffs_sp_run_now">
				<?php wp_nonce_field( 'ffs_sp_run_now' ); ?>
				<?php submit_button( __( 'Fetch and build roundup', 'scholarship-pulse-auto-publisher' ), 'secondary', 'submit', false ); ?>
			</form>

			<?php if ( is_array( $log ) && ! empty( $log ) ) : ?>
				<h2><?php esc_html_e( 'Last run', 'scholarship-pulse-auto-publisher' ); ?></h2>
				<pre style="max-width:900px;white-space:pre-wrap;background:#fff;border:1px solid #ccd0d4;padding:12px;"><?php echo esc_html( wp_json_encode( $log, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) ); ?></pre>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Handle a manual administrator run.
	 *
	 * @return void
	 */
	public function handle_manual_run() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to run this tool.', 'scholarship-pulse-auto-publisher' ) );
		}

		check_admin_referer( 'ffs_sp_run_now' );
		$result = $this->generate_roundup( true );
		set_transient( 'ffs_sp_notice_' . get_current_user_id(), $result, MINUTE_IN_SECONDS );
		wp_safe_redirect( admin_url( 'options-general.php?page=' . self::PAGE_SLUG ) );
		exit;
	}

	/**
	 * Display result from a manual run.
	 *
	 * @return void
	 */
	public function show_admin_notice() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$notice_key = 'ffs_sp_notice_' . get_current_user_id();
		$notice     = get_transient( $notice_key );
		if ( ! is_array( $notice ) ) {
			return;
		}

		delete_transient( $notice_key );
		$class = empty( $notice['success'] ) ? 'notice notice-warning is-dismissible' : 'notice notice-success is-dismissible';
		printf( '<div class="%1$s"><p>%2$s</p></div>', esc_attr( $class ), esc_html( $notice['message'] ?? '' ) );
	}

	/**
	 * Cron callback.
	 *
	 * @return void
	 */
	public function run_scheduled_roundup() {
		$this->generate_roundup( false );
	}

	/**
	 * WP-CLI callback.
	 *
	 * @return void
	 */
	public function cli_run() {
		$result = $this->generate_roundup( true );
		if ( ! empty( $result['success'] ) ) {
			WP_CLI::success( $result['message'] );
		} else {
			WP_CLI::warning( $result['message'] );
		}
	}

	/**
	 * Collect, filter, deduplicate, and publish/update today's roundup.
	 *
	 * @param bool $manual Whether this was started manually.
	 * @return array{success:bool,message:string,post_id:int,new_items:int}
	 */
	public function generate_roundup( $manual = false ) {
		$lock_key = 'ffs_sp_generation_lock';
		if ( get_transient( $lock_key ) ) {
			return array(
				'success'   => false,
				'message'   => __( 'A Scholarship Pulse run is already in progress.', 'scholarship-pulse-auto-publisher' ),
				'post_id'   => 0,
				'new_items' => 0,
			);
		}

		set_transient( $lock_key, 1, 10 * MINUTE_IN_SECONDS );
		try {
			return $this->perform_roundup_generation( $manual );
		} finally {
			delete_transient( $lock_key );
		}
	}

	/**
	 * Internal roundup generation after the concurrency lock is acquired.
	 *
	 * @param bool $manual Whether this was started manually.
	 * @return array{success:bool,message:string,post_id:int,new_items:int}
	 */
	private function perform_roundup_generation( $manual ) {
		$this->run_messages = array();
		$settings           = $this->settings();
		$raw_items          = array();

		$raw_items = array_merge( $raw_items, $this->fetch_feed_items( $settings ) );
		$raw_items = array_merge( $raw_items, $this->fetch_x_items( $settings ) );
		$raw_items = array_merge( $raw_items, $this->fetch_facebook_items( $settings ) );

		/**
		 * Allow extensions to add providers or modify raw normalized records.
		 *
		 * @param array<int,array<string,mixed>> $raw_items
		 * @param array<string,mixed>            $settings
		 */
		$raw_items = apply_filters( 'ffs_sp_collected_items', $raw_items, $settings );

		$prepared = array();
		foreach ( $raw_items as $item ) {
			$item = $this->prepare_item( $item, $settings );
			if ( $item ) {
				$prepared[] = $item;
			}
		}

		$new_items = $this->remove_seen_and_duplicate_items( $prepared, $settings );
		$new_items = array_slice( $new_items, 0, (int) $settings['max_items'] );

		$today        = wp_date( 'Y-m-d' );
		$existing_id  = $this->find_today_roundup( $today );
		$existing     = $existing_id ? get_post_meta( $existing_id, self::META_ITEMS, true ) : array();
		$existing     = is_array( $existing ) ? $existing : array();
		$merged_items = $this->merge_unique_items( $existing, $new_items );
		$merged_items = array_slice( $merged_items, 0, (int) $settings['max_items'] );

		if ( empty( $new_items ) ) {
			$message = $existing_id
				? __( 'No new scholarship opportunities were found. Today’s existing roundup was left unchanged.', 'scholarship-pulse-auto-publisher' )
				: __( 'No eligible new scholarship opportunities were found, so no article was created.', 'scholarship-pulse-auto-publisher' );
			$this->save_log( $manual, count( $raw_items ), count( $prepared ), 0, $existing_id, $message );
			return array( 'success' => false, 'message' => $message, 'post_id' => (int) $existing_id, 'new_items' => 0 );
		}

		usort( $merged_items, array( $this, 'sort_items' ) );
		$post_id = $this->save_roundup_post( $today, $merged_items, $settings, $existing_id );

		if ( is_wp_error( $post_id ) ) {
			$message = sprintf( __( 'WordPress could not save the roundup: %s', 'scholarship-pulse-auto-publisher' ), $post_id->get_error_message() );
			$this->run_messages[] = $message;
			$this->save_log( $manual, count( $raw_items ), count( $prepared ), count( $new_items ), 0, $message );
			return array( 'success' => false, 'message' => $message, 'post_id' => 0, 'new_items' => count( $new_items ) );
		}

		$this->mark_items_seen( $new_items );
		$message = sprintf(
			/* translators: 1: new item count, 2: post ID */
			__( 'Roundup saved with %1$d new opportunities. WordPress post ID: %2$d.', 'scholarship-pulse-auto-publisher' ),
			count( $new_items ),
			(int) $post_id
		);
		$this->save_log( $manual, count( $raw_items ), count( $prepared ), count( $new_items ), (int) $post_id, $message );

		return array( 'success' => true, 'message' => $message, 'post_id' => (int) $post_id, 'new_items' => count( $new_items ) );
	}

	/**
	 * Fetch RSS and Atom items using WordPress' bundled SimplePie integration.
	 * Feed URLs are administrator-configured and should be trusted public feeds.
	 *
	 * @param array<string,mixed> $settings Settings.
	 * @return array<int,array<string,mixed>>
	 */
	private function fetch_feed_items( $settings ) {
		$urls = preg_split( '/\r\n|\r|\n/', (string) $settings['feed_urls'] );
		$urls = array_filter( array_map( 'trim', (array) $urls ) );
		if ( empty( $urls ) ) {
			return array();
		}

		require_once ABSPATH . WPINC . '/feed.php';
		$items  = array();
		$cutoff = time() - ( (int) $settings['max_age_days'] * DAY_IN_SECONDS );

		foreach ( $urls as $url ) {
			if ( ! wp_http_validate_url( $url ) ) {
				$this->run_messages[] = 'Skipped invalid feed URL: ' . $url;
				continue;
			}

			$feed = fetch_feed( $url );
			if ( is_wp_error( $feed ) ) {
				$this->run_messages[] = sprintf( 'Feed error (%s): %s', $url, $feed->get_error_message() );
				continue;
			}

			$feed_title = sanitize_text_field( $feed->get_title() ?: $this->host_label( $url ) );
			$quantity   = min( 50, (int) $feed->get_item_quantity( 50 ) );
			foreach ( $feed->get_items( 0, $quantity ) as $entry ) {
				$published = (int) $entry->get_date( 'U' );
				if ( $published && $published < $cutoff ) {
					continue;
				}

				$link = esc_url_raw( (string) $entry->get_link(), array( 'http', 'https' ) );
				if ( ! $link ) {
					continue;
				}

				$items[] = array(
					'title'       => wp_strip_all_tags( (string) $entry->get_title() ),
					'description' => wp_strip_all_tags( (string) $entry->get_description() . ' ' . (string) $entry->get_content() ),
					'url'         => $link,
					'source_url'  => $link,
					'source'      => $feed_title,
					'published'   => $published ?: time(),
					'provider'    => 'RSS/Atom',
				);
			}
		}

		return $items;
	}

	/**
	 * Fetch recent X posts using authenticated API v2 search.
	 *
	 * @param array<string,mixed> $settings Settings.
	 * @return array<int,array<string,mixed>>
	 */
	private function fetch_x_items( $settings ) {
		$token = trim( (string) $settings['x_bearer_token'] );
		$query = trim( (string) $settings['x_query'] );
		if ( '' === $token || '' === $query ) {
			return array();
		}

		$endpoint = add_query_arg(
			array(
				'query'         => $query,
				'max_results'   => min( 100, max( 10, (int) $settings['max_items'] * 2 ) ),
				'tweet.fields'  => 'created_at,entities,author_id',
				'expansions'    => 'author_id',
				'user.fields'   => 'name,username',
			),
			'https://api.x.com/2/tweets/search/recent'
		);

		$response = wp_safe_remote_get(
			$endpoint,
			array(
				'timeout' => 20,
				'headers' => array(
					'Authorization' => 'Bearer ' . $token,
					'User-Agent'    => 'ScholarshipPulse/' . self::VERSION . '; ' . home_url( '/' ),
				),
			)
		);

		if ( is_wp_error( $response ) ) {
			$this->run_messages[] = 'X API error: ' . $response->get_error_message();
			return array();
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( 200 !== $code || ! is_array( $body ) ) {
			$this->run_messages[] = 'X API returned HTTP ' . $code . '.';
			return array();
		}

		$users = array();
		foreach ( (array) ( $body['includes']['users'] ?? array() ) as $user ) {
			if ( ! empty( $user['id'] ) ) {
				$users[ (string) $user['id'] ] = $user;
			}
		}

		$items = array();
		foreach ( (array) ( $body['data'] ?? array() ) as $post ) {
			$text     = sanitize_textarea_field( $post['text'] ?? '' );
			$author   = $users[ (string) ( $post['author_id'] ?? '' ) ] ?? array();
			$username = sanitize_user( $author['username'] ?? '', true );
			$post_url = ( $username && ! empty( $post['id'] ) ) ? 'https://x.com/' . rawurlencode( $username ) . '/status/' . rawurlencode( (string) $post['id'] ) : 'https://x.com/';
			$link     = $this->first_external_entity_url( $post['entities']['urls'] ?? array(), array( 'x.com', 'twitter.com', 't.co' ) );

			$items[] = array(
				'title'       => wp_trim_words( $text, 24, '…' ),
				'description' => $text,
				'url'         => $link ?: $post_url,
				'source_url'  => $post_url,
				'source'      => $username ? 'X @' . $username : 'X',
				'published'   => ! empty( $post['created_at'] ) ? strtotime( $post['created_at'] ) : time(),
				'provider'    => 'X',
			);
		}

		return $items;
	}

	/**
	 * Fetch posts from one authorized Facebook Page.
	 *
	 * @param array<string,mixed> $settings Settings.
	 * @return array<int,array<string,mixed>>
	 */
	private function fetch_facebook_items( $settings ) {
		$page_id = trim( (string) $settings['facebook_page_id'] );
		$token   = trim( (string) $settings['facebook_access_token'] );
		if ( '' === $page_id || '' === $token ) {
			return array();
		}

		$endpoint = add_query_arg(
			array(
				'fields'       => 'id,message,created_time,permalink_url,attachments{unshimmed_url,url,title}',
				'limit'        => min( 100, max( 10, (int) $settings['max_items'] * 2 ) ),
			),
			'https://graph.facebook.com/v25.0/' . rawurlencode( $page_id ) . '/posts'
		);

		$response = wp_safe_remote_get(
			$endpoint,
			array(
				'timeout' => 20,
				'headers' => array(
					'Authorization' => 'Bearer ' . $token,
					'User-Agent'    => 'ScholarshipPulse/' . self::VERSION . '; ' . home_url( '/' ),
				),
			)
		);

		if ( is_wp_error( $response ) ) {
			$this->run_messages[] = 'Facebook API error: ' . $response->get_error_message();
			return array();
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( 200 !== $code || ! is_array( $body ) ) {
			$this->run_messages[] = 'Facebook API returned HTTP ' . $code . '.';
			return array();
		}

		$items = array();
		foreach ( (array) ( $body['data'] ?? array() ) as $post ) {
			$message    = sanitize_textarea_field( $post['message'] ?? '' );
			$permalink  = esc_url_raw( $post['permalink_url'] ?? '', array( 'http', 'https' ) );
			$attachment = $post['attachments']['data'][0] ?? array();
			$external   = esc_url_raw( $attachment['unshimmed_url'] ?? $attachment['url'] ?? '', array( 'http', 'https' ) );
			$title      = sanitize_text_field( $attachment['title'] ?? '' );
			if ( '' === $title ) {
				$title = wp_trim_words( $message, 24, '…' );
			}
			if ( '' === $title || ! $permalink ) {
				continue;
			}

			$items[] = array(
				'title'       => $title,
				'description' => $message,
				'url'         => $external ?: $permalink,
				'source_url'  => $permalink,
				'source'      => 'Facebook Page ' . $page_id,
				'published'   => ! empty( $post['created_time'] ) ? strtotime( $post['created_time'] ) : time(),
				'provider'    => 'Facebook',
			);
		}

		return $items;
	}

	/**
	 * Normalize and validate one provider item.
	 *
	 * @param mixed               $item Item.
	 * @param array<string,mixed> $settings Settings.
	 * @return array<string,mixed>|false
	 */
	private function prepare_item( $item, $settings ) {
		if ( ! is_array( $item ) ) {
			return false;
		}

		$title       = sanitize_text_field( $item['title'] ?? '' );
		$description = sanitize_textarea_field( $item['description'] ?? '' );
		$url         = esc_url_raw( $item['url'] ?? '', array( 'http', 'https' ) );
		$source_url  = esc_url_raw( $item['source_url'] ?? $url, array( 'http', 'https' ) );
		$source      = sanitize_text_field( $item['source'] ?? $this->host_label( $url ) );
		$provider    = sanitize_text_field( $item['provider'] ?? 'Feed' );
		$published   = absint( $item['published'] ?? time() );

		if ( $published && $published < ( time() - ( (int) $settings['max_age_days'] * DAY_IN_SECONDS ) ) ) {
			return false;
		}

		if ( '' === $title || ! $url || ! wp_http_validate_url( $url ) ) {
			return false;
		}

		if ( ! $this->matches_keywords( $title . ' ' . $description, (string) $settings['keywords'] ) ) {
			return false;
		}

		$deadline = $this->extract_deadline( $title . ' ' . $description );
		if ( empty( $deadline['timestamp'] ) && empty( $settings['include_no_deadline'] ) ) {
			return false;
		}

		$today_start = current_datetime()->setTime( 0, 0, 0 )->getTimestamp();
		if ( ! empty( $deadline['timestamp'] ) && $deadline['timestamp'] < $today_start ) {
			return false;
		}

		return array(
			'title'              => $title,
			'url'                => $this->normalize_url( $url ),
			'source_url'         => $source_url ?: $url,
			'source'             => $source ?: $this->host_label( $url ),
			'provider'           => $provider,
			'type'               => $this->classify_type( $title . ' ' . $description ),
			'deadline'           => $deadline['label'],
			'deadline_timestamp' => (int) $deadline['timestamp'],
			'published'          => $published ?: time(),
			'published_label'    => wp_date( 'M j, Y', $published ?: time() ),
		);
	}

	/**
	 * Check keyword relevance.
	 *
	 * @param string $text Text.
	 * @param string $keyword_string Comma-separated keywords.
	 * @return bool
	 */
	private function matches_keywords( $text, $keyword_string ) {
		$keywords = preg_split( '/[,\r\n]+/', $keyword_string );
		$keywords = array_filter( array_map( 'trim', (array) $keywords ) );
		if ( empty( $keywords ) ) {
			return true;
		}

		foreach ( $keywords as $keyword ) {
			if ( false !== stripos( $text, $keyword ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Extract a defensible deadline only when date language is nearby.
	 * This deliberately avoids treating every date in a post as a deadline.
	 *
	 * @param string $text Source text.
	 * @return array{label:string,timestamp:int}
	 */
	private function extract_deadline( $text ) {
		$text = html_entity_decode( wp_strip_all_tags( $text ), ENT_QUOTES, 'UTF-8' );
		if ( preg_match( '/\b(rolling deadline|rolling basis|applications? accepted year[- ]round|open until filled)\b/i', $text ) ) {
			return array( 'label' => 'Rolling / not fixed', 'timestamp' => 0 );
		}

		$month = '(?:Jan(?:uary)?|Feb(?:ruary)?|Mar(?:ch)?|Apr(?:il)?|May|Jun(?:e)?|Jul(?:y)?|Aug(?:ust)?|Sep(?:t(?:ember)?)?|Oct(?:ober)?|Nov(?:ember)?|Dec(?:ember)?)';
		$lead  = '(?:application\s+deadline|deadline|closing\s+date|last\s+date|apply\s+by|applications?\s+(?:close|closes|due|end)|submissions?\s+(?:close|closes|due))';
		$patterns = array(
			'/\b' . $lead . '\s*(?:is|on|:|-)?\s*(' . $month . '\s+\d{1,2}(?:st|nd|rd|th)?(?:,?\s+\d{4})?)/i',
			'/\b' . $lead . '\s*(?:is|on|:|-)?\s*(\d{1,2}(?:st|nd|rd|th)?\s+' . $month . '(?:\s+\d{4})?)/i',
			'/\b' . $lead . '\s*(?:is|on|:|-)?\s*(\d{4}-\d{2}-\d{2})/i',
			'/\b' . $lead . '\s*(?:is|on|:|-)?\s*(\d{1,2}[\/.-]\d{1,2}[\/.-]\d{4})/i',
		);

		foreach ( $patterns as $pattern ) {
			if ( ! preg_match( $pattern, $text, $match ) ) {
				continue;
			}

			$raw = preg_replace( '/(\d)(st|nd|rd|th)\b/i', '$1', trim( $match[1] ) );
			if ( ! preg_match( '/\b\d{4}\b/', $raw ) && preg_match( '/[A-Za-z]/', $raw ) ) {
				$current_year = (int) wp_date( 'Y' );
				$raw_with_year = $raw . ' ' . $current_year;
				$test_timestamp = strtotime( $raw_with_year );
				if ( $test_timestamp && $test_timestamp < ( time() - 30 * DAY_IN_SECONDS ) ) {
					$raw_with_year = $raw . ' ' . ( $current_year + 1 );
				}
				$raw = $raw_with_year;
			}

			$timestamp = false;
			if ( preg_match( '/^(\d{1,2})[\/. -](\d{1,2})[\/. -](\d{4})$/', $raw, $numeric ) ) {
				$day   = (int) $numeric[1];
				$month_number = (int) $numeric[2];
				$year  = (int) $numeric[3];
				if ( checkdate( $month_number, $day, $year ) ) {
					$date = new DateTimeImmutable( sprintf( '%04d-%02d-%02d 23:59:59', $year, $month_number, $day ), wp_timezone() );
					$timestamp = $date->getTimestamp();
				}
			} else {
				try {
					$date      = new DateTimeImmutable( $raw . ' 23:59:59', wp_timezone() );
					$timestamp = $date->getTimestamp();
				} catch ( Exception $exception ) {
					$timestamp = false;
				}
			}

			if ( $timestamp ) {
				return array( 'label' => wp_date( 'F j, Y', $timestamp ), 'timestamp' => $timestamp );
			}
		}

		return array( 'label' => 'Not stated', 'timestamp' => 0 );
	}

	/**
	 * Basic opportunity type classifier.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	private function classify_type( $text ) {
		$map = array(
			'Postdoctoral Fellowship' => array( 'postdoc', 'postdoctoral fellowship' ),
			'Fellowship'              => array( 'fellowship', 'fellow' ),
			'Studentship'             => array( 'studentship' ),
			'Internship'              => array( 'internship', 'intern' ),
			'Bursary'                 => array( 'bursary' ),
			'Grant'                   => array( 'grant' ),
			'Scholarship'             => array( 'scholarship', 'tuition waiver', 'financial aid' ),
		);

		foreach ( $map as $label => $needles ) {
			foreach ( $needles as $needle ) {
				if ( false !== stripos( $text, $needle ) ) {
					return $label;
				}
			}
		}

		return 'Opportunity';
	}

	/**
	 * Remove duplicates in the current run and across the retention window.
	 * URL and normalized-title hashes are both checked, so the same opportunity
	 * shared by a university feed and a social account is normally kept once.
	 *
	 * @param array<int,array<string,mixed>> $items Items.
	 * @param array<string,mixed>            $settings Settings.
	 * @return array<int,array<string,mixed>>
	 */
	private function remove_seen_and_duplicate_items( $items, $settings ) {
		unset( $settings );
		$seen         = get_option( self::SEEN_KEY, array() );
		$seen         = is_array( $seen ) ? $seen : array();
		$cutoff       = time() - 180 * DAY_IN_SECONDS;
		$pruned_seen  = array();
		$current_keys = array();

		foreach ( $seen as $key => $timestamp ) {
			if ( absint( $timestamp ) >= $cutoff ) {
				$pruned_seen[ $key ] = absint( $timestamp );
			}
		}
		if ( count( $pruned_seen ) !== count( $seen ) ) {
			update_option( self::SEEN_KEY, $pruned_seen, false );
		}

		$out = array();
		foreach ( $items as $item ) {
			$url_key   = 'u:' . hash( 'sha256', (string) $item['url'] );
			$title_key = 't:' . hash( 'sha256', $this->normalize_title( (string) $item['title'] ) );
			if ( isset( $pruned_seen[ $url_key ] ) || isset( $pruned_seen[ $title_key ] ) ) {
				continue;
			}
			if ( isset( $current_keys[ $url_key ] ) || isset( $current_keys[ $title_key ] ) ) {
				continue;
			}

			$current_keys[ $url_key ]   = true;
			$current_keys[ $title_key ] = true;
			$out[]                      = $item;
		}

		return $out;
	}

	/**
	 * Merge new items into today's saved item array.
	 *
	 * @param array<int,array<string,mixed>> $existing Existing.
	 * @param array<int,array<string,mixed>> $new New.
	 * @return array<int,array<string,mixed>>
	 */
	private function merge_unique_items( $existing, $new ) {
		$out  = array();
		$keys = array();
		foreach ( array_merge( $existing, $new ) as $item ) {
			if ( ! is_array( $item ) || empty( $item['url'] ) || empty( $item['title'] ) ) {
				continue;
			}
			$key = hash( 'sha256', $item['url'] . '|' . $this->normalize_title( $item['title'] ) );
			if ( isset( $keys[ $key ] ) ) {
				continue;
			}
			$keys[ $key ] = true;
			$out[]        = $item;
		}
		return $out;
	}

	/**
	 * Sort deadlines first, then newest source publication time.
	 *
	 * @param array<string,mixed> $a First.
	 * @param array<string,mixed> $b Second.
	 * @return int
	 */
	private function sort_items( $a, $b ) {
		$ad = (int) ( $a['deadline_timestamp'] ?? 0 );
		$bd = (int) ( $b['deadline_timestamp'] ?? 0 );
		if ( $ad && $bd && $ad !== $bd ) {
			return $ad <=> $bd;
		}
		if ( $ad && ! $bd ) {
			return -1;
		}
		if ( ! $ad && $bd ) {
			return 1;
		}
		return (int) ( $b['published'] ?? 0 ) <=> (int) ( $a['published'] ?? 0 );
	}

	/**
	 * Find today's existing roundup.
	 *
	 * @param string $date Y-m-d.
	 * @return int
	 */
	private function find_today_roundup( $date ) {
		$ids = get_posts(
			array(
				'post_type'      => 'post',
				'post_status'    => 'any',
				'posts_per_page' => 1,
				'fields'         => 'ids',
				'meta_key'       => self::META_DATE,
				'meta_value'     => $date,
				'no_found_rows'  => true,
			)
		);
		return empty( $ids ) ? 0 : (int) $ids[0];
	}

	/**
	 * Save the post and item metadata.
	 *
	 * @param string                         $today Date.
	 * @param array<int,array<string,mixed>> $items Items.
	 * @param array<string,mixed>            $settings Settings.
	 * @param int                            $existing_id Existing post ID.
	 * @return int|WP_Error
	 */
	private function save_roundup_post( $today, $items, $settings, $existing_id ) {
		$title = trim( (string) $settings['roundup_title_prefix'] ) . ' — ' . wp_date( 'F j, Y' );
		$data  = array(
			'post_title'   => wp_strip_all_tags( $title ),
			'post_content' => $this->build_post_content( $items, $settings ),
			'post_excerpt' => sprintf( 'A verified-source checklist of %d recently announced scholarships, fellowships, grants, and related opportunities.', count( $items ) ),
			'post_status'  => $settings['post_status'],
			'post_type'    => 'post',
			'post_author'  => absint( $settings['author_id'] ),
			'tags_input'   => array( 'scholarships', 'fellowships', 'funding opportunities' ),
			'meta_input'   => array(
				self::META_DATE  => $today,
				self::META_ITEMS => $items,
			),
		);

		if ( ! empty( $settings['category_id'] ) ) {
			$data['post_category'] = array( absint( $settings['category_id'] ) );
		}
		if ( $existing_id ) {
			$data['ID'] = $existing_id;
		}

		/**
		 * Filter the final post array before insertion/update.
		 *
		 * @param array<string,mixed>            $data
		 * @param array<int,array<string,mixed>> $items
		 * @param array<string,mixed>            $settings
		 */
		$data = apply_filters( 'ffs_sp_before_publish', $data, $items, $settings );

		return wp_insert_post( wp_slash( $data ), true );
	}

	/**
	 * Build semantic WordPress table markup.
	 *
	 * @param array<int,array<string,mixed>> $items Items.
	 * @param array<string,mixed>            $settings Settings.
	 * @return string
	 */
	private function build_post_content( $items, $settings ) {
		$intro = sprintf(
			'<p>This daily roundup contains <strong>%d recently announced funding opportunities</strong> collected from configured public feeds and authorized social APIs. Deadlines are extracted only when the source text identifies a closing date; always open the source and verify eligibility, funding, and the final deadline before applying.</p>',
			count( $items )
		);

		$rows = '';
		foreach ( $items as $item ) {
			$rows .= '<tr>';
			$rows .= '<td><a href="' . esc_url( $item['url'] ) . '" rel="nofollow noopener">' . esc_html( $item['title'] ) . '</a></td>';
			$rows .= '<td>' . esc_html( $item['type'] ) . '</td>';
			$rows .= '<td>' . esc_html( $item['deadline'] ) . '</td>';
			$rows .= '<td><a href="' . esc_url( $item['source_url'] ) . '" rel="nofollow noopener">' . esc_html( $item['source'] ) . '</a><br><small>' . esc_html( $item['provider'] ) . '</small></td>';
			$rows .= '<td>' . esc_html( $item['published_label'] ) . '</td>';
			$rows .= '</tr>';
		}

		$table = '<figure class="wp-block-table is-style-stripes"><table><thead><tr><th>Opportunity</th><th>Type</th><th>Deadline</th><th>Source</th><th>Announced</th></tr></thead><tbody>' . $rows . '</tbody></table></figure>';
		$note  = '<p><strong>Editorial check:</strong> Automated extraction can miss changed, extended, timezone-specific, or programme-level deadlines. Treat “Not stated” as a prompt to inspect the official announcement—not as proof that no deadline exists.</p>';

		$attribution = '';
		if ( ! empty( $settings['show_attribution'] ) ) {
			$attribution = '<p><small>Powered by Scholarship Pulse Auto Publisher, an open-source project maintained by <a href="https://fully-fundedscholarships.com/">Fully Funded Scholarships</a>.</small></p>';
		}

		return wp_kses_post( $intro . $table . $note . $attribution );
	}

	/**
	 * Store hashes only after WordPress successfully saves the roundup.
	 *
	 * @param array<int,array<string,mixed>> $items Items.
	 * @return void
	 */
	private function mark_items_seen( $items ) {
		$seen = get_option( self::SEEN_KEY, array() );
		$seen = is_array( $seen ) ? $seen : array();
		$now = time();
		foreach ( $items as $item ) {
			$seen[ 'u:' . hash( 'sha256', (string) $item['url'] ) ] = $now;
			$seen[ 't:' . hash( 'sha256', $this->normalize_title( (string) $item['title'] ) ) ] = $now;
		}
		update_option( self::SEEN_KEY, $seen, false );
	}

	/**
	 * Normalize a URL and remove common tracking parameters.
	 *
	 * @param string $url URL.
	 * @return string
	 */
	private function normalize_url( $url ) {
		$url   = esc_url_raw( $url, array( 'http', 'https' ) );
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) ) {
			return $url;
		}

		$scheme = strtolower( $parts['scheme'] ?? 'https' );
		$host   = strtolower( $parts['host'] );
		$path   = isset( $parts['path'] ) ? preg_replace( '#/+#', '/', $parts['path'] ) : '/';
		$path   = '/' === $path ? '/' : untrailingslashit( $path );
		$query  = array();
		if ( ! empty( $parts['query'] ) ) {
			parse_str( $parts['query'], $query );
			foreach ( array_keys( $query ) as $key ) {
				if ( preg_match( '/^(utm_|fbclid$|gclid$|mc_cid$|mc_eid$)/i', (string) $key ) ) {
					unset( $query[ $key ] );
				}
			}
			ksort( $query );
		}

		$normalized = $scheme . '://' . $host . $path;
		if ( ! empty( $query ) ) {
			$normalized .= '?' . http_build_query( $query, '', '&', PHP_QUERY_RFC3986 );
		}
		return esc_url_raw( $normalized, array( 'http', 'https' ) );
	}

	/**
	 * Normalize titles for cross-platform duplicate detection.
	 *
	 * @param string $title Title.
	 * @return string
	 */
	private function normalize_title( $title ) {
		$title = strtolower( remove_accents( wp_strip_all_tags( $title ) ) );
		$title = preg_replace( '/\b(now open|applications? open|apply now|deadline|closing date)\b/i', ' ', $title );
		$title = preg_replace( '/[^a-z0-9]+/', ' ', $title );
		return trim( preg_replace( '/\s+/', ' ', $title ) );
	}

	/**
	 * Get first suitable expanded URL from an X entity list.
	 *
	 * @param mixed    $entities URL entities.
	 * @param string[] $blocked_hosts Hosts to skip.
	 * @return string
	 */
	private function first_external_entity_url( $entities, $blocked_hosts ) {
		foreach ( (array) $entities as $entity ) {
			$url  = esc_url_raw( $entity['unwound_url'] ?? $entity['expanded_url'] ?? '', array( 'http', 'https' ) );
			$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
			if ( ! $url || $this->host_is_blocked( $host, $blocked_hosts ) ) {
				continue;
			}
			return $url;
		}
		return '';
	}

	/**
	 * Check a host against exact domains and their subdomains.
	 *
	 * @param string   $host Host name.
	 * @param string[] $blocked_hosts Blocked domains.
	 * @return bool
	 */
	private function host_is_blocked( $host, $blocked_hosts ) {
		$host = strtolower( trim( $host, '.' ) );
		foreach ( $blocked_hosts as $blocked ) {
			$blocked = strtolower( trim( $blocked, '.' ) );
			if ( $host === $blocked || ( strlen( $host ) > strlen( $blocked ) && substr( $host, -strlen( '.' . $blocked ) ) === '.' . $blocked ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Friendly host label.
	 *
	 * @param string $url URL.
	 * @return string
	 */
	private function host_label( $url ) {
		$host = (string) wp_parse_url( $url, PHP_URL_HOST );
		return preg_replace( '/^www\./i', '', $host );
	}

	/**
	 * Save an inspectable run log without exposing credentials.
	 *
	 * @param bool   $manual Manual flag.
	 * @param int    $raw Raw count.
	 * @param int    $eligible Eligible count.
	 * @param int    $new New count.
	 * @param int    $post_id Post ID.
	 * @param string $summary Summary.
	 * @return void
	 */
	private function save_log( $manual, $raw, $eligible, $new, $post_id, $summary ) {
		update_option(
			self::LOG_KEY,
			array(
				'ran_at'          => wp_date( DATE_ATOM ),
				'trigger'         => $manual ? 'manual' : 'wp-cron',
				'raw_items'       => (int) $raw,
				'eligible_items'  => (int) $eligible,
				'new_items'       => (int) $new,
				'post_id'         => (int) $post_id,
				'summary'         => sanitize_text_field( $summary ),
				'provider_notes'  => array_map( 'sanitize_text_field', $this->run_messages ),
			),
			false
		);
	}
}

register_activation_hook( __FILE__, array( 'FFS_Scholarship_Pulse_Auto_Publisher', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'FFS_Scholarship_Pulse_Auto_Publisher', 'deactivate' ) );
FFS_Scholarship_Pulse_Auto_Publisher::instance();
