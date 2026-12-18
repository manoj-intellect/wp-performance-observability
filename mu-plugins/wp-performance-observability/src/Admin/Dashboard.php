<?php
/**
 * Admin dashboard: Tools > Performance Observability.
 *
 * Loads only in wp-admin for users with the configured capability. Assets
 * load only on its own screen. Every state change goes through admin-post.php
 * with a nonce and a capability check. Reports are generated on demand, never
 * on page load.
 *
 * @package WPO
 */

namespace WPO\Admin;

use WPO\Core\Manager;
use WPO\Core\Plugin;
use WPO\Reporting\ReportBuilder;
use WPO\Reporting\Renderers\Renderer;

/**
 * Dashboard.
 */
final class Dashboard {

	const SLUG = 'wpo-performance';

	/** @var Plugin */
	private $plugin;

	/** @var Manager */
	private $m;

	/** @var string */
	private $hook = '';

	/**
	 * Constructor.
	 *
	 * @param Plugin $plugin Plugin.
	 */
	public function __construct( Plugin $plugin ) {
		$this->plugin = $plugin;
		$this->m      = new Manager( $plugin );
	}

	/**
	 * Register hooks.
	 *
	 * @param Plugin $plugin Plugin.
	 */
	public static function register( Plugin $plugin ): void {
		$d = new self( $plugin );
		add_action( 'admin_menu', array( $d, 'menu' ) );
		foreach ( array( 'enable', 'disable', 'emergency', 'report', 'export', 'maintain' ) as $a ) {
			add_action( 'admin_post_wpo_' . $a, array( $d, 'handle_' . $a ) );
		}
	}

	/**
	 * Capability.
	 */
	private function cap(): string {
		return (string) $this->plugin->config->get( 'admin.capability', 'manage_options' );
	}

	/**
	 * Menu.
	 */
	public function menu(): void {
		$this->hook = (string) add_management_page( 'Performance Observability', 'Performance Observability', $this->cap(), self::SLUG, array( $this, 'page' ) );
		if ( '' !== $this->hook ) {
			add_action( 'admin_print_styles-' . $this->hook, array( $this, 'styles' ) );
		}
	}

	/**
	 * Styles (only on our screen).
	 */
	public function styles(): void {
		$file = WPO_DIR . '/assets/css/admin.css';
		if ( is_readable( $file ) ) {
			wp_enqueue_style( 'wpo-admin', plugins_url( 'assets/css/admin.css', WPO_DIR . '/bootstrap.php' ), array(), WPO_VERSION );
		}
	}

