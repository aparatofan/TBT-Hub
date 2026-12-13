<?php
/**
 * TBT AI — one place for every AI key on the site, a shared client, and a
 * usage log (Hub 1.7.0). Images through OpenAI since 1.8.0, and through
 * Google Gemini per image slot since 1.9.0.
 *
 * Tools call TBT_AI::text( '<slot>', [...] ) when TBT_AI::has_key( '<slot>' )
 * is true, and keep their own code path otherwise. Each slot has its own
 * OpenAI key, so spend can be split per tool. When OpenAI fails, one attempt
 * goes to the backup provider (Anthropic) if a backup key is set.
 *
 * Keys never leave the server: they are encrypted at rest when OpenSSL is
 * available, never printed, never logged. The log stores counts only — no
 * prompts, no outputs.
 */

defined( 'ABSPATH' ) || exit;

class TBT_AI {

	const OPTION                 = 'tbt_hub_ai_keys';
	const OPENAI_ENDPOINT        = 'https://api.openai.com/v1/chat/completions';
	const OPENAI_IMAGES_ENDPOINT = 'https://api.openai.com/v1/images/generations';
	const OPENAI_MODELS_ENDPOINT = 'https://api.openai.com/v1/models/';
	const ANTHROPIC_ENDPOINT     = 'https://api.anthropic.com/v1/messages';
	const ANTHROPIC_VERSION      = '2023-06-01';
	const ELEVENLABS_USER        = 'https://api.elevenlabs.io/v1/user';
	const GEMINI_ENDPOINT        = 'https://generativelanguage.googleapis.com/v1/models/';
	const DEFAULT_GEMINI_IMAGE_MODEL = 'gemini-3.1-flash-image';
	const DEFAULT_BACKUP_MODEL   = 'claude-haiku-5-5';
	const DEFAULT_IMAGE_MODEL    = 'gpt-image-2.5-flare'; // Admin placeholder and test() only.
	const DEFAULT_IMAGE_SIZE     = '1024x1024';
	const DEFAULT_IMAGE_TIMEOUT  = 150;
	const DEFAULT_TIMEOUT        = 120;
	const DEFAULT_MAX_TOKENS     = 4096;
	const LOG_TABLE              = 'tbt_ai_log';
	const PRUNE_HOOK             = 'tbt_hub_ai_log_prune';
	const LOG_MONTHS             = 13;

	/**
	 * Text slots, in display order. Slugs are data contracts: never rename.
	 *
	 * @return array<string,string> slug => label
	 */
	public static function text_slots() {
		return array(
			'swipe'         => 'Swipe',
			'drill'         => 'Translation Drill',
			'dictionary'    => 'Dictionary',
			'matching_game' => 'Matching Game',
			'flashcards'    => 'Flashcards',
			'notes_ask_ai'  => 'Notes — Ask AI',
			'notes_cards'   => 'Notes — Expression cards',
			'speaking_cards' => 'Speaking Cards',
			'paraphrase'     => 'Paraphrase',
		);
	}

	/**
	 * Image slots, in display order (1.8.0). Each slug must also be a text
	 * slot: an OpenAI image slot uses the text key of the same slug; a Gemini
	 * one (1.9.0) uses the one Google key.
	 *
	 * @return array<string,string>
	 */
	public static function image_slots() {
		return array( 'speaking_cards' => 'Speaking Cards' );
	}

	/**
	 * Image providers (1.9.0). Slugs are stored in image[slot][provider].
	 *
	 * @return array<string,string> slug => label
	 */
	public static function image_providers() {
		return array(
			'openai' => 'OpenAI',
			'gemini' => 'Google Gemini',
		);
	}

	/**
	 * A stored provider value as a known slug: anything unknown or missing
	 * (settings saved before 1.9.0) reads as 'openai'.
	 *
	 * @param mixed $value Stored value.
	 * @return string 'openai' | 'gemini'
	 */
	public static function normalise_image_provider( $value ) {
		$value = is_string( $value ) ? strtolower( trim( $value ) ) : '';
		return isset( self::image_providers()[ $value ] ) ? $value : 'openai';
	}

	/**
	 * @return string[] Allowed image qualities.
	 */
	public static function image_qualities() {
		return array( 'low', 'medium', 'high' );
	}

	/**
	 * ElevenLabs slots, in display order.
	 *
	 * @return array<string,string>
	 */
	public static function audio_slots() {
		return array(
			'flashcards' => 'Flashcards',
			'fill'       => 'Fill',
			'drill'      => 'Translation Drill',
			'dictionary' => 'Dictionary',
			'notes'      => 'Notes',
			'paraphrase' => 'Paraphrase',
		);
	}

	/* ------------------------------------------------------------------ *
	 * Settings
	 * ------------------------------------------------------------------ */

	/**
	 * The stored settings, with every slot present.
	 *
	 * @return array
	 */
	public static function settings() {
		$stored = get_option( self::OPTION, array() );
		$stored = is_array( $stored ) ? $stored : array();

		$out = array(
			'backup' => array(
				'anthropic_key' => '',
				'model'         => self::DEFAULT_BACKUP_MODEL,
			),
			'gemini' => array( 'key' => '' ),
			'text'   => array(),
			'audio'  => array(),
			'image'  => array(),
			'prices' => array(
				'gpt-5.6-luna' => array(
					'in'  => 0.20,
					'out' => 1.20,
				),
			),
		);

		if ( isset( $stored['backup'] ) && is_array( $stored['backup'] ) ) {
			$out['backup'] = array_merge( $out['backup'], $stored['backup'] );
		}
		if ( isset( $stored['gemini'] ) && is_array( $stored['gemini'] ) ) {
			$out['gemini'] = array_merge( $out['gemini'], $stored['gemini'] );
		}
		foreach ( self::text_slots() as $slot => $label ) {
			$row                  = isset( $stored['text'][ $slot ] ) && is_array( $stored['text'][ $slot ] ) ? $stored['text'][ $slot ] : array();
			$out['text'][ $slot ] = array_merge(
				array(
					'key'   => '',
					'model' => '',
				),
				$row
			);
		}
		foreach ( self::audio_slots() as $slot => $label ) {
			$row                   = isset( $stored['audio'][ $slot ] ) && is_array( $stored['audio'][ $slot ] ) ? $stored['audio'][ $slot ] : array();
			$out['audio'][ $slot ] = array_merge( array( 'key' => '' ), $row );
		}
		foreach ( self::image_slots() as $slot => $label ) {
			$row                   = isset( $stored['image'][ $slot ] ) && is_array( $stored['image'][ $slot ] ) ? $stored['image'][ $slot ] : array();
			$out['image'][ $slot ] = array_merge(
				array(
					'provider' => 'openai',
					'model'    => '',
					'quality'  => '',
				),
				$row
			);
			$out['image'][ $slot ]['provider'] = self::normalise_image_provider( $out['image'][ $slot ]['provider'] );
		}
		if ( isset( $stored['prices'] ) && is_array( $stored['prices'] ) ) {
			$out['prices'] = $stored['prices'];
		}

		return $out;
	}

