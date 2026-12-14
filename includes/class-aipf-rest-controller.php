<?php
/**
 * REST endpoint the shortcode form posts to: POST /wp-json/aipf/v1/feedback
 */

defined( 'ABSPATH' ) || exit;

final class AIPF_Rest_Controller {

	public const NAMESPACE = 'aipf/v1';
	private const USAGE_META = 'aipf_usage';
	public const TOTAL_META  = 'aipf_usage_total';
	private const MAX_PROMPT_CHARS = 2000;

	public static function init(): void {
		add_action( 'rest_api_init', array( self::class, 'register_routes' ) );
	}

	public static function register_routes(): void {
		register_rest_route(
			self::NAMESPACE,
			'/feedback',
			array(
				'methods'             => 'POST',
				'callback'            => array( self::class, 'handle' ),
				'permission_callback' => array( self::class, 'can_use' ),
			)
		);
	}

	/**
	 * Cookie auth only counts as logged in when the request carries a valid wp_rest nonce
	 * (X-WP-Nonce), so this also protects against CSRF.
	 */
	public static function can_use() {
		if ( ! is_user_logged_in() ) {
			return new WP_Error( 'aipf_not_logged_in', __( 'Please log in to get feedback on your photos.', 'ai-photo-feedback' ), array( 'status' => 401 ) );
		}
		if ( ! AIPF_Settings::user_allowed() ) {
			return new WP_Error( 'aipf_forbidden', __( 'Your account does not have access to photo feedback.', 'ai-photo-feedback' ), array( 'status' => 403 ) );
		}
		return true;
	}

	public static function handle( WP_REST_Request $request ) {
		$settings = AIPF_Settings::get();
		$user_id  = get_current_user_id();

		if ( ! AIPF_Settings::is_configured() ) {
			return self::error( 'aipf_not_configured', __( 'Photo feedback is not set up yet. Please contact the site administrator.', 'ai-photo-feedback' ), 503 );
		}

		$remaining = self::remaining( $user_id, (int) $settings['daily_limit'] );
		if ( 0 === $remaining ) {
			return self::error( 'aipf_limit', __( 'You have reached today\'s limit. Please come back tomorrow.', 'ai-photo-feedback' ), 429 );
		}

		$image = self::validate_upload( $request->get_file_params()['image'] ?? null, (int) $settings['max_upload_mb'] );
		if ( is_wp_error( $image ) ) {
			return $image;
		}

		$prompt = trim( sanitize_textarea_field( (string) $request->get_param( 'prompt' ) ) );
		$prompt = mb_substr( $prompt, 0, self::MAX_PROMPT_CHARS );
		if ( '' === $prompt ) {
			$prompt = trim( $settings['default_prompt'] ) ?: __( 'Please give me feedback on this photo.', 'ai-photo-feedback' );
		}

		// One request at a time per user, so double-clicks don't bill twice.
		$lock = 'aipf_busy_' . $user_id;
		if ( get_transient( $lock ) ) {
			return self::error( 'aipf_busy', __( 'Your previous photo is still being reviewed. Please wait.', 'ai-photo-feedback' ), 429 );
		}
		set_transient( $lock, 1, 5 * MINUTE_IN_SECONDS );

		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 300 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		}

		$mode = 'scorecard' === $request->get_param( 'mode' ) ? 'scorecard' : 'feedback';
		$tone = (string) $request->get_param( 'tone' );
		$tone = isset( AIPF_Feedback_Service::TONES[ $tone ] ) ? $tone : 'gentle';
		$kind = 'scorecard' === $mode ? $mode : $mode . '-' . $tone; // For the usage log.

		try {
			if ( 'scorecard' === $mode ) {
				$result = array( 'scorecard' => AIPF_Feedback_Service::get_scorecard( $image['bytes'], $image['mime'], $prompt ) );
			} else {
				$result = AIPF_Feedback_Service::get_feedback( $image['bytes'], $image['mime'], $prompt, $tone ) + array( 'tone' => $tone );
			}
		} catch ( AIPF_Exception $e ) {
			AIPF_Usage_Log::record( wp_get_current_user(), $kind, 'error' );
			return self::error( 'aipf_feedback_failed', $e->getMessage(), 502 );
		} finally {
			delete_transient( $lock );
		}

