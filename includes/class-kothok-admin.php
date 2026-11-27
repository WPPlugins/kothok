<?php
/**
 * The Kothok page in WordPress admin, in the Kothok dashboard's look.
 *
 * Not connected: onboarding. Create a Kothok account here, or connect an
 * existing one. Connected: Overview, Messenger, Knowledge, Billing and
 * Settings tabs. The merchant edits the knowledge base in the Kothok
 * dashboard. The Knowledge tab opens it through a one-time signed-in link.
 *
 * Every action is a form posted to admin-post.php with a nonce, and needs
 * manage_options. The CSS loads on this page only and is scoped to .kothok.
 * All output is escaped where it is printed.
 *
 * @package Kothok
 */

defined( 'ABSPATH' ) || exit;

class Kothok_Admin {

	const PAGE        = 'kothok';
	// The Kothok K mark. WordPress paints the fill in the colour of the admin menu.
	const MENU_ICON   = 'data:image/svg+xml;base64,PHN2ZyB4bWxucz0iaHR0cDovL3d3dy53My5vcmcvMjAwMC9zdmciIHZpZXdCb3g9Ii0xNyAwIDI4NiAyODYiPjxwYXRoIGZpbGw9ImJsYWNrIiBkPSJNMTAgMEwxMDAgMFExMTAgMCAxMTAgMTBMMTEwIDE0MFExMTAgMTQ0IDEwNy44IDE0Ny40TDIzLjQgMjc3LjZRMTggMjg2IDggMjg2TDEwIDI4NlEwIDI4NiAwIDI3NkwwIDEwUTAgMCAxMCAwWk0xMTUuNCAxMzkuOEwyMTMuOCA5LjZRMjIxIDAgMjMzIDBMMjQyIDBRMjUyIDAgMjUyIDEwTDI1MiAxMzRRMjUyIDE0NCAyNDIgMTQzLjlMMTE3IDE0M1ExMTMgMTQzIDExNS40IDEzOS44Wk0xMTQuMiAxNDkuNEwyMjkuNSAyMzQuNFEyNTIgMjUxIDI1MiAyNzlMMjUyIDI3NlEyNTIgMjg2IDI0MiAyODZMMTIxIDI4NlExMTEgMjg2IDExMSAyNzZMMTExIDE1MVExMTEgMTQ3IDExNC4yIDE0OS40WiIvPjwvc3ZnPg==';
	const ACTION_SAVE = 'kothok_save';
	const ACTION_SYNC = 'kothok_sync_now';
	const ACTION_SELLING = 'kothok_selling';
	const ACTION_CONFLICT = 'kothok_conflict';
	// Chat plugins whose button sits where Kothok's does, by folder slug. With
	// two of them, a visitor sees two chat buttons and does not know which to use.
	const OTHER_CHATS = array(
		'chatway-live-chat'                   => 'Chatway',
		'tidio-live-chat'                     => 'Tidio',
		'tawkto-live-chat'                    => 'tawk.to',
		'crisp'                               => 'Crisp',
		'wp-live-chat-software-for-wordpress' => 'LiveChat',
		'smartsupp-live-chat'                 => 'Smartsupp',
		'jivochat'                            => 'JivoChat',
		'zoho-salesiq'                        => 'Zoho SalesIQ',
	);
	const TABS        = array( 'overview', 'widget', 'knowledge', 'billing', 'settings' );

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_action( 'admin_post_' . self::ACTION_SAVE, array( __CLASS__, 'save' ) );
		add_action( 'admin_post_' . self::ACTION_SYNC, array( __CLASS__, 'sync_now' ) );
		add_action( 'admin_post_' . self::ACTION_SELLING, array( __CLASS__, 'save_selling' ) );
		add_action( 'admin_post_' . self::ACTION_CONFLICT, array( __CLASS__, 'save_conflict' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( KOTHOK_FILE ), array( __CLASS__, 'links' ) );
		add_action( 'admin_notices', array( __CLASS__, 'auth_notice' ) );
	}

	/**
	 * On every admin screen except Kothok's own, while Kothok refuses this
	 * site's token. The sync has stopped, and the merchant may not open the
	 * Kothok page for weeks. The cost is one option read, for administrators only.
	 */
	public static function auth_notice() {
		// Not connected: a marker left by a 401 that landed just after a
		// Disconnect must not keep the notice on the screen permanently.
		if ( ! current_user_can( 'manage_options' ) || ! Kothok_Options::is_connected() ) {
			return;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( $screen && 'toplevel_page_' . self::PAGE === $screen->id ) {
			return; // The Kothok page shows its own banner.
		}
		$failing = Kothok_Options::auth_failing();
		if ( ! $failing ) {
			return;
		}
		printf(
			'<div class="notice notice-error"><p>%s <a href="%s">%s</a></p></div>',
			esc_html( self::auth_text( $failing ) ),
			esc_url( Kothok_Connect::admin_url() ),
			esc_html__( 'Reconnect Kothok', 'kothok' )
		);
	}

	private static function auth_text( array $failing ) {
		return sprintf(
			/* translators: %s: date and time */
			__( 'Kothok refuses this site\'s key (since %s). If you disconnected it in the Kothok dashboard, click Reconnect or Disconnect here. Product and page syncing is paused; the chat widget keeps working.', 'kothok' ),
			wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $failing['since'] )
		);
	}

	public static function menu() {
		$hook = add_menu_page( __( 'Kothok', 'kothok' ), __( 'Kothok', 'kothok' ), 'manage_options', self::PAGE, array( __CLASS__, 'render' ), self::MENU_ICON, 58 );
		// The Kothok page schedules again any job that a deactivation or a
		// failed activation left unscheduled. Only this page pays for the check.
		add_action( 'load-' . $hook, array( 'Kothok_Jobs', 'resume' ) );
	}

