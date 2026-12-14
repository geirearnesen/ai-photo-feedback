<?php
/**
 * Admin settings: API key, model, prompts, who may use the shortcode, and limits.
 */

defined( 'ABSPATH' ) || exit;

final class AIPF_Settings {

	public const OPTION = 'aipf_settings';
	public const PAGE   = 'ai-photo-feedback';
	public const GROUP  = 'aipf';

	/** Image formats users can upload (all accepted by the Claude API). */
	public const ALLOWED_MIME_TYPES = array( 'image/jpeg', 'image/png', 'image/webp' );

	/** The Claude API limit for one base64 image is 5 MB. */
	public const MAX_UPLOAD_MB_LIMIT = 5;

	/**
	 * Largest file a user may pick. The browser scales photos down before upload
	 * (see assets/aipf.js), so what reaches the server stays under max_upload_mb.
	 */
	public const MAX_SELECT_MB = 20;

	public static function models(): array {
		return array(
			'claude-opus-5-5'   => __( 'Claude Opus 5.5 (best quality)', 'ai-photo-feedback' ),
			'claude-sonnet-5-5' => __( 'Claude Sonnet 5.5 (faster, lower cost)', 'ai-photo-feedback' ),
			'claude-haiku-5-5'  => __( 'Claude Haiku 5.5 (fastest, lowest cost)', 'ai-photo-feedback' ),
		);
	}

	public static function efforts(): array {
		return array(
			'low'    => __( 'Low (fastest)', 'ai-photo-feedback' ),
			'medium' => __( 'Medium', 'ai-photo-feedback' ),
			'high'   => __( 'High (most thorough)', 'ai-photo-feedback' ),
		);
	}

	public static function defaults(): array {
		return array(
			'api_key'        => '',
			'model'          => 'claude-opus-5-5',
			'effort'         => 'medium',
			'system_prompt'  => "You are an experienced, encouraging photography mentor. Give honest, specific feedback on the photo the user shares.\n\nCover composition, light, exposure, colour, focus and subject, but only where relevant. Start with what works, then give the two or three changes that would improve the photo most, each with a concrete tip. Answer the user's own question if they asked one. Keep it under 300 words and use short markdown headings and bullet lists. Reply in the same language as the user's message.",
			'critique_prompt' => "You are an experienced, demanding photography critic, like a judge in a serious competition or a portfolio review. Give a thorough, honest critique of the photo the user shares. Be direct and name weaknesses plainly, without softening them, but stay respectful and constructive.\n\nGo through composition, light, exposure, colour, focus and sharpness, subject and moment, story and emotional impact, and processing. For each, say specifically what works and what doesn't in this photo. Then list the most important improvements in order of impact, each with a concrete way to achieve it, in editing or when shooting. Answer the user's own question if they asked one. End with a short overall assessment. Use markdown headings and bullet lists, up to about 700 words. Reply in the same language as the user's message.",
			'default_prompt' => __( 'Please give me feedback on this photo.', 'ai-photo-feedback' ),
			'scorecard_prompt'     => "You are an experienced, demanding but fair photography judge. Score the photo the user shares honestly.\n\nScore each category from 1 to 10 in steps of 0.5, using the whole scale:\n- 9-10: exceptional, would stand out in a major competition\n- 8: strong portfolio image\n- 7: solid, clearly above average\n- 5-6: decent, with obvious weaknesses\n- 3-4: significant problems\n- 1-2: fundamental failures\nMost good amateur photos land between 5 and 8. Each category note is one short sentence about this specific photo.\n\nFirst impression: one or two sentences. What's working and what's not: two to four specific points each. Easy fixes: two to four concrete things the photographer can do, in editing or next time. Bottom line: at most two sentences. Title ideas: three short titles in each tone (serious, poetic, funny).\n\nTake the user's message into account. Write all text in the same language as the user's message.",
			'scorecard_categories' => implode(
				"\n",
				array(
					__( 'Composition', 'ai-photo-feedback' ),
					__( 'Light', 'ai-photo-feedback' ),
					__( 'Moment', 'ai-photo-feedback' ),
					__( 'Story', 'ai-photo-feedback' ),
					__( 'Emotional impact', 'ai-photo-feedback' ),
				)
			),
			'allowed_roles'  => array(),
			'daily_limit'    => 10,
			'max_upload_mb'  => self::MAX_UPLOAD_MB_LIMIT,
			'log_usage'      => false,
			'log_retention_months' => 12,
		);
	}