	/**
	 * @param array $settings Full settings array (keys already encrypted).
	 */
	public static function save_settings( array $settings ) {
		// autoload = no: the keys are needed only when a tool calls the API.
		if ( false === get_option( self::OPTION, false ) ) {
			add_option( self::OPTION, $settings, '', 'no' );
		} else {
			update_option( self::OPTION, $settings, false );
		}
	}

	/* ------------------------------------------------------------------ *
	 * Encryption at rest
	 * ------------------------------------------------------------------ */

	/**
	 * @param string $plain Key as typed.
	 * @return string Stored form: "enc:<base64>" with OpenSSL, else the key.
	 */
	public static function encrypt( $plain ) {
		$plain = (string) $plain;
		if ( '' === $plain || ! function_exists( 'openssl_encrypt' ) ) {
			return $plain;
		}
		$iv     = random_bytes( 16 );
		$cipher = openssl_encrypt( $plain, 'aes-256-cbc', self::crypto_key(), OPENSSL_RAW_DATA, $iv );
		if ( false === $cipher ) {
			return $plain;
		}
		return 'enc:' . base64_encode( $iv . $cipher );
	}

	/**
	 * @param string $stored Stored form.
	 * @return string The key, or '' when it cannot be read (e.g. salts changed).
	 */
	public static function decrypt( $stored ) {
		$stored = (string) $stored;
		if ( 0 !== strpos( $stored, 'enc:' ) ) {
			return $stored;
		}
		if ( ! function_exists( 'openssl_decrypt' ) ) {
			return '';
		}
		$raw = base64_decode( substr( $stored, 4 ), true );
		if ( false === $raw || strlen( $raw ) < 17 ) {
			return '';
		}
		$plain = openssl_decrypt( substr( $raw, 16 ), 'aes-256-cbc', self::crypto_key(), OPENSSL_RAW_DATA, substr( $raw, 0, 16 ) );
		return false === $plain ? '' : $plain;
	}

	private static function crypto_key() {
		return hash( 'sha256', wp_salt( 'auth' ) . '|tbt-hub-ai', true );
	}

	/**
	 * "•••• abcd" for the admin page. Never the key itself.
	 *
	 * @param string $stored Stored form.
	 * @return string '' when no key is stored.
	 */
	public static function mask( $stored ) {
		if ( '' === (string) $stored ) {
			return '';
		}
		$plain = self::decrypt( $stored );
		if ( '' === $plain ) {
			return '?';
		}
		return '•••• ' . substr( $plain, -4 );
	}

	/* ------------------------------------------------------------------ *
	 * Public getters
	 * ------------------------------------------------------------------ */

	public static function has_key( $slot ) {
		return '' !== self::key( $slot );
	}

	public static function key( $slot ) {
		$s = self::settings();
		return isset( $s['text'][ $slot ] ) ? self::decrypt( $s['text'][ $slot ]['key'] ) : '';
	}

	public static function model( $slot ) {
		$s = self::settings();
		return isset( $s['text'][ $slot ] ) ? trim( (string) $s['text'][ $slot ]['model'] ) : '';
	}

	public static function audio_key( $slot ) {
		$s = self::settings();
		return isset( $s['audio'][ $slot ] ) ? self::decrypt( $s['audio'][ $slot ]['key'] ) : '';
	}

	/**
	 * The one Google key for every Gemini image slot (1.9.0).
	 */
	public static function gemini_key() {
		$s = self::settings();
		return self::decrypt( $s['gemini']['key'] );
	}

	/**
	 * @return string 'openai' | 'gemini'
	 */
	public static function image_provider( $slot ) {
		$s = self::settings();
		return self::normalise_image_provider( isset( $s['image'][ $slot ]['provider'] ) ? $s['image'][ $slot ]['provider'] : '' );
	}

	/**
	 * An OpenAI image slot uses the text key of the same slug; a Gemini one
	 * uses the Google key.
	 */
	public static function has_image_key( $slot ) {
		if ( ! isset( self::image_slots()[ $slot ] ) ) {
			return false;
		}
		if ( 'gemini' === self::image_provider( $slot ) ) {
			return '' !== self::gemini_key();
		}
		return self::has_key( $slot );
	}

	public static function image_model( $slot ) {
		$s = self::settings();
		return isset( $s['image'][ $slot ] ) ? trim( (string) $s['image'][ $slot ]['model'] ) : '';
	}

	/**
	 * @return string 'low' | 'medium' | 'high', or '' when unset.
	 */
	public static function image_quality( $slot ) {
		$s       = self::settings();
		$quality = isset( $s['image'][ $slot ] ) ? (string) $s['image'][ $slot ]['quality'] : '';
		return in_array( $quality, self::image_qualities(), true ) ? $quality : '';
	}

	public static function backup_key() {
		$s = self::settings();
		return self::decrypt( $s['backup']['anthropic_key'] );
	}

