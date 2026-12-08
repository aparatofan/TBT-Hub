<?php
/**
 * TBT → AI Keys admin page: Keys tab (save + Test) and Spend tab (Hub 1.7.0;
 * image slots since 1.8.0).
 *
 * Administrator-only. A key is never printed: the page shows "•••• last4"
 * and an empty field where a new key replaces the stored one.
 */

defined( 'ABSPATH' ) || exit;

class TBT_AI_Admin {

	const SLUG       = 'tbt-hub-ai-keys';
	const CAP        = 'manage_options';
	const SAVE       = 'tbt_hub_ai_keys_save';
	const TEST       = 'tbt_hub_ai_test';
	const NONCE_TEST = 'tbt_hub_ai_test';

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 20 );
		add_action( 'admin_post_' . self::SAVE, array( __CLASS__, 'save' ) );
		add_action( 'wp_ajax_' . self::TEST, array( __CLASS__, 'ajax_test' ) );
		add_filter( 'tbt_hub_items', array( __CLASS__, 'registry' ) );
	}

	public static function menu() {
		add_submenu_page(
			TBT_HUB_SLUG,
			'AI Keys',
			'AI Keys',
			self::CAP,
			self::SLUG,
			array( __CLASS__, 'render' )
		);
	}

	public static function registry( $items ) {
		$items[] = array(
			'slug'        => self::SLUG,
			'title'       => 'AI Keys',
			'description' => 'API keys for every TBT tool, a backup provider, and monthly AI spend.',
			'capability'  => self::CAP,
		);
		return $items;
	}

	private static function url( array $args = array() ) {
		return add_query_arg( array_merge( array( 'page' => self::SLUG ), $args ), admin_url( 'admin.php' ) );
	}

	/* ------------------------------------------------------------------ *
	 * Save
	 * ------------------------------------------------------------------ */

	public static function save() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( 'You do not have permission to change AI keys.' );
		}
		check_admin_referer( self::SAVE );

		$s    = TBT_AI::settings();
		$post = wp_unslash( $_POST ); // phpcs:ignore WordPress.Security.NonceVerification -- checked above.

		// Backup.
		$new = isset( $post['backup']['key'] ) ? trim( (string) $post['backup']['key'] ) : '';
		if ( ! empty( $post['backup']['remove'] ) ) {
			$s['backup']['anthropic_key'] = '';
		} elseif ( '' !== $new ) {
			$s['backup']['anthropic_key'] = TBT_AI::encrypt( $new );
		}
		$model                = isset( $post['backup']['model'] ) ? sanitize_text_field( $post['backup']['model'] ) : '';
		$s['backup']['model'] = '' !== $model ? $model : TBT_AI::DEFAULT_BACKUP_MODEL;

		// Google (Gemini) key for images.
		$new = isset( $post['gemini']['key'] ) ? trim( (string) $post['gemini']['key'] ) : '';
		if ( ! empty( $post['gemini']['remove'] ) ) {
			$s['gemini']['key'] = '';
		} elseif ( '' !== $new ) {
			$s['gemini']['key'] = TBT_AI::encrypt( $new );
		}

		// Text slots.
		foreach ( TBT_AI::text_slots() as $slot => $label ) {
			$row = isset( $post['text'][ $slot ] ) && is_array( $post['text'][ $slot ] ) ? $post['text'][ $slot ] : array();
			$new = isset( $row['key'] ) ? trim( (string) $row['key'] ) : '';
			if ( ! empty( $row['remove'] ) ) {
				$s['text'][ $slot ]['key'] = '';
			} elseif ( '' !== $new ) {
				$s['text'][ $slot ]['key'] = TBT_AI::encrypt( $new );
			}
			$s['text'][ $slot ]['model'] = isset( $row['model'] ) ? sanitize_text_field( $row['model'] ) : '';
		}

		// Image slots: provider, model and quality. An OpenAI slot uses the text
		// key of the same slug; a Gemini slot uses the Google key.
		foreach ( TBT_AI::image_slots() as $slot => $label ) {
			$row      = isset( $post['image'][ $slot ] ) && is_array( $post['image'][ $slot ] ) ? $post['image'][ $slot ] : array();
			$quality  = isset( $row['quality'] ) ? sanitize_key( $row['quality'] ) : '';
			$provider = isset( $row['provider'] ) ? sanitize_key( $row['provider'] ) : '';
			$s['image'][ $slot ]['provider'] = isset( TBT_AI::image_providers()[ $provider ] ) ? $provider : 'openai';
			$s['image'][ $slot ]['model']   = isset( $row['model'] ) ? sanitize_text_field( $row['model'] ) : '';
			$s['image'][ $slot ]['quality'] = in_array( $quality, TBT_AI::image_qualities(), true ) ? $quality : 'medium';
		}

		// Audio slots.
		foreach ( TBT_AI::audio_slots() as $slot => $label ) {
			$row = isset( $post['audio'][ $slot ] ) && is_array( $post['audio'][ $slot ] ) ? $post['audio'][ $slot ] : array();
			$new = isset( $row['key'] ) ? trim( (string) $row['key'] ) : '';
			if ( ! empty( $row['remove'] ) ) {
				$s['audio'][ $slot ]['key'] = '';
			} elseif ( '' !== $new ) {
				$s['audio'][ $slot ]['key'] = TBT_AI::encrypt( $new );
			}
		}

		// Prices: existing rows, then the "add a model" row.
		$prices = array();
		if ( isset( $post['prices'] ) && is_array( $post['prices'] ) ) {
			foreach ( $post['prices'] as $row ) {
				$model = isset( $row['model'] ) ? sanitize_text_field( $row['model'] ) : '';
				if ( '' === $model || ( '' === trim( (string) ( $row['in'] ?? '' ) ) && '' === trim( (string) ( $row['out'] ?? '' ) ) ) ) {
					continue;
				}
				$prices[ $model ] = array(
					'in'  => max( 0, (float) str_replace( ',', '.', (string) ( $row['in'] ?? 0 ) ) ),
					'out' => max( 0, (float) str_replace( ',', '.', (string) ( $row['out'] ?? 0 ) ) ),
				);
			}
		}
		$s['prices'] = $prices;

		TBT_AI::save_settings( $s );

		wp_safe_redirect( self::url( array( 'saved' => 1 ) ) );
		exit;
	}

	/* ------------------------------------------------------------------ *
	 * Test (AJAX)
	 * ------------------------------------------------------------------ */

	public static function ajax_test() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_send_json_error( array( 'message' => 'Not allowed.' ), 403 );
		}
		check_ajax_referer( self::NONCE_TEST, 'nonce' );

		$kind = isset( $_POST['kind'] ) ? sanitize_key( wp_unslash( $_POST['kind'] ) ) : '';
		$slot = isset( $_POST['slot'] ) ? sanitize_key( wp_unslash( $_POST['slot'] ) ) : '';

		$valid = ( 'backup' === $kind )
			|| ( 'text' === $kind && isset( TBT_AI::text_slots()[ $slot ] ) )
			|| ( 'audio' === $kind && isset( TBT_AI::audio_slots()[ $slot ] ) )
			|| ( 'image' === $kind && isset( TBT_AI::image_slots()[ $slot ] ) );
		if ( ! $valid ) {
			wp_send_json_error( array( 'message' => 'Unknown slot.' ), 400 );
		}

		$result = TBT_AI::test( $kind, $slot );
		wp_send_json_success( $result );
	}

	/* ------------------------------------------------------------------ *
	 * Render
	 * ------------------------------------------------------------------ */

	public static function render() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( 'You do not have permission to view this page.' );
		}
		$tab = isset( $_GET['tab'] ) && 'spend' === $_GET['tab'] ? 'spend' : 'keys'; // phpcs:ignore WordPress.Security.NonceVerification
		?>
		<div class="wrap tbt-ai">
			<h1>AI Keys</h1>
			<nav class="nav-tab-wrapper" style="margin-bottom:16px;">
				<a href="<?php echo esc_url( self::url() ); ?>" class="nav-tab <?php echo 'keys' === $tab ? 'nav-tab-active' : ''; ?>">Keys</a>
				<a href="<?php echo esc_url( self::url( array( 'tab' => 'spend' ) ) ); ?>" class="nav-tab <?php echo 'spend' === $tab ? 'nav-tab-active' : ''; ?>">Spend</a>
			</nav>
			<?php
			if ( 'spend' === $tab ) {
				self::render_spend();
			} else {
				self::render_keys();
			}
			?>
		</div>
		<?php
	}

	private static function key_cell( $stored ) {
		$mask = TBT_AI::mask( $stored );
		if ( '' === $mask ) {
			return '<span style="color:#787c82;">not set</span>';
		}
		if ( '?' === $mask ) {
			return '<span style="color:#b32d2e;">can’t be read — enter it again</span>';
		}
		return '<code>' . esc_html( $mask ) . '</code>';
	}

	private static function test_button( $kind, $slot = '' ) {
		printf(
			'<button type="button" class="button tbt-ai-test" data-kind="%1$s" data-slot="%2$s">Test</button> <span class="tbt-ai-result" style="margin-left:6px;"></span>',
			esc_attr( $kind ),
			esc_attr( $slot )
		);
	}

	private static function render_keys() {
		$s = TBT_AI::settings();

		if ( isset( $_GET['saved'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			echo '<div class="notice notice-success is-dismissible"><p>AI keys saved.</p></div>';
		}
		if ( ! function_exists( 'openssl_encrypt' ) ) {
			echo '<div class="notice notice-warning inline"><p>OpenSSL is not available on this server, so keys are stored unencrypted in the database (as each tool stores them today).</p></div>';
		}
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" autocomplete="off">
			<input type="hidden" name="action" value="<?php echo esc_attr( self::SAVE ); ?>">
			<?php wp_nonce_field( self::SAVE ); ?>

			<h2>Text tools (OpenAI)</h2>
			<p class="description">Create one key per tool in your OpenAI project, named after the tool (e.g. “TBT Swipe”), and paste it here straight away. A tool with no key here keeps using its old key.</p>
			<table class="widefat striped" style="max-width:1100px;">
				<thead><tr><th>Tool</th><th>Key</th><th>New key</th><th>Model</th><th>Remove</th><th></th></tr></thead>
				<tbody>
				<?php foreach ( TBT_AI::text_slots() as $slot => $label ) : $row = $s['text'][ $slot ]; ?>
					<tr>
						<td><strong><?php echo esc_html( $label ); ?></strong></td>
						<td><?php echo self::key_cell( $row['key'] ); // phpcs:ignore WordPress.Security.EscapeOutput -- built from escaped parts. ?></td>
						<td><input type="password" name="text[<?php echo esc_attr( $slot ); ?>][key]" value="" class="regular-text" placeholder="sk-… (leave blank to keep)" autocomplete="new-password"></td>
						<td><input type="text" name="text[<?php echo esc_attr( $slot ); ?>][model]" value="<?php echo esc_attr( $row['model'] ); ?>" placeholder="e.g. gpt-5.6-luna" style="width:160px;"></td>
						<td><?php if ( '' !== $row['key'] ) : ?><label><input type="checkbox" name="text[<?php echo esc_attr( $slot ); ?>][remove]" value="1"> remove</label><?php endif; ?></td>
						<td style="white-space:nowrap;"><?php self::test_button( 'text', $slot ); ?></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>

			<h2 style="margin-top:28px;">Images</h2>
			<table class="widefat striped" style="max-width:1100px;">
				<thead><tr><th>Tool</th><th>Provider</th><th>Key</th><th>Model</th><th>Quality</th><th></th></tr></thead>
				<tbody>
				<?php
				foreach ( TBT_AI::image_slots() as $slot => $label ) :
					$row     = $s['image'][ $slot ];
					$text    = isset( $s['text'][ $slot ] ) ? $s['text'][ $slot ] : array( 'key' => '' );
					$quality  = in_array( $row['quality'], TBT_AI::image_qualities(), true ) ? $row['quality'] : 'medium';
					$provider = TBT_AI::normalise_image_provider( $row['provider'] );
					$gemini   = 'gemini' === $provider;
					?>
					<tr>
						<td><strong><?php echo esc_html( $label ); ?></strong></td>
						<td>
							<select name="image[<?php echo esc_attr( $slot ); ?>][provider]">
								<?php foreach ( TBT_AI::image_providers() as $value => $name ) : ?>
									<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $provider, $value ); ?>><?php echo esc_html( $name ); ?></option>
								<?php endforeach; ?>
							</select>
						</td>
						<?php if ( $gemini ) : ?>
							<td>Uses the Google key below (<?php echo self::key_cell( $s['gemini']['key'] ); // phpcs:ignore WordPress.Security.EscapeOutput -- built from escaped parts. ?>)</td>
						<?php else : ?>
							<td>Uses the <?php echo esc_html( $label ); ?> key above (<?php echo self::key_cell( $text['key'] ); // phpcs:ignore WordPress.Security.EscapeOutput -- built from escaped parts. ?>)</td>
						<?php endif; ?>
						<td><input type="text" name="image[<?php echo esc_attr( $slot ); ?>][model]" value="<?php echo esc_attr( $row['model'] ); ?>" placeholder="<?php echo esc_attr( $gemini ? TBT_AI::DEFAULT_GEMINI_IMAGE_MODEL : TBT_AI::DEFAULT_IMAGE_MODEL ); ?>" style="width:180px;"></td>
						<td style="white-space:nowrap;">
							<select name="image[<?php echo esc_attr( $slot ); ?>][quality]">
								<option value="low" <?php selected( $quality, 'low' ); ?>>Low</option>
								<option value="medium" <?php selected( $quality, 'medium' ); ?>>Medium</option>
								<option value="high" <?php selected( $quality, 'high' ); ?>>High</option>
							</select>
							<span class="description">(OpenAI only)</span>
						</td>
						<td style="white-space:nowrap;"><?php self::test_button( 'image', $slot ); ?></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
			<p class="description">Choose the provider per tool. OpenAI pictures use the tool’s text key; Gemini pictures use the Google key below. Quality applies to OpenAI only. Medium is enough for the small card pictures; High costs about three times more.</p>

			<h2 style="margin-top:28px;">Google (Gemini) — images</h2>
			<p class="description">Create the key in Google AI Studio (aistudio.google.com → Get API key). Image generation needs billing switched on for that Google project.</p>
			<table class="widefat striped" style="max-width:1100px;">
				<thead><tr><th>Provider</th><th>Key</th><th>New key</th><th>Remove</th></tr></thead>
				<tbody>
					<tr>
						<td><strong>Google Gemini</strong></td>
						<td><?php echo self::key_cell( $s['gemini']['key'] ); // phpcs:ignore WordPress.Security.EscapeOutput ?></td>
						<td><input type="password" name="gemini[key]" value="" class="regular-text" placeholder="AIza… (leave blank to keep)" autocomplete="new-password"></td>
						<td><?php if ( '' !== $s['gemini']['key'] ) : ?><label><input type="checkbox" name="gemini[remove]" value="1"> remove</label><?php endif; ?></td>
					</tr>
				</tbody>
			</table>

			<h2 style="margin-top:28px;">Backup (Anthropic)</h2>
			<p class="description">Used only when OpenAI fails for a tool (outage, no credit, retired model, timeout). Leave empty for no backup.</p>
			<table class="widefat striped" style="max-width:1100px;">
				<thead><tr><th>Provider</th><th>Key</th><th>New key</th><th>Model</th><th>Remove</th><th></th></tr></thead>
				<tbody>
					<tr>
						<td><strong>Anthropic</strong></td>
						<td><?php echo self::key_cell( $s['backup']['anthropic_key'] ); // phpcs:ignore WordPress.Security.EscapeOutput ?></td>
						<td><input type="password" name="backup[key]" value="" class="regular-text" placeholder="sk-ant-… (leave blank to keep)" autocomplete="new-password"></td>
						<td><input type="text" name="backup[model]" value="<?php echo esc_attr( $s['backup']['model'] ); ?>" style="width:160px;"></td>
						<td><?php if ( '' !== $s['backup']['anthropic_key'] ) : ?><label><input type="checkbox" name="backup[remove]" value="1"> remove</label><?php endif; ?></td>
						<td style="white-space:nowrap;"><?php self::test_button( 'backup' ); ?></td>
					</tr>
				</tbody>
			</table>

			<h2 style="margin-top:28px;">Audio (ElevenLabs)</h2>
			<table class="widefat striped" style="max-width:1100px;">
				<thead><tr><th>Tool</th><th>Key</th><th>New key</th><th>Remove</th><th></th></tr></thead>
				<tbody>
				<?php foreach ( TBT_AI::audio_slots() as $slot => $label ) : $row = $s['audio'][ $slot ]; ?>
					<tr>
						<td><strong><?php echo esc_html( $label ); ?></strong></td>
						<td><?php echo self::key_cell( $row['key'] ); // phpcs:ignore WordPress.Security.EscapeOutput ?></td>
						<td><input type="password" name="audio[<?php echo esc_attr( $slot ); ?>][key]" value="" class="regular-text" placeholder="leave blank to keep" autocomplete="new-password"></td>
						<td><?php if ( '' !== $row['key'] ) : ?><label><input type="checkbox" name="audio[<?php echo esc_attr( $slot ); ?>][remove]" value="1"> remove</label><?php endif; ?></td>
						<td style="white-space:nowrap;"><?php self::test_button( 'audio', $slot ); ?></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>

			<h2 style="margin-top:28px;">Prices</h2>
			<p class="description">US dollars per 1 million tokens, from the providers’ price pages. Used only for the estimated cost on the Spend tab. A model with no price shows tokens only. For Gemini image models, enter the output price per 1M tokens from Google’s price page.</p>
			<table class="widefat striped" style="max-width:600px;">
				<thead><tr><th>Model</th><th>$ in / 1M</th><th>$ out / 1M</th></tr></thead>
				<tbody>
				<?php
				$i = 0;
				foreach ( self::price_models( $s ) as $model ) :
					$p = isset( $s['prices'][ $model ] ) ? $s['prices'][ $model ] : array( 'in' => '', 'out' => '' );
					?>
					<tr>
						<td><code><?php echo esc_html( $model ); ?></code><input type="hidden" name="prices[<?php echo (int) $i; ?>][model]" value="<?php echo esc_attr( $model ); ?>"></td>
						<td><input type="text" inputmode="decimal" name="prices[<?php echo (int) $i; ?>][in]" value="<?php echo esc_attr( (string) $p['in'] ); ?>" style="width:90px;"></td>
						<td><input type="text" inputmode="decimal" name="prices[<?php echo (int) $i; ?>][out]" value="<?php echo esc_attr( (string) $p['out'] ); ?>" style="width:90px;"></td>
					</tr>
					<?php
					++$i;
				endforeach;
				?>
					<tr>
						<td><input type="text" name="prices[<?php echo (int) $i; ?>][model]" value="" placeholder="add a model" style="width:180px;"></td>
						<td><input type="text" inputmode="decimal" name="prices[<?php echo (int) $i; ?>][in]" value="" style="width:90px;"></td>
						<td><input type="text" inputmode="decimal" name="prices[<?php echo (int) $i; ?>][out]" value="" style="width:90px;"></td>
					</tr>
				</tbody>
			</table>

			<?php submit_button( 'Save' ); ?>
		</form>

		<script>
		( function () {
			var ajax = <?php echo wp_json_encode( admin_url( 'admin-ajax.php' ) ); ?>;
			var nonce = <?php echo wp_json_encode( wp_create_nonce( self::NONCE_TEST ) ); ?>;
			document.querySelectorAll( '.tbt-ai-test' ).forEach( function ( btn ) {
				btn.addEventListener( 'click', function () {
					var out = btn.nextElementSibling;
					var body = new FormData();
					body.append( 'action', <?php echo wp_json_encode( self::TEST ); ?> );
					body.append( 'nonce', nonce );
					body.append( 'kind', btn.dataset.kind );
					body.append( 'slot', btn.dataset.slot );
					btn.disabled = true;
					out.style.color = '#50575e';
					out.textContent = 'Testing…';
					fetch( ajax, { method: 'POST', credentials: 'same-origin', body: body } )
						.then( function ( r ) { return r.json(); } )
						.then( function ( res ) {
							var d = ( res && res.data ) || {};
							out.textContent = d.message || 'Something went wrong.';
							out.style.color = ( res.success && d.ok ) ? '#008a20' : '#b32d2e';
						} )
						.catch( function () {
							out.textContent = 'Something went wrong.';
							out.style.color = '#b32d2e';
						} )
						.then( function () { btn.disabled = false; } );
				} );
			} );
		} )();
		</script>
		<?php
	}

	/**
	 * Models to list under Prices: priced, used in a slot or the backup, or
	 * seen in the log.
	 */
	private static function price_models( array $s ) {
		global $wpdb;
		$models = array_keys( $s['prices'] );
		foreach ( $s['text'] as $row ) {
			$models[] = trim( (string) $row['model'] );
		}
		foreach ( $s['image'] as $row ) {
			$model    = trim( (string) $row['model'] );
			$default  = 'gemini' === TBT_AI::normalise_image_provider( $row['provider'] ) ? TBT_AI::DEFAULT_GEMINI_IMAGE_MODEL : TBT_AI::DEFAULT_IMAGE_MODEL;
			$models[] = '' !== $model ? $model : $default;
		}
		$models[] = trim( (string) $s['backup']['model'] );
		if ( get_option( 'tbt_hub_db_version' ) === TBT_HUB_DB_VERSION ) {
			$logged = $wpdb->get_col( "SELECT DISTINCT model FROM " . TBT_AI::table() . " WHERE model <> ''" ); // phpcs:ignore
			$models = array_merge( $models, (array) $logged );
		}
		$models = array_values( array_unique( array_filter( $models ) ) );
		sort( $models );
		return $models;
	}

	/* ------------------------------------------------------------------ *
	 * Spend
	 * ------------------------------------------------------------------ */

	private static function render_spend() {
		global $wpdb;

		if ( get_option( 'tbt_hub_db_version' ) !== TBT_HUB_DB_VERSION ) {
			echo '<div class="notice notice-warning inline"><p>The usage log is not set up yet. Reload this page in a moment.</p></div>';
			return;
		}

		$s     = TBT_AI::settings();
		$table = TBT_AI::table();

		// Month picker: this month and the 11 before it, plus "last 12 months".
		$current = gmdate( 'Y-m' );
		$period  = isset( $_GET['period'] ) ? sanitize_text_field( wp_unslash( $_GET['period'] ) ) : $current; // phpcs:ignore WordPress.Security.NonceVerification
		$months  = array();
		for ( $i = 0; $i < 12; $i++ ) {
			$months[] = gmdate( 'Y-m', strtotime( gmdate( 'Y-m-01' ) . " -{$i} months" ) );
		}
		if ( '12m' !== $period && ! in_array( $period, $months, true ) ) {
			$period = $current;
		}

		if ( '12m' === $period ) {
			$from = $months[11] . '-01 00:00:00';
			$to   = gmdate( 'Y-m-d H:i:s', strtotime( gmdate( 'Y-m-01' ) . ' +1 month' ) );
		} else {
			$from = $period . '-01 00:00:00';
			$to   = gmdate( 'Y-m-d H:i:s', strtotime( $period . '-01 +1 month' ) );
		}
		?>
		<form method="get" style="margin-bottom:12px;">
			<input type="hidden" name="page" value="<?php echo esc_attr( self::SLUG ); ?>">
			<input type="hidden" name="tab" value="spend">
			<label for="tbt-ai-period"><strong>Period</strong></label>
			<select id="tbt-ai-period" name="period" onchange="this.form.submit()">
				<?php foreach ( $months as $m ) : ?>
					<option value="<?php echo esc_attr( $m ); ?>" <?php selected( $period, $m ); ?>><?php echo esc_html( date_i18n( 'F Y', strtotime( $m . '-01' ) ) ); ?></option>
				<?php endforeach; ?>
				<option value="12m" <?php selected( $period, '12m' ); ?>>Last 12 months</option>
			</select>
		</form>
		<?php
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is ours.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT tool, provider, model,
					COUNT(*) AS calls,
					SUM( ok = 0 ) AS failed,
					SUM( input_tokens ) AS tin,
					SUM( output_tokens ) AS tout,
					SUM( chars ) AS chars
				FROM {$table}
				WHERE created_at >= %s AND created_at < %s AND tool NOT LIKE %s
				GROUP BY tool, provider, model",
				$from,
				$to,
				'%:test'
			),
			ARRAY_A
		);
		// phpcs:enable

		// Fold rows into one line per tool.
		$labels = array();
		foreach ( TBT_AI::text_slots() as $slug => $label ) {
			$labels[ $slug ] = $label;
		}
		foreach ( TBT_AI::audio_slots() as $slug => $label ) {
			$labels[ 'audio:' . $slug ] = $label . ' (audio)';
		}
		foreach ( TBT_AI::image_slots() as $slug => $label ) {
			$labels[ 'image:' . $slug ] = $label . ' (images)';
		}

		$tools = array();
		$total = array( 'calls' => 0, 'failed' => 0, 'backup' => 0, 'tin' => 0, 'tout' => 0, 'chars' => 0, 'cost' => 0.0, 'unpriced' => false );
		foreach ( (array) $rows as $r ) {
			$t = $r['tool'];
			if ( ! isset( $tools[ $t ] ) ) {
				$tools[ $t ] = array( 'calls' => 0, 'failed' => 0, 'backup' => 0, 'tin' => 0, 'tout' => 0, 'chars' => 0, 'cost' => 0.0, 'unpriced' => false );
			}
			$cost = 'elevenlabs' === $r['provider'] ? 0.0 : TBT_AI::cost( $r['model'], $r['tin'], $r['tout'], $s['prices'] );
			$ok   = (int) $r['calls'] - (int) $r['failed'];

			foreach ( array( 'calls', 'failed', 'tin', 'tout', 'chars' ) as $k ) {
				$tools[ $t ][ $k ] += (int) $r[ $k ];
				$total[ $k ]       += (int) $r[ $k ];
			}
			if ( 'anthropic' === $r['provider'] ) {
				$tools[ $t ]['backup'] += $ok;
				$total['backup']       += $ok;
			}
			if ( null === $cost ) {
				if ( (int) $r['tin'] + (int) $r['tout'] > 0 ) {
					$tools[ $t ]['unpriced'] = true;
					$total['unpriced']       = true;
				}
			} else {
				$tools[ $t ]['cost'] += $cost;
				$total['cost']       += $cost;
			}
		}

		if ( empty( $tools ) ) {
			echo '<p>No AI calls through TBT → AI Keys in this period yet. Calls appear here once a tool uses a key from this page (tests are not counted).</p>';
			self::spend_footnote();
			return;
		}

		uasort(
			$tools,
			function ( $a, $b ) {
				return $b['cost'] <=> $a['cost'] ?: $b['calls'] <=> $a['calls'];
			}
		);
		?>
		<table class="widefat striped" style="max-width:1100px;">
			<thead><tr>
				<th>Tool</th><th style="text-align:right;">Calls</th><th style="text-align:right;">Failed</th><th style="text-align:right;">Backup used</th>
				<th style="text-align:right;">Input tokens</th><th style="text-align:right;">Output tokens</th><th style="text-align:right;">Characters</th><th style="text-align:right;">Est. cost ($)</th>
			</tr></thead>
			<tbody>
			<?php foreach ( $tools as $tool => $t ) : ?>
				<tr>
					<td>
						<details>
							<summary style="cursor:pointer;"><strong><?php echo esc_html( isset( $labels[ $tool ] ) ? $labels[ $tool ] : $tool ); ?></strong></summary>
							<?php self::render_recent( $tool, $from, $to ); ?>
						</details>
					</td>
					<?php self::number_cells( $t ); ?>
				</tr>
			<?php endforeach; ?>
			</tbody>
			<tfoot>
				<tr><th><strong>Total</strong></th><?php self::number_cells( $total, true ); ?></tr>
			</tfoot>
		</table>
		<?php
		self::spend_footnote();
	}

	private static function number_cells( array $t, $bold = false ) {
		$cells = array(
			number_format_i18n( $t['calls'] ),
			number_format_i18n( $t['failed'] ),
			number_format_i18n( $t['backup'] ),
			number_format_i18n( $t['tin'] ),
			number_format_i18n( $t['tout'] ),
			$t['chars'] ? number_format_i18n( $t['chars'] ) : '—',
			( $t['tin'] + $t['tout'] > 0 ) ? number_format_i18n( $t['cost'], 4 ) . ( $t['unpriced'] ? ' *' : '' ) : '—',
		);
		foreach ( $cells as $c ) {
			printf( '<td style="text-align:right;">%s</td>', $bold ? '<strong>' . esc_html( $c ) . '</strong>' : esc_html( $c ) );
		}
	}

	private static function render_recent( $tool, $from, $to ) {
		global $wpdb;
		$table = TBT_AI::table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$calls = $wpdb->get_results( $wpdb->prepare( "SELECT created_at, provider, model, ok, error, ms FROM {$table} WHERE tool = %s AND created_at >= %s AND created_at < %s ORDER BY id DESC LIMIT 20", $tool, $from, $to ), ARRAY_A );
		if ( empty( $calls ) ) {
			return;
		}
		echo '<table class="widefat" style="margin-top:8px;font-size:12px;"><thead><tr><th>When</th><th>Provider</th><th>Model</th><th>Result</th><th>Seconds</th></tr></thead><tbody>';
		foreach ( $calls as $c ) {
			printf(
				'<tr><td>%1$s</td><td>%2$s</td><td>%3$s</td><td style="color:%4$s;">%5$s</td><td>%6$s</td></tr>',
				esc_html( get_date_from_gmt( $c['created_at'], 'j M H:i' ) ),
				esc_html( $c['provider'] ),
				esc_html( $c['model'] ),
				$c['ok'] ? '#008a20' : '#b32d2e',
				esc_html( $c['ok'] ? '✓' : '✗ ' . $c['error'] ),
				esc_html( number_format_i18n( $c['ms'] / 1000, 1 ) )
			);
		}
		echo '</tbody></table>';
	}

	private static function spend_footnote() {
		echo '<p class="description" style="max-width:800px;margin-top:12px;">Estimated from token counts and the prices on the Keys tab (* = a model with no price yet). Your OpenAI, Anthropic, Google and ElevenLabs dashboards show the amounts actually billed; with one key per tool you can filter them by key.</p>';
	}
}