	public static function get(): array {
		$saved = get_option( self::OPTION, array() );
		return wp_parse_args( is_array( $saved ) ? $saved : array(), self::defaults() );
	}

	/** A key defined in wp-config.php wins over one saved in the database. */
	public static function key_from_constant(): bool {
		return defined( 'AIPF_ANTHROPIC_API_KEY' ) && '' !== (string) AIPF_ANTHROPIC_API_KEY;
	}

	public static function api_key(): string {
		return self::key_from_constant() ? (string) AIPF_ANTHROPIC_API_KEY : (string) self::get()['api_key'];
	}

	/** Most categories a scorecard may have. */
	public const MAX_CATEGORIES = 8;

	/** @return list<string> Scorecard category names, from the admin setting (one per line). */
	public static function categories(): array {
		$categories = self::parse_categories( (string) self::get()['scorecard_categories'] );
		return $categories ?: self::parse_categories( self::defaults()['scorecard_categories'] );
	}

	private static function parse_categories( string $text ): array {
		$lines = array_filter( array_map( 'trim', preg_split( '/\R/', $text ) ) );
		return array_slice( array_values( array_unique( $lines ) ), 0, self::MAX_CATEGORIES );
	}

	public static function is_configured(): bool {
		return '' !== self::api_key();
	}

	/** Logged in, and in one of the allowed roles (no roles selected = every logged-in user). */
	public static function user_allowed( ?WP_User $user = null ): bool {
		$user = $user ?? wp_get_current_user();
		if ( ! $user || ! $user->exists() ) {
			return false;
		}
		$allowed = self::get()['allowed_roles'];
		if ( empty( $allowed ) ) {
			return true;
		}
		return (bool) array_intersect( $allowed, (array) $user->roles );
	}

	public static function init(): void {
		add_action( 'admin_menu', array( self::class, 'add_menu' ) );
		add_action( 'admin_init', array( self::class, 'register' ) );
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue' ) );
		add_action( 'wp_ajax_aipf_test_connection', array( self::class, 'ajax_test_connection' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( AIPF_FILE ), array( self::class, 'action_links' ) );
	}

	public static function add_menu(): void {
		add_options_page(
			__( 'AI Photo Feedback', 'ai-photo-feedback' ),
			__( 'AI Photo Feedback', 'ai-photo-feedback' ),
			'manage_options',
			self::PAGE,
			array( self::class, 'render' )
		);
	}

	public static function register(): void {
		register_setting(
			self::GROUP,
			self::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( self::class, 'sanitize' ),
				'default'           => self::defaults(),
			)
		);
	}

