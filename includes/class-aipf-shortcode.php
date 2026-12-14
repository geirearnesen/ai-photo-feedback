<?php
/**
 * [ai_photo_feedback] shortcode: the upload form for logged-in users.
 *
 * Optional attributes:
 *   mode="feedback|scorecard"  free-text feedback (default) or a scored scorecard
 *   tone="choose|gentle|thorough"  feedback mode only: let the user pick "Gentle tips" or
 *                              "Thorough critique" (default), or fix one and hide the choice
 *   print="yes|no"             show the "Print / save as PDF" button (default yes)
 *   title, description         heading and text above the form
 * Example: [ai_photo_feedback mode="scorecard" title="Photo review"]
 */

defined( 'ABSPATH' ) || exit;

final class AIPF_Shortcode {

	public const TAG = 'ai_photo_feedback';

	public static function init(): void {
		add_shortcode( self::TAG, array( self::class, 'render' ) );
		add_action( 'wp_enqueue_scripts', array( self::class, 'register_assets' ) );
	}

	public static function register_assets(): void {
		wp_register_style( 'aipf', AIPF_URL . 'assets/aipf.css', array(), AIPF_VERSION );
		wp_register_script( 'aipf', AIPF_URL . 'assets/aipf.js', array(), AIPF_VERSION, true );
	}

	public static function render( $atts = array() ): string {
		wp_enqueue_style( 'aipf' );

		$atts = shortcode_atts(
			array(
				'mode'        => 'feedback',
				'tone'        => 'choose',
				'print'       => 'yes',
				'title'       => __( 'AI photo review', 'ai-photo-feedback' ),
				'description' => __( 'Get constructive feedback on your photos and develop as a photographer.', 'ai-photo-feedback' ),
			),
			is_array( $atts ) ? $atts : array(),
			self::TAG
		);

		if ( ! is_user_logged_in() ) {
			return self::card(
				$atts,
				sprintf(
					/* translators: %s: login link */
					esc_html__( 'Please %s to get feedback on your photos.', 'ai-photo-feedback' ),
					'<a href="' . esc_url( wp_login_url( get_permalink() ?: home_url() ) ) . '">' . esc_html__( 'log in', 'ai-photo-feedback' ) . '</a>'
				)
			);
		}
		if ( ! AIPF_Settings::user_allowed() ) {
			return self::card( $atts, esc_html__( 'Your account does not have access to photo feedback.', 'ai-photo-feedback' ) );
		}
		if ( ! AIPF_Settings::is_configured() ) {
			if ( current_user_can( 'manage_options' ) ) {
				$url = admin_url( 'options-general.php?page=' . AIPF_Settings::PAGE );
				return self::card( $atts, '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Add an Anthropic API key to enable photo feedback.', 'ai-photo-feedback' ) . '</a>' );
			}
			return self::card( $atts, esc_html__( 'Photo feedback is not available right now.', 'ai-photo-feedback' ) );
		}

		$mode  = 'scorecard' === strtolower( trim( (string) $atts['mode'] ) ) ? 'scorecard' : 'feedback';
		$tone  = strtolower( trim( (string) $atts['tone'] ) );
		$tone  = isset( AIPF_Feedback_Service::TONES[ $tone ] ) ? $tone : 'choose';
		$tones = array(
			'gentle'   => array( __( 'Gentle tips', 'ai-photo-feedback' ), __( 'Encouraging, with the few changes that matter most', 'ai-photo-feedback' ) ),
			'thorough' => array( __( 'Thorough critique', 'ai-photo-feedback' ), __( 'Honest and detailed, like a competition judge', 'ai-photo-feedback' ) ),
		);
		$print = ! in_array( strtolower( trim( (string) $atts['print'] ) ), array( 'no', 'false', '0', 'off' ), true );

		$settings  = AIPF_Settings::get();
		$select_mb = AIPF_Settings::MAX_SELECT_MB;
		$remaining = AIPF_Rest_Controller::remaining( get_current_user_id(), (int) $settings['daily_limit'] );

		// What the server accepts: the admin setting, capped by PHP's own upload limits.
		$upload_bytes = min( (int) $settings['max_upload_mb'] * MB_IN_BYTES, (int) wp_max_upload_size() );

