<?php
/**
 * Standalone tests for TBT_AI's pure parts (no WordPress).
 *
 *   php tests/test-ai-client.php
 */

if ( 'cli' !== PHP_SAPI ) {
	exit;
}

define( 'ABSPATH', __DIR__ . '/' );

class WP_Error {
	private $code;
	private $message;
	private $data = array();
	public function __construct( $code = '', $message = '', $data = array() ) {
		$this->code    = $code;
		$this->message = $message;
		$this->data    = (array) $data;
	}
	public function get_error_code() { return $this->code; }
	public function get_error_message() { return $this->message; }
	public function add_data( $data ) { $this->data = array_merge( $this->data, (array) $data ); }
	public function get_error_data() { return $this->data; }
}
function is_wp_error( $x ) { return $x instanceof WP_Error; }
function wp_salt( $scheme = 'auth' ) { return 'test-salt-' . $scheme; }

require __DIR__ . '/../includes/class-tbt-ai.php';

$fails = 0;
function check( $label, $cond ) {
	global $fails;
	echo ( $cond ? 'ok   ' : 'FAIL ' ) . $label . "\n";
	if ( ! $cond ) {
		++$fails;
	}
}

// Reasoning-model rule.
foreach ( array( 'gpt-5.6-luna' => true, 'gpt-5-mini' => true, 'o3-mini' => true, 'o4-mini' => true, 'gpt-5.1-chat-latest' => false, 'gpt-4o-mini' => false, 'gpt-4.1-mini' => false, 'claude-haiku-5-5' => false ) as $m => $want ) {
	check( "reasoning($m) = " . var_export( $want, true ), TBT_AI::is_reasoning_model( $m ) === $want );
}

// OpenAI body.
$b = TBT_AI::build_openai_body( 'gpt-5.6-luna', array( 'system' => 'S', 'user' => 'U', 'max_tokens' => 100, 'json' => true ) );
check( 'openai: system + user messages', 2 === count( $b['messages'] ) && 'system' === $b['messages'][0]['role'] && 'U' === $b['messages'][1]['content'] );
check( 'openai: max_completion_tokens', 100 === $b['max_completion_tokens'] );
check( 'openai: json_object', 'json_object' === $b['response_format']['type'] );
check( 'openai: low effort on reasoning model', 'low' === $b['reasoning_effort'] );

$b = TBT_AI::build_openai_body( 'gpt-4o-mini', array( 'user' => 'U', 'json_schema' => array( 'name' => 'cards', 'schema' => array( 'type' => 'object' ) ) ) );
check( 'openai: no effort on gpt-4o-mini', ! isset( $b['reasoning_effort'] ) );
check( 'openai: json_schema strict', 'json_schema' === $b['response_format']['type'] && true === $b['response_format']['json_schema']['strict'] && 'cards' === $b['response_format']['json_schema']['name'] );
check( 'openai: default max tokens', TBT_AI::DEFAULT_MAX_TOKENS === $b['max_completion_tokens'] );

$b = TBT_AI::build_openai_body( 'gpt-5-mini', array( 'user' => 'U', 'reasoning' => '' ) );
check( 'openai: reasoning "" sends no effort', ! isset( $b['reasoning_effort'] ) );

// Anthropic body.
$a = TBT_AI::build_anthropic_body( 'claude-haiku-5-5', array( 'system' => 'S', 'user' => 'U', 'json_schema' => array( 'name' => 'x', 'schema' => array( 'type' => 'object' ) ) ) );
check( 'anthropic: schema → output_config.format', 'json_schema' === $a['output_config']['format']['type'] && array( 'type' => 'object' ) === $a['output_config']['format']['schema'] );
check( 'anthropic: system kept', 'S' === $a['system'] );
check( 'anthropic: one user message', 1 === count( $a['messages'] ) && 'user' === $a['messages'][0]['role'] );

$a = TBT_AI::build_anthropic_body( 'claude-haiku-5-5', array( 'user' => 'U', 'json' => true ) );
check( 'anthropic: json → JSON-only instruction', false !== strpos( $a['system'], 'Return only a JSON object' ) && ! isset( $a['output_config'] ) );

$a = TBT_AI::build_anthropic_body( 'claude-haiku-5-5', array( 'user' => 'U' ) );
check( 'anthropic: no system when none given', ! isset( $a['system'] ) );