	public static function action_links( array $links ): array {
		$url = admin_url( 'options-general.php?page=' . self::PAGE );
		array_unshift( $links, '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Settings', 'ai-photo-feedback' ) . '</a>' );
		return $links;
	}

	public static function enqueue( string $hook ): void {
		if ( 'settings_page_' . self::PAGE !== $hook ) {
			return;
		}
		wp_enqueue_script( 'aipf-admin', AIPF_URL . 'assets/aipf-admin.js', array(), AIPF_VERSION, true );
		wp_localize_script(
			'aipf-admin',
			'aipfAdmin',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( 'aipf_test_connection' ),
				'testing' => __( 'Testing…', 'ai-photo-feedback' ),
			)
		);
	}

	/**
	 * Note: WordPress runs this twice when the option is first created, the second time on
	 * its own output, so it must be idempotent (a saved key is kept when the field is blank).
	 */
	public static function sanitize( $input ): array {
		$in  = is_array( $input ) ? $input : array();
		$old = self::get();
		$out = $old;

		$new_key = trim( (string) ( $in['api_key'] ?? '' ) );
		if ( ! empty( $in['clear_api_key'] ) ) {
			$out['api_key'] = '';
		} elseif ( '' !== $new_key ) {
			$out['api_key'] = sanitize_text_field( $new_key );
		}

		$model        = (string) ( $in['model'] ?? '' );
		$out['model'] = array_key_exists( $model, self::models() ) ? $model : $old['model'];

		$effort        = (string) ( $in['effort'] ?? '' );
		$out['effort'] = array_key_exists( $effort, self::efforts() ) ? $effort : $old['effort'];

		if ( isset( $in['system_prompt'] ) ) {
			$out['system_prompt'] = sanitize_textarea_field( (string) $in['system_prompt'] );
		}
		if ( isset( $in['critique_prompt'] ) ) {
			$out['critique_prompt'] = sanitize_textarea_field( (string) $in['critique_prompt'] );
		}
		if ( isset( $in['default_prompt'] ) ) {
			$out['default_prompt'] = sanitize_textarea_field( (string) $in['default_prompt'] );
		}
		if ( isset( $in['scorecard_prompt'] ) ) {
			$out['scorecard_prompt'] = sanitize_textarea_field( (string) $in['scorecard_prompt'] );
		}
		if ( isset( $in['scorecard_categories'] ) ) {
			$lines                       = array_map( 'sanitize_text_field', preg_split( '/\R/', (string) $in['scorecard_categories'] ) );
			$out['scorecard_categories'] = implode( "\n", self::parse_categories( implode( "\n", $lines ) ) );
		}

		$roles                = array_keys( wp_roles()->roles );
		$out['allowed_roles'] = array_values( array_intersect( array_map( 'strval', (array) ( $in['allowed_roles'] ?? array() ) ), $roles ) );

		$out['daily_limit']   = max( 0, min( 1000, (int) ( $in['daily_limit'] ?? $old['daily_limit'] ) ) );
		$out['max_upload_mb'] = max( 1, min( self::MAX_UPLOAD_MB_LIMIT, (int) ( $in['max_upload_mb'] ?? $old['max_upload_mb'] ) ) );
		$out['log_usage']     = ! empty( $in['log_usage'] );
		$out['log_retention_months'] = max( 0, min( 120, (int) ( $in['log_retention_months'] ?? $old['log_retention_months'] ) ) );

		return $out;
	}

	public static function ajax_test_connection(): void {
		check_ajax_referer( 'aipf_test_connection', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Not allowed.', 'ai-photo-feedback' ) ), 403 );
		}

		$model_id = self::get()['model'];
		try {
			// Free call: confirms the key works and has access to the chosen model.
			$model = AIPF_Feedback_Service::client()->models->retrieve( $model_id );
			wp_send_json_success(
				array(
					/* translators: %s: model name */
					'message' => sprintf( __( 'Connected. %s is available to this API key.', 'ai-photo-feedback' ), $model->displayName ),
				)
			);
		} catch ( Throwable $e ) {
			wp_send_json_error( array( 'message' => AIPF_Feedback_Service::admin_error_message( $e ) ) );
		}
	}

	public static function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$s        = self::get();
		$name     = self::OPTION;
		$constant = self::key_from_constant();
		$key      = self::api_key();
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'AI Photo Feedback', 'ai-photo-feedback' ); ?></h1>
			<p>
				<?php
				printf(
					/* translators: %s: shortcode */
					esc_html__( 'Add %s to a page to show the upload form. Only logged-in users can use it.', 'ai-photo-feedback' ),
					'<code>[ai_photo_feedback]</code>'
				);
				?>
			</p>

			<form method="post" action="options.php">
				<?php settings_fields( self::GROUP ); ?>

				<h2><?php esc_html_e( 'Claude API connection', 'ai-photo-feedback' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="aipf-api-key"><?php esc_html_e( 'Anthropic API key', 'ai-photo-feedback' ); ?></label></th>
						<td>
							<?php if ( $constant ) : ?>
								<p><?php esc_html_e( 'Set by the AIPF_ANTHROPIC_API_KEY constant in wp-config.php.', 'ai-photo-feedback' ); ?></p>
							<?php else : ?>
								<input type="password" id="aipf-api-key" name="<?php echo esc_attr( $name ); ?>[api_key]" value="" class="regular-text" autocomplete="new-password"
									placeholder="<?php echo esc_attr( $key ? sprintf( /* translators: %s: last 4 characters */ __( 'Saved (ends in %s). Leave blank to keep.', 'ai-photo-feedback' ), substr( $key, -4 ) ) : 'sk-ant-…' ); ?>" />
								<?php if ( $key ) : ?>
									<label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[clear_api_key]" value="1" /> <?php esc_html_e( 'Remove saved key', 'ai-photo-feedback' ); ?></label>
								<?php endif; ?>
								<p class="description">
									<?php esc_html_e( 'Create a key in the Claude Console (platform.claude.com). The key is stored in the WordPress database; to keep it out of the database, define AIPF_ANTHROPIC_API_KEY in wp-config.php instead.', 'ai-photo-feedback' ); ?>
								</p>
							<?php endif; ?>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="aipf-model"><?php esc_html_e( 'Model', 'ai-photo-feedback' ); ?></label></th>
						<td>
							<select id="aipf-model" name="<?php echo esc_attr( $name ); ?>[model]">
								<?php foreach ( self::models() as $id => $label ) : ?>
									<option value="<?php echo esc_attr( $id ); ?>" <?php selected( $s['model'], $id ); ?>><?php echo esc_html( $label ); ?></option>
								<?php endforeach; ?>
							</select>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="aipf-effort"><?php esc_html_e( 'Effort', 'ai-photo-feedback' ); ?></label></th>
						<td>
							<select id="aipf-effort" name="<?php echo esc_attr( $name ); ?>[effort]">
								<?php foreach ( self::efforts() as $id => $label ) : ?>
									<option value="<?php echo esc_attr( $id ); ?>" <?php selected( $s['effort'], $id ); ?>><?php echo esc_html( $label ); ?></option>
								<?php endforeach; ?>
							</select>
							<p class="description"><?php esc_html_e( 'How much Claude thinks before answering. Higher is slower and uses more tokens.', 'ai-photo-feedback' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Test', 'ai-photo-feedback' ); ?></th>
						<td>
							<button type="button" class="button" id="aipf-test" <?php disabled( ! $key ); ?>><?php esc_html_e( 'Test connection', 'ai-photo-feedback' ); ?></button>
							<span id="aipf-test-result" style="margin-left:8px"></span>
							<p class="description"><?php esc_html_e( 'Uses the saved settings, so save changes first. This check is free.', 'ai-photo-feedback' ); ?></p>
						</td>
					</tr>
				</table>

				<h2><?php esc_html_e( 'Prompts', 'ai-photo-feedback' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="aipf-system"><?php esc_html_e( 'Instructions: Gentle tips', 'ai-photo-feedback' ); ?></label></th>
						<td>
							<textarea id="aipf-system" name="<?php echo esc_attr( $name ); ?>[system_prompt]" rows="8" class="large-text"><?php echo esc_textarea( $s['system_prompt'] ); ?></textarea>
							<p class="description"><?php esc_html_e( 'System prompt when the user chooses "Gentle tips" in feedback mode: how Claude should judge photos and format its feedback. Users do not see it.', 'ai-photo-feedback' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="aipf-critique"><?php esc_html_e( 'Instructions: Thorough critique', 'ai-photo-feedback' ); ?></label></th>
						<td>
							<textarea id="aipf-critique" name="<?php echo esc_attr( $name ); ?>[critique_prompt]" rows="8" class="large-text"><?php echo esc_textarea( $s['critique_prompt'] ); ?></textarea>
							<p class="description">
								<?php
								printf(
									/* translators: 1: shortcode attribute for gentle tips only, 2: for thorough critique only */
									esc_html__( 'System prompt when the user chooses "Thorough critique". Users choose in the form; to offer only one of them, add %1$s or %2$s to the shortcode.', 'ai-photo-feedback' ),
									'<code>tone="gentle"</code>',
									'<code>tone="thorough"</code>'
								);
								?>
							</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="aipf-default"><?php esc_html_e( 'Default prompt', 'ai-photo-feedback' ); ?></label></th>
						<td>
							<textarea id="aipf-default" name="<?php echo esc_attr( $name ); ?>[default_prompt]" rows="3" class="large-text"><?php echo esc_textarea( $s['default_prompt'] ); ?></textarea>
							<p class="description"><?php esc_html_e( 'Pre-filled in the text field under the photo. Users can edit it; if they empty the field, this text is used.', 'ai-photo-feedback' ); ?></p>
						</td>
					</tr>
				</table>

				<h2><?php esc_html_e( 'Scorecard', 'ai-photo-feedback' ); ?></h2>
				<p>
					<?php
					printf(
						/* translators: 1: shortcode with scorecard mode, 2: shortcode without print button */
						esc_html__( 'Use %1$s to show a scorecard instead of free-text feedback. Add print="no" to hide the print / save as PDF button, e.g. %2$s.', 'ai-photo-feedback' ),
						'<code>[ai_photo_feedback mode="scorecard"]</code>',
						'<code>[ai_photo_feedback print="no"]</code>'
					);
					?>
				</p>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="aipf-scorecard-prompt"><?php esc_html_e( 'Scorecard instructions', 'ai-photo-feedback' ); ?></label></th>
						<td>
							<textarea id="aipf-scorecard-prompt" name="<?php echo esc_attr( $name ); ?>[scorecard_prompt]" rows="12" class="large-text"><?php echo esc_textarea( $s['scorecard_prompt'] ); ?></textarea>
							<p class="description"><?php esc_html_e( 'System prompt in scorecard mode, used instead of "Instructions for Claude". Describe what each score means, so scores stay consistent. The layout of the answer is fixed by the plugin.', 'ai-photo-feedback' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="aipf-categories"><?php esc_html_e( 'Categories', 'ai-photo-feedback' ); ?></label></th>
						<td>
							<textarea id="aipf-categories" name="<?php echo esc_attr( $name ); ?>[scorecard_categories]" rows="6" class="regular-text"><?php echo esc_textarea( $s['scorecard_categories'] ); ?></textarea>
							<p class="description">
								<?php
								/* translators: %d: maximum number of categories */
								echo esc_html( sprintf( __( 'One per line, at most %d. Each is scored from 1 to 10; the overall score is their average.', 'ai-photo-feedback' ), self::MAX_CATEGORIES ) );
								?>
							</p>
						</td>
					</tr>
				</table>

				<h2><?php esc_html_e( 'Access and limits', 'ai-photo-feedback' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Who can use it', 'ai-photo-feedback' ); ?></th>
						<td>
							<fieldset>
								<?php foreach ( wp_roles()->get_names() as $role => $label ) : ?>
									<label style="display:block">
										<input type="checkbox" name="<?php echo esc_attr( $name ); ?>[allowed_roles][]" value="<?php echo esc_attr( $role ); ?>" <?php checked( in_array( $role, $s['allowed_roles'], true ) ); ?> />
										<?php echo esc_html( translate_user_role( $label ) ); ?>
									</label>
								<?php endforeach; ?>
								<p class="description"><?php esc_html_e( 'Leave all unchecked to allow every logged-in user.', 'ai-photo-feedback' ); ?></p>
							</fieldset>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="aipf-limit"><?php esc_html_e( 'Requests per user per day', 'ai-photo-feedback' ); ?></label></th>
						<td>
							<input type="number" id="aipf-limit" name="<?php echo esc_attr( $name ); ?>[daily_limit]" value="<?php echo esc_attr( (string) $s['daily_limit'] ); ?>" min="0" max="1000" class="small-text" />
							<p class="description"><?php esc_html_e( '0 means no limit. Only successful requests count.', 'ai-photo-feedback' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="aipf-size"><?php esc_html_e( 'Maximum image size (MB)', 'ai-photo-feedback' ); ?></label></th>
						<td>
							<input type="number" id="aipf-size" name="<?php echo esc_attr( $name ); ?>[max_upload_mb]" value="<?php echo esc_attr( (string) $s['max_upload_mb'] ); ?>" min="1" max="<?php echo esc_attr( (string) self::MAX_UPLOAD_MB_LIMIT ); ?>" class="small-text" />
							<p class="description"><?php esc_html_e( 'Largest file the server accepts, at most 5 MB (the Claude API limit). Users can pick photos up to 20 MB: the browser scales them down to the resolution Claude uses before uploading, which usually gives files of 1-2 MB. The server\'s upload_max_filesize also applies.', 'ai-photo-feedback' ); ?></p>
						</td>
					</tr>
				</table>

				<h2><?php esc_html_e( 'Usage log', 'ai-photo-feedback' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Log usage', 'ai-photo-feedback' ); ?></th>
						<td>
							<label>
								<input type="checkbox" name="<?php echo esc_attr( $name ); ?>[log_usage]" value="1" <?php checked( ! empty( $s['log_usage'] ) ); ?> />
								<?php esc_html_e( 'Write a line to a log file for each review: time, user ID, username, mode and result', 'ai-photo-feedback' ); ?>
							</label>
							<p class="description">
								<?php esc_html_e( 'One file per month. The log contains personal data, so mention it in your privacy policy. To keep it outside the web folder, define AIPF_LOG_DIR in wp-config.php.', 'ai-photo-feedback' ); ?>
							</p>
							<p class="description">
								<?php esc_html_e( 'This month\'s file:', 'ai-photo-feedback' ); ?>
								<code><?php echo esc_html( AIPF_Usage_Log::path() ); ?></code>
							</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="aipf-retention"><?php esc_html_e( 'Keep logs for (months)', 'ai-photo-feedback' ); ?></label></th>
						<td>
							<input type="number" id="aipf-retention" name="<?php echo esc_attr( $name ); ?>[log_retention_months]" value="<?php echo esc_attr( (string) $s['log_retention_months'] ); ?>" min="0" max="120" class="small-text" />
							<p class="description"><?php esc_html_e( 'Monthly log files older than this are deleted automatically, once a day and when you save these settings. 0 keeps them forever. Keep logs no longer than you need them.', 'ai-photo-feedback' ); ?></p>
						</td>
					</tr>
					<?php $entries = AIPF_Usage_Log::tail( 20 ); ?>
					<?php if ( $entries ) : ?>
						<tr>
							<th scope="row"><?php esc_html_e( 'Latest entries', 'ai-photo-feedback' ); ?></th>
							<td>
								<table class="widefat striped" style="max-width:640px">
									<thead>
										<tr>
											<th><?php esc_html_e( 'Time', 'ai-photo-feedback' ); ?></th>
											<th><?php esc_html_e( 'User ID', 'ai-photo-feedback' ); ?></th>
											<th><?php esc_html_e( 'Username', 'ai-photo-feedback' ); ?></th>
											<th><?php esc_html_e( 'Mode', 'ai-photo-feedback' ); ?></th>
											<th><?php esc_html_e( 'Result', 'ai-photo-feedback' ); ?></th>
										</tr>
									</thead>
									<tbody>
										<?php foreach ( $entries as $entry ) : ?>
											<tr>
												<?php foreach ( array_pad( explode( "\t", $entry ), 5, '' ) as $field ) : ?>
													<td><?php echo esc_html( $field ); ?></td>
												<?php endforeach; ?>
											</tr>
										<?php endforeach; ?>
									</tbody>
								</table>
							</td>
						</tr>
					<?php endif; ?>
				</table>

				<?php submit_button(); ?>
			</form>
		</div>
		<?php
	}
}