		/* translators: %d: size in MB */
		$too_large = sprintf( __( 'The image is too large. The maximum is %d MB.', 'ai-photo-feedback' ), $select_mb );

		global $wp_locale;

		wp_enqueue_script( 'aipf' );
		wp_localize_script(
			'aipf',
			'aipfConfig',
			array(
				'restUrl'     => esc_url_raw( rest_url( AIPF_Rest_Controller::NAMESPACE . '/feedback' ) ),
				'nonce'       => wp_create_nonce( 'wp_rest' ),
				'selectBytes' => $select_mb * MB_IN_BYTES,
				'uploadBytes' => $upload_bytes,
				'types'       => AIPF_Settings::ALLOWED_MIME_TYPES,
				'cssUrl'      => AIPF_URL . 'assets/aipf.css?ver=' . AIPF_VERSION,
				'decimal'     => isset( $wp_locale ) ? $wp_locale->number_format['decimal_point'] : '.',
				'i18n'        => array(
					'noImage'    => __( 'Please choose a photo first.', 'ai-photo-feedback' ),
					'tooLarge'   => $too_large,
					'badType'    => __( 'Please choose a JPEG, PNG or WebP image.', 'ai-photo-feedback' ),
					'unreadable' => __( 'This file could not be read as an image.', 'ai-photo-feedback' ),
					'preparing'  => __( 'Preparing your photo…', 'ai-photo-feedback' ),
					'working'    => __( 'Claude is looking at your photo. This can take up to a minute…', 'ai-photo-feedback' ),
					'failed'     => __( 'Something went wrong. Please try again.', 'ai-photo-feedback' ),
					'truncated'  => __( '(The feedback was cut short.)', 'ai-photo-feedback' ),
					/* translators: %d: number of requests */
					'remaining'  => __( 'Reviews left today: %d', 'ai-photo-feedback' ),
					'print'           => __( 'Print / save as PDF', 'ai-photo-feedback' ),
					'feedbackTitle'   => __( 'Photo feedback', 'ai-photo-feedback' ),
					'feedbackType'    => __( 'Type', 'ai-photo-feedback' ),
					'tones'           => array_map( static fn( $t ) => $t[0], $tones ),
					'scorecardTitle'  => __( 'Photo scorecard', 'ai-photo-feedback' ),
					'image'           => __( 'Image', 'ai-photo-feedback' ),
					'date'            => __( 'Date', 'ai-photo-feedback' ),
					'overallScore'    => __( 'Overall score', 'ai-photo-feedback' ),
					'scores'          => __( 'Scores', 'ai-photo-feedback' ),
					'category'        => __( 'Category', 'ai-photo-feedback' ),
					'score'           => __( 'Score', 'ai-photo-feedback' ),
					'notes'           => __( 'Notes', 'ai-photo-feedback' ),
					'overall'         => __( 'Overall', 'ai-photo-feedback' ),
					'firstImpression' => __( 'First impression', 'ai-photo-feedback' ),
					'working'         => __( 'What\'s working', 'ai-photo-feedback' ),
					'notWorking'      => __( 'What\'s not', 'ai-photo-feedback' ),
					'easyFixes'       => __( 'Easy fixes', 'ai-photo-feedback' ),
					'bottomLine'      => __( 'Bottom line', 'ai-photo-feedback' ),
					'titleIdeas'      => __( 'Title ideas', 'ai-photo-feedback' ),
					'serious'         => __( 'Serious', 'ai-photo-feedback' ),
					'poetic'          => __( 'Poetic', 'ai-photo-feedback' ),
					'funny'           => __( 'Funny', 'ai-photo-feedback' ),
				),
			)
		);

