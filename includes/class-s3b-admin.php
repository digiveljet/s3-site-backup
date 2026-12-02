<?php
defined( 'ABSPATH' ) || exit;

/**
 * Tools → S3 Backup. One WordPress nav tab per job:
 * Overview (status), Backups (download), Storage (connect), Schedule & contents, Log.
 */
final class S3B_Admin {

	const SLUG = 's3-site-backup';
	const CAP  = 'manage_options';
	const TABS = array( 'overview', 'backups', 'storage', 'schedule', 'log' );

	private static string $hook = '';

	public static function init(): void {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_init', array( __CLASS__, 'register' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_action( 'admin_post_s3b_run_now', array( __CLASS__, 'run_now' ) );
		add_action( 'admin_post_s3b_test', array( __CLASS__, 'test' ) );
		add_action( 'admin_post_s3b_disconnect', array( __CLASS__, 'disconnect' ) );
		add_action( 'wp_ajax_s3b_status', array( __CLASS__, 'ajax_status' ) );
		add_action( 'wp_ajax_s3b_connect', array( __CLASS__, 'ajax_connect' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( S3B_FILE ), array( __CLASS__, 'action_links' ) );
	}

	public static function menu(): void {
		self::$hook = (string) add_management_page( __( 'S3 Site Backup', 's3-site-backup' ), __( 'S3 Backup', 's3-site-backup' ), self::CAP, self::SLUG, array( __CLASS__, 'render' ) );
	}

	public static function register(): void {
		register_setting(
			's3b',
			S3B_Settings::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( 'S3B_Settings', 'sanitize' ),
				'default'           => array(),
			)
		);
	}

	public static function assets( string $hook ): void {
		if ( $hook !== self::$hook ) {
			return;
		}
		wp_enqueue_style( 's3b-admin', plugins_url( 'assets/admin.css', S3B_FILE ), array( 'dashicons' ), S3B_VERSION );
		wp_enqueue_script( 's3b-admin', plugins_url( 'assets/admin.js', S3B_FILE ), array(), S3B_VERSION, true );
		wp_localize_script(
			's3b-admin',
			'S3B',
			array(
				'ajaxUrl'     => admin_url( 'admin-ajax.php' ),
				'connectNonce'=> wp_create_nonce( 's3b_connect' ),
				'statusNonce' => wp_create_nonce( 's3b_status' ),
				'i18n'        => array(
					'checking'      => __( 'Checking…', 's3-site-backup' ),
					'connecting'    => __( 'Connecting…', 's3-site-backup' ),
					'connect'       => __( 'Connect', 's3-site-backup' ),
					'continue'      => __( 'Continue', 's3-site-backup' ),
					'writeTest'     => __( 'Writing and deleting a test file…', 's3-site-backup' ),
					'writeOk'       => __( 'Passed just now', 's3-site-backup' ),
					'fromUrl'       => __( 'from the URL', 's3-site-backup' ),
					'onlyBucket'    => __( 'the only bucket this token can see', 's3-site-backup' ),
					'create'        => __( 'will be created', 's3-site-backup' ),
					'connected'     => __( 'Connected', 's3-site-backup' ),
					'failed'        => __( 'Could not connect', 's3-site-backup' ),
					'unexpected'    => __( 'Unexpected response from the server. Reload the page and try again.', 's3-site-backup' ),
					'chooseBucket'  => __( 'Choose a bucket, or create one.', 's3-site-backup' ),
					'noBuckets'     => __( 'This account has no buckets yet. Create one:', 's3-site-backup' ),
					'needBucket'    => __( 'This token can only see the buckets it was scoped to, so enter the bucket name.', 's3-site-backup' ),
					'chooseBelow'   => __( 'choose below', 's3-site-backup' ),
					'enterBelow'    => __( 'enter the name below', 's3-site-backup' ),
					'keysListed'    => __( 'Accepted, can list buckets', 's3-site-backup' ),
					'keysScoped'    => __( 'Accepted, limited to this bucket', 's3-site-backup' ),
					'keysAccepted'  => __( 'Accepted', 's3-site-backup' ),
					'scopeListed'   => __( 'These keys can list every bucket in the account, so you can pick one or create a new one.', 's3-site-backup' ),
					'scopeLimited'  => __( 'These keys are limited to specific buckets and cannot list them, so the bucket has to be named.', 's3-site-backup' ),
					'scopeFromUrl'  => __( 'The bucket was read from the URL you pasted.', 's3-site-backup' ),
				),
			)
		);
	}

	public static function action_links( array $links ): array {
		array_unshift( $links, '<a href="' . esc_url( self::url() ) . '">' . esc_html__( 'Settings', 's3-site-backup' ) . '</a>' );
		return $links;
	}

	private static function url( string $tab = '', array $args = array() ): string {
		$base = admin_url( 'tools.php?page=' . self::SLUG );
		if ( '' !== $tab ) {
			$args = array( 'tab' => $tab ) + $args;
		}
		return add_query_arg( $args, $base );
	}

	private static function current_tab( bool $configured ): string {
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		if ( in_array( $tab, self::TABS, true ) ) {
			return $tab;
		}
		return $configured ? 'overview' : 'storage';
	}

	/* ------------------------------------------------------------------ actions */