		self::count_usage( $user_id );
		AIPF_Usage_Log::record( wp_get_current_user(), $kind, 'ok' );

		return rest_ensure_response(
			array(
				'mode'      => $mode,
				'remaining' => null === $remaining ? null : $remaining - 1,
			) + $result
		);
	}

	/** @return array{bytes: string, mime: string}|WP_Error */
	private static function validate_upload( $file, int $max_mb ) {
		if ( ! is_array( $file ) || ! isset( $file['error'], $file['tmp_name'] ) ) {
			return self::error( 'aipf_no_image', __( 'Please choose a photo to upload.', 'ai-photo-feedback' ), 400 );
		}
		if ( UPLOAD_ERR_INI_SIZE === $file['error'] || UPLOAD_ERR_FORM_SIZE === $file['error'] ) {
			return self::too_large( $max_mb );
		}
		if ( UPLOAD_ERR_OK !== $file['error'] || ! is_uploaded_file( $file['tmp_name'] ) ) {
			return self::error( 'aipf_upload_failed', __( 'The upload failed. Please try again.', 'ai-photo-feedback' ), 400 );
		}
		if ( filesize( $file['tmp_name'] ) > $max_mb * MB_IN_BYTES ) {
			return self::too_large( $max_mb );
		}

		// Detect the type from the file's contents, never from its name or the browser's claim.
		$mime = wp_get_image_mime( $file['tmp_name'] );
		if ( ! $mime || ! in_array( $mime, AIPF_Settings::ALLOWED_MIME_TYPES, true ) || false === @getimagesize( $file['tmp_name'] ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors
			return self::error( 'aipf_bad_type', __( 'Please upload a JPEG, PNG or WebP image.', 'ai-photo-feedback' ), 415 );
		}

		$bytes = file_get_contents( $file['tmp_name'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		if ( false === $bytes ) {
			return self::error( 'aipf_upload_failed', __( 'The upload failed. Please try again.', 'ai-photo-feedback' ), 400 );
		}

		return array(
			'bytes' => $bytes,
			'mime'  => $mime,
		);
	}

	/** Requests left today, or null when there is no limit. */
	public static function remaining( int $user_id, int $limit ): ?int {
		if ( $limit <= 0 ) {
			return null;
		}
		return max( 0, $limit - self::used_today( $user_id ) );
	}

	/** Successful reviews today (site timezone). */
	public static function used_today( int $user_id ): int {
		$usage = get_user_meta( $user_id, self::USAGE_META, true );
		return ( is_array( $usage ) && ( $usage['date'] ?? '' ) === current_time( 'Y-m-d' ) ) ? (int) $usage['count'] : 0;
	}

	/** Successful reviews since the running total was added (version 1.5.0). */
	public static function total( int $user_id ): int {
		return (int) get_user_meta( $user_id, self::TOTAL_META, true );
	}

	private static function count_usage( int $user_id ): void {
		update_user_meta( $user_id, self::TOTAL_META, self::total( $user_id ) + 1 );

		$today = current_time( 'Y-m-d' );
		$usage = get_user_meta( $user_id, self::USAGE_META, true );
		$count = ( is_array( $usage ) && ( $usage['date'] ?? '' ) === $today ) ? (int) $usage['count'] : 0;
		update_user_meta(
			$user_id,
			self::USAGE_META,
			array(
				'date'  => $today,
				'count' => $count + 1,
			)
		);
	}

	private static function too_large( int $max_mb ): WP_Error {
		/* translators: %d: size in MB */
		return self::error( 'aipf_too_large', sprintf( __( 'The image is too large. The maximum is %d MB.', 'ai-photo-feedback' ), $max_mb ), 413 );
	}

	private static function error( string $code, string $message, int $status ): WP_Error {
		return new WP_Error( $code, $message, array( 'status' => $status ) );
	}
}
