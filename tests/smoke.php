<?php
/**
 * Smoke test for AIPF_Feedback_Service without WordPress or network access.
 * Stubs the few WP functions the service uses and mocks HTTP with Guzzle's MockHandler.
 *
 * Run: php tests/smoke.php
 */

use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;

define( 'ABSPATH', '/' );
define( 'AIPF_ANTHROPIC_API_KEY', 'sk-ant-test' );

$GLOBALS['aipf_test'] = array(
	'options' => array(
		'model'         => 'claude-opus-5-5',
		'effort'        => 'medium',
		'system_prompt' => 'SYS',
		'critique_prompt' => 'CRIT',
	),
	'history' => array(),
	'mock'    => null,
);

function __( $s ) { return $s; }
function sanitize_text_field( $s ) { return trim( $s ); }
function get_option( $k, $d ) { return $GLOBALS['aipf_test']['options']; }
function wp_parse_args( $a, $d ) { return array_merge( $d, $a ); }
function apply_filters( $name, $value ) {
	$stack = HandlerStack::create( $GLOBALS['aipf_test']['mock'] );
	$stack->push( Middleware::history( $GLOBALS['aipf_test']['history'] ) );
	return $value + array( 'handler' => $stack );
}

$root = dirname( __DIR__ );
require $root . '/vendor/autoload.php';
require $root . '/includes/class-aipf-settings.php';
require $root . '/includes/class-aipf-feedback-service.php';

ini_set( 'error_log', '/dev/null' );

$failures = 0;
function check( string $label, bool $ok ): void {
	global $failures;
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . $label . "\n";
	$failures += $ok ? 0 : 1;
}
function respond( int $status, array $json ): void {
	$GLOBALS['aipf_test']['mock']    = new MockHandler( array( new Response( $status, array( 'content-type' => 'application/json' ), json_encode( $json ) ) ) );
	$GLOBALS['aipf_test']['history'] = array();
}

$message = array(
	'id'            => 'msg_1',
	'type'          => 'message',
	'role'          => 'assistant',
	'model'         => 'claude-opus-5-5',
	'content'       => array( array( 'type' => 'text', 'text' => "## Nice\n- good light" ) ),
	'stop_reason'   => 'end_turn',
	'stop_sequence' => null,
	'usage'         => array( 'input_tokens' => 1, 'output_tokens' => 1 ),
);

// 1. Successful request: check what is sent and what comes back.
respond( 200, $message );
$result = AIPF_Feedback_Service::get_feedback( 'img-bytes', 'image/png', 'How is the light?' );
$req    = $GLOBALS['aipf_test']['history'][0]['request'];
$body   = json_decode( (string) $req->getBody(), true );
$image  = $body['messages'][0]['content'][0];

check( 'posts to /v1/messages', '/v1/messages' === $req->getUri()->getPath() );
check( 'sends fallback beta header', str_contains( $req->getHeaderLine( 'anthropic-beta' ), 'server-side-fallback-2026-07-01' ) );
check( 'sends the configured key', str_contains( $req->getHeaderLine( 'Authorization' ), 'sk-ant-test' ) );
check( 'model, effort, fallbacks, system', 'claude-opus-5-5' === $body['model'] && 'medium' === $body['output_config']['effort'] && 'default' === $body['fallbacks'] && 'SYS' === $body['system'] );
check( 'image block is base64 with media_type', 'image' === $image['type'] && 'image/png' === $image['source']['media_type'] && base64_encode( 'img-bytes' ) === $image['source']['data'] );
check( 'user prompt follows the image', 'How is the light?' === $body['messages'][0]['content'][1]['text'] );
check( 'returns feedback text', "## Nice\n- good light" === $result['feedback'] && false === $result['truncated'] );

// 1b. "Thorough critique" uses its own system prompt; unknown tones fall back to gentle.
respond( 200, $message );
AIPF_Feedback_Service::get_feedback( 'x', 'image/png', 'p', 'thorough' );
check( 'thorough tone sends the critique prompt', 'CRIT' === json_decode( (string) $GLOBALS['aipf_test']['history'][0]['request']->getBody(), true )['system'] );
respond( 200, $message );
AIPF_Feedback_Service::get_feedback( 'x', 'image/png', 'p', 'bogus' );
check( 'unknown tone falls back to gentle', 'SYS' === json_decode( (string) $GLOBALS['aipf_test']['history'][0]['request']->getBody(), true )['system'] );