	/**
	 * Guard an admin-post action.
	 *
	 * @param string $action Action.
	 */
	private function guard( string $action ): void {
		if ( ! current_user_can( $this->cap() ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'wp-performance-observability' ), 403 );
		}
		check_admin_referer( 'wpo_' . $action );
	}

	/**
	 * Redirect back with a notice.
	 *
	 * @param string $msg Message.
	 * @param bool   $ok Success.
	 * @param string $tab Tab.
	 */
	private function back( string $msg, bool $ok, string $tab = 'overview' ): void {
		set_transient( 'wpo_notice_' . get_current_user_id(), array( 'm' => $msg, 'ok' => $ok ), 60 );
		wp_safe_redirect( add_query_arg( array( 'page' => self::SLUG, 'tab' => $tab ), admin_url( 'tools.php' ) ) );
		exit;
	}

	/**
	 * POST value.
	 *
	 * @param string $k Key.
	 */
	private static function post( string $k ): string {
		return isset( $_POST[ $k ] ) ? sanitize_text_field( wp_unslash( $_POST[ $k ] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
	}

	/**
	 * Enable.
	 */
	public function handle_enable(): void {
		$this->guard( 'enable' );
		$r = $this->m->enable(
			(float) self::post( 'hours' ),
			array(
				'sample'          => self::post( 'sample' ),
				'rum_sample'      => self::post( 'rum_sample' ),
				'no_rum'          => '1' === self::post( 'no_rum' ),
				'label'           => self::post( 'label' ),
				'by'              => 'admin:' . get_current_user_id(),
				'clear_emergency' => '1' === self::post( 'clear_emergency' ),
			)
		);
		$this->back( $r['message'], $r['ok'] );
	}

	/**
	 * Disable.
	 */
	public function handle_disable(): void {
		$this->guard( 'disable' );
		$r = $this->m->disable( false, 'admin:' . get_current_user_id() );
		$this->back( $r['message'], true );
	}

	/**
	 * Emergency stop.
	 */
	public function handle_emergency(): void {
		$this->guard( 'emergency' );
		$r = $this->m->disable( true, 'admin:' . get_current_user_id() );
		$this->back( $r['message'], true );
	}

	/**
	 * Maintenance now.
	 */
	public function handle_maintain(): void {
		$this->guard( 'maintain' );
		$r = $this->m->storage()->maintain( false );
		$this->back( $r['locked'] ? 'Maintenance is already running.' : sprintf( 'Maintenance done: %d file(s) deleted, %d retained.', count( $r['deleted'] ), $r['files'] ), ! $r['locked'], 'logs' );
	}

	/**
	 * Report options from the form.
	 */
	private function form_opts(): array {
		$cfg   = $this->plugin->config;
		$hours = max( 1, min( 24 * 31, (int) self::post( 'hours' ) ) );
		$f     = array();
		foreach ( array( 'type', 'page', 'device', 'device_tier', 'endpoint', 'integration', 'cache_status' ) as $k ) {
			$v = self::post( 'f_' . $k );
			if ( '' !== $v ) {
				$f[ $k ] = $v;
			}
		}
		if ( '1' === self::post( 'f_slow_only' ) ) {
			$f['slow_only'] = true;
		}
		$sections = array_values( array_intersect( array_keys( ReportBuilder::types() ), array_map( 'sanitize_key', (array) wp_unslash( $_POST['sections'] ?? array() ) ) ) ); // phpcs:ignore
		return array(
			'from'        => time() - $hours * 3600,
			'to'          => time(),
			'filters'     => $f,
			'sections'    => $sections,
			'max_records' => (int) $cfg->get( 'reporting.dashboard_max_records', 300000 ),
		);
	}

	/**
	 * Generate a report and save it (HTML) for viewing.
	 */
	public function handle_report(): void {
		$this->guard( 'report' );
		@set_time_limit( 120 ); // phpcs:ignore
		$report = $this->m->report( $this->form_opts() );
		$html   = Renderer::html( $report, true );
		$path   = $this->m->save_report( $html, 'html', 'dashboard-latest' );
		$this->back( null === $path ? 'Report could not be saved (log directory not writable).' : 'Report generated.', null !== $path, 'report' );
	}

	/**
	 * Download an export.
	 */
	public function handle_export(): void {
		$this->guard( 'export' );
		$format = self::post( 'format' );
		if ( ! in_array( $format, array( 'csv', 'json', 'markdown', 'html' ), true ) ) {
			$format = 'json';
		}
		@set_time_limit( 120 ); // phpcs:ignore
		$report = $this->m->report( $this->form_opts() );
		$body   = Renderer::render( $report, $format );
		$ext    = 'markdown' === $format ? 'md' : $format;
		$types  = array( 'csv' => 'text/csv', 'json' => 'application/json', 'md' => 'text/markdown', 'html' => 'text/html' );
		nocache_headers();
		header( 'Content-Type: ' . $types[ $ext ] . '; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="wpo-report-' . gmdate( 'Ymd-His' ) . '.' . $ext . '"' );
		header( 'X-Content-Type-Options: nosniff' );
		echo $body; // phpcs:ignore WordPress.Security.EscapeOutput -- download body; HTML renderer escapes every value.
		exit;
	}

	/**
	 * Hidden nonce + action fields.
	 *
	 * @param string $action Action.
	 */
	private function fields( string $action ): void {
		echo '<input type="hidden" name="action" value="wpo_' . esc_attr( $action ) . '">';
		wp_nonce_field( 'wpo_' . $action );
	}

	/**
	 * Page.
	 */
	public function page(): void {
		if ( ! current_user_can( $this->cap() ) ) {
			return;
		}
		$tab  = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'overview'; // phpcs:ignore WordPress.Security.NonceVerification
		$tabs = array( 'overview' => 'Overview', 'report' => 'Report', 'doctor' => 'Environment check', 'logs' => 'Logs' );
		if ( ! isset( $tabs[ $tab ] ) ) {
			$tab = 'overview';
		}
		$post = admin_url( 'admin-post.php' );
		echo '<div class="wrap wpo-admin"><h1>Performance Observability</h1>';
		$n = get_transient( 'wpo_notice_' . get_current_user_id() );
		if ( is_array( $n ) ) {
			delete_transient( 'wpo_notice_' . get_current_user_id() );
			echo '<div class="notice notice-' . ( $n['ok'] ? 'success' : 'error' ) . ' is-dismissible"><p>' . esc_html( (string) $n['m'] ) . '</p></div>';
		}
		echo '<nav class="nav-tab-wrapper">';
		foreach ( $tabs as $id => $label ) {
			$url = add_query_arg( array( 'page' => self::SLUG, 'tab' => $id ), admin_url( 'tools.php' ) );
			echo '<a class="nav-tab' . ( $id === $tab ? ' nav-tab-active' : '' ) . '" href="' . esc_url( $url ) . '">' . esc_html( $label ) . '</a>';
		}
		echo '</nav>';
		$m = 'tab_' . $tab;
		$this->$m( $post );
		echo '</div>';
	}

	/**
	 * Overview tab.
	 *
	 * @param string $post admin-post URL.
	 */
	private function tab_overview( string $post ): void {
		$s = $this->m->status();
		echo '<div class="wpo-cards">';
		$this->card( 'Monitoring', $s['active'] ? 'Active' : 'Inactive', $s['active'] ? 'Until ' . $s['expires_at'] . ' (' . $s['remaining_hours'] . ' h left)' : 'Reason: ' . $s['reason'], $s['active'] ? 'ok' : 'idle' );
		$this->card( 'Log storage', Manager::size( $s['log_bytes'] ), $s['log_files'] . ' files. ' . ( $s['log_dir_ok'] ? 'Directory OK' : 'Directory problem: ' . $s['log_dir_problem'] ), $s['log_dir_ok'] && ! $s['over_quota'] && ! $s['low_disk'] ? 'ok' : 'warn' );
		$this->card( 'Browser RUM', $s['rum_enabled'] ? ( 100 * $s['rum_rate'] ) . '%' : 'Off', 'Share of page views that send one beacon', 'idle' );
		$this->card( 'Frontend sample', ( 100 * (float) ( $s['rates']['frontend'] ?? 0 ) ) . '%', 'wc-ajax ' . ( 100 * (float) ( $s['rates']['wc_ajax'] ?? 0 ) ) . '%, REST ' . ( 100 * (float) ( $s['rates']['rest'] ?? 0 ) ) . '%', 'idle' );
		echo '</div>';
		if ( $s['emergency'] ) {
			echo '<div class="notice notice-warning inline"><p>The emergency stop flag is present. Monitoring cannot run until it is cleared.</p></div>';
		}
		if ( $s['suspended'] ) {
			echo '<div class="notice notice-warning inline"><p>Automatically suspended collectors (over budget or failed): ' . esc_html( implode( ', ', $s['suspended'] ) ) . '. Clear with <code>wp wpo collectors reset</code>.</p></div>';
		}

		echo '<h2>Monitoring window</h2>';
		if ( $s['active'] ) {
			echo '<form method="post" action="' . esc_url( $post ) . '" class="wpo-inline">';
			$this->fields( 'disable' );
			submit_button( 'Stop monitoring now', 'secondary', 'submit', false );
			echo '</form> ';
		} else {
			$max = (float) $this->plugin->config->get( 'monitoring.max_hours', 168 );
			echo '<form method="post" action="' . esc_url( $post ) . '"><table class="form-table" role="presentation">';
			$this->fields( 'enable' );
			echo '<tr><th scope="row"><label for="wpo-hours">Duration (hours)</label></th><td><input id="wpo-hours" name="hours" type="number" min="1" max="' . esc_attr( (string) $max ) . '" step="1" value="48" class="small-text"> <p class="description">Monitoring stops automatically at the end of the window (maximum ' . esc_html( (string) $max ) . ' hours).</p></td></tr>';
			echo '<tr><th scope="row"><label for="wpo-sample">Server sample rate</label></th><td><input id="wpo-sample" name="sample" type="number" min="0" max="1" step="0.01" placeholder="config" class="small-text"> <p class="description">0 to 1, applied to every request class except login. Leave empty for the configured per-class rates.</p></td></tr>';
			echo '<tr><th scope="row"><label for="wpo-rum">Browser sample rate</label></th><td><input id="wpo-rum" name="rum_sample" type="number" min="0" max="1" step="0.01" placeholder="config" class="small-text"> <label><input type="checkbox" name="no_rum" value="1"> Disable browser monitoring</label></td></tr>';
			echo '<tr><th scope="row"><label for="wpo-label">Label</label></th><td><input id="wpo-label" name="label" type="text" maxlength="64" class="regular-text" placeholder="e.g. before-cache-change"></td></tr>';
			if ( $s['emergency'] ) {
				echo '<tr><th scope="row">Emergency flag</th><td><label><input type="checkbox" name="clear_emergency" value="1"> Remove the emergency stop flag</label></td></tr>';
			}
			echo '</table>';
			submit_button( 'Start monitoring window' );
			echo '</form>';
		}
		echo '<h2>Emergency stop</h2><p>Stops monitoring and writes a flag file that blocks it until cleared. If wp-admin is unavailable, define <code>WPO_DISABLE</code> as true in wp-config.php or remove the must-use plugin files.</p>';
		echo '<form method="post" action="' . esc_url( $post ) . '">';
		$this->fields( 'emergency' );
		submit_button( 'Emergency stop', 'delete', 'submit', false );
		echo '</form>';
		echo '<p class="description">Log directory: <code>' . esc_html( $s['log_dir'] ) . '</code>. Version ' . esc_html( $s['version'] ) . '.</p>';
	}

	/**
	 * Card.
	 *
	 * @param string $t Title.
	 * @param string $v Value.
	 * @param string $d Detail.
	 * @param string $k Kind.
	 */
	private function card( string $t, string $v, string $d, string $k ): void {
		echo '<div class="wpo-card wpo-' . esc_attr( $k ) . '"><div class="wpo-card-t">' . esc_html( $t ) . '</div><div class="wpo-card-v">' . esc_html( $v ) . '</div><div class="wpo-card-d">' . esc_html( $d ) . '</div></div>';
	}

	/**
	 * Report tab.
	 *
	 * @param string $post admin-post URL.
	 */
	private function tab_report( string $post ): void {
		$filters = array(
			'type'         => array( '' => 'All request types', 'frontend' => 'Frontend', 'ajax' => 'AJAX (incl. wc-ajax)', 'wc-ajax' => 'wc-ajax only', 'rest' => 'REST', 'admin' => 'Admin', 'cron' => 'Cron / Action Scheduler' ),
			'device'       => array( '' => 'All devices', 'mobile' => 'Mobile', 'tablet' => 'Tablet', 'desktop' => 'Desktop' ),
			'device_tier'  => array( '' => 'All tiers', 'low' => 'Low', 'medium' => 'Medium', 'high' => 'High', 'unknown' => 'Unknown' ),
			'cache_status' => array( '' => 'Any cache status', 'direct' => 'Direct (PHP)', 'cached_response' => 'Cached response', 'uncorrelated' => 'Uncorrelated' ),
		);
		foreach ( array( 'report' => 'Generate report', 'export' => 'Download' ) as $action => $label ) {
			echo '<form method="post" action="' . esc_url( $post ) . '" class="wpo-report-form">';
			$this->fields( $action );
			echo '<label>Last <input name="hours" type="number" min="1" max="744" value="24" class="small-text"> hours</label> ';
			foreach ( $filters as $k => $opts ) {
				echo '<select name="f_' . esc_attr( $k ) . '" aria-label="' . esc_attr( $k ) . '">';
				foreach ( $opts as $v => $l ) {
					echo '<option value="' . esc_attr( $v ) . '">' . esc_html( $l ) . '</option>';
				}
				echo '</select> ';
			}
			echo '<input name="f_page" type="text" placeholder="page type" class="regular-text wpo-small" aria-label="page type"> ';
			echo '<input name="f_endpoint" type="text" placeholder="endpoint" class="regular-text wpo-small" aria-label="endpoint"> ';
			echo '<label><input type="checkbox" name="f_slow_only" value="1"> slow only</label> ';
			if ( 'export' === $action ) {
				echo '<select name="format" aria-label="format"><option value="html">HTML</option><option value="markdown">Markdown</option><option value="csv">CSV</option><option value="json">JSON</option></select> ';
			}
			submit_button( $label, 'export' === $action ? 'secondary' : 'primary', 'submit', false );
			echo '</form>';
		}
		echo '<p class="description">Reports are built from the log files on request and may take a few seconds for large windows. Percentiles with fewer than the minimum samples are flagged as low confidence.</p>';
		$file = $this->m->storage()->dir() . '/reports/dashboard-latest.html';
		if ( is_readable( $file ) ) {
			echo '<p class="description">Last generated: ' . esc_html( gmdate( 'Y-m-d H:i', (int) filemtime( $file ) ) ) . ' UTC.</p>';
			echo '<div class="wpo-report">';
			// The file is written by Renderer::html(), which escapes every value; it lives outside the web root.
			echo file_get_contents( $file ); // phpcs:ignore
			echo '</div>';
		}
	}

	/**
	 * Doctor tab.
	 *
	 * @param string $post admin-post URL.
	 */
	private function tab_doctor( string $post ): void {
		echo '<table class="widefat striped wpo-table"><thead><tr><th>Check</th><th>Status</th><th>Detail</th></tr></thead><tbody>';
		foreach ( $this->m->doctor() as $r ) {
			echo '<tr><td>' . esc_html( $r['check'] ) . '</td><td><span class="wpo-badge wpo-' . esc_attr( $r['status'] ) . '">' . esc_html( $r['status'] ) . '</span></td><td>' . esc_html( $r['detail'] ) . '</td></tr>';
		}
		echo '</tbody></table>';
	}

	/**
	 * Logs tab.
	 *
	 * @param string $post admin-post URL.
	 */
	private function tab_logs( string $post ): void {
		$rows = $this->m->logs();
		echo '<p>' . count( $rows ) . ' file(s), ' . esc_html( Manager::size( (int) array_sum( array_column( $rows, 'bytes' ) ) ) ) . '. Retention ' . esc_html( (string) $this->plugin->config->get( 'storage.retention_days' ) ) . ' days. Log files are not downloadable from the browser; use WP-CLI or SFTP.</p>';
		echo '<form method="post" action="' . esc_url( $post ) . '">';
		$this->fields( 'maintain' );
		submit_button( 'Run retention and quota check now', 'secondary', 'submit', false );
		echo '</form>';
		echo '<table class="widefat striped wpo-table"><thead><tr><th>Stream</th><th>File</th><th>Size</th><th>Date</th></tr></thead><tbody>';
		foreach ( array_slice( $rows, 0, 500 ) as $r ) {
			echo '<tr><td>' . esc_html( $r['stream'] ) . '</td><td>' . esc_html( $r['file'] ) . '</td><td>' . esc_html( $r['size'] ) . '</td><td>' . esc_html( $r['date'] ) . '</td></tr>';
		}
		echo '</tbody></table>';
	}
}