// Parsers.
$r = TBT_AI::parse_openai( 200, array( 'choices' => array( array( 'message' => array( 'content' => ' [1] ' ) ) ), 'usage' => array( 'prompt_tokens' => 10, 'completion_tokens' => 5 ) ), 'gpt-5.6-luna' );
check( 'parse_openai: text and tokens', is_array( $r ) && '[1]' === $r['text'] && 10 === $r['input_tokens'] && 5 === $r['output_tokens'] && 'openai' === $r['provider'] );

$r = TBT_AI::parse_openai( 200, array( 'choices' => array( array( 'message' => array( 'content' => '' ), 'finish_reason' => 'length' ) ) ), 'gpt-5.6-luna' );
check( 'parse_openai: empty content is an error', is_wp_error( $r ) && false !== strpos( $r->get_error_message(), 'length' ) );

$r = TBT_AI::parse_openai( 401, array( 'error' => array( 'message' => 'Incorrect API key provided' ) ), 'gpt-5.6-luna' );
check( 'parse_openai: HTTP error message', is_wp_error( $r ) && 'OpenAI HTTP 401: Incorrect API key provided' === $r->get_error_message() );

$r = TBT_AI::parse_anthropic( 200, array( 'content' => array( array( 'type' => 'text', 'text' => '{"a":1}' ) ), 'usage' => array( 'input_tokens' => 7, 'output_tokens' => 3 ) ), 'claude-haiku-5-5' );
check( 'parse_anthropic: text and tokens', is_array( $r ) && '{"a":1}' === $r['text'] && 7 === $r['input_tokens'] && 'anthropic' === $r['provider'] );

$r = TBT_AI::parse_anthropic( 529, array( 'error' => array( 'message' => 'Overloaded' ) ), 'claude-haiku-5-5' );
check( 'parse_anthropic: HTTP error message', is_wp_error( $r ) && 'Anthropic HTTP 529: Overloaded' === $r->get_error_message() );

// Image body (1.8.0).
$ib = TBT_AI::build_openai_image_body( 'gpt-image-2.5-flare', 'A cat', '1024x1024', 'high' );
check( 'image body: model, prompt, n = 1, size', 'gpt-image-2.5-flare' === $ib['model'] && 'A cat' === $ib['prompt'] && 1 === $ib['n'] && '1024x1024' === $ib['size'] );
check( 'image body: quality kept when valid', 'high' === $ib['quality'] );
check( 'image body: webp format keys present', 'webp' === $ib['output_format'] && 82 === $ib['output_compression'] );

$ib = TBT_AI::build_openai_image_body( 'gpt-image-2.5-flare', 'A cat', '1024x1024', 'medium', false );
check( 'image body: no format keys without format', ! isset( $ib['output_format'] ) && ! isset( $ib['output_compression'] ) && 1 === $ib['n'] );

foreach ( array( 'ultra', '', 'HIGH', 'auto' ) as $q ) {
	$ib = TBT_AI::build_openai_image_body( 'm', 'p', '1024x1024', $q );
	check( "image body: quality '$q' → medium", 'medium' === $ib['quality'] );
}
foreach ( array( 'low', 'medium', 'high' ) as $q ) {
	$ib = TBT_AI::build_openai_image_body( 'm', 'p', '1024x1024', $q );
	check( "image body: quality '$q' kept", $q === $ib['quality'] );
}

// Image parser.
$r = TBT_AI::parse_openai_image( 200, array( 'data' => array( array( 'b64_json' => 'AAAA' ) ), 'usage' => array( 'input_tokens' => 40, 'output_tokens' => 272 ) ), 'gpt-image-2.5-flare', 'image/webp' );
check( 'parse_openai_image: success with usage', is_array( $r ) && 'AAAA' === $r['b64'] && 'image/webp' === $r['mime'] && 'openai' === $r['provider'] && 'gpt-image-2.5-flare' === $r['model'] && 40 === $r['input_tokens'] && 272 === $r['output_tokens'] );

$r = TBT_AI::parse_openai_image( 200, array( 'data' => array( array( 'b64_json' => 'BBBB' ) ) ), 'gpt-image-2.5-flare', 'image/png' );
check( 'parse_openai_image: success without usage → tokens 0', is_array( $r ) && 'BBBB' === $r['b64'] && 'image/png' === $r['mime'] && 0 === $r['input_tokens'] && 0 === $r['output_tokens'] );