// 2. max_tokens is reported as truncated.
respond( 200, array_merge( $message, array( 'stop_reason' => 'max_tokens' ) ) );
check( 'max_tokens -> truncated', true === AIPF_Feedback_Service::get_feedback( 'x', 'image/png', 'p' )['truncated'] );

// 3. Refusal and API errors become user-safe AIPF_Exception messages.
$cases = array(
	'refusal'     => array( 200, array_merge( $message, array( 'stop_reason' => 'refusal', 'content' => array() ) ) ),
	'401'         => array( 401, array( 'type' => 'error', 'error' => array( 'type' => 'authentication_error', 'message' => 'invalid key' ) ) ),
	'400'         => array( 400, array( 'type' => 'error', 'error' => array( 'type' => 'invalid_request_error', 'message' => 'bad image' ) ) ),
);
foreach ( $cases as $label => [ $status, $json ] ) {
	respond( $status, $json );
	try {
		AIPF_Feedback_Service::get_feedback( 'x', 'image/png', 'p' );
		check( "$label throws", false );
	} catch ( AIPF_Exception $e ) {
		check( "$label -> \"{$e->getMessage()}\"", ! str_contains( $e->getMessage(), 'invalid key' ) );
	}
}

// 4. Scorecard: structured-output request, clamping/rounding and the computed overall score.
$scorecard_json = array(
	'scores'           => array(
		'cat_1' => array( 'score' => 11, 'note' => 'Strong frame.' ),   // clamped to 10
		'cat_2' => array( 'score' => 7.3, 'note' => 'Good contrast.' ),  // rounded to 7.5
		'cat_3' => array( 'score' => 8, 'note' => 'Natural moment.' ),
		'cat_4' => array( 'score' => 7, 'note' => 'Quiet story.' ),
		'cat_5' => array( 'score' => 6.5, 'note' => 'Calm mood.' ),
	),
	'first_impression' => 'A boy and his bike in an archway.',
	'working'          => array( 'Frame', ' ', 'Light' ),
	'not_working'      => array( 'Small subject' ),
	'easy_fixes'       => array( 'Crop left' ),
	'bottom_line'      => 'Strong bones.',
	'titles'           => array(
		'serious' => array( 'a', 'b', 'c', 'd' ),
		'poetic'  => array( 'e' ),
		'funny'   => array(),
	),
);
respond( 200, array_merge( $message, array( 'content' => array( array( 'type' => 'text', 'text' => json_encode( $scorecard_json ) ) ) ) ) );
$sc   = AIPF_Feedback_Service::get_scorecard( 'img', 'image/jpeg', 'Score it' );
$body = json_decode( (string) $GLOBALS['aipf_test']['history'][0]['request']->getBody(), true );
$fmt  = $body['output_config']['format'] ?? array();

check( 'scorecard sends json_schema format', 'json_schema' === ( $fmt['type'] ?? '' ) && false === $fmt['schema']['additionalProperties'] );
check( 'schema has one entry per category', array( 'cat_1', 'cat_2', 'cat_3', 'cat_4', 'cat_5' ) === $fmt['schema']['properties']['scores']['required'] );
check( 'system prompt names the categories', str_contains( $body['system'], 'cat_1 = Composition' ) && str_contains( $body['system'], 'cat_5 = Emotional impact' ) );
check( 'scores clamped and rounded to 0.5', array( 10.0, 7.5, 8.0, 7.0, 6.5 ) === array_column( $sc['categories'], 'score' ) );
check( 'overall is the average (7.8) with label and band', 7.8 === $sc['overall'] && 'Solid image' === $sc['label'] && 'mid' === $sc['band'] );
check( 'empty list items dropped, titles capped at 3', array( 'Frame', 'Light' ) === $sc['working'] && 3 === count( $sc['titles']['serious'] ) );

respond( 200, array_merge( $message, array( 'content' => array( array( 'type' => 'text', 'text' => '{"scores":{}}' ) ) ) ) );
try {
	AIPF_Feedback_Service::get_scorecard( 'img', 'image/jpeg', 'p' );
	check( 'incomplete scorecard throws', false );
} catch ( AIPF_Exception $e ) {
	check( 'incomplete scorecard throws', true );
}

exit( $failures ? 1 : 0 );