	public static function links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( Kothok_Connect::admin_url() ) . '">' . esc_html__( 'Settings', 'kothok' ) . '</a>' );
		return $links;
	}

	public static function assets( $hook ) {
		if ( 'toplevel_page_' . self::PAGE !== $hook ) {
			return;
		}
		wp_enqueue_style( 'kothok-admin', plugins_url( 'assets/admin.css', KOTHOK_FILE ), array(), KOTHOK_VERSION );
		// Plain, readable JavaScript on core's own packages: no build step, no bundled library.
		wp_enqueue_script(
			'kothok-admin',
			plugins_url( 'assets/admin.js', KOTHOK_FILE ),
			array( 'wp-api-fetch', 'wp-i18n', 'wp-html-entities' ),
			KOTHOK_VERSION,
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);
		wp_set_script_translations( 'kothok-admin', 'kothok' );
		// For the live sync progress (assets/admin.js). Core's api-fetch adds the REST nonce.
		wp_add_inline_script(
			'kothok-admin',
			'window.kothokLive = ' . wp_json_encode(
				array(
					'run'      => '/kothok/v1/run',
					'progress' => '/kothok/v1/progress',
				)
			) . ';',
			'before'
		);
	}

	private static function guard( $action ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to change Kothok settings.', 'kothok' ), 403 );
		}
		check_admin_referer( $action );
	}

	private static function tab_url( $tab, array $args = array() ) {
		return add_query_arg( array_merge( array( 'tab' => $tab ), $args ), Kothok_Connect::admin_url() );
	}

	// ------------------------------------------------------------------
	// Actions
	// ------------------------------------------------------------------

	public static function save() {
		self::guard( self::ACTION_SAVE );
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- checked in guard().
		$tab = isset( $_POST['tab'] ) ? sanitize_key( wp_unslash( $_POST['tab'] ) ) : '';
		$tab = in_array( $tab, self::TABS, true ) ? $tab : 'overview';

		if ( isset( $_POST['public_key_only'] ) ) {
			if ( ! Kothok_Options::is_connected() && isset( $_POST['public_key'] ) ) {
				// The manual way in, for agencies and locked-down admins. Only the
				// key changes: the Messenger settings stay as they are.
				Kothok_Options::save_widget(
					array(
						'public_key' => sanitize_text_field( wp_unslash( $_POST['public_key'] ) ),
						'enabled'    => true,
					)
				);
			}
		} elseif ( isset( $_POST['reset_color'] ) ) {
			// A colour from plugin 1.2 or older, which no field here edits any more.
			Kothok_Options::save_widget(
				array(
					'color'        => '',
					'color_synced' => false,
				)
			);
		} elseif ( isset( $_POST['widget'] ) ) {
			// Ticked pages from the list, plus any other IDs typed below it.
			$hide_on = isset( $_POST['hide_pages'] ) ? array_map( 'absint', (array) wp_unslash( $_POST['hide_pages'] ) ) : array();
			if ( isset( $_POST['hide_on'] ) ) {
				$hide_on = array_merge( $hide_on, array_map( 'absint', explode( ',', sanitize_text_field( wp_unslash( $_POST['hide_on'] ) ) ) ) );
			}
			$offset = function ( $name ) {
				// phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in guard().
				$value = isset( $_POST[ $name ] ) ? trim( sanitize_text_field( wp_unslash( $_POST[ $name ] ) ) ) : '';
				// Empty keeps the widget's default; 0 is a real distance.
				return is_numeric( $value ) ? min( 200, absint( $value ) ) : '';
			};
			// Position and colour are not posted: the dashboard sets them.
			$widget = array(
				'enabled'       => ! empty( $_POST['enabled'] ),
				'open'          => ! empty( $_POST['open'] ),
				'promo'         => ! empty( $_POST['promo'] ),
				'hide_on'       => array_values( array_unique( array_filter( $hide_on ) ) ),
				'hide_checkout' => ! empty( $_POST['hide_checkout'] ),
				'offset_x'      => $offset( 'offset_x' ),
				'offset_y'      => $offset( 'offset_y' ),
			);
			Kothok_Options::save_widget( $widget );
		}

		if ( isset( $_POST['sync'] ) ) {
			$before = Kothok_Options::settings();
			$hosts  = isset( $_POST['image_hosts'] ) ? explode( ',', sanitize_text_field( wp_unslash( $_POST['image_hosts'] ) ) ) : $before['image_hosts'];
			$hosts  = array_values( array_filter( array_map( function ( $h ) {
				$h = strtolower( trim( $h ) );
				return preg_match( '/^[a-z0-9.-]+\.[a-z]{2,}$/', $h ) ? $h : '';
			}, (array) $hosts ) ) );
			$exclude = $before['exclude_pages'];
			if ( isset( $_POST['exclude_present'] ) ) {
				// The chips, or without JavaScript the IDs field.
				$exclude = isset( $_POST['exclude_pages'] ) ? (array) wp_unslash( $_POST['exclude_pages'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- absint below.
				if ( isset( $_POST['exclude_ids'] ) ) {
					$exclude = array_merge( $exclude, explode( ',', sanitize_text_field( wp_unslash( $_POST['exclude_ids'] ) ) ) );
				}
				$exclude = array_slice( array_values( array_unique( array_filter( array_map( 'absint', $exclude ) ) ) ), 0, 500 );
			}
			$settings = array(
				'sync_paused'   => isset( $_POST['sync_paused'] ) ? ! empty( $_POST['sync_paused'] ) : $before['sync_paused'],
				'push_posts'    => isset( $_POST['push_posts_present'] ) ? ! empty( $_POST['push_posts'] ) : $before['push_posts'],
				'image_hosts'   => array_slice( $hosts, 0, 10 ),
				'exclude_pages' => $exclude,
			);
			Kothok_Options::save_settings( $settings );
			// A page left out, or taken back: send it again. item() sends a delete for a page left out.
			$changed = array_merge( array_diff( $exclude, (array) $before['exclude_pages'] ), array_diff( (array) $before['exclude_pages'], $exclude ) );
			if ( $changed && Kothok_Options::is_connected() ) {
				Kothok_Queue::note( Kothok_Content::QUEUE, array_fill_keys( array_map( 'intval', $changed ), 'upsert' ) );
				Kothok_Jobs::enqueue( Kothok_Content::HOOK_PUSH );
			}
			if ( Kothok_Options::is_connected() && $before['image_hosts'] !== $settings['image_hosts'] ) {
				$result = Kothok_Api::request( 'POST', '/integrations/wordpress/v1/settings', array( 'image_hosts' => $settings['image_hosts'] ) );
				if ( ! Kothok_Api::ok( $result ) ) {
					Kothok_Options::record_error( $result['error'] );
				}
			}
			if ( $settings['push_posts'] && ! $before['push_posts'] ) {
				Kothok_Jobs::enqueue( Kothok_Content::HOOK_FULL );
			}
			if ( $before['sync_paused'] && ! $settings['sync_paused'] ) {
				// Changes noted while paused are still queued; send them now.
				Kothok_Jobs::resume();
			}
		}
		// phpcs:enable
		wp_safe_redirect( self::tab_url( $tab, array( 'saved' => '1' ) ) );
		exit;
	}

	/** The answer to "Visitors see two chat buttons": hide Kothok's chat, or keep both. */
	public static function save_conflict() {
		self::guard( self::ACTION_CONFLICT );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in guard().
		$choice = isset( $_POST['choice'] ) ? sanitize_key( wp_unslash( $_POST['choice'] ) ) : '';
		if ( 'hide' === $choice ) {
			Kothok_Options::save_widget( array( 'enabled' => false ) );
		} elseif ( 'keep' === $choice ) {
			$settings = Kothok_Options::settings();
			Kothok_Options::save_settings( array( 'chats_ok' => array_values( array_unique( array_merge( (array) $settings['chats_ok'], array_keys( self::other_chats() ) ) ) ) ) );
		}
		wp_safe_redirect( self::tab_url( 'overview', array( 'saved' => '1' ) ) );
		exit;
	}

	/**
	 * The other chat plugins that are active, and that the merchant did not
	 * choose to keep: folder slug => name.
	 */
	private static function other_chats() {
		$active = (array) get_option( 'active_plugins', array() );
		if ( is_multisite() ) {
			$active = array_merge( $active, array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
		}
		$kept  = (array) Kothok_Options::settings()['chats_ok'];
		$found = array();
		foreach ( $active as $file ) {
			$slug = strtok( (string) $file, '/' );
			if ( isset( self::OTHER_CHATS[ $slug ] ) && ! in_array( $slug, $kept, true ) ) {
				$found[ $slug ] = self::OTHER_CHATS[ $slug ];
			}
		}
		return $found;
	}

	private static function render_conflict() {
		$others = Kothok_Options::widget()['enabled'] ? self::other_chats() : array();
		if ( ! $others ) {
			return;
		}
		$names = implode( ', ', $others );
		?>
		<div class="kothok-banner" role="status">
			<div class="kothok-banner-body">
				<span class="kothok-tile sm"><?php echo self::icon( 'chat', 18 ); // phpcs:ignore WordPress.Security.EscapeOutput -- static SVG. ?></span>
				<div><strong><?php esc_html_e( 'Visitors see two chat buttons', 'kothok' ); ?></strong>
					<?php /* translators: %s: names of other chat plugins, such as "Chatway" */ ?>
					<span><?php echo esc_html( sprintf( __( '%s is also active on this site. Choose one chat, so that visitors know where to ask.', 'kothok' ), $names ) ); ?></span></div>
			</div>
			<div class="kothok-actions">
				<a class="kothok-btn kothok-btn-outline" href="<?php echo esc_url( admin_url( 'plugins.php' ) ); ?>"><?php esc_html_e( 'Open Plugins', 'kothok' ); ?></a>
				<?php
				self::form_open( self::ACTION_CONFLICT, array( 'choice' => 'hide' ), 'kothok-inline' );
				self::button( __( "Hide Kothok's chat", 'kothok' ), 'outline' );
				echo '</form>';
				self::form_open( self::ACTION_CONFLICT, array( 'choice' => 'keep' ), 'kothok-inline' );
				self::button( __( 'Keep both', 'kothok' ), 'outline' );
				echo '</form>';
				?>
			</div>
		</div>
		<?php
	}

	public static function sync_now() {
		self::guard( self::ACTION_SYNC );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in guard().
		$what = isset( $_POST['what'] ) && 'content' === $_POST['what'] ? 'content' : 'products';
		if ( 'products' === $what ) {
			Kothok_Full_Sync::clear_busy();
		}
		Kothok_Jobs::enqueue( 'content' === $what ? Kothok_Content::HOOK_FULL : Kothok_Full_Sync::HOOK_START );
		wp_safe_redirect( self::tab_url( 'content' === $what ? 'knowledge' : 'overview', array( 'syncing' => '1' ) ) );
		exit;
	}

	/**
	 * The selling switch and the customer-email setting.
	 *
	 * The plugin tells Kothok first, and Kothok pings this site before it
	 * answers. Only an answer turns selling on here. "Off" takes effect on
	 * this site at once, even when the plugin cannot tell Kothok. The
	 * merchant's "off" must stop orders, whatever Kothok's state.
	 */
	public static function save_selling() {
		self::guard( self::ACTION_SELLING );
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- checked in guard().
		$enabled = ! empty( $_POST['selling_enabled'] );
		$emails  = ! empty( $_POST['selling_customer_emails'] );
		// phpcs:enable
		$status = (array) get_option( Kothok_Options::STATUS, array() );
		if ( ! Kothok_Options::is_connected() || ( $enabled && empty( $status['selling_available'] ) ) ) {
			wp_safe_redirect( self::tab_url( 'settings' ) );
			exit;
		}
		$before = Kothok_Options::settings();
		Kothok_Options::save_settings( array( 'selling_customer_emails' => $emails ) );
		if ( ! $enabled ) {
			Kothok_Options::save_settings( array( 'selling_enabled' => false ) );
		}
		$result = Kothok_Api::selling( $enabled, $emails );
		if ( Kothok_Api::ok( $result ) && is_array( $result['body'] ) ) {
			$answer = $result['body'];
			Kothok_Options::save_selling(
				array(
					'enabled'    => ! empty( $answer['enabled'] ),
					'status'     => isset( $answer['status'] ) ? (string) $answer['status'] : '',
					'last_error' => isset( $answer['last_error'] ) && is_string( $answer['last_error'] ) ? $answer['last_error'] : null,
					'at'         => time(),
				)
			);
			Kothok_Options::save_settings( array( 'selling_enabled' => $enabled && ! empty( $answer['enabled'] ) ) );
			// Kothok's selling_enabled gates the order routes: read it now,
			// not when the cached status expires.
			Kothok_Api::status( Kothok_Api::INTERACTIVE_TIMEOUT );
		} elseif ( $enabled ) {
			Kothok_Options::record_error(
				/* translators: %s: error from Kothok */
				sprintf( __( 'Selling in chat could not be switched on: %s', 'kothok' ), $result['error'] )
			);
		} elseif ( $before['selling_enabled'] ) {
			Kothok_Options::record_error(
				/* translators: %s: error from Kothok */
				sprintf( __( 'Selling in chat is off on this site, but Kothok could not be told (%s). Save again to retry.', 'kothok' ), $result['error'] )
			);
		}
		wp_safe_redirect( self::tab_url( 'settings', array( 'saved' => '1' ) ) );
		exit;
	}

	/**
	 * On, Off, or why Kothok cannot reach the site, from Kothok's last
	 * answer to the switch.
	 *
	 * @return array{0:string, 1:string} tone and text.
	 */
	private static function selling_state() {
		$settings = Kothok_Options::settings();
		if ( ! $settings['selling_enabled'] ) {
			return array( '', __( 'Off', 'kothok' ) );
		}
		$status = (array) get_option( Kothok_Options::STATUS, array() );
		if ( empty( $status['selling_available'] ) ) {
			// Kothok withdrew selling for this site (for example, rolled the
			// flag back) while the merchant's switch is still on.
			return array( 'warn', __( 'Selling in chat is paused by Kothok', 'kothok' ) );
		}
		$selling = Kothok_Options::selling();
		if ( isset( $selling['status'] ) && 'error' === $selling['status'] ) {
			$error = ! empty( $selling['last_error'] ) ? (string) $selling['last_error'] : __( 'no answer from this site', 'kothok' );
			// Kothok's message may already start with this.
			if ( 0 === stripos( $error, "Kothok can't reach" ) ) {
				return array( 'warn', $error );
			}
			/* translators: %s: error from Kothok */
			return array( 'warn', sprintf( __( 'Kothok can\'t reach this site: %s', 'kothok' ), $error ) );
		}
		return array( 'on', __( 'On', 'kothok' ) );
	}

	// ------------------------------------------------------------------
	// Pieces
	// ------------------------------------------------------------------

	/** Lucide icons, inline: no icon font, no request. */
	private static function icon( $name, $size = 18 ) {
		$paths = array(
			'chat'     => '<path d="M7.9 20A9 9 0 1 0 4 16.1L2 22Z"/>',
			'package'  => '<path d="m7.5 4.27 9 5.15"/><path d="M21 8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16Z"/><path d="m3.3 7 8.7 5 8.7-5"/><path d="M12 22V12"/>',
			'book'     => '<path d="M2 3h6a4 4 0 0 1 4 4v14a3 3 0 0 0-3-3H2z"/><path d="M22 3h-6a4 4 0 0 0-4 4v14a3 3 0 0 1 3-3h7z"/>',
			'card'     => '<rect width="20" height="14" x="2" y="5" rx="2"/><line x1="2" x2="22" y1="10" y2="10"/>',
			'truck'    => '<path d="M14 18V6a2 2 0 0 0-2-2H4a2 2 0 0 0-2 2v11a1 1 0 0 0 1 1h2"/><path d="M15 18H9"/><path d="M19 18h2a1 1 0 0 0 1-1v-3.65a1 1 0 0 0-.22-.624l-3.48-4.35A1 1 0 0 0 17.52 8H14"/><circle cx="17" cy="18" r="2"/><circle cx="7" cy="18" r="2"/>',
			'refresh'  => '<path d="M3 12a9 9 0 0 1 9-9 9.75 9.75 0 0 1 6.74 2.74L21 8"/><path d="M21 3v5h-5"/><path d="M21 12a9 9 0 0 1-9 9 9.75 9.75 0 0 1-6.74-2.74L3 16"/><path d="M8 16H3v5"/>',
			'alert'    => '<path d="m21.73 18-8-14a2 2 0 0 0-3.48 0l-8 14A2 2 0 0 0 4 21h16a2 2 0 0 0 1.73-3"/><path d="M12 9v4"/><path d="M12 17h.01"/>',
			'check'    => '<path d="M20 6 9 17l-5-5"/>',
			'external' => '<path d="M15 3h6v6"/><path d="M10 14 21 3"/><path d="M18 13v6a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h6"/>',
			'arrow'    => '<path d="M5 12h14"/><path d="m12 5 7 7-7 7"/>',
			'globe'    => '<circle cx="12" cy="12" r="10"/><path d="M12 2a14.5 14.5 0 0 0 0 20 14.5 14.5 0 0 0 0-20"/><path d="M2 12h20"/>',
			'inbox'    => '<polyline points="22 12 16 12 14 15 10 15 8 12 2 12"/><path d="M5.45 5.11 2 12v6a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2v-6l-3.45-6.89A2 2 0 0 0 16.76 4H7.24a2 2 0 0 0-1.79 1.11z"/>',
			'palette'  => '<circle cx="13.5" cy="6.5" r=".5" fill="currentColor"/><circle cx="17.5" cy="10.5" r=".5" fill="currentColor"/><circle cx="8.5" cy="7.5" r=".5" fill="currentColor"/><circle cx="6.5" cy="12.5" r=".5" fill="currentColor"/><path d="M12 2C6.5 2 2 6.5 2 12s4.5 10 10 10c.926 0 1.648-.746 1.648-1.688 0-.437-.18-.835-.437-1.125-.29-.289-.438-.652-.438-1.125a1.64 1.64 0 0 1 1.668-1.668h1.996c3.051 0 5.555-2.503 5.555-5.554C21.965 6.012 17.461 2 12 2z"/>',
			'sparkles' => '<path d="M9.937 15.5A2 2 0 0 0 8.5 14.063l-6.135-1.582a.5.5 0 0 1 0-.962L8.5 9.936A2 2 0 0 0 9.937 8.5l1.582-6.135a.5.5 0 0 1 .963 0L14.063 8.5A2 2 0 0 0 15.5 9.937l6.135 1.581a.5.5 0 0 1 0 .964L15.5 14.063a2 2 0 0 0-1.437 1.437l-1.582 6.135a.5.5 0 0 1-.963 0z"/>',
			'send'     => '<path d="m22 2-7 20-4-9-9-4Z"/><path d="M22 2 11 13"/>',
		);
		$path = isset( $paths[ $name ] ) ? $paths[ $name ] : '';
		// Static markup from the list above; nothing user-supplied.
		return '<svg xmlns="http://www.w3.org/2000/svg" width="' . (int) $size . '" height="' . (int) $size . '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . $path . '</svg>';
	}

	private static function form_open( $action, array $hidden = array(), $class = '' ) {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"' . ( $class ? ' class="' . esc_attr( $class ) . '"' : '' ) . '>';
		echo '<input type="hidden" name="action" value="' . esc_attr( $action ) . '">';
		foreach ( $hidden as $name => $value ) {
			echo '<input type="hidden" name="' . esc_attr( $name ) . '" value="' . esc_attr( $value ) . '">';
		}
		wp_nonce_field( $action );
	}

	private static function button( $label, $style = 'primary', $icon = '' ) {
		echo '<button type="submit" class="kothok-btn kothok-btn-' . esc_attr( $style ) . '">';
		if ( $icon ) {
			echo self::icon( $icon, 16 ); // phpcs:ignore WordPress.Security.EscapeOutput -- static SVG.
		}
		echo esc_html( $label ) . '</button>';
	}

	/** A dashboard link button: posts to the handoff action, which redirects. */
	private static function open_in_kothok( $to, $label, $style = 'primary' ) {
		self::form_open( Kothok_Account::ACTION_OPEN, array( 'to' => $to ), 'kothok-inline' );
		self::button( $label, $style, 'external' );
		echo '</form>';
	}

	private static function metric( $tone, $icon, $label, $value, $sub ) {
		?>
		<div class="kothok-card kothok-metric kothok-tone-<?php echo esc_attr( $tone ); ?>">
			<span class="kothok-tile"><?php echo self::icon( $icon, 20 ); // phpcs:ignore WordPress.Security.EscapeOutput -- static SVG. ?></span>
			<div>
				<p class="kothok-label"><?php echo esc_html( $label ); ?></p>
				<div class="kothok-value"><strong><?php echo esc_html( $value ); ?></strong><span><?php echo esc_html( $sub ); ?></span></div>
			</div>
		</div>
		<?php
	}

	private static function banner( $kind, $icon, $title, $text ) {
		?>
		<div class="kothok-banner<?php echo $kind ? ' is-' . esc_attr( $kind ) : ''; ?>" role="status">
			<div class="kothok-banner-body">
				<span class="kothok-tile sm"><?php echo self::icon( $icon, 18 ); // phpcs:ignore WordPress.Security.EscapeOutput -- static SVG. ?></span>
				<div><strong><?php echo esc_html( $title ); ?></strong><span><?php echo esc_html( $text ); ?></span></div>
			</div>
		</div>
		<?php
	}

	/**
	 * One line of sync progress. While work waits, assets/admin.js runs the
	 * jobs and updates the line from the /progress route.
	 *
	 * @param array  $progress Kothok_Runner::progress().
	 * @param string $kind     "content" or "products".
	 */
	private static function live( array $progress, $kind ) {
		$line = $progress[ $kind ];
		?>
		<p class="kothok-live" data-kind="<?php echo esc_attr( $kind ); ?>"<?php echo $line['busy'] ? ' data-busy="1"' : ''; ?> role="status" aria-live="polite">
			<span class="kothok-live-dot" aria-hidden="true"></span><span class="kothok-live-text"><?php echo esc_html( $line['line'] ); ?></span>
		</p>
		<?php
	}

	/**
	 * Pages that Kothok did not add in the last 24 hours, with the reason and
	 * one action. Kothok answers a push at once and saves it later, so this is
	 * the only place where the merchant sees a refusal.
	 */
	private static function render_content_errors( array $status, $sources, $limit ) {
		$sync = isset( $status['content_sync'] ) && is_array( $status['content_sync'] ) ? $status['content_sync'] : array();
		$full = $limit && $sources >= $limit;
		if ( empty( $sync['failed'] ) && ! $full ) {
			return;
		}
		$failed = isset( $sync['failed'] ) ? (int) $sync['failed'] : 0;
		?>
		<div class="kothok-banner is-error" role="status">
			<div class="kothok-banner-body">
				<span class="kothok-tile sm"><?php echo self::icon( 'alert', 18 ); // phpcs:ignore WordPress.Security.EscapeOutput -- static SVG. ?></span>
				<div>
					<strong>
					<?php
					echo esc_html(
						$failed
							/* translators: %s: number of pages */
							? sprintf( _n( '%s page was not added to your assistant', '%s pages were not added to your assistant', $failed, 'kothok' ), number_format_i18n( $failed ) )
							: __( 'Your knowledge base is full', 'kothok' )
					);
					?>
					</strong>
					<?php if ( $full ) : ?>
						<?php /* translators: %s: number of sources */ ?>
						<span><?php echo esc_html( sprintf( __( 'Your plan allows %s knowledge sources, and all are used. Upgrade, or remove sources in the Kothok dashboard, to add more pages.', 'kothok' ), number_format_i18n( $limit ) ) ); ?></span>
					<?php elseif ( ! empty( $sync['batch_error'] ) ) : ?>
						<span><?php esc_html_e( 'Kothok could not save them. Click "Send all pages again" to try again.', 'kothok' ); ?></span>
					<?php endif; ?>
					<?php if ( ! empty( $sync['errors'] ) ) : ?>
						<ul class="kothok-errors">
							<?php
							foreach ( array_slice( (array) $sync['errors'], 0, 5 ) as $error ) {
								$id    = isset( $error['item'] ) ? absint( $error['item'] ) : 0;
								$title = $id ? get_the_title( $id ) : '';
								$text  = isset( $error['message'] ) ? (string) $error['message'] : '';
								// A full knowledge base: the banner says why once; the list names the pages.
								if ( $full && '' !== $title ) {
									echo '<li><b>' . esc_html( wp_strip_all_tags( $title ) ) . '</b></li>';
								} else {
									echo '<li>' . ( '' !== $title ? '<b>' . esc_html( wp_strip_all_tags( $title ) ) . '</b>: ' : '' ) . esc_html( $text ) . '</li>';
								}
							}
							?>
						</ul>
					<?php endif; ?>
				</div>
			</div>
			<?php if ( $full ) : ?>
				<div class="kothok-actions"><a class="kothok-btn kothok-btn-primary" href="<?php echo esc_url( self::tab_url( 'billing' ) ); ?>"><?php esc_html_e( 'See plans', 'kothok' ); ?></a></div>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * A field that holds a list of posts: chips, and a search that adds one
	 * (assets/admin.js). The chips' inputs start disabled: admin.js enables
	 * them. Without JavaScript, the IDs field in noscript carries the list.
	 *
	 * @param array $field id (prefix of the element IDs), label, name (of the
	 *                     chip inputs), ids, subtype (for /wp/v2/search),
	 *                     placeholder, remove (label format of the remove
	 *                     button), empty (text for an empty list), noscript
	 *                     (name of the IDs field) and noscript_id.
	 */
	private static function picker( array $field ) {
		$ids = array_values( array_filter( array_map( 'intval', (array) $field['ids'] ) ) );
		// Admin only: the titles of the chosen posts, in one query.
		$found = array();
		if ( $ids ) {
			foreach ( get_posts(
				array(
					'post_type'      => 'any',
					'post_status'    => 'any',
					'post__in'       => $ids,
					'posts_per_page' => count( $ids ),
					'orderby'        => 'post__in',
				)
			) as $item ) {
				$found[ $item->ID ] = $item;
			}
		}
		// Singular names by post type, for the chips and the search results.
		$types = array();
		foreach ( get_post_types( array( 'public' => true ), 'objects' ) as $name => $type ) {
			$types[ $name ] = $type->labels->singular_name;
		}
		$id = $field['id'];
		?>
		<div class="kothok-field kothok-section">
			<span class="kothok-field-label" id="<?php echo esc_attr( $id ); ?>-label"><?php echo esc_html( $field['label'] ); ?></span>
			<div class="kothok-picker" data-types="<?php echo esc_attr( wp_json_encode( $types ) ); ?>" data-name="<?php echo esc_attr( $field['name'] ); ?>" data-subtype="<?php echo esc_attr( $field['subtype'] ); ?>" data-remove="<?php echo esc_attr( $field['remove'] ); ?>">
				<ul class="kothok-chips" aria-labelledby="<?php echo esc_attr( $id ); ?>-label">
					<?php foreach ( $ids as $post_id ) : ?>
						<?php
						$item  = isset( $found[ $post_id ] ) ? $found[ $post_id ] : null;
						$title = $item ? get_the_title( $item ) : '';
						$title = '' !== $title ? $title : sprintf( /* translators: %d: post ID */ __( '#%d', 'kothok' ), $post_id );
						$kind  = $item && isset( $types[ $item->post_type ] ) ? $types[ $item->post_type ] : ( $item ? $item->post_type : __( 'Not found', 'kothok' ) );
						?>
						<li class="kothok-chip"><input type="hidden" name="<?php echo esc_attr( $field['name'] ); ?>" value="<?php echo (int) $post_id; ?>" disabled>
							<span><?php echo esc_html( $title ); ?></span><small><?php echo esc_html( $kind ); ?></small>
							<button type="button" class="kothok-chip-remove" aria-label="<?php echo esc_attr( sprintf( $field['remove'], $title ) ); ?>">&times;</button></li>
					<?php endforeach; ?>
				</ul>
				<div class="kothok-picker-search" hidden>
					<input id="<?php echo esc_attr( $id ); ?>-search" type="search" autocomplete="off" role="combobox" aria-autocomplete="list" aria-expanded="false" aria-controls="<?php echo esc_attr( $id ); ?>-results" aria-labelledby="<?php echo esc_attr( $id ); ?>-label" placeholder="<?php echo esc_attr( $field['placeholder'] ); ?>">
					<ul id="<?php echo esc_attr( $id ); ?>-results" class="kothok-results" role="listbox" hidden></ul>
				</div>
			</div>
			<p class="kothok-help kothok-picker-empty"<?php echo $ids ? ' hidden' : ''; ?>><?php echo esc_html( $field['empty'] ); ?></p>
			<noscript>
				<input id="<?php echo esc_attr( $field['noscript_id'] ); ?>" name="<?php echo esc_attr( $field['noscript'] ); ?>" type="text" aria-labelledby="<?php echo esc_attr( $id ); ?>-label" value="<?php echo esc_attr( implode( ',', $ids ) ); ?>">
				<p class="kothok-help"><?php esc_html_e( 'Page, post or product IDs, separated by commas.', 'kothok' ); ?></p>
			</noscript>
		</div>
		<?php
	}

	private static function bar( $label, $used, $quota ) {
		$used    = (int) $used;
		$percent = $quota ? min( 100, round( 100 * $used / max( 1, (int) $quota ) ) ) : 0;
		$state   = $percent >= 100 ? ' is-full' : ( $percent >= 80 ? ' is-high' : '' );
		?>
		<div class="kothok-bar-row">
			<div class="kothok-bar-top"><b><?php echo esc_html( $label ); ?></b>
				<span><?php echo esc_html( $quota ? sprintf( '%s / %s (%d%%)', number_format_i18n( $used ), number_format_i18n( (int) $quota ), $percent ) : number_format_i18n( $used ) ); ?></span></div>
			<div class="kothok-bar<?php echo esc_attr( $state ); ?>"><i style="width: <?php echo (int) $percent; ?>%"></i></div>
		</div>
		<?php
	}

	private static function check( $name, $checked, $title, $help ) {
		?>
		<label class="kothok-check">
			<input type="checkbox" name="<?php echo esc_attr( $name ); ?>" value="1" <?php checked( $checked ); ?>>
			<span><b><?php echo esc_html( $title ); ?></b><span><?php echo esc_html( $help ); ?></span></span>
		</label>
		<?php
	}

	// ------------------------------------------------------------------
	// Page
	// ------------------------------------------------------------------

	public static function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$connected = Kothok_Options::is_connected();
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- display state only.
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : '';
		$tab = in_array( $tab, self::TABS, true ) ? $tab : 'overview';
		$flags = array(
			'saved'    => isset( $_GET['saved'] ),
			'syncing'  => isset( $_GET['syncing'] ),
			'welcome'  => isset( $_GET['welcome'] ),
			'checkout' => isset( $_GET['checkout'] ) ? sanitize_key( wp_unslash( $_GET['checkout'] ) ) : '',
		);
		// phpcs:enable
		$status = (array) get_option( Kothok_Options::STATUS, array() );
		if ( $connected && ( empty( $status['fetched_at'] ) || time() - (int) $status['fetched_at'] > Kothok_Jobs::STATUS_TTL ) ) {
			Kothok_Api::status( Kothok_Api::INTERACTIVE_TIMEOUT );
			$status    = (array) get_option( Kothok_Options::STATUS, array() );
			$connected = Kothok_Options::is_connected();
		}
		$error   = (array) get_option( Kothok_Options::LAST_ERROR, array() );
		$failing = $connected ? Kothok_Options::auth_failing() : array();
		?>
		<div class="kothok">
			<div class="kothok-top">
				<div class="kothok-brand">
					<span class="kothok-mark" aria-hidden="true">K</span>
					<div>
						<h1><?php esc_html_e( 'Kothok AI', 'kothok' ); ?></h1>
						<p><?php echo esc_html( wp_parse_url( home_url(), PHP_URL_HOST ) ); ?></p>
					</div>
				</div>
				<div class="kothok-top-actions">
					<?php
					$unreachable = $connected && ! empty( $status['unreachable'] );
					$pill_class  = $failing || $unreachable ? ' is-warn' : ( $connected ? ' is-on' : '' );
					$pill_text   = $failing ? __( 'Reconnect needed', 'kothok' ) : ( $unreachable ? __( 'Kothok unreachable', 'kothok' ) : ( $connected ? __( 'Connected', 'kothok' ) : __( 'Not connected', 'kothok' ) ) );
					?>
					<span class="kothok-pill<?php echo esc_attr( $pill_class ); ?>"><?php echo esc_html( $pill_text ); ?></span>
					<?php
					if ( $connected ) {
						self::open_in_kothok( 'conversations', __( 'Inbox', 'kothok' ), 'outline' );
						self::open_in_kothok( 'dashboard', __( 'Open Kothok', 'kothok' ), 'outline' );
					}
					?>
				</div>
			</div>
			<div class="kothok-wrap">
				<?php
				if ( $failing ) {
					// Kothok cannot say "revoked" without telling any caller that a
					// connection exists, so the merchant decides: reconnect, or
					// disconnect if they meant to. Until then, the plugin tries again.
					self::banner( 'error', 'alert', __( 'Kothok refuses this site\'s key', 'kothok' ), self::auth_text( $failing ) . ' ' . __( 'It is retried every 15 minutes.', 'kothok' ) );
					self::form_open( Kothok_Connect::ACTION_CONNECT, array(), 'kothok-inline' );
					self::button( __( 'Reconnect', 'kothok' ), 'primary', 'globe' );
					echo '</form>';
					self::form_open( Kothok_Connect::ACTION_DISCONNECT, array(), 'kothok-inline' );
					self::button( __( 'Disconnect', 'kothok' ), 'danger' );
					echo '</form>';
				}
				// The refusal has its own banner above; any other error still shows.
				if ( ! empty( $error['message'] ) && ( ! $failing || $error['message'] !== $failing['message'] ) ) {
					self::banner( 'error', 'alert', __( 'Something needs your attention', 'kothok' ), $error['message'] );
				}
				if ( $connected && ! empty( $status['unreachable'] ) ) {
					self::banner( '', 'alert', __( 'Kothok cannot be reached right now', 'kothok' ), __( 'This page shows the last known state. Your chat and syncing continue when Kothok is back.', 'kothok' ) );
				}
				if ( $flags['saved'] ) {
					self::banner( 'ok', 'check', __( 'Saved', 'kothok' ), __( 'Your changes are live.', 'kothok' ) );
				}
				if ( ! empty( $status['min_plugin_version'] ) && version_compare( KOTHOK_VERSION, $status['min_plugin_version'], '<' ) ) {
					self::banner( '', 'alert', __( 'Update the Kothok plugin', 'kothok' ), __( 'Sync is paused until you update. The chat still works.', 'kothok' ) );
				}
				if ( $connected && defined( 'KOTHOK_SYNC_DISABLED' ) && KOTHOK_SYNC_DISABLED ) {
					// Set by a developer or a host. Without this banner, nothing tells the merchant why nothing syncs.
					self::banner( '', 'alert', __( 'Sync is switched off for this site', 'kothok' ), __( 'KOTHOK_SYNC_DISABLED is set in wp-config.php, so no page or product reaches Kothok. Remove it to sync again. The chat still works.', 'kothok' ) );
				}
				if ( ! $connected ) {
					self::render_onboarding();
				} else {
					self::render_tabs( $tab );
					call_user_func( array( __CLASS__, 'render_' . $tab ), $status, $flags );
				}
				?>
				<p class="kothok-footer"><?php echo esc_html( sprintf( /* translators: %s: version */ __( 'Kothok AI %s', 'kothok' ), KOTHOK_VERSION ) ); ?></p>
			</div>
		</div>
		<?php
	}

	private static function render_tabs( $current ) {
		$labels = array(
			'overview'  => __( 'Overview', 'kothok' ),
			'widget'    => __( 'Messenger', 'kothok' ),
			'knowledge' => __( 'Knowledge', 'kothok' ),
			'billing'   => __( 'Billing', 'kothok' ),
			'settings'  => __( 'Settings', 'kothok' ),
		);
		echo '<nav class="kothok-tabs" aria-label="' . esc_attr__( 'Kothok sections', 'kothok' ) . '">';
		foreach ( $labels as $tab => $label ) {
			$active = $tab === $current;
			echo '<a href="' . esc_url( self::tab_url( $tab ) ) . '"' . ( $active ? ' class="is-active" aria-current="page"' : '' ) . '>' . esc_html( $label ) . '</a>';
		}
		echo '</nav>';
	}

	// ------------------------------------------------------------------
	// Onboarding
	// ------------------------------------------------------------------

	private static function render_onboarding() {
		$user  = wp_get_current_user();
		$woo   = class_exists( 'WooCommerce' );
		$store = get_bloginfo( 'name' );
		?>
		<ol class="kothok-steps">
			<li class="is-current"><b>1</b><?php esc_html_e( 'Create your account', 'kothok' ); ?></li>
			<li><b>2</b><?php esc_html_e( 'Set up the chat', 'kothok' ); ?></li>
			<li><b>3</b><?php esc_html_e( 'Go live', 'kothok' ); ?></li>
		</ol>
		<div class="kothok-grid kothok-grid-2">
			<div class="kothok-card kothok-hero">
				<h2><?php esc_html_e( 'Add an AI assistant to your site', 'kothok' ); ?></h2>
				<p><?php esc_html_e( 'Kothok answers your visitors in a chat, from your own pages and products. It takes about a minute.', 'kothok' ); ?></p>
				<ul class="kothok-list">
					<li><?php echo self::icon( 'check', 16 ); // phpcs:ignore WordPress.Security.EscapeOutput -- static SVG. ?><?php esc_html_e( 'Learns from your published pages and policies', 'kothok' ); ?></li>
					<?php if ( $woo ) : ?>
						<li><?php echo self::icon( 'check', 16 ); // phpcs:ignore WordPress.Security.EscapeOutput -- static SVG. ?><?php esc_html_e( 'Knows your products, prices and stock, kept in sync', 'kothok' ); ?></li>
						<li><?php echo self::icon( 'check', 16 ); // phpcs:ignore WordPress.Security.EscapeOutput -- static SVG. ?><?php esc_html_e( 'Tells shoppers where their order is', 'kothok' ); ?></li>
					<?php endif; ?>
					<li><?php echo self::icon( 'check', 16 ); // phpcs:ignore WordPress.Security.EscapeOutput -- static SVG. ?><?php esc_html_e( 'Free to start. Upgrade from this page when you need more.', 'kothok' ); ?></li>
				</ul>
				<?php self::form_open( Kothok_Account::ACTION_SIGNUP ); ?>
					<div class="kothok-section">
						<div class="kothok-field"><label for="k-store"><?php esc_html_e( 'Store name', 'kothok' ); ?></label>
							<input id="k-store" name="store_name" type="text" required value="<?php echo esc_attr( $store ); ?>"></div>
						<div class="kothok-field"><label for="k-name"><?php esc_html_e( 'Your name', 'kothok' ); ?></label>
							<input id="k-name" name="name" type="text" value="<?php echo esc_attr( $user->display_name ); ?>"></div>
						<div class="kothok-field"><label for="k-email"><?php esc_html_e( 'Email', 'kothok' ); ?></label>
							<input id="k-email" name="email" type="email" required value="<?php echo esc_attr( $user->user_email ); ?>">
							<p class="kothok-help"><?php esc_html_e( 'Kothok sends receipts and alerts here.', 'kothok' ); ?></p></div>
						<div class="kothok-field"><label for="k-country"><?php esc_html_e( 'Country', 'kothok' ); ?></label>
							<input id="k-country" name="country" type="text" maxlength="2" placeholder="US" value="<?php echo esc_attr( $woo ? substr( (string) get_option( 'woocommerce_default_country' ), 0, 2 ) : '' ); ?>">
							<p class="kothok-help"><?php esc_html_e( 'Two-letter code. Bangladesh (BD) can pay in taka.', 'kothok' ); ?></p></div>
					</div>
					<?php self::button( __( 'Create my free account', 'kothok' ), 'primary', 'arrow' ); ?>
				</form>
			</div>
			<div class="kothok-card kothok-hero">
				<h2><?php esc_html_e( 'Already use Kothok?', 'kothok' ); ?></h2>
				<p><?php esc_html_e( 'Connect this site to your account. You confirm in Kothok and come straight back here.', 'kothok' ); ?></p>
				<div class="kothok-actions">
					<?php self::form_open( Kothok_Connect::ACTION_CONNECT, array(), 'kothok-inline' ); ?>
						<?php self::button( __( 'Connect to Kothok', 'kothok' ), 'outline', 'globe' ); ?>
					</form>
				</div>
				<details class="kothok-section">
					<summary class="kothok-muted"><?php esc_html_e( 'Cannot use Connect? Paste your public key', 'kothok' ); ?></summary>
					<?php
					self::form_open(
						self::ACTION_SAVE,
						array(
							'tab'             => 'overview',
							'public_key_only' => '1',
						)
					);
					?>
						<div class="kothok-field kothok-section"><label for="k-key"><?php esc_html_e( 'Public key', 'kothok' ); ?></label>
							<input id="k-key" name="public_key" type="text" value="<?php echo esc_attr( Kothok_Options::widget()['public_key'] ); ?>">
							<p class="kothok-help"><?php esc_html_e( 'Shows the chat only. Products and pages do not sync without Connect.', 'kothok' ); ?></p></div>
						<?php self::button( __( 'Save key', 'kothok' ), 'outline' ); ?>
					</form>
				</details>
			</div>
		</div>
		<?php
	}

	// ------------------------------------------------------------------
	// Tabs
	// ------------------------------------------------------------------

	/**
	 * Getting started, as a checklist: each step is done from Kothok's own
	 * state, and an open step links to where it is done. Gone once all are done.
	 *
	 * @param array $status The cached status answer.
	 */
	private static function render_setup( array $status ) {
		$woo    = class_exists( 'WooCommerce' );
		$look   = self::look( $status );
		$widget = Kothok_Options::widget();
		$steps  = array(
			array(
				'done'  => true,
				'title' => __( 'Connect this site', 'kothok' ),
				'text'  => __( 'Kothok and this site are linked.', 'kothok' ),
			),
			array(
				// Kothok says so; an older Kothok without the flag: a colour or logo of their own.
				'done'  => isset( $look['customized'] ) ? ! empty( $look['customized'] ) : ( ! empty( $look['color'] ) || ! empty( $look['logo'] ) ),
				'title' => __( 'Make the messenger yours', 'kothok' ),
				'text'  => __( 'Your name, logo, colour and greeting.', 'kothok' ),
				'open'  => 'installation',
				'label' => __( 'Customize', 'kothok' ),
			),
			array(
				// The site's own pages count: they are sent without a step from the merchant.
				'done'  => ! empty( $status['knowledge_source_count'] ) || ! empty( $status['site_page_count'] ),
				'title' => __( 'Teach your assistant', 'kothok' ),
				'text'  => ! empty( $status['content_push_enabled'] ) ? __( 'Your published pages are learned on their own. Add files, websites and answers too.', 'kothok' ) : __( 'Add files, websites and answers it can use.', 'kothok' ),
				'open'  => 'knowledge-base',
				'label' => __( 'Add knowledge', 'kothok' ),
			),
		);
		if ( $woo ) {
			// Synced once, not "has products": product_count counts in-stock ones only.
			$on      = ! empty( $status['sync_enabled'] );
			$steps[] = array(
				'done'  => ! empty( $status['last_synced_at'] ),
				'title' => __( 'Sync your products', 'kothok' ),
				'text'  => $on ? __( 'Prices and stock, so it can recommend and sell.', 'kothok' ) : __( 'Waiting for Kothok to switch product sync on for your account.', 'kothok' ),
				'sync'  => $on,
				'label' => __( 'Sync now', 'kothok' ),
			);
		}
		$steps[] = array(
			'done'  => ! empty( $look['installed'] ) && $widget['enabled'],
			'title' => __( 'Go live', 'kothok' ),
			'text'  => $widget['enabled'] ? __( 'Done after the first chat on your site. Try it yourself.', 'kothok' ) : __( 'The messenger is switched off on this site.', 'kothok' ),
			'url'   => $widget['enabled'] ? home_url( '/' ) : self::tab_url( 'widget' ),
			'blank' => $widget['enabled'],
			'label' => $widget['enabled'] ? __( 'Visit your site', 'kothok' ) : __( 'Turn on', 'kothok' ),
		);
		$done    = count( array_filter( wp_list_pluck( $steps, 'done' ) ) );
		if ( count( $steps ) === $done ) {
			return;
		}
		?>
		<div class="kothok-card kothok-setup">
			<div class="kothok-card-head"><div><h2><?php esc_html_e( 'Get your assistant ready', 'kothok' ); ?></h2>
				<p><?php echo esc_html( sprintf( /* translators: 1: steps done, 2: all steps */ __( '%1$d of %2$d done', 'kothok' ), $done, count( $steps ) ) ); ?></p></div>
				<span class="kothok-tile sm indigo"><?php echo self::icon( 'sparkles', 18 ); // phpcs:ignore WordPress.Security.EscapeOutput -- static SVG. ?></span></div>
			<div class="kothok-bar"><i style="width: <?php echo (int) round( 100 * $done / count( $steps ) ); ?>%"></i></div>
			<ol class="kothok-checklist">
				<?php foreach ( $steps as $step ) : ?>
					<li class="<?php echo $step['done'] ? 'is-done' : ''; ?>">
						<span class="kothok-check-dot"><?php echo $step['done'] ? self::icon( 'check', 14 ) : ''; // phpcs:ignore WordPress.Security.EscapeOutput -- static SVG. ?></span>
						<div><b><?php echo esc_html( $step['title'] ); ?></b><span><?php echo esc_html( $step['text'] ); ?></span></div>
						<?php
						if ( ! $step['done'] ) {
							if ( ! empty( $step['open'] ) ) {
								self::open_in_kothok( $step['open'], $step['label'], 'outline' );
							} elseif ( ! empty( $step['sync'] ) ) {
								self::form_open( self::ACTION_SYNC, array( 'what' => 'products' ), 'kothok-inline' );
								self::button( $step['label'], 'outline', 'refresh' );
								echo '</form>';
							} elseif ( ! empty( $step['url'] ) ) {
								echo '<a class="kothok-btn kothok-btn-outline" href="' . esc_url( $step['url'] ) . '"' . ( ! empty( $step['blank'] ) ? ' target="_blank" rel="noopener"' : '' ) . '>' . esc_html( $step['label'] ) . '</a>';
							}
						}
						?>
					</li>
				<?php endforeach; ?>
			</ol>
		</div>
		<?php
	}

	private static function render_overview( array $status, array $flags ) {
		$woo     = class_exists( 'WooCommerce' );
		$billing = Kothok_Account::billing();
		$usage   = isset( $billing['usage'] ) ? (array) $billing['usage'] : array();
		$plan    = isset( $billing['plan']['display_name'] ) ? $billing['plan']['display_name'] : '—';
		$name    = ! empty( $status['company_name'] ) ? $status['company_name'] : get_bloginfo( 'name' );
		?>
		<div class="kothok-greeting">
			<h2><?php echo esc_html( $flags['welcome'] ? sprintf( /* translators: %s: store name */ __( 'Welcome to Kothok, %s', 'kothok' ), $name ) : $name ); ?></h2>
			<p><?php esc_html_e( "Here's how your assistant is set up.", 'kothok' ); ?></p>
		</div>
		<?php
		if ( $flags['welcome'] ) {
			self::banner( 'ok', 'check', __( 'Your assistant is live', 'kothok' ), __( 'Finish the steps below to make it yours.', 'kothok' ) );
		}
		self::render_conflict();
		if ( $woo && ! empty( $status['product_sync']['failed'] ) ) {
			$first = ! empty( $status['product_sync']['errors'][0]['message'] ) ? (string) $status['product_sync']['errors'][0]['message'] : __( 'Kothok could not save them. Click "Sync all products now" to try again.', 'kothok' );
			$count = (int) $status['product_sync']['failed'];
			/* translators: %s: number of products */
			self::banner( 'error', 'alert', sprintf( _n( '%s product was not added to your assistant', '%s products were not added to your assistant', $count, 'kothok' ), number_format_i18n( $count ) ), $first );
		}
		if ( $woo && isset( $status['sync_enabled'] ) && ! $status['sync_enabled'] ) {
			self::banner( '', 'alert', __( 'Product sync is not switched on yet', 'kothok' ), __( 'The chat works now. Products sync as soon as Kothok enables it for your account.', 'kothok' ) );
		}
		self::render_setup( $status );
		?>
		<div class="kothok-grid kothok-grid-4">
			<?php
			self::metric( 'indigo', 'chat', __( 'Plan', 'kothok' ), $plan,
				isset( $usage['conversations_used'] ) ? sprintf( /* translators: %s: count */ __( '%s chats this month', 'kothok' ), number_format_i18n( (int) $usage['conversations_used'] ) ) : '' );
			if ( $woo ) {
				self::metric( 'emerald', 'package', __( 'Products', 'kothok' ), number_format_i18n( isset( $status['product_count'] ) ? (int) $status['product_count'] : 0 ),
					! empty( $status['sync_enabled'] ) ? __( 'In sync', 'kothok' ) : __( 'Waiting', 'kothok' ) );
			}
			self::metric( 'sky', 'book', __( 'Knowledge', 'kothok' ), number_format_i18n( isset( $status['knowledge_source_count'] ) ? (int) $status['knowledge_source_count'] : 0 ),
				__( 'sources', 'kothok' ) );
			if ( $woo ) {
				self::metric( 'amber', 'truck', __( 'Order tracking', 'kothok' ), ! empty( $status['order_tracking_enabled'] ) ? __( 'On', 'kothok' ) : __( 'Off', 'kothok' ),
					__( 'Where is my order', 'kothok' ) );
			}
			if ( $woo && self::selling_card( $status ) ) {
				$selling = self::selling_state();
				self::metric( 'emerald', 'card', __( 'Selling in chat', 'kothok' ), 'on' === $selling[0] ? __( 'On', 'kothok' ) : ( 'warn' === $selling[0] ? __( 'Needs attention', 'kothok' ) : __( 'Off', 'kothok' ) ),
					__( 'Cash on delivery', 'kothok' ) );
			}
			?>
		</div>
		<div class="kothok-grid kothok-grid-2 kothok-section">
			<div class="kothok-card">
				<div class="kothok-card-head"><div><h2><?php esc_html_e( 'Usage this month', 'kothok' ); ?></h2>
					<p><?php esc_html_e( 'Conversations your assistant handled.', 'kothok' ); ?></p></div></div>
				<?php
				if ( $usage ) {
					self::bar( __( 'Conversations', 'kothok' ), $usage['conversations_used'], isset( $usage['effective_quota'] ) ? $usage['effective_quota'] : $usage['conversations_quota'] );
					if ( ! empty( $usage['messages_quota'] ) ) {
						self::bar( __( 'Messages', 'kothok' ), $usage['messages_used'], $usage['effective_message_quota'] );
					}
				} else {
					echo '<p class="kothok-muted">' . esc_html__( 'Usage appears once Kothok answers.', 'kothok' ) . '</p>';
				}
				?>
				<div class="kothok-actions"><a class="kothok-btn kothok-btn-outline" href="<?php echo esc_url( self::tab_url( 'billing' ) ); ?>"><?php esc_html_e( 'Plans and billing', 'kothok' ); ?></a></div>
			</div>
			<div class="kothok-card">
				<div class="kothok-card-head"><div><h2><?php esc_html_e( 'Sync', 'kothok' ); ?></h2>
					<p><?php esc_html_e( 'Changes reach Kothok in the background.', 'kothok' ); ?></p></div></div>
				<?php
				$jobs     = Kothok_Runner::job_state();
				$progress = Kothok_Runner::progress();
				?>
				<dl class="kothok-kv">
					<dt><?php esc_html_e( 'Background jobs', 'kothok' ); ?></dt>
					<dd class="kothok-jobs is-<?php echo esc_attr( $jobs['state'] ); ?>"><?php echo esc_html( $jobs['text'] ); ?></dd>
					<dt><?php esc_html_e( 'Pages', 'kothok' ); ?></dt>
					<dd>
						<?php
						if ( empty( $status['content_push_enabled'] ) ) {
							esc_html_e( 'Not switched on yet', 'kothok' );
						} else {
							self::live( $progress, 'content' );
						}
						?>
					</dd>
					<?php if ( $woo ) : ?>
						<dt><?php esc_html_e( 'Products', 'kothok' ); ?></dt>
						<dd><?php self::live( $progress, 'products' ); ?></dd>
						<dt><?php esc_html_e( 'Last product sync', 'kothok' ); ?></dt>
						<dd><?php echo esc_html( ! empty( $status['last_synced_at'] ) ? mysql2date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), get_date_from_gmt( gmdate( 'Y-m-d H:i:s', strtotime( $status['last_synced_at'] ) ) ) ) : __( 'Not yet', 'kothok' ) ); ?></dd>
					<?php endif; ?>
				</dl>
				<?php if ( 'late' === $jobs['state'] ) : ?>
					<div class="kothok-actions">
						<?php self::form_open( Kothok_Runner::ACTION_RUN, array(), 'kothok-inline' ); ?>
							<?php self::button( __( 'Run now', 'kothok' ), 'primary', 'refresh' ); ?>
						</form>
					</div>
				<?php endif; ?>
				<?php if ( $woo ) : ?>
					<div class="kothok-actions">
						<?php self::form_open( self::ACTION_SYNC, array( 'what' => 'products' ), 'kothok-inline' ); ?>
							<?php self::button( __( 'Sync all products now', 'kothok' ), 'outline', 'refresh' ); ?>
						</form>
						<?php self::open_in_kothok( 'store', __( 'Products in Kothok', 'kothok' ), 'outline' ); ?>
					</div>
				<?php endif; ?>
			</div>
		</div>
		<?php
	}

	/**
	 * The dashboard's widget settings from the last status answer.
	 *
	 * @param array $status The cached status answer.
	 * @return array The widget block, or an empty array.
	 */
	private static function look( array $status ) {
		return isset( $status['widget'] ) && is_array( $status['widget'] ) ? $status['widget'] : array();
	}

	/**
	 * A static picture of the messenger as the dashboard sets it up. Only
	 * markup and CSS: no script. The one request from the browser is the
	 * dashboard's logo, over HTTPS and without the admin URL as referrer.
	 *
	 * @param array $look   The dashboard's widget settings.
	 * @param array $widget This site's widget option.
	 */
	private static function render_preview( array $look, array $widget ) {
		$color = ! empty( $look['color'] ) ? $look['color'] : $widget['color'];
		$color = preg_match( '/^#[0-9a-fA-F]{3,8}$/', (string) $color ) ? $color : '#4f46e5';
		$theme = isset( $look['theme'] ) && in_array( $look['theme'], array( 'dark', 'brand' ), true ) ? $look['theme'] : 'light';
		$left  = isset( $look['position'] ) ? 'left' === $look['position'] : 'bottom-left' === $widget['position'];
		$title = ! empty( $look['title'] ) ? $look['title'] : get_bloginfo( 'name' );
		$logo  = ! empty( $look['logo'] ) ? esc_url( (string) $look['logo'], array( 'https' ) ) : '';
		?>
		<div class="kothok-preview is-<?php echo esc_attr( $theme ); ?><?php echo $left ? ' is-left' : ''; ?>" style="--k-brand: <?php echo esc_attr( $color ); ?>" aria-hidden="true">
			<div class="kothok-pv-panel">
				<div class="kothok-pv-head">
					<?php if ( '' !== $logo ) : ?>
						<img src="<?php echo $logo; // phpcs:ignore WordPress.Security.EscapeOutput -- esc_url() above. ?>" alt="" width="32" height="32" referrerpolicy="no-referrer">
					<?php else : ?>
						<span class="kothok-pv-avatar"><?php echo esc_html( function_exists( 'mb_substr' ) ? mb_substr( $title, 0, 1 ) : substr( $title, 0, 1 ) ); ?></span>
					<?php endif; ?>
					<div><b><?php echo esc_html( $title ); ?></b><span><?php esc_html_e( 'Replies instantly', 'kothok' ); ?></span></div>
				</div>
				<div class="kothok-pv-body">
					<p class="kothok-pv-bubble"><?php echo esc_html( ! empty( $look['greeting'] ) ? $look['greeting'] : __( 'Hi 👋 How can I help you today?', 'kothok' ) ); ?></p>				</div>
				<div class="kothok-pv-composer">
					<span><?php echo esc_html( ! empty( $look['placeholder'] ) ? $look['placeholder'] : __( 'How can we help?', 'kothok' ) ); ?></span>
					<i><?php echo self::icon( 'send', 14 ); // phpcs:ignore WordPress.Security.EscapeOutput -- static SVG. ?></i>
				</div>
			</div>
			<span class="kothok-pv-launcher"><?php echo self::icon( 'chat', 22 ); // phpcs:ignore WordPress.Security.EscapeOutput -- static SVG. ?></span>
		</div>
		<?php
	}

	private static function render_widget( array $status, array $flags ) {
		$widget = Kothok_Options::widget();
		$look   = self::look( $status );
		$woo    = class_exists( 'WooCommerce' );
		$hidden = array_map( 'intval', $widget['hide_on'] );
		?>
		<div class="kothok-grid kothok-grid-messenger">
			<div class="kothok-card">
				<div class="kothok-card-head"><div><h2><?php esc_html_e( 'On this site', 'kothok' ); ?></h2>
					<p><?php esc_html_e( 'Where and when the messenger shows. It loads after your page, so it never slows it down.', 'kothok' ); ?></p></div></div>
				<?php
				self::form_open(
					self::ACTION_SAVE,
					array(
						'tab'    => 'widget',
						'widget' => '1',
					)
				);
				?>
					<?php
					self::check( 'enabled', $widget['enabled'], __( 'Show the messenger', 'kothok' ), __( 'On every page, except the ones you hide it on below.', 'kothok' ) );
					self::check( 'promo', $widget['promo'], __( 'Show the greeting bubble', 'kothok' ), __( 'A short hello beside the launcher, before the visitor opens the chat.', 'kothok' ) );
					self::check( 'open', $widget['open'], __( 'Open when the page loads', 'kothok' ), __( 'Most sites leave this off.', 'kothok' ) );
					if ( $woo ) {
						self::check( 'hide_checkout', $widget['hide_checkout'], __( 'Hide on cart and checkout', 'kothok' ), __( 'Keeps the launcher clear of the order button while the shopper pays.', 'kothok' ) );
					}
					?>
					<?php
					self::picker(
						array(
							'id'          => 'k-hide',
							'label'       => __( 'Hide on pages', 'kothok' ),
							'name'        => 'hide_pages[]',
							'ids'         => $hidden,
							'subtype'     => 'any',
							'placeholder' => __( 'Search pages, posts and products', 'kothok' ),
							/* translators: %s: page title */
							'remove'      => __( 'Show on %s again', 'kothok' ),
							'empty'       => __( 'The messenger shows on every page.', 'kothok' ),
							'noscript'    => 'hide_on',
							'noscript_id' => 'k-exclude',
						)
					);
					?>
					<div class="kothok-grid kothok-grid-2 kothok-section">
						<div class="kothok-field"><label for="k-offset-x"><?php esc_html_e( 'Space from the side', 'kothok' ); ?></label>
							<input id="k-offset-x" name="offset_x" type="number" min="0" max="200" placeholder="20" value="<?php echo esc_attr( '' === $widget['offset_x'] ? '' : (int) $widget['offset_x'] ); ?>"></div>
						<div class="kothok-field"><label for="k-offset-y"><?php esc_html_e( 'Space from the bottom', 'kothok' ); ?></label>
							<input id="k-offset-y" name="offset_y" type="number" min="0" max="200" placeholder="20" value="<?php echo esc_attr( '' === $widget['offset_y'] ? '' : (int) $widget['offset_y'] ); ?>"></div>
					</div>
					<p class="kothok-help"><?php esc_html_e( 'In pixels. Raise them when the launcher covers a cookie notice or a back-to-top button. Empty is 20.', 'kothok' ); ?></p>
					<div class="kothok-actions"><?php self::button( __( 'Save', 'kothok' ) ); ?></div>
				</form>
			</div>
			<div class="kothok-card kothok-preview-card">
				<div class="kothok-card-head"><div><h2><?php esc_html_e( 'Messenger', 'kothok' ); ?></h2>
					<p><?php esc_html_e( 'Its look, text and answers are set in Kothok and reach every page within a minute.', 'kothok' ); ?></p></div>
					<?php if ( $look ) : ?>
						<span class="kothok-pill<?php echo ! empty( $look['installed'] ) ? ' is-on' : ''; ?>"><?php echo esc_html( ! empty( $look['installed'] ) ? __( 'Live', 'kothok' ) : __( 'No chats yet', 'kothok' ) ); ?></span>
					<?php endif; ?></div>
				<?php self::render_preview( $look, $widget ); ?>
				<?php if ( ! $look ) : ?>
					<p class="kothok-help kothok-section"><?php esc_html_e( 'The preview shows defaults until Kothok sends this site\'s settings.', 'kothok' ); ?></p>
				<?php endif; ?>
				<?php if ( '' !== $widget['color'] && empty( $widget['color_synced'] ) && empty( $look['color'] ) ) : ?>
					<div class="kothok-legacy">
						<p class="kothok-help"><?php echo esc_html( sprintf( /* translators: %s: hex colour */ __( 'The colour %s was set in an earlier version of this plugin. Set a colour in Kothok to replace it, or remove it here.', 'kothok' ), $widget['color'] ) ); ?></p>
						<?php
						self::form_open(
							self::ACTION_SAVE,
							array(
								'tab'         => 'widget',
								'reset_color' => '1',
							),
							'kothok-inline'
						);
						?>
							<?php self::button( __( 'Use Kothok\'s colour', 'kothok' ), 'outline' ); ?>
						</form>
					</div>
				<?php endif; ?>
				<div class="kothok-actions">
					<?php self::open_in_kothok( 'installation', __( 'Customize in Kothok', 'kothok' ) ); ?>
					<?php self::open_in_kothok( 'behaviour', __( 'AI behaviour', 'kothok' ), 'outline' ); ?>
				</div>
			</div>
		</div>
		<?php
	}

	private static function render_knowledge( array $status, array $flags ) {
		$settings = Kothok_Options::settings();
		$sources  = isset( $status['knowledge_source_count'] ) ? (int) $status['knowledge_source_count'] : 0;
		$limit    = isset( $status['knowledge_source_limit'] ) ? (int) $status['knowledge_source_limit'] : 0;
		self::render_content_errors( $status, $sources, $limit );
		?>
		<div class="kothok-grid kothok-grid-2">
			<div class="kothok-card kothok-tone-sky">
				<div class="kothok-card-head"><div><h2><?php esc_html_e( 'Knowledge base', 'kothok' ); ?></h2>
					<p><?php esc_html_e( 'What your assistant knows: your pages, files, websites and custom answers.', 'kothok' ); ?></p></div>
					<span class="kothok-tile sky"><?php echo self::icon( 'book', 18 ); // phpcs:ignore WordPress.Security.EscapeOutput -- static SVG. ?></span></div>
				<div class="kothok-value"><strong><?php echo esc_html( number_format_i18n( $sources ) ); ?></strong><span><?php esc_html_e( 'sources', 'kothok' ); ?></span></div>
				<?php
				if ( $limit ) {
					// Before the limit stops a page, not after.
					self::bar( __( 'Sources in your plan', 'kothok' ), $sources, $limit );
				}
				?>
				<p class="kothok-help"><?php esc_html_e( 'Add files and websites, write custom answers and edit what the assistant learned in the Kothok dashboard. Pages from this site update here when you publish.', 'kothok' ); ?></p>
				<div class="kothok-actions"><?php self::open_in_kothok( 'knowledge-base', __( 'Update knowledge base', 'kothok' ) ); ?></div>
			</div>
			<div class="kothok-card">
				<div class="kothok-card-head"><div><h2><?php esc_html_e( 'From this site', 'kothok' ); ?></h2>
					<p><?php esc_html_e( 'Published pages, including your policies, teach the assistant.', 'kothok' ); ?></p></div></div>
				<?php
				self::live( Kothok_Runner::progress(), 'content' );
				if ( isset( $status['site_page_count'] ) ) {
					echo '<p class="kothok-help">' . esc_html( sprintf( /* translators: %s: number of pages */ _n( '%s page of this site is in your knowledge base.', '%s pages of this site are in your knowledge base.', (int) $status['site_page_count'], 'kothok' ), number_format_i18n( (int) $status['site_page_count'] ) ) ) . '</p>';
				}
				$skipped = array_count_values( Kothok_Content::skipped() );
				if ( $skipped ) {
					$parts = array();
					if ( ! empty( $skipped['store'] ) ) {
						/* translators: %s: number of pages */
						$parts[] = sprintf( _n( '%s store page (cart, checkout, account, shop)', '%s store pages (cart, checkout, account, shop)', $skipped['store'], 'kothok' ), number_format_i18n( $skipped['store'] ) );
					}
					if ( ! empty( $skipped['short'] ) ) {
						/* translators: %s: number of pages */
						$parts[] = sprintf( _n( '%s page with almost no text', '%s pages with almost no text', $skipped['short'], 'kothok' ), number_format_i18n( $skipped['short'] ) );
					}
					if ( ! empty( $skipped['filter'] ) ) {
						/* translators: %s: number of pages */
						$parts[] = sprintf( _n( '%s page excluded by a filter', '%s pages excluded by a filter', $skipped['filter'], 'kothok' ), number_format_i18n( $skipped['filter'] ) );
					}
					if ( ! empty( $skipped['excluded'] ) ) {
						/* translators: %s: number of pages */
						echo '<p class="kothok-help">' . esc_html( sprintf( _n( '%s page left out by you.', '%s pages left out by you.', $skipped['excluded'], 'kothok' ), number_format_i18n( $skipped['excluded'] ) ) ) . '</p>';
					}
					if ( $parts ) {
						/* translators: %s: list such as "4 store pages, 2 pages with almost no text" */
						echo '<p class="kothok-help">' . esc_html( sprintf( __( 'Left out, since they teach the assistant nothing: %s.', 'kothok' ), implode( ', ', $parts ) ) ) . '</p>';
					}
				}
				// Posts the assistant does not read yet: say so where the switch is.
				$posts = $settings['push_posts'] ? 0 : (int) wp_count_posts( 'post' )->publish;
				self::form_open(
					self::ACTION_SAVE,
					array(
						'tab'                => 'knowledge',
						'sync'               => '1',
						'push_posts_present' => '1',
						'exclude_present'    => '1',
					)
				);
				?>
					<?php
					self::check(
						'push_posts',
						$settings['push_posts'],
						__( 'Also learn from blog posts', 'kothok' ),
						$posts > 1
							/* translators: %s: number of posts */
							? sprintf( _n( 'Your site has %s blog post that the assistant does not read yet. Any author can publish a post, so this is off by default.', 'Your site has %s blog posts that the assistant does not read yet. Any author can publish a post, so this is off by default.', $posts, 'kothok' ), number_format_i18n( $posts ) )
							: __( 'Any author can publish a post, and the assistant reads it, so this is off by default.', 'kothok' )
					);
					self::picker(
						array(
							'id'          => 'k-leave',
							'label'       => __( 'Leave out pages', 'kothok' ),
							'name'        => 'exclude_pages[]',
							'ids'         => $settings['exclude_pages'],
							'subtype'     => 'page,post',
							'placeholder' => __( 'Search pages and posts', 'kothok' ),
							/* translators: %s: page title */
							'remove'      => __( 'Learn from %s again', 'kothok' ),
							'empty'       => __( 'The assistant learns from every published page.', 'kothok' ),
							'noscript'    => 'exclude_ids',
							'noscript_id' => 'k-leave-ids',
						)
					);
					?>
					<div class="kothok-actions"><?php self::button( __( 'Save', 'kothok' ), 'outline' ); ?></div>
				</form>
				<div class="kothok-actions">
					<?php self::form_open( self::ACTION_SYNC, array( 'what' => 'content' ), 'kothok-inline' ); ?>
						<?php self::button( __( 'Send all pages again', 'kothok' ), 'outline', 'refresh' ); ?>
					</form>
				</div>
			</div>
		</div>
		<?php
	}

	private static function price( array $plan, $currency, $cycle ) {
		$key   = 'price_' . strtolower( $currency ) . '_' . $cycle;
		$value = isset( $plan[ $key ] ) ? $plan[ $key ] : null;
		if ( null === $value || '' === $value ) {
			return null;
		}
		$symbol = 'BDT' === $currency ? '৳' : '$';
		return $symbol . number_format_i18n( (float) $value, (float) $value === floor( (float) $value ) ? 0 : 2 );
	}

	private static function render_billing( array $status, array $flags ) {
		$billing = Kothok_Account::billing( '' !== $flags['checkout'] );
		if ( 'success' === $flags['checkout'] ) {
			self::banner( 'ok', 'check', __( 'Thank you', 'kothok' ), __( 'Your plan updates as soon as the payment is confirmed, usually within a minute.', 'kothok' ) );
		} elseif ( in_array( $flags['checkout'], array( 'failed', 'cancelled' ), true ) ) {
			self::banner( '', 'alert', __( 'The payment did not go through', 'kothok' ), __( 'Nothing was charged. You can try again below.', 'kothok' ) );
		}
		if ( empty( $billing['plans'] ) ) {
			echo '<div class="kothok-card"><p class="kothok-muted">' . esc_html__( 'Billing could not be loaded. Try again in a moment.', 'kothok' ) . '</p></div>';
			return;
		}
		$current   = isset( $billing['plan']['slug'] ) ? $billing['plan']['slug'] : '';
		$currencies = isset( $billing['currencies'] ) ? (array) $billing['currencies'] : array( 'USD' );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display choice only.
		$cycle    = isset( $_GET['cycle'] ) && 'yearly' === $_GET['cycle'] ? 'yearly' : 'monthly';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display choice only.
		$currency = isset( $_GET['currency'] ) && 'BDT' === $_GET['currency'] && in_array( 'BDT', $currencies, true ) ? 'BDT' : 'USD';
		$usage    = isset( $billing['usage'] ) ? (array) $billing['usage'] : array();
		?>
		<div class="kothok-grid kothok-grid-2">
			<div class="kothok-card">
				<div class="kothok-card-head"><div><h2><?php esc_html_e( 'Current plan', 'kothok' ); ?></h2>
					<p><?php echo esc_html( isset( $billing['plan']['tagline'] ) ? $billing['plan']['tagline'] : '' ); ?></p></div>
					<span class="kothok-badge"><?php echo esc_html( isset( $billing['plan']['display_name'] ) ? $billing['plan']['display_name'] : '' ); ?></span></div>
				<?php
				if ( $usage ) {
					self::bar( __( 'Conversations', 'kothok' ), $usage['conversations_used'], isset( $usage['effective_quota'] ) ? $usage['effective_quota'] : $usage['conversations_quota'] );
				}
				?>
				<?php if ( ! empty( $billing['can_manage_in_portal'] ) ) : ?>
					<div class="kothok-actions">
						<?php self::form_open( Kothok_Account::ACTION_PORTAL, array(), 'kothok-inline' ); ?>
							<?php self::button( __( 'Manage payment and invoices', 'kothok' ), 'outline', 'card' ); ?>
						</form>
					</div>
				<?php endif; ?>
			</div>
			<div class="kothok-card">
				<div class="kothok-card-head"><div><h2><?php esc_html_e( 'How you pay', 'kothok' ); ?></h2>
					<p><?php esc_html_e( 'Payment opens on our payment provider\'s secure page and brings you back here.', 'kothok' ); ?></p></div></div>
				<nav class="kothok-tabs" aria-label="<?php esc_attr_e( 'Billing period', 'kothok' ); ?>">
					<a href="<?php echo esc_url( self::tab_url( 'billing', array( 'cycle' => 'monthly', 'currency' => $currency ) ) ); ?>"<?php echo 'monthly' === $cycle ? ' class="is-active"' : ''; ?>><?php esc_html_e( 'Monthly', 'kothok' ); ?></a>
					<a href="<?php echo esc_url( self::tab_url( 'billing', array( 'cycle' => 'yearly', 'currency' => $currency ) ) ); ?>"<?php echo 'yearly' === $cycle ? ' class="is-active"' : ''; ?>><?php esc_html_e( 'Yearly', 'kothok' ); ?></a>
				</nav>
				<?php if ( count( $currencies ) > 1 ) : ?>
					<nav class="kothok-tabs" aria-label="<?php esc_attr_e( 'Currency', 'kothok' ); ?>">
						<?php foreach ( $currencies as $code ) : ?>
							<a href="<?php echo esc_url( self::tab_url( 'billing', array( 'cycle' => $cycle, 'currency' => $code ) ) ); ?>"<?php echo $code === $currency ? ' class="is-active"' : ''; ?>><?php echo esc_html( $code ); ?></a>
						<?php endforeach; ?>
					</nav>
				<?php endif; ?>
			</div>
		</div>
		<div class="kothok-grid kothok-grid-3 kothok-section">
			<?php foreach ( $billing['plans'] as $plan ) : ?>
				<?php
				$plan       = (array) $plan;
				$is_current = $plan['slug'] === $current;
				$amount     = self::price( $plan, $currency, $cycle );
				?>
				<div class="kothok-card kothok-plan<?php echo $is_current ? ' is-current' : ''; ?>">
					<h3><?php echo esc_html( $plan['display_name'] ); ?>
						<?php if ( ! empty( $plan['is_popular'] ) ) : ?><span class="kothok-badge amber"><?php esc_html_e( 'Popular', 'kothok' ); ?></span><?php endif; ?>
						<?php if ( $is_current ) : ?><span class="kothok-badge"><?php esc_html_e( 'Current', 'kothok' ); ?></span><?php endif; ?>
					</h3>
					<p class="kothok-tagline"><?php echo esc_html( isset( $plan['tagline'] ) ? (string) $plan['tagline'] : '' ); ?></p>
					<p class="kothok-price">
						<?php if ( ! empty( $plan['is_enterprise'] ) ) : ?>
							<strong><?php esc_html_e( 'Custom', 'kothok' ); ?></strong>
						<?php else : ?>
							<strong><?php echo esc_html( null === $amount ? '—' : $amount ); ?></strong>
							<span><?php echo esc_html( 'yearly' === $cycle ? __( '/ year', 'kothok' ) : __( '/ month', 'kothok' ) ); ?></span>
						<?php endif; ?>
					</p>
					<?php if ( ! empty( $plan['monthly_conversation_quota'] ) ) : ?>
						<p class="kothok-muted"><?php echo esc_html( sprintf( /* translators: %s: number */ __( '%s conversations a month', 'kothok' ), number_format_i18n( (int) ( 'USD' === $currency && ! empty( $plan['monthly_conversation_quota_usd'] ) ? $plan['monthly_conversation_quota_usd'] : $plan['monthly_conversation_quota'] ) ) ) ); ?></p>
					<?php endif; ?>
					<div class="kothok-actions">
						<?php if ( ! $is_current && 'free' !== $plan['slug'] ) : ?>
							<?php self::form_open( Kothok_Account::ACTION_CHECKOUT, array( 'plan' => $plan['slug'], 'cycle' => $cycle, 'currency' => $currency ), 'kothok-inline' ); ?>
								<?php self::button( ! empty( $plan['is_enterprise'] ) ? __( 'Talk to us', 'kothok' ) : __( 'Choose plan', 'kothok' ), ! empty( $plan['is_popular'] ) ? 'primary' : 'outline' ); ?>
							</form>
						<?php endif; ?>
					</div>
				</div>
			<?php endforeach; ?>
		</div>
		<?php
	}

	/**
	 * Show the Selling card when Kothok offers selling, or when the merchant's
	 * switch is still on after Kothok withdrew it. The merchant can then turn
	 * it off here.
	 */
	private static function selling_card( array $status ) {
		$settings = Kothok_Options::settings();
		return ! empty( $status['selling_available'] ) || $settings['selling_enabled'];
	}

	private static function render_selling( array $settings ) {
		$state = self::selling_state();
		?>
		<div class="kothok-card kothok-section">
			<div class="kothok-card-head"><div><h2><?php esc_html_e( 'Selling in chat', 'kothok' ); ?></h2>
				<p><?php esc_html_e( 'Shoppers order in the chat and the order appears in WooCommerce, cash on delivery, at your store\'s own prices.', 'kothok' ); ?></p></div>
				<span class="kothok-pill<?php echo $state[0] ? ' is-' . esc_attr( $state[0] ) : ''; ?>"><?php echo esc_html( 'warn' === $state[0] ? __( 'Needs attention', 'kothok' ) : $state[1] ); ?></span></div>
			<?php if ( 'warn' === $state[0] ) : ?>
				<p class="kothok-help"><?php echo esc_html( $state[1] ); ?></p>
			<?php endif; ?>
			<?php self::form_open( self::ACTION_SELLING ); ?>
				<?php
				self::check( 'selling_enabled', $settings['selling_enabled'], __( 'Take orders in the chat', 'kothok' ), __( 'Kothok creates the order here and checks that it can reach this site when you save.', 'kothok' ) );
				self::check( 'selling_customer_emails', $settings['selling_customer_emails'], __( 'Send WooCommerce customer emails for chat orders', 'kothok' ), __( 'Kothok already confirms the order in the chat. Turn this off to skip WooCommerce\'s own order email to the shopper.', 'kothok' ) );
				?>
				<p class="kothok-help"><?php esc_html_e( 'Security plugins and firewalls that log request bodies may store the shopper\'s name, phone and address from these orders.', 'kothok' ); ?></p>
				<?php self::button( __( 'Save', 'kothok' ) ); ?>
			</form>
		</div>
		<?php
	}

	private static function render_settings( array $status, array $flags ) {
		$settings = Kothok_Options::settings();
		$woo      = class_exists( 'WooCommerce' );
		?>
		<div class="kothok-card">
			<div class="kothok-card-head"><div><h2><?php esc_html_e( 'Sync', 'kothok' ); ?></h2>
				<p><?php esc_html_e( 'Syncing runs in background jobs, one at a time, so it never slows your site.', 'kothok' ); ?></p></div></div>
			<?php self::form_open( self::ACTION_SAVE, array( 'tab' => 'settings', 'sync' => '1', 'sync_paused' => '' ) ); ?>
				<?php self::check( 'sync_paused', $settings['sync_paused'], __( 'Pause all syncing to Kothok', 'kothok' ), __( 'The chat keeps working; changes wait until you resume.', 'kothok' ) ); ?>
				<?php if ( $woo ) : ?>
					<div class="kothok-field kothok-section"><label for="k-hosts"><?php esc_html_e( 'Image hosts', 'kothok' ); ?></label>
						<input id="k-hosts" name="image_hosts" type="text" placeholder="cdn.example.com" value="<?php echo esc_attr( implode( ',', $settings['image_hosts'] ) ); ?>">
						<p class="kothok-help"><?php esc_html_e( 'If product images come from a CDN, list its host names. Images from other hosts are refused.', 'kothok' ); ?></p></div>
				<?php endif; ?>
				<?php self::button( __( 'Save settings', 'kothok' ) ); ?>
			</form>
			<p class="kothok-help kothok-section"><?php esc_html_e( 'Background jobs use WordPress cron, which runs when your site has visitors. On a quiet site, a server cron keeps syncing prompt.', 'kothok' ); ?></p>
		</div>
		<?php
		if ( $woo && self::selling_card( $status ) ) {
			self::render_selling( $settings );
		}
		?>
		<div class="kothok-card kothok-danger-zone">
			<div class="kothok-card-head"><div><h2><?php esc_html_e( 'Disconnect', 'kothok' ); ?></h2>
				<p><?php esc_html_e( 'Stops the chat and syncing on this site. Your Kothok account and its data stay.', 'kothok' ); ?></p></div></div>
			<?php self::form_open( Kothok_Connect::ACTION_DISCONNECT, array(), 'kothok-inline' ); ?>
				<?php self::button( __( 'Disconnect this site', 'kothok' ), 'danger' ); ?>
			</form>
		</div>
		<?php
	}
}