	private static function guard( string $action ): void {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 's3-site-backup' ), 403 );
		}
		check_admin_referer( $action );
	}

	public static function run_now(): void {
		self::guard( 's3b_run_now' );

		if ( S3B_Backup_Runner::is_running() ) {
			self::notice( 'warning', __( 'A backup is already running.', 's3-site-backup' ) );
		} else {
			// Run in the background through WP-Cron so the browser request returns at once.
			wp_schedule_single_event( time(), S3B_CRON_HOOK, array( 'manual' ) );
			spawn_cron();
			update_option(
				S3B_Backup_Runner::STATUS_OPTION,
				array(
					'phase'   => __( 'Waiting for WP-Cron to start it', 's3-site-backup' ),
					'started' => time(),
					'updated' => time(),
					'queued'  => true,
				),
				false
			);
		}
		wp_safe_redirect( self::url( 'overview' ) );
		exit;
	}

	public static function test(): void {
		self::guard( 's3b_test' );
		$s = S3B_Settings::get();
		try {
			S3B_Settings::client( $s )->test( S3B_Settings::prefix( $s ) );
			S3B_Settings::mark_verified();
			self::notice( 'success', __( 'Connection works: a test file was written to the backup folder and deleted.', 's3-site-backup' ) );
		} catch ( Throwable $e ) {
			$x = S3B_Connect::explain( $e, $s['provider'] );
			self::notice( 'error', $x['message'] . ( $x['detail'] ? ' (' . $x['detail'] . ')' : '' ) );
		}
		wp_safe_redirect( self::url( 'storage' ) );
		exit;
	}

	public static function disconnect(): void {
		self::guard( 's3b_disconnect' );
		S3B_Settings::disconnect();
		delete_transient( S3B_Backup_Runner::LIST_CACHE );
		self::notice( 'success', __( 'Storage disconnected. Backups already in the bucket were not touched.', 's3-site-backup' ) );
		wp_safe_redirect( self::url( 'storage' ) );
		exit;
	}

	public static function ajax_connect(): void {
		if ( ! current_user_can( self::CAP ) ) {
			wp_send_json_error( array( 'message' => __( 'Sorry, you are not allowed to do that.', 's3-site-backup' ) ), 403 );
		}
		check_ajax_referer( 's3b_connect' );

		$in   = wp_unslash( $_POST ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- each field is validated in S3B_Connect.
		$step = isset( $in['step'] ) ? (string) $in['step'] : 'detect';
		try {
			wp_send_json_success( 'connect' === $step ? S3B_Connect::connect( $in ) : S3B_Connect::detect( $in ) );
		} catch ( Throwable $e ) {
			$out             = S3B_Connect::explain( $e, (string) ( $in['provider'] ?? 'r2' ) );
			$out['step']     = 'connect' === $step ? 'connect' : 'detect';
			$out['detected'] = S3B_Connect::preview( $in );
			wp_send_json_error( $out );
		}
	}

	public static function ajax_status(): void {
		if ( ! current_user_can( self::CAP ) ) {
			wp_send_json_error( null, 403 );
		}
		check_ajax_referer( 's3b_status' );
		$status = get_option( S3B_Backup_Runner::STATUS_OPTION );
		wp_send_json_success(
			array(
				'running' => S3B_Backup_Runner::is_running() || self::is_queued( $status ),
				'phase'   => $status['phase'] ?? '',
			)
		);
	}

	/**
	 * A manual run waiting for WP-Cron. Give up showing it after 10 minutes so a cron that
	 * never fires does not leave the page spinning forever.
	 */
	private static function is_queued( $status ): bool {
		return is_array( $status ) && ! empty( $status['queued'] ) && time() - (int) $status['updated'] < 10 * MINUTE_IN_SECONDS;
	}

	private static function notice( string $type, string $message ): void {
		set_transient( 's3b_notice_' . get_current_user_id(), array( $type, $message ), MINUTE_IN_SECONDS );
	}

	/* ------------------------------------------------------------------ page */

	public static function render(): void {
		if ( ! current_user_can( self::CAP ) ) {
			return;
		}
		$s          = S3B_Settings::get();
		$configured = S3B_Settings::is_configured( $s );
		$tab        = self::current_tab( $configured );
		$history    = (array) get_option( S3B_Backup_Runner::HISTORY_OPTION, array() );
		$status     = get_option( S3B_Backup_Runner::STATUS_OPTION );
		$running    = S3B_Backup_Runner::is_running() || self::is_queued( $status );

		$notice = get_transient( 's3b_notice_' . get_current_user_id() );
		if ( $notice ) {
			delete_transient( 's3b_notice_' . get_current_user_id() );
		}

		$labels = array(
			'overview' => __( 'Overview', 's3-site-backup' ),
			'backups'  => __( 'Backups', 's3-site-backup' ),
			'storage'  => __( 'Storage', 's3-site-backup' ),
			'schedule' => __( 'Schedule & contents', 's3-site-backup' ),
			'log'      => __( 'Log', 's3-site-backup' ),
		);
		?>
		<div class="wrap s3b" data-running="<?php echo $running ? '1' : '0'; ?>">
			<h1 class="s3b-title">
				<?php esc_html_e( 'S3 Site Backup', 's3-site-backup' ); ?>
				<?php self::pill( $configured, $running, $history ); ?>
			</h1>
			<hr class="wp-header-end">

			<?php if ( $notice ) : ?>
				<div class="notice notice-<?php echo esc_attr( $notice[0] ); ?> is-dismissible"><p><?php echo esc_html( $notice[1] ); ?></p></div>
			<?php endif; ?>
			<?php settings_errors(); ?>

			<nav class="nav-tab-wrapper s3b-tabs" aria-label="<?php esc_attr_e( 'Backup sections', 's3-site-backup' ); ?>">
				<?php foreach ( $labels as $id => $label ) : ?>
					<a href="<?php echo esc_url( self::url( $id ) ); ?>" class="nav-tab<?php echo $tab === $id ? ' nav-tab-active' : ''; ?>"<?php echo $tab === $id ? ' aria-current="page"' : ''; ?>><?php echo esc_html( $label ); ?></a>
				<?php endforeach; ?>
			</nav>

			<div class="s3b-body">
				<?php
				switch ( $tab ) {
					case 'backups':
						self::tab_backups( $s, $configured );
						break;
					case 'storage':
						self::tab_storage( $s, $configured );
						break;
					case 'schedule':
						self::tab_schedule( $s );
						break;
					case 'log':
						self::tab_log( $history );
						break;
					default:
						self::tab_overview( $s, $configured, $running, $status, $history );
				}
				?>
			</div>
		</div>
		<?php
	}

	private static function pill( bool $configured, bool $running, array $history ): void {
		if ( $running ) {
			$state = 'info';
			$text  = __( 'Backing up', 's3-site-backup' );
		} elseif ( ! $configured ) {
			$state = 'warning';
			$text  = __( 'Not connected', 's3-site-backup' );
		} elseif ( ! $history ) {
			$state = 'neutral';
			$text  = __( 'Connected, no backups yet', 's3-site-backup' );
		} elseif ( 'failed' === $history[0]['status'] ) {
			$state = 'error';
			$text  = __( 'Last backup failed', 's3-site-backup' );
		} else {
			$state = 'success';
			/* translators: %s: human time diff, e.g. "3 hours" */
			$text = sprintf( __( 'Backed up %s ago', 's3-site-backup' ), human_time_diff( (int) $history[0]['started'] ) );
		}
		printf( '<span class="s3b-pill s3b-pill--%1$s" id="s3b-pill">%2$s</span>', esc_attr( $state ), esc_html( $text ) );
	}

	/* ------------------------------------------------------------------ Overview */

	private static function tab_overview( array $s, bool $configured, bool $running, $status, array $history ): void {
		if ( ! $configured ) {
			?>
			<section class="s3b-panel s3b-empty">
				<h2><?php esc_html_e( 'Connect storage to start backing up', 's3-site-backup' ); ?></h2>
				<p><?php esc_html_e( 'Paste the S3 API URL and key pair from a Cloudflare R2 API token. The bucket, region and folder are detected for you, and daily backups start at 03:00.', 's3-site-backup' ); ?></p>
				<p><a class="button button-primary" href="<?php echo esc_url( self::url( 'storage' ) ); ?>"><?php esc_html_e( 'Connect storage', 's3-site-backup' ); ?></a></p>
			</section>
			<?php
			return;
		}

		$last = $history[0] ?? null;
		$next = wp_next_scheduled( S3B_CRON_HOOK );
		$fmt  = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );

		if ( $running ) {
			$state = 'running';
		} elseif ( ! $last ) {
			$state = 'idle';
		} else {
			$state = 'failed' === $last['status'] ? 'failed' : 'success';
		}
		?>
		<section class="s3b-status s3b-status--<?php echo esc_attr( $state ); ?>" aria-live="polite">
			<div class="s3b-status__main">
				<?php if ( 'running' === $state ) : ?>
					<h2 class="s3b-status__title"><span class="spinner is-active"></span><?php esc_html_e( 'Backing up now', 's3-site-backup' ); ?></h2>
					<p class="s3b-status__meta" id="s3b-phase"><?php echo esc_html( $status['phase'] ?? '' ); ?></p>
					<?php if ( ! empty( $status['started'] ) ) : ?>
						<p class="s3b-status__meta">
							<?php
							/* translators: %s: human time diff */
							printf( esc_html__( 'Started %s ago. You can leave this page; the backup keeps running.', 's3-site-backup' ), esc_html( human_time_diff( (int) $status['started'] ) ) );
							?>
						</p>
					<?php endif; ?>
				<?php elseif ( 'idle' === $state ) : ?>
					<h2 class="s3b-status__title"><span class="dashicons dashicons-cloud-upload" aria-hidden="true"></span><?php esc_html_e( 'Storage is connected. No backups yet.', 's3-site-backup' ); ?></h2>
					<p class="s3b-status__meta"><?php esc_html_e( 'Run the first one now to confirm everything works end to end.', 's3-site-backup' ); ?></p>
				<?php else : ?>
					<?php $size = array_sum( wp_list_pluck( $last['files'], 'size' ) ); ?>
					<h2 class="s3b-status__title">
						<span class="dashicons <?php echo 'failed' === $state ? 'dashicons-warning' : 'dashicons-yes-alt'; ?>" aria-hidden="true"></span>
						<?php
						echo esc_html(
							sprintf(
								'failed' === $state
									/* translators: %s: human time diff */
									? __( 'Last backup failed %s ago', 's3-site-backup' )
									/* translators: %s: human time diff */
									: __( 'Last backup succeeded %s ago', 's3-site-backup' ),
								human_time_diff( (int) $last['started'] )
							)
						);
						?>
					</h2>
					<p class="s3b-status__meta">
						<?php
						$bits = array( wp_date( $fmt, (int) $last['started'] ) );
						if ( $size ) {
							$bits[] = size_format( $size, 1 );
						}
						$bits[] = self::duration( (int) $last['finished'] - (int) $last['started'] );
						$bits[] = self::trigger_label( $last['trigger'] );
						echo esc_html( implode( ' · ', $bits ) );
						?>
					</p>
					<?php if ( 'failed' === $state ) : ?>
						<div class="s3b-status__error">
							<p><strong><?php echo esc_html( $last['hint'] ?? $last['error'] ); ?></strong></p>
							<?php if ( ! empty( $last['hint'] ) ) : ?>
								<p><code><?php echo esc_html( $last['error'] ); ?></code></p>
							<?php endif; ?>
							<p><a href="<?php echo esc_url( self::url( 'log' ) ); ?>"><?php esc_html_e( 'See the full log', 's3-site-backup' ); ?></a></p>
						</div>
					<?php endif; ?>
				<?php endif; ?>

				<p class="s3b-status__next">
					<?php if ( $next ) : ?>
						<?php
						/* translators: 1: date and time, 2: frequency */
						printf( esc_html__( 'Next backup: %1$s (%2$s)', 's3-site-backup' ), '<strong>' . esc_html( wp_date( $fmt, $next ) ) . '</strong>', esc_html( self::schedule_label( $s['schedule'] ) ) );
						?>
					<?php else : ?>
						<?php
						printf(
							/* translators: %s: link to the Schedule tab */
							esc_html__( 'Scheduled backups are off. %s', 's3-site-backup' ),
							'<a href="' . esc_url( self::url( 'schedule' ) ) . '">' . esc_html__( 'Turn them on', 's3-site-backup' ) . '</a>'
						);
						?>
					<?php endif; ?>
				</p>
			</div>
			<form class="s3b-status__actions" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="s3b_run_now">
				<?php wp_nonce_field( 's3b_run_now' ); ?>
				<button type="submit" class="button button-primary button-hero"<?php disabled( $running ); ?>><?php esc_html_e( 'Back up now', 's3-site-backup' ); ?></button>
			</form>
		</section>

		<div class="s3b-grid">
			<section class="s3b-panel">
				<h2><?php esc_html_e( 'Setup', 's3-site-backup' ); ?></h2>
				<dl class="s3b-summary">
					<?php
					self::summary_row( __( 'Storage', 's3-site-backup' ), self::provider_label( $s['provider'] ), 'storage', __( 'Change', 's3-site-backup' ), 's3://' . $s['bucket'] . '/' . S3B_Settings::prefix( $s ) );
					self::summary_row( __( 'Schedule', 's3-site-backup' ), self::schedule_sentence( $s ), 'schedule', __( 'Edit', 's3-site-backup' ) );
					self::summary_row( __( 'Contents', 's3-site-backup' ), self::contents_sentence( $s ), 'schedule', __( 'Edit', 's3-site-backup' ) );
					self::summary_row(
						__( 'Alerts', 's3-site-backup' ),
						is_email( $s['notify_email'] )
							/* translators: %s: email address */
							? sprintf( __( 'Email %s if a backup fails', 's3-site-backup' ), $s['notify_email'] )
							: __( 'No email alerts', 's3-site-backup' ),
						'schedule',
						__( 'Edit', 's3-site-backup' )
					);
					?>
				</dl>
			</section>

			<section class="s3b-panel">
				<h2><?php esc_html_e( 'Recent runs', 's3-site-backup' ); ?></h2>
				<?php if ( $history ) : ?>
					<?php self::runs_table( array_slice( $history, 0, 5 ), false ); ?>
					<p><a href="<?php echo esc_url( self::url( 'log' ) ); ?>"><?php esc_html_e( 'All runs and the last log', 's3-site-backup' ); ?></a></p>
				<?php else : ?>
					<p class="description"><?php esc_html_e( 'Each run is listed here with its result, size and duration.', 's3-site-backup' ); ?></p>
				<?php endif; ?>
			</section>
		</div>
		<?php
	}

	private static function summary_row( string $label, string $value, string $tab, string $action, string $code = '' ): void {
		?>
		<div class="s3b-summary__row">
			<dt><?php echo esc_html( $label ); ?></dt>
			<dd><?php echo esc_html( $value ); ?><?php echo '' !== $code ? '<br><code>' . esc_html( $code ) . '</code>' : ''; ?></dd>
			<dd class="s3b-summary__action"><a href="<?php echo esc_url( self::url( $tab ) ); ?>" aria-label="<?php echo esc_attr( $action . ' ' . strtolower( $label ) ); ?>"><?php echo esc_html( $action ); ?></a></dd>
		</div>
		<?php
	}

	/* ------------------------------------------------------------------ Storage */

	private static function tab_storage( array $s, bool $configured ): void {
		$change = isset( $_GET['change'] ) || ! $configured; // phpcs:ignore WordPress.Security.NonceVerification
		$locked = S3B_Settings::has_constants();
		?>
		<div class="s3b-storage">
			<div class="s3b-storage__main">
				<?php if ( $change && ! ( $locked && $configured ) ) : ?>
					<?php self::connect_form( $s, $configured ); ?>
				<?php else : ?>
					<?php self::connection_summary( $s, $locked ); ?>
				<?php endif; ?>
			</div>
			<aside class="s3b-storage__side">
				<?php self::detected_panel( $s, $configured && ! $change ); ?>
			</aside>
		</div>

		<?php if ( $configured && ! $change ) : ?>
			<form method="post" action="options.php" class="s3b-panel s3b-advanced">
				<?php settings_fields( 's3b' ); ?>
				<h2><?php esc_html_e( 'Storage options', 's3-site-backup' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="s3b-prefix"><?php esc_html_e( 'Folder in bucket', 's3-site-backup' ); ?></label></th>
						<td>
							<input type="text" class="regular-text code" id="s3b-prefix" name="<?php echo esc_attr( S3B_Settings::OPTION ); ?>[prefix]" value="<?php echo esc_attr( $s['prefix'] ); ?>" placeholder="<?php echo esc_attr( S3B_Settings::auto_prefix() ); ?>" spellcheck="false" aria-describedby="s3b-prefix-help">
							<p class="description" id="s3b-prefix-help"><?php esc_html_e( 'Leave empty to use this site’s domain, so a staging copy never writes into production’s folder. Each backup goes into a dated subfolder.', 's3-site-backup' ); ?></p>
						</td>
					</tr>
					<?php if ( count( S3B_Settings::STORAGE_CLASSES[ $s['provider'] ] ) > 1 ) : ?>
						<tr>
							<th scope="row"><label for="s3b-storage-class"><?php esc_html_e( 'Storage class', 's3-site-backup' ); ?></label></th>
							<td>
								<select id="s3b-storage-class" name="<?php echo esc_attr( S3B_Settings::OPTION ); ?>[storage_class]" aria-describedby="s3b-sc-help">
									<?php foreach ( S3B_Settings::STORAGE_CLASSES[ $s['provider'] ] as $class ) : ?>
										<option value="<?php echo esc_attr( $class ); ?>" <?php selected( $s['storage_class'], $class ); ?>><?php echo esc_html( self::storage_class_label( $class ) ); ?></option>
									<?php endforeach; ?>
								</select>
								<p class="description" id="s3b-sc-help">
									<?php
									echo esc_html(
										'r2' === $s['provider']
											? __( 'Infrequent Access costs less to store but charges for retrieval and keeps each object for at least 30 days. Fine for backups you rarely download.', 's3-site-backup' )
											: __( 'Cheaper classes have minimum storage durations and retrieval fees.', 's3-site-backup' )
									);
									?>
								</p>
							</td>
						</tr>
					<?php endif; ?>
				</table>
				<?php submit_button( __( 'Save storage options', 's3-site-backup' ), 'secondary' ); ?>
			</form>
		<?php endif; ?>
		<?php
	}

	private static function connect_form( array $s, bool $configured ): void {
		$provider = $s['provider'];
		$opt      = S3B_Settings::OPTION;
		$saved    = '' !== $s['secret_key'];
		?>
		<form id="s3b-connect" class="s3b-connect" novalidate data-provider="<?php echo esc_attr( $provider ); ?>">
			<h2><?php echo esc_html( $configured ? __( 'Change connection', 's3-site-backup' ) : __( 'Connect storage', 's3-site-backup' ) ); ?></h2>
			<p class="s3b-lede"><?php esc_html_e( 'Paste three things from your storage provider. Bucket, region and folder are detected.', 's3-site-backup' ); ?></p>

			<fieldset class="s3b-segmented"<?php disabled( S3B_Settings::is_constant( 'provider' ) ); ?>>
				<legend class="screen-reader-text"><?php esc_html_e( 'Storage provider', 's3-site-backup' ); ?></legend>
				<?php foreach ( S3B_Settings::PROVIDERS as $p ) : ?>
					<label class="s3b-segmented__option">
						<input type="radio" name="provider" value="<?php echo esc_attr( $p ); ?>" <?php checked( $provider, $p ); ?>>
						<span><?php echo esc_html( self::provider_label( $p ) ); ?></span>
					</label>
				<?php endforeach; ?>
			</fieldset>

			<div class="s3b-field" data-for="r2">
				<label for="s3b-s3-url"><?php esc_html_e( 'S3 API URL', 's3-site-backup' ); ?></label>
				<input type="url" id="s3b-s3-url" name="s3_url" class="code" value="<?php echo esc_attr( 'r2' === $provider ? $s['s3_url'] : '' ); ?>" placeholder="https://<account-id>.r2.cloudflarestorage.com/<bucket>" spellcheck="false" autocomplete="off" aria-describedby="s3b-s3-url-help s3b-s3_url-error">
				<p class="description" id="s3b-s3-url-help"><?php esc_html_e( 'Shown after you create the API token, and on the bucket’s Settings page (“S3 API”). If it ends in a bucket name, that bucket is used.', 's3-site-backup' ); ?></p>
				<p class="s3b-field__error" id="s3b-s3_url-error" role="alert" hidden></p>
			</div>

			<div class="s3b-field" data-for="other" hidden>
				<label for="s3b-endpoint"><?php esc_html_e( 'S3 endpoint', 's3-site-backup' ); ?></label>
				<input type="url" id="s3b-endpoint" name="endpoint" class="code" value="<?php echo esc_attr( 'other' === $provider ? $s['endpoint'] : '' ); ?>" placeholder="https://s3.eu-central-003.backblazeb2.com" spellcheck="false" autocomplete="off" aria-describedby="s3b-endpoint-error">
				<p class="s3b-field__error" id="s3b-endpoint-error" role="alert" hidden></p>
			</div>
			<div class="s3b-field s3b-field--short" data-for="other" hidden>
				<label for="s3b-region"><?php esc_html_e( 'Region', 's3-site-backup' ); ?> <span class="s3b-optional"><?php esc_html_e( 'optional', 's3-site-backup' ); ?></span></label>
				<input type="text" id="s3b-region" name="region" class="code" value="<?php echo esc_attr( 'other' === $provider ? $s['region'] : '' ); ?>" placeholder="us-east-1" spellcheck="false" autocomplete="off">
			</div>

			<div class="s3b-field">
				<label for="s3b-access-key"><?php esc_html_e( 'Access Key ID', 's3-site-backup' ); ?></label>
				<input type="text" id="s3b-access-key" name="access_key" class="code" value="<?php echo esc_attr( $s['access_key'] ); ?>" spellcheck="false" autocomplete="off" aria-describedby="s3b-access_key-error"<?php disabled( S3B_Settings::is_constant( 'access_key' ) ); ?>>
				<p class="s3b-field__error" id="s3b-access_key-error" role="alert" hidden></p>
			</div>

			<div class="s3b-field">
				<label for="s3b-secret-key"><?php esc_html_e( 'Secret Access Key', 's3-site-backup' ); ?></label>
				<input type="password" id="s3b-secret-key" name="secret_key" class="code" value="" autocomplete="new-password" spellcheck="false" placeholder="<?php echo esc_attr( $saved ? __( 'Saved. Leave empty to keep it.', 's3-site-backup' ) : '' ); ?>" aria-describedby="s3b-secret-help s3b-secret_key-error"<?php disabled( S3B_Settings::is_constant( 'secret_key' ) ); ?>>
				<p class="description" id="s3b-secret-help"><?php esc_html_e( 'Stored encrypted. To keep keys out of the database, define them in wp-config.php instead (see readme).', 's3-site-backup' ); ?></p>
				<p class="s3b-field__error" id="s3b-secret_key-error" role="alert" hidden></p>
			</div>

			<div class="s3b-field" data-for="aws other" hidden>
				<label for="s3b-bucket-hint"><?php esc_html_e( 'Bucket', 's3-site-backup' ); ?> <span class="s3b-optional"><?php esc_html_e( 'optional', 's3-site-backup' ); ?></span></label>
				<input type="text" id="s3b-bucket-hint" name="bucket" class="code" value="" spellcheck="false" autocomplete="off" aria-describedby="s3b-bucket-hint-help">
				<p class="description" id="s3b-bucket-hint-help"><?php esc_html_e( 'Leave empty to choose from the buckets these keys can see.', 's3-site-backup' ); ?></p>
			</div>

			<fieldset class="s3b-bucket-picker" id="s3b-bucket-picker" hidden>
				<legend id="s3b-bucket-legend"><?php esc_html_e( 'Bucket', 's3-site-backup' ); ?></legend>
				<div class="s3b-bucket-picker__list" id="s3b-bucket-list"></div>
				<label class="s3b-bucket-picker__create" id="s3b-bucket-create">
					<input type="radio" name="bucket_choice" value="__create">
					<span><?php esc_html_e( 'Create a new bucket:', 's3-site-backup' ); ?></span>
					<input type="text" id="s3b-new-bucket" class="code" spellcheck="false" autocomplete="off" aria-label="<?php esc_attr_e( 'New bucket name', 's3-site-backup' ); ?>">
				</label>
				<div class="s3b-field" id="s3b-bucket-typed" hidden>
					<label for="s3b-bucket-name"><?php esc_html_e( 'Bucket name', 's3-site-backup' ); ?></label>
					<input type="text" id="s3b-bucket-name" class="code" spellcheck="false" autocomplete="off">
				</div>
				<p class="s3b-field__error" id="s3b-bucket-error" role="alert" hidden></p>
			</fieldset>

			<div class="s3b-form-error notice notice-error inline" id="s3b-form-error" role="alert" hidden><p></p></div>

			<p class="s3b-actions">
				<button type="submit" class="button button-primary" id="s3b-connect-submit"><?php esc_html_e( 'Connect', 's3-site-backup' ); ?></button>
				<?php if ( $configured ) : ?>
					<a class="button" href="<?php echo esc_url( self::url( 'storage' ) ); ?>"><?php esc_html_e( 'Cancel', 's3-site-backup' ); ?></a>
				<?php endif; ?>
			</p>
		</form>

		<div class="s3b-connected" id="s3b-connected" hidden tabindex="-1">
			<h2><span class="dashicons dashicons-yes-alt" aria-hidden="true"></span><?php echo esc_html( $configured ? __( 'Connection updated', 's3-site-backup' ) : __( 'Storage connected', 's3-site-backup' ) ); ?></h2>
			<p>
				<?php
				if ( 'off' === $s['schedule'] ) {
					esc_html_e( 'Scheduled backups are off. Back up now to confirm everything works end to end.', 's3-site-backup' );
				} else {
					/* translators: 1: frequency, 2: time */
					echo esc_html( sprintf( __( 'Backups run %1$s at %2$s. Back up now to confirm everything works end to end.', 's3-site-backup' ), strtolower( self::schedule_label( $s['schedule'] ) ), $s['time'] ) );
				}
				?>
			</p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="s3b-actions">
				<input type="hidden" name="action" value="s3b_run_now">
				<?php wp_nonce_field( 's3b_run_now' ); ?>
				<button type="submit" class="button button-primary"><?php echo esc_html( $configured ? __( 'Back up now', 's3-site-backup' ) : __( 'Run first backup', 's3-site-backup' ) ); ?></button>
				<a class="button" href="<?php echo esc_url( self::url( 'schedule' ) ); ?>"><?php esc_html_e( 'Review schedule & contents', 's3-site-backup' ); ?></a>
			</form>
		</div>
		<?php
		unset( $opt );
	}

	private static function connection_summary( array $s, bool $locked ): void {
		$verified = (int) $s['verified'];
		?>
		<div class="s3b-connection">
			<h2>
				<?php
				/* translators: %s: provider name */
				echo esc_html( sprintf( __( 'Connected to %s', 's3-site-backup' ), self::provider_label( $s['provider'] ) ) );
				?>
			</h2>
			<p class="s3b-lede">
				<?php echo esc_html__( 'Backups go to', 's3-site-backup' ); ?>
				<code><?php echo esc_html( 's3://' . $s['bucket'] . '/' . S3B_Settings::prefix( $s ) ); ?></code>
			</p>
			<?php if ( $locked ) : ?>
				<p class="description"><?php esc_html_e( 'Connection details are set by S3B_* constants in wp-config.php, so they can only be changed there.', 's3-site-backup' ); ?></p>
			<?php endif; ?>
			<div class="s3b-actions">
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="s3b_test">
					<?php wp_nonce_field( 's3b_test' ); ?>
					<button type="submit" class="button"><?php esc_html_e( 'Test connection', 's3-site-backup' ); ?></button>
				</form>
				<?php if ( ! $locked ) : ?>
					<a class="button" href="<?php echo esc_url( self::url( 'storage', array( 'change' => 1 ) ) ); ?>"><?php esc_html_e( 'Change connection', 's3-site-backup' ); ?></a>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="s3b-disconnect">
						<input type="hidden" name="action" value="s3b_disconnect">
						<?php wp_nonce_field( 's3b_disconnect' ); ?>
						<button type="submit" class="button-link button-link-delete"><?php esc_html_e( 'Disconnect', 's3-site-backup' ); ?></button>
					</form>
				<?php endif; ?>
			</div>
			<?php if ( $verified ) : ?>
				<p class="description">
					<?php
					/* translators: %s: human time diff */
					printf( esc_html__( 'Write access last verified %s ago.', 's3-site-backup' ), esc_html( human_time_diff( $verified ) ) );
					?>
				</p>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Right-hand panel. Before connecting it teaches where the three inputs come from; while
	 * connecting the script fills its rows; once connected it is the receipt.
	 */
	private static function detected_panel( array $s, bool $connected ): void {
		$parsed = 'r2' === $s['provider'] ? S3B_Settings::parse_r2( $s['endpoint'] ) : null;
		$rows   = array(
			'account'      => array( __( 'Account', 's3-site-backup' ), $parsed ? substr( $parsed['account'], 0, 8 ) . '…' . substr( $parsed['account'], -5 ) : '', 'r2' ),
			'jurisdiction' => array( __( 'Jurisdiction', 's3-site-backup' ), $parsed ? ( array( '' => __( 'Default', 's3-site-backup' ), 'eu' => __( 'EU', 's3-site-backup' ), 'fedramp' => __( 'FedRAMP', 's3-site-backup' ), 'us' => __( 'US', 's3-site-backup' ) )[ $parsed['jurisdiction'] ] ?? '' ) : '', 'r2' ),
			'endpoint'     => array( __( 'Endpoint', 's3-site-backup' ), 'other' === $s['provider'] ? $s['endpoint'] : '', 'other' ),
			'region'       => array( __( 'Region', 's3-site-backup' ), $s['region'], 'r2 aws other' ),
			'bucket'       => array( __( 'Bucket', 's3-site-backup' ), $s['bucket'], 'r2 aws other' ),
			'folder'       => array( __( 'Folder', 's3-site-backup' ), S3B_Settings::prefix( $s ), 'r2 aws other' ),
			'keys'         => array( __( 'Key pair', 's3-site-backup' ), $s['verified'] ? ( $s['can_list'] ? __( 'Accepted, can list buckets', 's3-site-backup' ) : __( 'Accepted, limited to this bucket', 's3-site-backup' ) ) : '', 'r2 aws other' ),
			'write'        => array( __( 'Write test', 's3-site-backup' ), $s['verified'] ? __( 'Passed', 's3-site-backup' ) : '', 'r2 aws other' ),
		);
		?>
		<section class="s3b-detected<?php echo $connected ? ' is-connected' : ''; ?>" id="s3b-detected" aria-live="polite" data-provider="<?php echo esc_attr( $s['provider'] ); ?>">
			<div class="s3b-help" id="s3b-help"<?php echo $connected ? ' hidden' : ''; ?>>
				<div data-for="r2">
					<h2><?php esc_html_e( 'Where to find these in Cloudflare', 's3-site-backup' ); ?></h2>
					<ol>
						<li><?php echo wp_kses( __( 'Open <strong>R2 Object Storage → Manage API tokens</strong> and create a token.', 's3-site-backup' ), array( 'strong' => array() ) ); ?></li>
						<li><?php echo wp_kses( __( 'Permission: <strong>Object Read &amp; Write</strong> on your backup bucket. Pick <strong>Admin Read &amp; Write</strong> instead to choose or create the bucket from this page.', 's3-site-backup' ), array( 'strong' => array() ) ); ?></li>
						<li><?php esc_html_e( 'Copy the Access Key ID, the Secret Access Key and the S3 API URL. The secret is shown only once.', 's3-site-backup' ); ?></li>
					</ol>
					<p><a href="https://dash.cloudflare.com/?to=/:account/r2/api-tokens" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Open R2 API tokens in Cloudflare', 's3-site-backup' ); ?><span class="screen-reader-text"> <?php esc_html_e( '(opens in a new tab)', 's3-site-backup' ); ?></span></a></p>
				</div>
				<div data-for="aws" hidden>
					<h2><?php esc_html_e( 'Where to find these in AWS', 's3-site-backup' ); ?></h2>
					<ol>
						<li><?php esc_html_e( 'In IAM, create a user for this site with an access key.', 's3-site-backup' ); ?></li>
						<li><?php esc_html_e( 'Allow ListBucket, PutObject, GetObject, DeleteObject and AbortMultipartUpload on the backup bucket (the readme has a minimal policy).', 's3-site-backup' ); ?></li>
						<li><?php esc_html_e( 'Region is detected from the bucket.', 's3-site-backup' ); ?></li>
					</ol>
				</div>
				<div data-for="other" hidden>
					<h2><?php esc_html_e( 'Any S3-compatible storage', 's3-site-backup' ); ?></h2>
					<p><?php esc_html_e( 'Backblaze B2, Wasabi, Hetzner, UpCloud, MinIO and others. Use the provider’s S3 endpoint and an access key pair that can read, write and delete objects in the bucket.', 's3-site-backup' ); ?></p>
				</div>
			</div>

			<div class="s3b-checklist" id="s3b-checklist"<?php echo $connected ? '' : ' hidden'; ?>>
				<h2><?php echo esc_html( $connected ? __( 'Connection', 's3-site-backup' ) : __( 'Detected', 's3-site-backup' ) ); ?></h2>
				<ul>
					<?php foreach ( $rows as $id => list( $label, $value, $for ) ) : ?>
						<?php
						if ( $connected && '' === $value ) {
							continue;
						}
						?>
						<li class="s3b-check <?php echo $connected ? 'is-done' : 'is-pending'; ?>" data-row="<?php echo esc_attr( $id ); ?>" data-for="<?php echo esc_attr( $for ); ?>">
							<span class="s3b-check__icon" aria-hidden="true"></span>
							<span class="s3b-check__label"><?php echo esc_html( $label ); ?></span>
							<span class="s3b-check__value"><?php echo esc_html( $value ); ?></span>
						</li>
					<?php endforeach; ?>
				</ul>
				<p class="description s3b-scope" id="s3b-scope" hidden></p>
			</div>
		</section>
		<?php
	}

	/* ------------------------------------------------------------------ Schedule & contents */

	private static function tab_schedule( array $s ): void {
		$opt     = S3B_Settings::OPTION;
		$uploads = S3B_Backup_Runner::uploads_dir();
		?>
		<form method="post" action="options.php" class="s3b-panel s3b-settings" id="s3b-schedule-form">
			<?php settings_fields( 's3b' ); ?>
			<?php foreach ( array( 'backup_db', 'backup_files', 'backup_media' ) as $cb ) : ?>
				<input type="hidden" name="<?php echo esc_attr( $opt ); ?>[_checkboxes][]" value="<?php echo esc_attr( $cb ); ?>">
			<?php endforeach; ?>

			<h2><?php esc_html_e( 'When', 's3-site-backup' ); ?></h2>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="s3b-schedule"><?php esc_html_e( 'Back up', 's3-site-backup' ); ?></label></th>
					<td>
						<select id="s3b-schedule" name="<?php echo esc_attr( $opt ); ?>[schedule]">
							<?php foreach ( S3B_Settings::SCHEDULES as $value ) : ?>
								<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $s['schedule'], $value ); ?>><?php echo esc_html( self::schedule_label( $value ) ); ?></option>
							<?php endforeach; ?>
						</select>
						<label for="s3b-time"><?php esc_html_e( 'at', 's3-site-backup' ); ?></label>
						<input type="time" id="s3b-time" name="<?php echo esc_attr( $opt ); ?>[time]" value="<?php echo esc_attr( $s['time'] ); ?>" aria-describedby="s3b-time-help"<?php disabled( 'off', $s['schedule'] ); ?>>
						<p class="description" id="s3b-time-help">
							<?php
							/* translators: %s: timezone name */
							printf( esc_html__( 'Site time zone: %s. Pick an hour with little traffic.', 's3-site-backup' ), esc_html( wp_timezone_string() ) );
							?>
						</p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="s3b-retention"><?php esc_html_e( 'Keep', 's3-site-backup' ); ?></label></th>
					<td>
						<input type="number" min="0" max="1000" class="small-text" id="s3b-retention" name="<?php echo esc_attr( $opt ); ?>[retention]" value="<?php echo esc_attr( (string) $s['retention'] ); ?>" aria-describedby="s3b-retention-help">
						<?php esc_html_e( 'newest backups', 's3-site-backup' ); ?>
						<p class="description" id="s3b-retention-help"><?php esc_html_e( 'Older backups are deleted from the bucket after each successful run. 0 keeps everything.', 's3-site-backup' ); ?></p>
					</td>
				</tr>
			</table>

			<h2><?php esc_html_e( 'What', 's3-site-backup' ); ?></h2>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><?php esc_html_e( 'Include', 's3-site-backup' ); ?></th>
					<td>
						<fieldset class="s3b-include">
							<legend class="screen-reader-text"><?php esc_html_e( 'Include', 's3-site-backup' ); ?></legend>
							<label><input type="checkbox" name="<?php echo esc_attr( $opt ); ?>[backup_db]" value="1" <?php checked( $s['backup_db'] ); ?>>
								<span><strong><?php esc_html_e( 'Database', 's3-site-backup' ); ?></strong> <code><?php echo esc_html( DB_NAME ); ?></code></span></label>
							<label><input type="checkbox" name="<?php echo esc_attr( $opt ); ?>[backup_files]" value="1" <?php checked( $s['backup_files'] ); ?>>
								<span><strong><?php esc_html_e( 'Site files', 's3-site-backup' ); ?></strong> <code><?php echo esc_html( untrailingslashit( ABSPATH ) ); ?></code>
								<span class="description"><?php esc_html_e( 'WordPress, themes, plugins and configuration', 's3-site-backup' ); ?></span></span></label>
							<label><input type="checkbox" name="<?php echo esc_attr( $opt ); ?>[backup_media]" value="1" <?php checked( $s['backup_media'] ); ?>>
								<span><strong><?php esc_html_e( 'Media uploads', 's3-site-backup' ); ?></strong> <code><?php echo esc_html( '' !== $uploads['relative'] ? $uploads['relative'] : $uploads['path'] ); ?></code>
								<span class="description">
									<?php
									if ( ! is_dir( $uploads['path'] ) ) {
										esc_html_e( 'This folder does not exist yet.', 's3-site-backup' );
									} elseif ( '' === $uploads['relative'] ) {
										esc_html_e( 'Outside the site folder; added to the archive as its own folder.', 's3-site-backup' );
									} else {
										esc_html_e( 'Read from WordPress settings. Usually the largest part of a backup; switch off if media is backed up elsewhere.', 's3-site-backup' );
									}
									?>
								</span></span></label>
						</fieldset>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="s3b-excludes"><?php esc_html_e( 'Skip', 's3-site-backup' ); ?></label></th>
					<td>
						<textarea id="s3b-excludes" class="large-text code" rows="7" name="<?php echo esc_attr( $opt ); ?>[excludes]" aria-describedby="s3b-excludes-help"><?php echo esc_textarea( $s['excludes'] ); ?></textarea>
						<p class="description" id="s3b-excludes-help"><?php esc_html_e( 'One path per line, relative to the site folder. A bare name such as node_modules matches at any depth; * works as a wildcard.', 's3-site-backup' ); ?></p>
					</td>
				</tr>
			</table>

			<h2><?php esc_html_e( 'Alerts', 's3-site-backup' ); ?></h2>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="s3b-email"><?php esc_html_e( 'Email if a backup fails', 's3-site-backup' ); ?></label></th>
					<td>
						<input type="email" class="regular-text" id="s3b-email" name="<?php echo esc_attr( $opt ); ?>[notify_email]" value="<?php echo esc_attr( $s['notify_email'] ); ?>" aria-describedby="s3b-email-help">
						<p class="description" id="s3b-email-help"><?php esc_html_e( 'Leave empty to send no email.', 's3-site-backup' ); ?></p>
					</td>
				</tr>
			</table>

			<?php submit_button( __( 'Save schedule & contents', 's3-site-backup' ) ); ?>
		</form>

		<section class="s3b-panel s3b-tip">
			<h2><?php esc_html_e( 'Large sites: run from system cron', 's3-site-backup' ); ?></h2>
			<p><?php esc_html_e( 'WP-Cron runs backups inside a web request, where server time limits can stop a long one. On big sites, set the schedule to Off and add a cron job instead:', 's3-site-backup' ); ?></p>
			<pre class="s3b-code"><code>30 3 * * *  cd <?php echo esc_html( untrailingslashit( ABSPATH ) ); ?> &amp;&amp; wp s3-backup run --quiet</code></pre>
		</section>
		<?php
	}

	/* ------------------------------------------------------------------ Backups */

	private static function tab_backups( array $s, bool $configured ): void {
		if ( ! $configured ) {
			self::needs_storage();
			return;
		}
		$prefix  = S3B_Settings::prefix( $s );
		$refresh = isset( $_GET['refresh'] ); // phpcs:ignore WordPress.Security.NonceVerification
		$runs    = $refresh ? false : get_transient( S3B_Backup_Runner::LIST_CACHE );
		$error   = '';

		if ( false === $runs ) {
			try {
				$runs = array();
				foreach ( S3B_Settings::client( $s )->list_objects( $prefix ) as $o ) {
					$rest = substr( $o['key'], strlen( $prefix ) );
					if ( preg_match( '#^(\d{4}-\d{2}-\d{2}_\d{6})/([^/]+)$#', $rest, $m ) ) {
						$runs[ $m[1] ]['files'][ $m[2] ] = $o;
					}
				}
				krsort( $runs, SORT_STRING );
				if ( $runs ) {
					set_transient( S3B_Backup_Runner::LIST_CACHE, $runs, 5 * MINUTE_IN_SECONDS );
				}
			} catch ( Throwable $e ) {
				$runs  = array();
				$x     = S3B_Connect::explain( $e, $s['provider'] );
				$error = $x['message'];
			}
		}
		$fmt   = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );
		$total = 0;
		foreach ( $runs as $run ) {
			$total += array_sum( wp_list_pluck( $run['files'], 'size' ) );
		}
		?>
		<section class="s3b-panel">
			<div class="s3b-panel__head">
				<h2><?php esc_html_e( 'Backups in the bucket', 's3-site-backup' ); ?></h2>
				<a class="button" href="<?php echo esc_url( self::url( 'backups', array( 'refresh' => 1 ) ) ); ?>"><?php esc_html_e( 'Refresh', 's3-site-backup' ); ?></a>
			</div>
			<p class="description">
				<code><?php echo esc_html( 's3://' . $s['bucket'] . '/' . $prefix ); ?></code>
				<?php if ( $runs ) : ?>
					·
					<?php
					/* translators: 1: number of backups, 2: total size */
					echo esc_html( sprintf( _n( '%1$d backup, %2$s', '%1$d backups, %2$s', count( $runs ), 's3-site-backup' ), count( $runs ), size_format( $total, 1 ) ) );
					?>
				<?php endif; ?>
			</p>

			<?php if ( $error ) : ?>
				<div class="notice notice-error inline"><p><?php echo esc_html( $error ); ?></p></div>
			<?php elseif ( ! $runs ) : ?>
				<?php
				$here      = 's3://' . $s['bucket'] . '/' . $prefix;
				$elsewhere = '';
				foreach ( (array) get_option( S3B_Backup_Runner::HISTORY_OPTION, array() ) as $run ) {
					if ( 'success' === $run['status'] && '' !== $run['location'] && 0 !== strpos( $run['location'], $here ) ) {
						$elsewhere = dirname( rtrim( $run['location'], '/' ) ) . '/';
						break;
					}
				}
				?>
				<div class="s3b-empty">
					<?php if ( $elsewhere ) : ?>
						<p>
							<?php esc_html_e( 'This folder has no backups yet. Earlier backups are in another folder, from before the site address or the Folder in bucket setting changed:', 's3-site-backup' ); ?>
							<code><?php echo esc_html( $elsewhere ); ?></code>
						</p>
					<?php else : ?>
						<p><?php esc_html_e( 'No backups in the bucket yet. They appear here after the first run, with download links.', 's3-site-backup' ); ?></p>
					<?php endif; ?>
					<p><a class="button" href="<?php echo esc_url( self::url( 'overview' ) ); ?>"><?php esc_html_e( 'Go to Overview to back up now', 's3-site-backup' ); ?></a></p>
				</div>
			<?php else : ?>
				<?php $client = S3B_Settings::client( $s ); ?>
				<table class="widefat striped s3b-table">
					<thead><tr>
						<th scope="col"><?php esc_html_e( 'Backup', 's3-site-backup' ); ?></th>
						<th scope="col"><?php esc_html_e( 'State', 's3-site-backup' ); ?></th>
						<th scope="col" class="num"><?php esc_html_e( 'Size', 's3-site-backup' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Download', 's3-site-backup' ); ?></th>
					</tr></thead>
					<tbody>
					<?php foreach ( $runs as $stamp => $run ) : ?>
						<?php
						$when     = DateTimeImmutable::createFromFormat( 'Y-m-d_His', $stamp, new DateTimeZone( 'UTC' ) );
						$complete = isset( $run['files']['manifest.json'] );
						?>
						<tr>
							<td class="s3b-nowrap"><?php echo esc_html( $when ? wp_date( $fmt, $when->getTimestamp() ) : $stamp ); ?></td>
							<td><?php self::badge( $complete ? 'success' : 'failed', $complete ? __( 'Complete', 's3-site-backup' ) : __( 'Incomplete', 's3-site-backup' ) ); ?></td>
							<td class="num"><?php echo esc_html( size_format( array_sum( wp_list_pluck( $run['files'], 'size' ) ), 1 ) ); ?></td>
							<td class="s3b-downloads">
								<?php foreach ( $run['files'] as $name => $o ) : ?>
									<?php
									if ( 'manifest.json' === $name ) {
										continue;
									}
									?>
									<a href="<?php echo esc_url( $client->presigned_url( $o['key'] ) ); ?>" download><span class="dashicons dashicons-download" aria-hidden="true"></span><?php echo esc_html( $name ); ?></a>
									<span class="s3b-size"><?php echo esc_html( size_format( $o['size'], 1 ) ); ?></span>
								<?php endforeach; ?>
							</td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
				<p class="description"><?php esc_html_e( 'Download links are signed and work for one hour.', 's3-site-backup' ); ?></p>
			<?php endif; ?>
		</section>

		<section class="s3b-panel">
			<h2><?php esc_html_e( 'Restoring a backup', 's3-site-backup' ); ?></h2>
			<ol class="s3b-steps">
				<li><?php esc_html_e( 'Download database.sql.gz and files.tar.gz (or files.zip) from the same backup.', 's3-site-backup' ); ?></li>
				<li><?php esc_html_e( 'Files:', 's3-site-backup' ); ?> <code>tar -xzf files.tar.gz -C /path/to/site</code></li>
				<li><?php esc_html_e( 'Database:', 's3-site-backup' ); ?> <code>gunzip -c database.sql.gz | mysql -u USER -p DBNAME</code></li>
			</ol>
		</section>
		<?php
	}

	/* ------------------------------------------------------------------ Log */

	private static function tab_log( array $history ): void {
		$log = (array) get_option( S3B_Backup_Runner::LOG_OPTION, array() );
		?>
		<section class="s3b-panel">
			<h2><?php esc_html_e( 'Runs', 's3-site-backup' ); ?></h2>
			<?php if ( $history ) : ?>
				<?php self::runs_table( $history, true ); ?>
			<?php else : ?>
				<p class="description"><?php esc_html_e( 'No runs yet. Every backup, scheduled, manual or from WP-CLI, is listed here.', 's3-site-backup' ); ?></p>
			<?php endif; ?>
		</section>
		<?php if ( $log ) : ?>
			<section class="s3b-panel">
				<h2><?php esc_html_e( 'Log of the last run', 's3-site-backup' ); ?></h2>
				<pre class="s3b-log" tabindex="0"><?php echo esc_html( implode( "\n", $log ) ); ?></pre>
			</section>
		<?php endif; ?>
		<?php
	}

	private static function runs_table( array $runs, bool $details ): void {
		$fmt = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );
		?>
		<table class="widefat striped s3b-table">
			<thead><tr>
				<th scope="col"><?php esc_html_e( 'Started', 's3-site-backup' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Result', 's3-site-backup' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Trigger', 's3-site-backup' ); ?></th>
				<th scope="col" class="num"><?php esc_html_e( 'Duration', 's3-site-backup' ); ?></th>
				<th scope="col" class="num"><?php esc_html_e( 'Size', 's3-site-backup' ); ?></th>
				<?php if ( $details ) : ?>
					<th scope="col"><?php esc_html_e( 'Details', 's3-site-backup' ); ?></th>
				<?php endif; ?>
			</tr></thead>
			<tbody>
			<?php foreach ( $runs as $run ) : ?>
				<?php $size = array_sum( wp_list_pluck( $run['files'], 'size' ) ); ?>
				<tr>
					<td class="s3b-nowrap"><?php echo esc_html( wp_date( $fmt, (int) $run['started'] ) ); ?></td>
					<td><?php self::badge( $run['status'] ); ?></td>
					<td class="s3b-nowrap"><?php echo esc_html( self::trigger_label( $run['trigger'] ) ); ?></td>
					<td class="num"><?php echo esc_html( self::duration( (int) $run['finished'] - (int) $run['started'] ) ); ?></td>
					<td class="num"><?php echo esc_html( $size ? size_format( $size, 1 ) : '—' ); ?></td>
					<?php if ( $details ) : ?>
						<td class="s3b-details"><?php echo esc_html( $run['error'] ? ( $run['hint'] ?? $run['error'] ) : $run['location'] ); ?></td>
					<?php endif; ?>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}

	/* ------------------------------------------------------------------ helpers */

	private static function needs_storage(): void {
		?>
		<section class="s3b-panel s3b-empty">
			<h2><?php esc_html_e( 'Connect storage first', 's3-site-backup' ); ?></h2>
			<p><?php esc_html_e( 'Backups are listed here once storage is connected.', 's3-site-backup' ); ?></p>
			<p><a class="button button-primary" href="<?php echo esc_url( self::url( 'storage' ) ); ?>"><?php esc_html_e( 'Connect storage', 's3-site-backup' ); ?></a></p>
		</section>
		<?php
	}

	private static function provider_label( string $p ): string {
		$labels = array(
			'r2'    => __( 'Cloudflare R2', 's3-site-backup' ),
			'aws'   => __( 'Amazon S3', 's3-site-backup' ),
			'other' => __( 'Other S3-compatible', 's3-site-backup' ),
		);
		return $labels[ $p ] ?? $p;
	}

	private static function schedule_label( string $schedule ): string {
		$labels = array(
			'off'        => __( 'Manually only', 's3-site-backup' ),
			'twicedaily' => __( 'Twice a day', 's3-site-backup' ),
			'daily'      => __( 'Every day', 's3-site-backup' ),
			'weekly'     => __( 'Every week', 's3-site-backup' ),
		);
		return $labels[ $schedule ] ?? $schedule;
	}

	private static function schedule_sentence( array $s ): string {
		if ( 'off' === $s['schedule'] ) {
			return __( 'Manual backups only', 's3-site-backup' );
		}
		$keep = (int) $s['retention'];
		return sprintf(
			/* translators: 1: frequency, 2: time, 3: retention sentence */
			__( '%1$s at %2$s, %3$s', 's3-site-backup' ),
			self::schedule_label( $s['schedule'] ),
			$s['time'],
			$keep
				/* translators: %d: number of backups */
				? sprintf( _n( 'keep newest %d', 'keep newest %d', $keep, 's3-site-backup' ), $keep )
				: __( 'keep all', 's3-site-backup' )
		);
	}

	private static function contents_sentence( array $s ): string {
		$parts = array();
		if ( $s['backup_db'] ) {
			$parts[] = __( 'Database', 's3-site-backup' );
		}
		if ( $s['backup_files'] ) {
			$parts[] = __( 'site files', 's3-site-backup' );
		}
		if ( $s['backup_media'] ) {
			$parts[] = __( 'media uploads', 's3-site-backup' );
		}
		return $parts ? ucfirst( implode( ', ', $parts ) ) : __( 'Nothing selected', 's3-site-backup' );
	}

	private static function storage_class_label( string $class ): string {
		$labels = array(
			''                    => __( 'Standard', 's3-site-backup' ),
			'STANDARD_IA'         => __( 'Infrequent Access', 's3-site-backup' ),
			'ONEZONE_IA'          => __( 'One Zone-Infrequent Access', 's3-site-backup' ),
			'INTELLIGENT_TIERING' => __( 'Intelligent-Tiering', 's3-site-backup' ),
			'GLACIER_IR'          => __( 'Glacier Instant Retrieval', 's3-site-backup' ),
		);
		return $labels[ $class ] ?? $class;
	}

	private static function trigger_label( string $trigger ): string {
		$labels = array(
			'scheduled' => __( 'Scheduled', 's3-site-backup' ),
			'manual'    => __( 'Manual', 's3-site-backup' ),
			'cli'       => __( 'WP-CLI', 's3-site-backup' ),
		);
		return $labels[ $trigger ] ?? $trigger;
	}

	private static function badge( string $status, string $label = '' ): void {
		$labels = array(
			'success' => __( 'Success', 's3-site-backup' ),
			'failed'  => __( 'Failed', 's3-site-backup' ),
			'skipped' => __( 'Skipped', 's3-site-backup' ),
			'running' => __( 'Running', 's3-site-backup' ),
		);
		printf( '<span class="s3b-badge s3b-badge--%s">%s</span>', esc_attr( $status ), esc_html( $label ?: ( $labels[ $status ] ?? $status ) ) );
	}

	private static function duration( int $secs ): string {
		$secs = max( 0, $secs );
		if ( $secs < 60 ) {
			/* translators: %d: seconds */
			return sprintf( __( '%d s', 's3-site-backup' ), $secs );
		}
		/* translators: 1: minutes, 2: seconds */
		return sprintf( __( '%1$d min %2$02d s', 's3-site-backup' ), intdiv( $secs, 60 ), $secs % 60 );
	}
}
