<?php
/**
 * "Photo reviews" column in Users → All Users: each user's running total and today's count.
 * Sortable by total; users who have never used the service sort as 0.
 */

defined( 'ABSPATH' ) || exit;

final class AIPF_Users_Column {

	private const COLUMN = 'aipf_reviews';

	public static function init(): void {
		add_filter( 'manage_users_columns', array( self::class, 'add_column' ) );
		add_filter( 'manage_users_custom_column', array( self::class, 'render' ), 10, 3 );
		add_filter( 'manage_users_sortable_columns', array( self::class, 'sortable' ) );
		add_action( 'pre_get_users', array( self::class, 'sort' ) );
	}

	public static function add_column( array $columns ): array {
		$columns[ self::COLUMN ] = __( 'Photo reviews', 'ai-photo-feedback' );
		return $columns;
	}

	/** @param string $output */
	public static function render( $output, $column, $user_id ) {
		if ( self::COLUMN !== $column ) {
			return $output;
		}
		$total = AIPF_Rest_Controller::total( (int) $user_id );
		$today = AIPF_Rest_Controller::used_today( (int) $user_id );
		$html  = esc_html( number_format_i18n( $total ) );
		if ( $today > 0 ) {
			/* translators: %s: number of reviews today */
			$html .= '<br /><span class="description">' . esc_html( sprintf( __( '%s today', 'ai-photo-feedback' ), number_format_i18n( $today ) ) ) . '</span>';
		}
		return $html;
	}

	public static function sortable( array $columns ): array {
		$columns[ self::COLUMN ] = array( self::COLUMN, true ); // First click sorts highest first.
		return $columns;
	}

	public static function sort( WP_User_Query $query ): void {
		if ( ! is_admin() || self::COLUMN !== $query->get( 'orderby' ) ) {
			return;
		}
		// The NOT EXISTS clause keeps users without the meta in the list instead of dropping them.
		$query->set(
			'meta_query',
			array(
				'relation'   => 'OR',
				'aipf_total' => array(
					'key'     => AIPF_Rest_Controller::TOTAL_META,
					'compare' => 'EXISTS',
					'type'    => 'NUMERIC',
				),
				array(
					'key'     => AIPF_Rest_Controller::TOTAL_META,
					'compare' => 'NOT EXISTS',
				),
			)
		);
		$query->set( 'orderby', 'aipf_total' );
	}
}