$r = TBT_AI::parse_openai_image( 200, array( 'data' => array() ), 'gpt-image-2.5-flare', 'image/webp' );
check( 'parse_openai_image: empty data is an error', is_wp_error( $r ) && 'OpenAI returned no image.' === $r->get_error_message() );

$r = TBT_AI::parse_openai_image( 400, array( 'error' => array( 'message' => 'Your request was rejected by the safety system.' ) ), 'gpt-image-2.5-flare', 'image/webp' );
check( 'parse_openai_image: 400 message passes through', is_wp_error( $r ) && 'OpenAI HTTP 400: Your request was rejected by the safety system.' === $r->get_error_message() );

// Gemini images (1.9.0).
check( 'gemini_aspect: 1024x1024 → 1:1', '1:1' === TBT_AI::gemini_aspect( '1024x1024' ) );
check( 'gemini_aspect: 1536x1024 → 3:2', '3:2' === TBT_AI::gemini_aspect( '1536x1024' ) );
check( 'gemini_aspect: 1024x1536 → 2:3', '2:3' === TBT_AI::gemini_aspect( '1024x1536' ) );
check( 'gemini_aspect: 1000x300 (10:3, not offered) → 1:1', '1:1' === TBT_AI::gemini_aspect( '1000x300' ) );
check( 'gemini_aspect: empty → 1:1', '1:1' === TBT_AI::gemini_aspect( '' ) );
check( 'gemini_aspect: garbage → 1:1', '1:1' === TBT_AI::gemini_aspect( 'abc' ) );
check( 'gemini_aspect: 1920x1080 → 16:9', '16:9' === TBT_AI::gemini_aspect( '1920x1080' ) );

$b = TBT_AI::build_gemini_image_body( 'A watercolour fox', '1024x1024', array( 'IMAGE' ) );
check( 'build_gemini_image_body: prompt in contents[0].parts[0].text', 'A watercolour fox' === $b['contents'][0]['parts'][0]['text'] );
check( 'build_gemini_image_body: modalities pass through', array( 'IMAGE' ) === $b['generationConfig']['responseModalities'] );
check( 'build_gemini_image_body: aspect 1:1', '1:1' === $b['generationConfig']['imageConfig']['aspectRatio'] );
check( 'build_gemini_image_body: imageSize 1K', '1K' === $b['generationConfig']['imageConfig']['imageSize'] );
$b = TBT_AI::build_gemini_image_body( 'x', '1024x1024', array( 'a' => 'TEXT', 'b' => 'IMAGE' ) );
check( 'build_gemini_image_body: TEXT+IMAGE as a list', array( 'TEXT', 'IMAGE' ) === $b['generationConfig']['responseModalities'] );

$ok = array(
	'candidates'    => array( array( 'content' => array( 'parts' => array( array( 'inlineData' => array( 'mimeType' => 'image/png', 'data' => 'AAAA' ) ) ) ), 'finishReason' => 'STOP' ) ),
	'usageMetadata' => array( 'promptTokenCount' => 12, 'candidatesTokenCount' => 1290 ),
);
$r  = TBT_AI::parse_gemini_image( 200, $ok, 'gemini-3.1-flash-image' );
check( 'parse_gemini_image: inlineData PNG + usage', is_array( $r ) && 'AAAA' === $r['b64'] && 'image/png' === $r['mime'] && 'gemini' === $r['provider'] && 'gemini-3.1-flash-image' === $r['model'] && 12 === $r['input_tokens'] && 1290 === $r['output_tokens'] );

$r = TBT_AI::parse_gemini_image( 200, array( 'candidates' => array( array( 'content' => array( 'parts' => array( array( 'inline_data' => array( 'mime_type' => 'image/jpeg', 'data' => 'JJJJ' ) ) ) ) ) ) ), 'm' );
check( 'parse_gemini_image: snake-case inline_data JPEG, no usage → 0', is_array( $r ) && 'JJJJ' === $r['b64'] && 'image/jpeg' === $r['mime'] && 0 === $r['input_tokens'] && 0 === $r['output_tokens'] );

