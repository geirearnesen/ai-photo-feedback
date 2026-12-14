<?php
/**
 * Sends a photo and prompt to Claude and returns the feedback text.
 */

defined( 'ABSPATH' ) || exit;

use Anthropic\Client;
use Anthropic\Core\Exceptions\APIConnectionException;
use Anthropic\Core\Exceptions\APIStatusException;
use Anthropic\Core\Exceptions\AuthenticationException;
use Anthropic\Core\Exceptions\BadRequestException;
use Anthropic\Core\Exceptions\ContentTooLargeException;
use Anthropic\Core\Exceptions\NotFoundException;
use Anthropic\Core\Exceptions\OverloadedException;
use Anthropic\Core\Exceptions\PaymentRequiredException;
use Anthropic\Core\Exceptions\PermissionDeniedException;
use Anthropic\Core\Exceptions\RateLimitException;
use GuzzleHttp\Client as GuzzleClient;

/** An error whose message is safe to show to the end user. */
class AIPF_Exception extends RuntimeException {}

final class AIPF_Feedback_Service {

	/** Beta header for server-side refusal fallbacks. */
	private const FALLBACK_BETA = 'server-side-fallback-2026-07-01';

	private const MAX_TOKENS = 16000;

	public static function client(): Client {
		$key = AIPF_Settings::api_key();
		if ( '' === $key ) {
			throw new AIPF_Exception( __( 'Photo feedback is not set up yet. Please contact the site administrator.', 'ai-photo-feedback' ) );
		}

		/** Filter: Guzzle options for calls to the Claude API (e.g. a proxy). */
		$guzzle_options = apply_filters( 'aipf_guzzle_options', array( 'timeout' => 120.0 ) );

		// Passing apiKey explicitly stops the SDK from picking up server env vars or CLI profiles.
		return new Client(
			apiKey: $key,
			requestOptions: array(
				'transporter' => new GuzzleClient( $guzzle_options ),
				'maxRetries'  => 1,
			)
		);
	}

	/**
	 * Free-text feedback (markdown).
	 *
	 * @return array{feedback: string, truncated: bool}
	 * @throws AIPF_Exception With a user-facing message.
	 */
	/** Feedback tones: the key is sent by the form, the value is the setting holding its system prompt. */
	public const TONES = array(
		'gentle'   => 'system_prompt',
		'thorough' => 'critique_prompt',
	);

	public static function get_feedback( string $image_bytes, string $mime_type, string $prompt, string $tone = 'gentle' ): array {
		$setting = self::TONES[ $tone ] ?? self::TONES['gentle'];
		$message = self::create_message( AIPF_Settings::get()[ $setting ], $image_bytes, $mime_type, $prompt );
		$text    = self::text_of( $message );
		if ( '' === trim( $text ) ) {
			throw new AIPF_Exception( __( 'Claude returned an empty answer. Please try again.', 'ai-photo-feedback' ) );
		}

		return array(
			'feedback'  => $text,
			'truncated' => 'max_tokens' === $message->stopReason,
		);
	}

	/**
	 * Scorecard: category scores plus fixed sections, returned as structured output
	 * (a JSON schema the response must match), so the layout never drifts.
	 *
	 * @throws AIPF_Exception With a user-facing message.
	 */
	public static function get_scorecard( string $image_bytes, string $mime_type, string $prompt ): array {
		$categories = AIPF_Settings::categories();
		$system     = trim( AIPF_Settings::get()['scorecard_prompt'] );

		$keys = array();
		foreach ( $categories as $i => $name ) {
			$keys[] = sprintf( '%s = %s', self::category_key( $i ), $name );
		}
		$system .= "\n\nScore these categories (key = category): " . implode( '; ', $keys ) . '.';

		$message = self::create_message(
			$system,
			$image_bytes,
			$mime_type,
			$prompt,
			array(
				'type'   => 'json_schema',
				'schema' => self::scorecard_schema( $categories ),
			)
		);

		$data = json_decode( self::text_of( $message ), true );
		if ( ! is_array( $data ) ) {
			throw new AIPF_Exception( __( 'Claude returned an incomplete scorecard. Please try again.', 'ai-photo-feedback' ) );
		}
		return self::build_scorecard( $data, $categories );
	}

	private static function category_key( int $index ): string {
		return 'cat_' . ( $index + 1 );
	}

