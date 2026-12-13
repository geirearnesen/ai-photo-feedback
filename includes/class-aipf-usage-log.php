<?php
/**
 * Optional usage log: one line per review request, with time, user ID, username, mode and result.
 *
 * Files are written to wp-content/uploads/aipf-logs/ (or the AIPF_LOG_DIR constant), one per
 * month. Uploads is web-accessible, so the folder gets .htaccess/index.php and the file names
 * carry a secret hash that can't be guessed. Nginx ignores .htaccess, which is why the hash matters.
 *
 * Retention: a daily WP-Cron job (and every settings save) deletes monthly files older than
 * the log_retention_months setting. It runs even when logging is switched off, so old files
 * still expire.
 */

defined( 'ABSPATH' ) || exit;

final class AIPF_Usage_Log {

	public const CRON_HOOK = 'aipf_purge_logs';

	public static function init(): void {
		add_action( self::CRON_HOOK, array( self::class, 'purge' ) );
		add_action( 'update_option_' . AIPF_Settings::OPTION, array( self::class, 'purge' ) );
		add_action(
			'init',
			static function () {
				if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
					wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CRON_HOOK );
				}
			}
		);
	}

	/** Called on plugin deactivation and uninstall. */
	public static function unschedule(): void {
		wp_clear_scheduled_hook( self::CRON_HOOK );
	}

	/**
	 * Deletes monthly files older than the retention setting (0 = keep forever).
	 * With 12 months, in December 2026 the files from December 2025 onwards are kept.
	 * Only files with this site's hash suffix are touched, so a shared AIPF_LOG_DIR is safe.
	 */
	public static function purge(): void {
		$months = (int) AIPF_Settings::get()['log_retention_months'];
		if ( $months <= 0 ) {
			return;
		}
		// Month arithmetic on plain numbers, so time zones can't shift the cut-off by a month.
		$index  = (int) wp_date( 'Y' ) * 12 + (int) wp_date( 'n' ) - 1 - $months;
		$oldest = sprintf( '%04d-%02d', intdiv( $index, 12 ), $index % 12 + 1 );

		foreach ( (array) glob( self::dir() . '/usage-*-' . self::suffix() . '.log' ) as $file ) {
			if ( preg_match( '/usage-(\d{4}-\d{2})-/', basename( $file ), $m ) && $m[1] < $oldest ) {
				wp_delete_file( $file );
			}
		}
	}

	/**
	 * Appends one line. Never throws: a logging problem must not break a review.
	 *
	 * @param string $result 'ok' or 'error'.
	 */
	public static function record( WP_User $user, string $mode, string $result ): void {
		if ( empty( AIPF_Settings::get()['log_usage'] ) ) {
			return;
		}

		$file = self::file();
		if ( ! $file ) {
			return;
		}

		$line = implode(
			"\t",
			array(
				wp_date( 'Y-m-d H:i:s' ),
				$user->ID,
				self::clean( $user->user_login ),
				self::clean( $mode ),
				self::clean( $result ),
			)
		) . "\n";

		// phpcs:ignore WordPress.WP.AlternativeFunctions
		if ( false === @file_put_contents( $file, $line, FILE_APPEND | LOCK_EX ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors
			error_log( 'AI Photo Feedback: could not write the usage log to ' . $file ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
		}
	}

	/** Folder the logs go in. */
	public static function dir(): string {
		if ( defined( 'AIPF_LOG_DIR' ) && '' !== (string) AIPF_LOG_DIR ) {
			return untrailingslashit( (string) AIPF_LOG_DIR );
		}
		return wp_upload_dir( null, false )['basedir'] . '/aipf-logs';
	}

	/** Log file for a month (default: this month), e.g. usage-2026-12-1a2b3c4d5e6f.log. */
	public static function path( ?string $month = null ): string {
		$month = $month ?? wp_date( 'Y-m' );
		return self::dir() . '/usage-' . $month . '-' . self::suffix() . '.log';
	}

	private static function suffix(): string {
		return substr( wp_hash( 'aipf-usage-log' ), 0, 12 );
	}

	/**
	 * Last lines of this month's log, newest first.
	 *
	 * @return list<string>
	 */
	public static function tail( int $count ): array {
		$file = self::path();
		if ( ! is_readable( $file ) ) {
			return array();
		}
		$lines = file( $file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES );
		return $lines ? array_reverse( array_slice( $lines, -$count ) ) : array();
	}

	/** Creates the folder with its protection files on first use. Returns the path, or '' on failure. */
	private static function file(): string {
		$dir = self::dir();
		if ( ! is_dir( $dir ) && ! wp_mkdir_p( $dir ) ) {
			error_log( 'AI Photo Feedback: could not create the log folder ' . $dir ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
			return '';
		}
		// phpcs:disable WordPress.WP.AlternativeFunctions
		if ( ! file_exists( $dir . '/.htaccess' ) ) {
			@file_put_contents( $dir . '/.htaccess', "<IfModule mod_authz_core.c>\n\tRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n\tDeny from all\n</IfModule>\n" ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		}
		if ( ! file_exists( $dir . '/index.php' ) ) {
			@file_put_contents( $dir . '/index.php', "<?php\n// Silence is golden.\n" ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		}
		// phpcs:enable
		return self::path();
	}

	/** Keeps each field on one line and free of tabs. */
	private static function clean( string $value ): string {
		return preg_replace( '/[\x00-\x1F\x7F]+/', ' ', $value );
	}
}