$r = TBT_AI::parse_gemini_image( 200, array( 'candidates' => array( array( 'content' => array( 'parts' => array( array( 'text' => 'Here is your picture.' ), array( 'inlineData' => array( 'data' => 'PPPP' ) ), array( 'inlineData' => array( 'data' => 'QQQQ' ) ) ) ) ) ) ), 'm' );
check( 'parse_gemini_image: text part first → first image, mime defaults to PNG', is_array( $r ) && 'PPPP' === $r['b64'] && 'image/png' === $r['mime'] );

$r = TBT_AI::parse_gemini_image( 200, array( 'candidates' => array( array( 'finishReason' => 'SAFETY' ) ) ), 'm' );
check( 'parse_gemini_image: no image + SAFETY', is_wp_error( $r ) && 'tbt_ai_empty' === $r->get_error_code() && 'Gemini returned no image (SAFETY).' === $r->get_error_message() );

$r = TBT_AI::parse_gemini_image( 200, array(), 'm' );
check( 'parse_gemini_image: empty body', is_wp_error( $r ) && 'Gemini returned no image.' === $r->get_error_message() );

$r = TBT_AI::parse_gemini_image( 200, array( 'promptFeedback' => array( 'blockReason' => 'PROHIBITED_CONTENT' ) ), 'm' );
check( 'parse_gemini_image: blockReason', is_wp_error( $r ) && 'tbt_ai_blocked' === $r->get_error_code() && 'Gemini blocked the prompt: PROHIBITED_CONTENT' === $r->get_error_message() );

$r = TBT_AI::parse_gemini_image( 400, array( 'error' => array( 'message' => 'API key not valid. Please pass a valid API key.' ) ), 'm' );
check( 'parse_gemini_image: 400 message passes through', is_wp_error( $r ) && 'Gemini HTTP 400: API key not valid. Please pass a valid API key.' === $r->get_error_message() );

check( 'normalise_image_provider: missing → openai', 'openai' === TBT_AI::normalise_image_provider( null ) && 'openai' === TBT_AI::normalise_image_provider( '' ) );
check( 'normalise_image_provider: unknown → openai', 'openai' === TBT_AI::normalise_image_provider( 'midjourney' ) );
check( 'normalise_image_provider: gemini / openai kept', 'gemini' === TBT_AI::normalise_image_provider( 'gemini' ) && 'openai' === TBT_AI::normalise_image_provider( 'openai' ) );
check( 'GEMINI_ENDPOINT is v1 and keyless', 'https://generativelanguage.googleapis.com/v1/models/' === TBT_AI::GEMINI_ENDPOINT );

// Slots.
check( 'image_slots ⊆ text_slots', array() === array_diff( array_keys( TBT_AI::image_slots() ), array_keys( TBT_AI::text_slots() ) ) );
check( 'text_slots: paraphrase is last', 'paraphrase' === array_key_last( TBT_AI::text_slots() ) );
check( 'audio_slots: paraphrase is last', 'paraphrase' === array_key_last( TBT_AI::audio_slots() ) );

// Cost.
$prices = array( 'gpt-5.6-luna' => array( 'in' => 0.20, 'out' => 1.20 ) );
check( 'cost: 1M in + 1M out = $1.40', abs( TBT_AI::cost( 'gpt-5.6-luna', 1000000, 1000000, $prices ) - 1.40 ) < 1e-9 );
check( 'cost: unpriced model is null', null === TBT_AI::cost( 'gpt-4o-mini', 10, 10, $prices ) );

// Encryption round trip.
if ( function_exists( 'openssl_encrypt' ) ) {
	$enc = TBT_AI::encrypt( 'sk-test-1234' );
	check( 'encrypt: stored form is not the key', 0 === strpos( $enc, 'enc:' ) && false === strpos( $enc, 'sk-test' ) );
	check( 'decrypt: round trip', 'sk-test-1234' === TBT_AI::decrypt( $enc ) );
	check( 'decrypt: garbage → empty', '' === TBT_AI::decrypt( 'enc:@@@' ) );
}
check( 'decrypt: plain stored key passes through', 'sk-plain' === TBT_AI::decrypt( 'sk-plain' ) );
check( 'encrypt: empty stays empty', '' === TBT_AI::encrypt( '' ) );

echo $fails ? "\n{$fails} FAILED\n" : "\nAll passed\n";
exit( $fails ? 1 : 0 );