	public static function backup_model() {
		$s     = self::settings();
		$model = trim( (string) $s['backup']['model'] );
		return '' !== $model ? $model : self::DEFAULT_BACKUP_MODEL;
	}

	/* ------------------------------------------------------------------ *
	 * The client
	 * ------------------------------------------------------------------ */

	/**
	 * Send one prompt for a tool, with backup.
	 *
	 * @param string $slot Text slot.
	 * @param array  $args {
	 *     @type string $user          Required. The user message.
	 *     @type string $system        Optional system/developer text.
	 *     @type int    $max_tokens    Default 4096.
	 *     @type bool   $json          Plain JSON object output.
	 *     @type array  $json_schema   ['name' => string, 'schema' => array].
	 *     @type int    $timeout       Seconds, default 120.
	 *     @type string $reasoning     'low' (default) | 'medium' | 'high' | ''.
	 *     @type string $default_model Used when the slot has no model set.
	 * }
	 * @return array|WP_Error ['text','provider','model','input_tokens','output_tokens']
	 */
	public static function text( $slot, array $args ) {
		$key = self::key( $slot );
		if ( '' === $key ) {
			return new WP_Error( 'tbt_ai_no_key', sprintf( 'No AI key for "%s" in TBT → AI Keys.', $slot ) );
		}
		$model = self::model( $slot );
		if ( '' === $model && ! empty( $args['default_model'] ) ) {
			$model = (string) $args['default_model'];
		}
		if ( '' === $model ) {
			return new WP_Error( 'tbt_ai_no_model', sprintf( 'No model for "%s" in TBT → AI Keys.', $slot ) );
		}
		if ( ! isset( $args['user'] ) || '' === (string) $args['user'] ) {
			return new WP_Error( 'tbt_ai_no_prompt', 'Empty prompt.' );
		}

		$primary = self::openai_call( $key, $model, $args );
		self::log_attempt( $slot, 'openai', $model, $primary );

		if ( ! is_wp_error( $primary['result'] ) ) {
			return $primary['result'];
		}

		$backup_key = self::backup_key();
		if ( '' === $backup_key ) {
			return $primary['result'];
		}

		$backup_model = self::backup_model();
		$backup       = self::anthropic_call( $backup_key, $backup_model, $args );
		self::log_attempt( $slot, 'anthropic', $backup_model, $backup );

		if ( ! is_wp_error( $backup['result'] ) ) {
			return $backup['result'];
		}

		$error = $primary['result'];
		$error->add_data(
			array(
				'backup_error' => $backup['result']->get_error_message(),
			)
		);
		return $error;
	}