	public static function scorecard_schema( array $categories ): array {
		$text = array( 'type' => 'string' );
		$list = array(
			'type'  => 'array',
			'items' => $text,
		);

		$scores = array();
		foreach ( $categories as $i => $name ) {
			$scores[ self::category_key( $i ) ] = array(
				'type'                 => 'object',
				'description'          => $name,
				'properties'           => array(
					'score' => array(
						'type'        => 'number',
						'description' => '1 to 10, in steps of 0.5',
					),
					'note'  => array(
						'type'        => 'string',
						'description' => 'One short sentence about this photo',
					),
				),
				'required'             => array( 'score', 'note' ),
				'additionalProperties' => false,
			);
		}

		return array(
			'type'                 => 'object',
			'properties'           => array(
				'scores'           => array(
					'type'                 => 'object',
					'properties'           => $scores,
					'required'             => array_keys( $scores ),
					'additionalProperties' => false,
				),
				'first_impression' => $text,
				'working'          => $list,
				'not_working'      => $list,
				'easy_fixes'       => $list,
				'bottom_line'      => $text,
				'titles'           => array(
					'type'                 => 'object',
					'properties'           => array(
						'serious' => $list,
						'poetic'  => $list,
						'funny'   => $list,
					),
					'required'             => array( 'serious', 'poetic', 'funny' ),
					'additionalProperties' => false,
				),
			),
			'required'             => array( 'scores', 'first_impression', 'working', 'not_working', 'easy_fixes', 'bottom_line', 'titles' ),
			'additionalProperties' => false,
		);
	}

	/**
	 * Turns Claude's JSON into what the front end shows. The overall score is computed
	 * here (the average), not asked of Claude, so it always matches the table.
	 *
	 * @throws AIPF_Exception When a category score is missing.
	 */
	public static function build_scorecard( array $data, array $categories ): array {
		$rows = array();
		$sum  = 0.0;
		foreach ( $categories as $i => $name ) {
			$item = $data['scores'][ self::category_key( $i ) ] ?? null;
			if ( ! is_array( $item ) || ! is_numeric( $item['score'] ?? null ) ) {
				throw new AIPF_Exception( __( 'Claude returned an incomplete scorecard. Please try again.', 'ai-photo-feedback' ) );
			}
			$score = max( 1.0, min( 10.0, round( (float) $item['score'] * 2 ) / 2 ) );
			$sum  += $score;
			$rows[] = array(
				'name'  => $name,
				'score' => $score,
				'note'  => trim( (string) ( $item['note'] ?? '' ) ),
			);
		}
		$overall = round( $sum / count( $rows ), 1 );

		$strings = static function ( $value, int $max ): array {
			$items = array_map( static fn( $v ) => is_string( $v ) ? trim( $v ) : '', is_array( $value ) ? $value : array() );
			return array_slice( array_values( array_filter( $items, 'strlen' ) ), 0, $max );
		};
		$titles = is_array( $data['titles'] ?? null ) ? $data['titles'] : array();

		return array(
			'categories'       => $rows,
			'overall'          => $overall,
			'label'            => self::score_label( $overall ),
			'band'             => $overall >= 8 ? 'high' : ( $overall >= 6 ? 'mid' : 'low' ),
			'first_impression' => trim( (string) ( $data['first_impression'] ?? '' ) ),
			'working'          => $strings( $data['working'] ?? null, 6 ),
			'not_working'      => $strings( $data['not_working'] ?? null, 6 ),
			'easy_fixes'       => $strings( $data['easy_fixes'] ?? null, 6 ),
			'bottom_line'      => trim( (string) ( $data['bottom_line'] ?? '' ) ),
			'titles'           => array(
				'serious' => $strings( $titles['serious'] ?? null, 3 ),
				'poetic'  => $strings( $titles['poetic'] ?? null, 3 ),
				'funny'   => $strings( $titles['funny'] ?? null, 3 ),
			),
		);
	}

	public static function score_label( float $overall ): string {
		if ( $overall >= 9 ) {
			return __( 'Exceptional image', 'ai-photo-feedback' );
		}
		if ( $overall >= 8 ) {
			return __( 'Strong portfolio image', 'ai-photo-feedback' );
		}
		if ( $overall >= 7 ) {
			return __( 'Solid image', 'ai-photo-feedback' );
		}
		if ( $overall >= 6 ) {
			return __( 'Good start, room to grow', 'ai-photo-feedback' );
		}
		if ( $overall >= 4.5 ) {
			return __( 'Needs work', 'ai-photo-feedback' );
		}
		return __( 'Keep practising', 'ai-photo-feedback' );
	}