		$id = wp_unique_id( 'aipf-' );
		ob_start();
		?>
		<div class="aipf" data-mode="<?php echo esc_attr( $mode ); ?>" data-print="<?php echo $print ? '1' : '0'; ?>">
			<?php echo self::header( $atts ); // phpcs:ignore WordPress.Security.EscapeOutput ?>
			<form class="aipf-form" novalidate>
				<label class="aipf-drop" for="<?php echo esc_attr( $id ); ?>-image">
					<input type="file" class="aipf-file" id="<?php echo esc_attr( $id ); ?>-image" name="image" accept="<?php echo esc_attr( implode( ',', AIPF_Settings::ALLOWED_MIME_TYPES ) ); ?>" />
					<span class="aipf-drop-empty">
						<svg class="aipf-drop-icon" width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
							<path d="M16 5h6"/><path d="M19 2v6"/><path d="M21 11.5V19a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h7.5"/><path d="m21 15-3.086-3.086a2 2 0 0 0-2.828 0L6 21"/><circle cx="9" cy="9" r="2"/>
						</svg>
						<strong class="aipf-drop-title"><?php esc_html_e( 'Drop your photo here', 'ai-photo-feedback' ); ?></strong>
						<span class="aipf-drop-hint"><?php esc_html_e( 'or click to choose a photo', 'ai-photo-feedback' ); ?></span>
						<span class="aipf-drop-meta">
							<?php
							/* translators: %d: size in MB */
							echo esc_html( sprintf( __( 'JPEG, PNG or WebP · Max. %d MB', 'ai-photo-feedback' ), $select_mb ) );
							?>
						</span>
					</span>
					<span class="aipf-drop-chosen" hidden>
						<img class="aipf-preview" alt="" />
						<span class="aipf-drop-filename"></span>
						<span class="aipf-drop-hint"><?php esc_html_e( 'Click or drop to choose another photo', 'ai-photo-feedback' ); ?></span>
					</span>
				</label>

				<?php if ( 'feedback' === $mode && 'choose' === $tone ) : ?>
					<fieldset class="aipf-field aipf-tones">
						<legend><?php esc_html_e( 'Type of feedback', 'ai-photo-feedback' ); ?></legend>
						<?php foreach ( $tones as $value => [ $label, $hint ] ) : ?>
							<label class="aipf-tone">
								<input type="radio" name="tone" value="<?php echo esc_attr( $value ); ?>" <?php checked( 'gentle', $value ); ?> />
								<span class="aipf-tone-label"><?php echo esc_html( $label ); ?></span>
								<span class="aipf-tone-hint"><?php echo esc_html( $hint ); ?></span>
							</label>
						<?php endforeach; ?>
					</fieldset>
				<?php elseif ( 'feedback' === $mode ) : ?>
					<input type="hidden" name="tone" value="<?php echo esc_attr( $tone ); ?>" />
				<?php endif; ?>

				<div class="aipf-field">
					<label for="<?php echo esc_attr( $id ); ?>-prompt"><?php esc_html_e( 'What would you like feedback on?', 'ai-photo-feedback' ); ?></label>
					<textarea id="<?php echo esc_attr( $id ); ?>-prompt" name="prompt" rows="3" maxlength="2000"><?php echo esc_textarea( $settings['default_prompt'] ); ?></textarea>
				</div>

				<button type="submit" class="aipf-submit"><?php esc_html_e( 'Analyse photo', 'ai-photo-feedback' ); ?></button>

				<p class="aipf-note">
					<svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect width="18" height="11" x="3" y="11" rx="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg>
					<?php esc_html_e( 'Your photo is sent to Anthropic\'s Claude API for review. It is not saved on this site.', 'ai-photo-feedback' ); ?>
					<?php if ( null !== $remaining ) : ?>
						<span class="aipf-remaining">
							<?php
							/* translators: %d: number of requests */
							echo esc_html( sprintf( __( 'Reviews left today: %d', 'ai-photo-feedback' ), $remaining ) );
							?>
						</span>
					<?php endif; ?>
				</p>
			</form>
			<div class="aipf-status" role="status" aria-live="polite"></div>
			<div class="aipf-result" hidden></div>
		</div>
		<?php
		return (string) ob_get_clean();
	}

	private static function header( array $atts ): string {
		$html = '';
		if ( '' !== trim( $atts['title'] ) ) {
			$html .= '<h3 class="aipf-title">' . esc_html( $atts['title'] ) . '</h3>';
		}
		if ( '' !== trim( $atts['description'] ) ) {
			$html .= '<p class="aipf-description">' . esc_html( $atts['description'] ) . '</p>';
		}
		return $html;
	}

	/** A card with the header and a message instead of the form. */
	private static function card( array $atts, string $message_html ): string {
		return '<div class="aipf aipf-notice">' . self::header( $atts ) . '<p>' . $message_html . '</p></div>';
	}
}