	/**
	 * One OpenAI Chat Completions call, with the reasoning-effort retry.
	 *
	 * @return array ['result' => array|WP_Error, 'http' => int, 'ms' => int]
	 */
	public static function openai_call( $key, $model, array $args ) {
		$timeout = isset( $args['timeout'] ) ? max( 10, (int) $args['timeout'] ) : self::DEFAULT_TIMEOUT;
		$body    = self::build_openai_body( $model, $args );
		$start   = microtime( true );

		$response = self::post( self::OPENAI_ENDPOINT, array( 'Authorization' => 'Bearer ' . $key ), $body, $timeout );

		if ( isset( $body['reasoning_effort'] ) && ! is_wp_error( $response )
			&& 400 === (int) wp_remote_retrieve_response_code( $response )
			&& false !== stripos( wp_remote_retrieve_body( $response ), 'reasoning' ) ) {
			unset( $body['reasoning_effort'] );
			$response = self::post( self::OPENAI_ENDPOINT, array( 'Authorization' => 'Bearer ' . $key ), $body, $timeout );
		}

		$ms = (int) round( ( microtime( true ) - $start ) * 1000 );

		if ( is_wp_error( $response ) ) {
			return array(
				'result' => new WP_Error( 'tbt_ai_http', 'OpenAI: ' . $response->get_error_message() ),
				'http'   => 0,
				'ms'     => $ms,
			);
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$data = json_decode( wp_remote_retrieve_body( $response ), true );

		return array(
			'result' => self::parse_openai( $code, is_array( $data ) ? $data : array(), $model ),
			'http'   => $code,
			'ms'     => $ms,
		);
	}

	/**
	 * One Anthropic Messages call.
	 *
	 * @return array ['result' => array|WP_Error, 'http' => int, 'ms' => int]
	 */
	public static function anthropic_call( $key, $model, array $args ) {
		$timeout = isset( $args['timeout'] ) ? max( 10, (int) $args['timeout'] ) : self::DEFAULT_TIMEOUT;
		$start   = microtime( true );

		$response = self::post(
			self::ANTHROPIC_ENDPOINT,
			array(
				'x-api-key'         => $key,
				'anthropic-version' => self::ANTHROPIC_VERSION,
			),
			self::build_anthropic_body( $model, $args ),
			$timeout
		);

		$ms = (int) round( ( microtime( true ) - $start ) * 1000 );

		if ( is_wp_error( $response ) ) {
			return array(
				'result' => new WP_Error( 'tbt_ai_http', 'Anthropic: ' . $response->get_error_message() ),
				'http'   => 0,
				'ms'     => $ms,
			);
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$data = json_decode( wp_remote_retrieve_body( $response ), true );

		return array(
			'result' => self::parse_anthropic( $code, is_array( $data ) ? $data : array(), $model ),
			'http'   => $code,
			'ms'     => $ms,
		);
	}

	/**
	 * Generate one picture for a tool. OpenAI only: there is no backup.
	 * The image data is returned to the caller and never logged or stored.
	 *
	 * @param string $slot Image slot.
	 * @param array  $args {
	 *     @type string $prompt        Required.
	 *     @type string $size          Default '1024x1024'.
	 *     @type string $quality       Overrides the slot's quality.
	 *     @type string $default_model Used when the slot has no model.
	 *     @type int    $timeout       Seconds, default 150.
	 * }
	 * @return array|WP_Error [ 'b64', 'mime', 'provider' => 'openai'|'gemini',
	 *                          'model', 'input_tokens', 'output_tokens' ]
	 */
	public static function image( $slot, array $args ) {
		if ( 'gemini' === self::image_provider( $slot ) ) {
			return self::gemini_image( $slot, $args );
		}

		$key = isset( self::image_slots()[ $slot ] ) ? self::key( $slot ) : '';
		if ( '' === $key ) {
			return new WP_Error( 'tbt_ai_no_key', sprintf( 'No AI key for "%s" in TBT → AI Keys.', $slot ) );
		}
		$model = self::image_model( $slot );
		if ( '' === $model && ! empty( $args['default_model'] ) ) {
			$model = (string) $args['default_model'];
		}
		if ( '' === $model ) {
			return new WP_Error( 'tbt_ai_no_model', sprintf( 'No image model for "%s" in TBT → AI Keys.', $slot ) );
		}
		$prompt = isset( $args['prompt'] ) ? trim( (string) $args['prompt'] ) : '';
		if ( '' === $prompt ) {
			return new WP_Error( 'tbt_ai_no_prompt', 'Empty prompt.' );
		}

		$quality = ! empty( $args['quality'] ) ? (string) $args['quality'] : self::image_quality( $slot );
		$size    = ! empty( $args['size'] ) ? (string) $args['size'] : self::DEFAULT_IMAGE_SIZE;
		$timeout = isset( $args['timeout'] ) ? max( 10, (int) $args['timeout'] ) : self::DEFAULT_IMAGE_TIMEOUT;
		$headers = array( 'Authorization' => 'Bearer ' . $key );
		$mime    = 'image/webp';
		$start   = microtime( true );

		$response = self::post( self::OPENAI_IMAGES_ENDPOINT, $headers, self::build_openai_image_body( $model, $prompt, $size, $quality, true ), $timeout );

		// A model that rejects the WebP options gets one PNG retry.
		if ( ! is_wp_error( $response ) && 400 === (int) wp_remote_retrieve_response_code( $response ) ) {
			$err = json_decode( wp_remote_retrieve_body( $response ), true );
			$msg = isset( $err['error']['message'] ) ? (string) $err['error']['message'] : '';
			if ( false !== stripos( $msg, 'output_format' ) || false !== stripos( $msg, 'output_compression' ) ) {
				$mime     = 'image/png';
				$response = self::post( self::OPENAI_IMAGES_ENDPOINT, $headers, self::build_openai_image_body( $model, $prompt, $size, $quality, false ), $timeout );
			}
		}

		$ms = (int) round( ( microtime( true ) - $start ) * 1000 );

		if ( is_wp_error( $response ) ) {
			$call = array(
				'result' => new WP_Error( 'tbt_ai_http', 'OpenAI: ' . $response->get_error_message() ),
				'http'   => 0,
				'ms'     => $ms,
			);
		} else {
			$code = (int) wp_remote_retrieve_response_code( $response );
			$data = json_decode( wp_remote_retrieve_body( $response ), true );
			$call = array(
				'result' => self::parse_openai_image( $code, is_array( $data ) ? $data : array(), $model, $mime ),
				'http'   => $code,
				'ms'     => $ms,
			);
			unset( $data, $response );
		}

		// log_attempt() records counts only; the base64 never reaches the log.
		self::log_attempt( 'image:' . $slot, 'openai', $model, $call );

		return $call['result'];
	}

	/**
	 * One picture from Google Gemini (1.9.0). Ignores default_model (an
	 * OpenAI name) and quality (OpenAI only). No fallback to OpenAI.
	 *
	 * @return array|WP_Error Same shape as image().
	 */
	private static function gemini_image( $slot, array $args ) {
		$key = isset( self::image_slots()[ $slot ] ) ? self::gemini_key() : '';
		if ( '' === $key ) {
			return new WP_Error( 'tbt_ai_no_key', 'No Google (Gemini) key in TBT → AI Keys.' );
		}
		$model = self::image_model( $slot );
		if ( '' === $model ) {
			$model = self::DEFAULT_GEMINI_IMAGE_MODEL;
		}
		$prompt = isset( $args['prompt'] ) ? trim( (string) $args['prompt'] ) : '';
		if ( '' === $prompt ) {
			return new WP_Error( 'tbt_ai_no_prompt', 'Empty prompt.' );
		}

		$size    = ! empty( $args['size'] ) ? (string) $args['size'] : self::DEFAULT_IMAGE_SIZE;
		$timeout = isset( $args['timeout'] ) ? max( 10, (int) $args['timeout'] ) : self::DEFAULT_IMAGE_TIMEOUT;
		// The key goes in a header, never in the URL.
		$headers = array( 'x-goog-api-key' => $key );
		$url     = self::GEMINI_ENDPOINT . rawurlencode( $model ) . ':generateContent';
		$start   = microtime( true );

		$response = self::post( $url, $headers, self::build_gemini_image_body( $prompt, $size, array( 'IMAGE' ) ), $timeout );

		// A model that needs text and image modalities together gets one retry.
		if ( ! is_wp_error( $response ) && 400 === (int) wp_remote_retrieve_response_code( $response ) ) {
			$err = json_decode( wp_remote_retrieve_body( $response ), true );
			$msg = isset( $err['error']['message'] ) ? (string) $err['error']['message'] : '';
			if ( false !== stripos( $msg, 'modalit' ) ) {
				$response = self::post( $url, $headers, self::build_gemini_image_body( $prompt, $size, array( 'TEXT', 'IMAGE' ) ), $timeout );
			}
		}

		$ms = (int) round( ( microtime( true ) - $start ) * 1000 );

		if ( is_wp_error( $response ) ) {
			$call = array(
				'result' => new WP_Error( 'tbt_ai_http', 'Gemini: ' . $response->get_error_message() ),
				'http'   => 0,
				'ms'     => $ms,
			);
		} else {
			$code = (int) wp_remote_retrieve_response_code( $response );
			$data = json_decode( wp_remote_retrieve_body( $response ), true );
			$call = array(
				'result' => self::parse_gemini_image( $code, is_array( $data ) ? $data : array(), $model ),
				'http'   => $code,
				'ms'     => $ms,
			);
			unset( $data, $response );
		}

		// log_attempt() records counts only; the base64 never reaches the log.
		self::log_attempt( 'image:' . $slot, 'gemini', $model, $call );

		return $call['result'];
	}

	private static function post( $url, array $headers, array $body, $timeout ) {
		return wp_remote_post(
			$url,
			array(
				'timeout' => $timeout,
				'headers' => array_merge( $headers, array( 'Content-Type' => 'application/json' ) ),
				'body'    => wp_json_encode( $body ),
			)
		);
	}

	/* ------------------------------------------------------------------ *
	 * Request builders and parsers — pure, covered by tests/
	 * ------------------------------------------------------------------ */

	/**
	 * gpt-5 family and the o-series reason; gpt-4o, gpt-4.1 and "-chat"
	 * variants do not and would reject reasoning_effort.
	 */
	public static function is_reasoning_model( $model ) {
		$model = strtolower( trim( (string) $model ) );
		if ( false !== strpos( $model, '-chat' ) ) {
			return false;
		}
		return (bool) preg_match( '/^(gpt-5|o[1-9])/', $model );
	}

	public static function build_openai_body( $model, array $args ) {
		$messages = array();
		if ( ! empty( $args['system'] ) ) {
			$messages[] = array(
				'role'    => 'system',
				'content' => (string) $args['system'],
			);
		}
		$messages[] = array(
			'role'    => 'user',
			'content' => (string) $args['user'],
		);

		$body = array(
			'model'                 => (string) $model,
			'max_completion_tokens' => isset( $args['max_tokens'] ) ? (int) $args['max_tokens'] : self::DEFAULT_MAX_TOKENS,
			'messages'              => $messages,
		);

		if ( ! empty( $args['json_schema']['schema'] ) ) {
			$body['response_format'] = array(
				'type'        => 'json_schema',
				'json_schema' => array(
					'name'   => ! empty( $args['json_schema']['name'] ) ? (string) $args['json_schema']['name'] : 'output',
					'schema' => $args['json_schema']['schema'],
					'strict' => true,
				),
			);
		} elseif ( ! empty( $args['json'] ) ) {
			$body['response_format'] = array( 'type' => 'json_object' );
		}

		$effort = array_key_exists( 'reasoning', $args ) ? (string) $args['reasoning'] : 'low';
		if ( '' !== $effort && self::is_reasoning_model( $model ) ) {
			$body['reasoning_effort'] = $effort;
		}

		return $body;
	}

	public static function build_anthropic_body( $model, array $args ) {
		$system = isset( $args['system'] ) ? (string) $args['system'] : '';
		$schema = ! empty( $args['json_schema']['schema'] ) ? $args['json_schema']['schema'] : null;

		if ( null === $schema && ! empty( $args['json'] ) ) {
			$system = trim( $system . "\n\nReturn only a JSON object, no other text." );
		}

		$body = array(
			'model'      => (string) $model,
			'max_tokens' => isset( $args['max_tokens'] ) ? (int) $args['max_tokens'] : self::DEFAULT_MAX_TOKENS,
			'messages'   => array(
				array(
					'role'    => 'user',
					'content' => (string) $args['user'],
				),
			),
		);
		if ( '' !== $system ) {
			$body['system'] = $system;
		}
		if ( null !== $schema ) {
			$body['output_config'] = array(
				'format' => array(
					'type'   => 'json_schema',
					'schema' => $schema,
				),
			);
		}
		return $body;
	}

	/**
	 * Body for POST /v1/images/generations. $format = false leaves out the
	 * WebP options (the API then returns PNG).
	 */
	public static function build_openai_image_body( $model, $prompt, $size, $quality, $format = true ) {
		$quality = in_array( (string) $quality, self::image_qualities(), true ) ? (string) $quality : 'medium';
		$body    = array(
			'model'   => (string) $model,
			'prompt'  => (string) $prompt,
			'n'       => 1,
			'size'    => '' !== (string) $size ? (string) $size : self::DEFAULT_IMAGE_SIZE,
			'quality' => $quality,
		);
		if ( $format ) {
			$body['output_format']      = 'webp';
			$body['output_compression'] = 82;
		}
		return $body;
	}

	public static function parse_openai_image( $code, array $data, $model, $mime ) {
		if ( 200 !== (int) $code ) {
			$detail = isset( $data['error']['message'] ) ? (string) $data['error']['message'] : 'unknown error';
			return new WP_Error( 'tbt_ai_api', sprintf( 'OpenAI HTTP %d: %s', $code, self::short( $detail ) ), array( 'http' => (int) $code ) );
		}
		$b64 = isset( $data['data'][0]['b64_json'] ) ? (string) $data['data'][0]['b64_json'] : '';
		if ( '' === $b64 ) {
			return new WP_Error( 'tbt_ai_empty', 'OpenAI returned no image.', array( 'http' => 200 ) );
		}
		return array(
			'b64'           => $b64,
			'mime'          => (string) $mime,
			'provider'      => 'openai',
			'model'         => (string) $model,
			'input_tokens'  => isset( $data['usage']['input_tokens'] ) ? (int) $data['usage']['input_tokens'] : 0,
			'output_tokens' => isset( $data['usage']['output_tokens'] ) ? (int) $data['usage']['output_tokens'] : 0,
		);
	}

	/**
	 * Gemini aspect ratio for an OpenAI-style "WxH" size. Anything Gemini
	 * does not offer, or cannot be read, is '1:1'.
	 */
	public static function gemini_aspect( $size ) {
		$allowed = array( '1:1', '1:4', '1:8', '2:3', '3:2', '3:4', '4:1', '4:3', '4:5', '5:4', '8:1', '9:16', '16:9', '21:9' );
		if ( ! preg_match( '/^\s*(\d+)\s*[xX×]\s*(\d+)\s*$/u', (string) $size, $m ) ) {
			return '1:1';
		}
		$w = (int) $m[1];
		$h = (int) $m[2];
		if ( $w <= 0 || $h <= 0 ) {
			return '1:1';
		}
		$a = $w;
		$b = $h;
		while ( 0 !== $b ) {
			$t = $a % $b;
			$a = $b;
			$b = $t;
		}
		$ratio = ( $w / $a ) . ':' . ( $h / $a );
		return in_array( $ratio, $allowed, true ) ? $ratio : '1:1';
	}

	/**
	 * Body for POST models/{model}:generateContent.
	 */
	public static function build_gemini_image_body( $prompt, $size, array $modalities ) {
		return array(
			'contents'         => array( array( 'parts' => array( array( 'text' => (string) $prompt ) ) ) ),
			'generationConfig' => array(
				'responseModalities' => array_values( $modalities ),
				'imageConfig'        => array(
					'aspectRatio' => self::gemini_aspect( $size ),
					'imageSize'   => '1K', // Uppercase K; the cheapest standard size.
				),
			),
		);
	}

	public static function parse_gemini_image( $code, array $data, $model ) {
		if ( 200 !== (int) $code ) {
			$detail = isset( $data['error']['message'] ) ? (string) $data['error']['message'] : 'unknown error';
			return new WP_Error( 'tbt_ai_api', sprintf( 'Gemini HTTP %d: %s', $code, self::short( $detail ) ), array( 'http' => (int) $code ) );
		}
		if ( ! empty( $data['promptFeedback']['blockReason'] ) ) {
			return new WP_Error( 'tbt_ai_blocked', 'Gemini blocked the prompt: ' . self::short( (string) $data['promptFeedback']['blockReason'] ), array( 'http' => 200 ) );
		}

		$b64   = '';
		$mime  = '';
		$parts = isset( $data['candidates'][0]['content']['parts'] ) && is_array( $data['candidates'][0]['content']['parts'] ) ? $data['candidates'][0]['content']['parts'] : array();
		foreach ( $parts as $part ) {
			$inline = null;
			if ( isset( $part['inlineData'] ) && is_array( $part['inlineData'] ) ) {
				$inline = $part['inlineData'];
			} elseif ( isset( $part['inline_data'] ) && is_array( $part['inline_data'] ) ) {
				$inline = $part['inline_data'];
			}
			if ( null !== $inline && isset( $inline['data'] ) && '' !== (string) $inline['data'] ) {
				$b64 = (string) $inline['data'];
				if ( ! empty( $inline['mimeType'] ) ) {
					$mime = (string) $inline['mimeType'];
				} elseif ( ! empty( $inline['mime_type'] ) ) {
					$mime = (string) $inline['mime_type'];
				}
				break;
			}
		}

		if ( '' === $b64 ) {
			$reason = isset( $data['candidates'][0]['finishReason'] ) ? (string) $data['candidates'][0]['finishReason'] : '';
			return new WP_Error( 'tbt_ai_empty', 'Gemini returned no image' . ( '' !== $reason ? ' (' . self::short( $reason ) . ')' : '' ) . '.', array( 'http' => 200 ) );
		}

		return array(
			'b64'           => $b64,
			'mime'          => '' !== $mime ? $mime : 'image/png',
			'provider'      => 'gemini',
			'model'         => (string) $model,
			'input_tokens'  => isset( $data['usageMetadata']['promptTokenCount'] ) ? (int) $data['usageMetadata']['promptTokenCount'] : 0,
			'output_tokens' => isset( $data['usageMetadata']['candidatesTokenCount'] ) ? (int) $data['usageMetadata']['candidatesTokenCount'] : 0,
		);
	}

	public static function parse_openai( $code, array $data, $model ) {
		if ( 200 !== (int) $code ) {
			$detail = isset( $data['error']['message'] ) ? (string) $data['error']['message'] : 'unknown error';
			return new WP_Error( 'tbt_ai_api', sprintf( 'OpenAI HTTP %d: %s', $code, self::short( $detail ) ), array( 'http' => (int) $code ) );
		}
		$text = isset( $data['choices'][0]['message']['content'] ) ? trim( (string) $data['choices'][0]['message']['content'] ) : '';
		if ( '' === $text ) {
			$reason = isset( $data['choices'][0]['finish_reason'] ) ? (string) $data['choices'][0]['finish_reason'] : 'empty';
			return new WP_Error( 'tbt_ai_empty', 'OpenAI returned no text (' . $reason . ').', array( 'http' => 200 ) );
		}
		return array(
			'text'          => $text,
			'provider'      => 'openai',
			'model'         => (string) $model,
			'input_tokens'  => isset( $data['usage']['prompt_tokens'] ) ? (int) $data['usage']['prompt_tokens'] : 0,
			'output_tokens' => isset( $data['usage']['completion_tokens'] ) ? (int) $data['usage']['completion_tokens'] : 0,
		);
	}

	public static function parse_anthropic( $code, array $data, $model ) {
		if ( 200 !== (int) $code ) {
			$detail = isset( $data['error']['message'] ) ? (string) $data['error']['message'] : 'unknown error';
			return new WP_Error( 'tbt_ai_api', sprintf( 'Anthropic HTTP %d: %s', $code, self::short( $detail ) ), array( 'http' => (int) $code ) );
		}
		$text = '';
		if ( isset( $data['content'] ) && is_array( $data['content'] ) ) {
			foreach ( $data['content'] as $block ) {
				if ( isset( $block['type'], $block['text'] ) && 'text' === $block['type'] ) {
					$text .= (string) $block['text'];
				}
			}
		}
		$text = trim( $text );
		if ( '' === $text ) {
			$reason = isset( $data['stop_reason'] ) ? (string) $data['stop_reason'] : 'empty';
			return new WP_Error( 'tbt_ai_empty', 'Anthropic returned no text (' . $reason . ').', array( 'http' => 200 ) );
		}
		return array(
			'text'          => $text,
			'provider'      => 'anthropic',
			'model'         => (string) $model,
			'input_tokens'  => isset( $data['usage']['input_tokens'] ) ? (int) $data['usage']['input_tokens'] : 0,
			'output_tokens' => isset( $data['usage']['output_tokens'] ) ? (int) $data['usage']['output_tokens'] : 0,
		);
	}

	/**
	 * Estimated USD for a token count. null when the model has no price.
	 *
	 * @param array $prices model => ['in' => $/1M, 'out' => $/1M]
	 * @return float|null
	 */
	public static function cost( $model, $in, $out, array $prices ) {
		if ( ! isset( $prices[ $model ] ) ) {
			return null;
		}
		$p_in  = isset( $prices[ $model ]['in'] ) ? (float) $prices[ $model ]['in'] : 0.0;
		$p_out = isset( $prices[ $model ]['out'] ) ? (float) $prices[ $model ]['out'] : 0.0;
		return ( (int) $in * $p_in + (int) $out * $p_out ) / 1000000;
	}

	private static function short( $text ) {
		$text = preg_replace( '/\s+/', ' ', (string) $text );
		return strlen( $text ) > 200 ? substr( $text, 0, 197 ) . '…' : $text;
	}

	/* ------------------------------------------------------------------ *
	 * Tests from the admin page
	 * ------------------------------------------------------------------ */

	/**
	 * @param string $kind 'text' | 'backup' | 'audio' | 'image'.
	 * @param string $slot Slot slug (ignored for backup).
	 * @return array ['ok' => bool, 'message' => string]
	 */
	public static function test( $kind, $slot ) {
		$probe = array(
			'user'       => 'Reply with the single word OK.',
			'max_tokens' => 200,
			'timeout'    => 45,
		);

		if ( 'backup' === $kind ) {
			$key = self::backup_key();
			if ( '' === $key ) {
				return array( 'ok' => false, 'message' => 'No backup key saved yet.' );
			}
			$model  = self::backup_model();
			$call   = self::anthropic_call( $key, $model, array_merge( $probe, array( 'max_tokens' => 16 ) ) );
			self::log_attempt( 'backup:test', 'anthropic', $model, $call );
			return self::test_result( $call, $model );
		}

		if ( 'audio' === $kind ) {
			$key = self::audio_key( $slot );
			if ( '' === $key ) {
				return array( 'ok' => false, 'message' => 'No key saved yet.' );
			}
			$start    = microtime( true );
			$response = wp_remote_get(
				self::ELEVENLABS_USER,
				array(
					'timeout' => 20,
					'headers' => array( 'xi-api-key' => $key ),
				)
			);
			$ms = (int) round( ( microtime( true ) - $start ) * 1000 );
			if ( is_wp_error( $response ) ) {
				return array( 'ok' => false, 'message' => '✗ ' . $response->get_error_message() );
			}
			$code = (int) wp_remote_retrieve_response_code( $response );
			$body = wp_remote_retrieve_body( $response );
			if ( 200 === $code ) {
				return array( 'ok' => true, 'message' => sprintf( '✓ Works (%.1f s)', $ms / 1000 ) );
			}
			// A key restricted to text-to-speech cannot read /v1/user, but it is valid.
			if ( false !== strpos( $body, 'missing_permissions' ) ) {
				return array( 'ok' => true, 'message' => '✓ Key accepted (limited permissions)' );
			}
			$data   = json_decode( $body, true );
			$detail = isset( $data['detail']['message'] ) ? $data['detail']['message'] : 'error';
			return array( 'ok' => false, 'message' => sprintf( '✗ HTTP %d: %s', $code, self::short( $detail ) ) );
		}

		if ( 'image' === $kind ) {
			return self::test_image( $slot );
		}

		$key = self::key( $slot );
		if ( '' === $key ) {
			return array( 'ok' => false, 'message' => 'No key saved yet.' );
		}
		$model = self::model( $slot );
		if ( '' === $model ) {
			return array( 'ok' => false, 'message' => 'Set a model first.' );
		}
		$call = self::openai_call( $key, $model, $probe );
		self::log_attempt( $slot . ':test', 'openai', $model, $call );
		return self::test_result( $call, $model );
	}

	/**
	 * Image test: look the model up with the key. Generates nothing, so it
	 * costs nothing. Logged as image:<slot>:test, which Spend leaves out.
	 */
	private static function test_image( $slot ) {
		if ( 'gemini' === self::image_provider( $slot ) ) {
			return self::test_gemini_image( $slot );
		}
		$key = self::key( $slot );
		if ( '' === $key ) {
			return array( 'ok' => false, 'message' => 'No key saved yet (uses the text key of this tool).' );
		}
		$model = self::image_model( $slot );
		if ( '' === $model ) {
			$model = self::DEFAULT_IMAGE_MODEL;
		}

		$start    = microtime( true );
		$response = wp_remote_get(
			self::OPENAI_MODELS_ENDPOINT . rawurlencode( $model ),
			array(
				'timeout' => 20,
				'headers' => array( 'Authorization' => 'Bearer ' . $key ),
			)
		);
		$ms = (int) round( ( microtime( true ) - $start ) * 1000 );

		if ( is_wp_error( $response ) ) {
			$result = new WP_Error( 'tbt_ai_http', 'OpenAI: ' . $response->get_error_message() );
			$code   = 0;
		} else {
			$code = (int) wp_remote_retrieve_response_code( $response );
			if ( 200 === $code ) {
				$result = array(
					'input_tokens'  => 0,
					'output_tokens' => 0,
				);
			} else {
				$data   = json_decode( wp_remote_retrieve_body( $response ), true );
				$detail = isset( $data['error']['message'] ) ? (string) $data['error']['message'] : 'error';
				$result = new WP_Error( 'tbt_ai_api', sprintf( 'HTTP %d: %s', $code, self::short( $detail ) ) );
			}
		}

		$call = array(
			'result' => $result,
			'http'   => $code,
			'ms'     => $ms,
		);
		self::log_attempt( 'image:' . $slot . ':test', 'openai', $model, $call );
		return self::test_result( $call, $model );
	}

	/**
	 * Gemini image test: GET models/{model} with the Google key. Generates
	 * nothing, so it costs nothing. Logged as image:<slot>:test.
	 */
	private static function test_gemini_image( $slot ) {
		$key = self::gemini_key();
		if ( '' === $key ) {
			return array( 'ok' => false, 'message' => 'No Google (Gemini) key saved yet.' );
		}
		$model = self::image_model( $slot );
		if ( '' === $model ) {
			$model = self::DEFAULT_GEMINI_IMAGE_MODEL;
		}

		$start    = microtime( true );
		$response = wp_remote_get(
			self::GEMINI_ENDPOINT . rawurlencode( $model ),
			array(
				'timeout' => 20,
				'headers' => array( 'x-goog-api-key' => $key ),
			)
		);
		$ms = (int) round( ( microtime( true ) - $start ) * 1000 );

		if ( is_wp_error( $response ) ) {
			$result = new WP_Error( 'tbt_ai_http', 'Gemini: ' . $response->get_error_message() );
			$code   = 0;
		} else {
			$code = (int) wp_remote_retrieve_response_code( $response );
			if ( 200 === $code ) {
				$result = array(
					'input_tokens'  => 0,
					'output_tokens' => 0,
				);
			} else {
				$data   = json_decode( wp_remote_retrieve_body( $response ), true );
				$detail = isset( $data['error']['message'] ) ? (string) $data['error']['message'] : 'error';
				$result = new WP_Error( 'tbt_ai_api', sprintf( 'HTTP %d: %s', $code, self::short( $detail ) ) );
			}
		}

		$call = array(
			'result' => $result,
			'http'   => $code,
			'ms'     => $ms,
		);
		self::log_attempt( 'image:' . $slot . ':test', 'gemini', $model, $call );
		return self::test_result( $call, $model );
	}

	private static function test_result( array $call, $model ) {
		if ( is_wp_error( $call['result'] ) ) {
			return array( 'ok' => false, 'message' => '✗ ' . $call['result']->get_error_message() );
		}
		return array( 'ok' => true, 'message' => sprintf( '✓ Works (%s, %.1f s)', $model, $call['ms'] / 1000 ) );
	}

	/* ------------------------------------------------------------------ *
	 * Usage log
	 * ------------------------------------------------------------------ */

	public static function table() {
		global $wpdb;
		return $wpdb->prefix . self::LOG_TABLE;
	}

	public static function install() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$charset = $wpdb->get_charset_collate();
		$table   = self::table();

		dbDelta(
			"CREATE TABLE {$table} (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  created_at DATETIME NOT NULL,
  tool VARCHAR(40) NOT NULL DEFAULT '',
  provider VARCHAR(20) NOT NULL DEFAULT '',
  model VARCHAR(80) NOT NULL DEFAULT '',
  ok TINYINT(1) NOT NULL DEFAULT 0,
  http_code SMALLINT NOT NULL DEFAULT 0,
  error VARCHAR(255) NOT NULL DEFAULT '',
  input_tokens INT UNSIGNED NOT NULL DEFAULT 0,
  output_tokens INT UNSIGNED NOT NULL DEFAULT 0,
  chars INT UNSIGNED NOT NULL DEFAULT 0,
  ms INT UNSIGNED NOT NULL DEFAULT 0,
  user_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY  (id),
  KEY tool_time (tool, created_at),
  KEY created_at (created_at)
) {$charset};"
		);

		update_option( 'tbt_hub_db_version', TBT_HUB_DB_VERSION );
	}