	/**
	 * One Messages API call with the photo and the user's text.
	 *
	 * @param array|null $format Structured-output format (output_config.format), or null for free text.
	 * @throws AIPF_Exception With a user-facing message.
	 */
	private static function create_message( string $system, string $image_bytes, string $mime_type, string $prompt, ?array $format = null ) {
		$settings = AIPF_Settings::get();

		$output_config = array( 'effort' => $settings['effort'] );
		if ( null !== $format ) {
			$output_config['format'] = $format;
		}

		$params = array(
			'model'        => $settings['model'],
			'maxTokens'    => self::MAX_TOKENS,
			'outputConfig' => $output_config,
			'messages'     => array(
				array(
					'role'    => 'user',
					'content' => array(
						array(
							'type'   => 'image',
							'source' => array(
								'type'      => 'base64',
								'mediaType' => $mime_type,
								'data'      => base64_encode( $image_bytes ),
							),
						),
						array(
							'type' => 'text',
							'text' => $prompt,
						),
					),
				),
			),
			// If the model declines for policy reasons, let the API retry on its default fallback model.
			'fallbacks'    => 'default',
			'betas'        => array( self::FALLBACK_BETA ),
		);
		if ( '' !== trim( $system ) ) {
			$params['system'] = $system;
		}

		try {
			$message = self::client()->beta->messages->create( ...$params );
		} catch ( AIPF_Exception $e ) {
			throw $e;
		} catch ( Throwable $e ) {
			error_log( 'AI Photo Feedback: ' . self::admin_error_message( $e ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
			throw new AIPF_Exception( self::user_error_message( $e ), 0, $e );
		}

		if ( 'refusal' === $message->stopReason ) {
			throw new AIPF_Exception( __( 'Claude could not give feedback on this image. Please try a different photo.', 'ai-photo-feedback' ) );
		}
		return $message;
	}

	private static function text_of( $message ): string {
		$text = '';
		foreach ( $message->content as $block ) {
			if ( 'text' === $block->type ) {
				$text .= $block->text;
			}
		}
		return $text;
	}

	/** Message for end users: no configuration details. */
	public static function user_error_message( Throwable $e ): string {
		if ( $e instanceof RateLimitException || $e instanceof OverloadedException ) {
			return __( 'The feedback service is busy right now. Please try again in a minute.', 'ai-photo-feedback' );
		}
		if ( $e instanceof ContentTooLargeException || $e instanceof BadRequestException ) {
			return __( 'This image could not be processed. Please try a smaller JPEG or PNG.', 'ai-photo-feedback' );
		}
		if ( $e instanceof APIConnectionException ) {
			return __( 'Could not reach the feedback service. Please try again.', 'ai-photo-feedback' );
		}
		if ( $e instanceof AuthenticationException || $e instanceof PermissionDeniedException
			|| $e instanceof PaymentRequiredException || $e instanceof NotFoundException ) {
			return __( 'Photo feedback is not working right now. Please contact the site administrator.', 'ai-photo-feedback' );
		}
		return __( 'Something went wrong while getting feedback. Please try again.', 'ai-photo-feedback' );
	}

	/** Message for administrators: says what to fix. */
	public static function admin_error_message( Throwable $e ): string {
		if ( $e instanceof AIPF_Exception ) {
			return $e->getMessage();
		}
		if ( $e instanceof AuthenticationException ) {
			return __( 'The API key was rejected. Check that it is correct and not revoked.', 'ai-photo-feedback' );
		}
		if ( $e instanceof PermissionDeniedException || $e instanceof NotFoundException ) {
			return __( 'This API key has no access to the selected model. Try another model or check the key\'s workspace.', 'ai-photo-feedback' );
		}
		if ( $e instanceof PaymentRequiredException ) {
			return __( 'The Claude Console organization has no credits left. Add credits under Billing.', 'ai-photo-feedback' );
		}
		if ( $e instanceof RateLimitException ) {
			return __( 'Rate limited by the Claude API. Try again shortly.', 'ai-photo-feedback' );
		}
		if ( $e instanceof APIConnectionException ) {
			return __( 'Could not connect to the Claude API from this server: ', 'ai-photo-feedback' ) . $e->getMessage();
		}
		if ( $e instanceof APIStatusException ) {
			return sprintf( 'Claude API error (%s): %s', $e->getType() ?? 'unknown', $e->getMessage() );
		}
		return get_class( $e ) . ': ' . $e->getMessage();
	}
}