	private static function log_attempt( $tool, $provider, $model, array $call ) {
		$result = $call['result'];
		$ok     = ! is_wp_error( $result );
		self::log(
			array(
				'tool'          => $tool,
				'provider'      => $provider,
				'model'         => $model,
				'ok'            => $ok ? 1 : 0,
				'http_code'     => (int) $call['http'],
				'error'         => $ok ? '' : $result->get_error_message(),
				'input_tokens'  => $ok ? $result['input_tokens'] : 0,
				'output_tokens' => $ok ? $result['output_tokens'] : 0,
				'ms'            => (int) $call['ms'],
			)
		);
	}

	/**
	 * Log one ElevenLabs call (characters sent).
	 */
	public static function log_audio( $slot, $chars, $ok, $http_code = 200, $error = '' ) {
		self::log(
			array(
				'tool'      => 'audio:' . $slot,
				'provider'  => 'elevenlabs',
				'ok'        => $ok ? 1 : 0,
				'http_code' => (int) $http_code,
				'error'     => (string) $error,
				'chars'     => max( 0, (int) $chars ),
			)
		);
	}

	private static function log( array $row ) {
		global $wpdb;
		if ( get_option( 'tbt_hub_db_version' ) !== TBT_HUB_DB_VERSION ) {
			return; // Table not ready; never let logging break a tool.
		}
		$row = array_merge(
			array(
				'created_at'    => gmdate( 'Y-m-d H:i:s' ),
				'tool'          => '',
				'provider'      => '',
				'model'         => '',
				'ok'            => 0,
				'http_code'     => 0,
				'error'         => '',
				'input_tokens'  => 0,
				'output_tokens' => 0,
				'chars'         => 0,
				'ms'            => 0,
				'user_id'       => get_current_user_id(),
			),
			$row
		);
		$row['error'] = substr( (string) $row['error'], 0, 255 );
		$row['tool']  = substr( (string) $row['tool'], 0, 40 );
		$row['model'] = substr( (string) $row['model'], 0, 80 );
		$wpdb->insert( self::table(), $row ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	public static function prune() {
		global $wpdb;
		$cutoff = gmdate( 'Y-m-d H:i:s', strtotime( '-' . self::LOG_MONTHS . ' months' ) );
		$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . self::table() . ' WHERE created_at < %s', $cutoff ) ); // phpcs:ignore
	}
}
