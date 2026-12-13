<?php
/**
 * Admin page, AJAX endpoints and file downloads for Purchase Orders.
 *
 * @package MannMade\PurchaseOrders
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class MMI_PO_Admin {

	const PAGE_SLUG    = 'mmi-po';
	const NONCE_ACTION = 'mmi_po_admin';
	const PER_PAGE     = 50;
	const MIN_SEARCH   = 2;

	const TABS = array(
		'orders'    => array( 'label' => 'Purchase Orders', 'icon' => 'clipboard' ),
		'edit'      => array( 'label' => 'New PO', 'icon' => 'plus-alt2' ),
		'suppliers' => array( 'label' => 'Suppliers', 'icon' => 'building' ),
		'activity'  => array( 'label' => 'Activity', 'icon' => 'backup' ),
		'settings'  => array( 'label' => 'Settings', 'icon' => 'admin-settings' ),
	);

	/** Tabs that need the 'manage' capability (settings and credentials) rather than 'operate'. */
	const MANAGE_TABS = array( 'settings' );

	const AJAX_ACTIONS = array( 'search_products', 'save', 'set_status', 'duplicate', 'delete', 'email_draft', 'send', 'draft_file', 'mark_emailed', 'save_supplier', 'search_wc_orders', 'load_wc_order', 'rate_carriers', 'rates', 'buy_label', 'void_label', 'resolve_label', 'ss_carriers' );

	/** Hooks the menu, assets, admin-post handlers and one wp_ajax_ action per AJAX_ACTIONS entry. */
	public static function init(): void {
		add_action( 'admin_menu', array( __CLASS__, 'register_submenu' ) );
		add_filter( 'mmi_dashboard_alerts', array( 'MMI_PO_ShipStation', 'dashboard_alerts' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_assets' ) );
		add_action( 'admin_post_mmi_po_save_settings', array( __CLASS__, 'save_settings' ) );
		add_action( 'admin_post_mmi_po_pdf', array( __CLASS__, 'serve_pdf' ) );
		add_action( 'admin_post_mmi_po_file', array( __CLASS__, 'serve_stored_file' ) );
		foreach ( self::AJAX_ACTIONS as $action ) {
			add_action( 'wp_ajax_mmi_po_' . $action, array( __CLASS__, 'ajax_' . $action ) );
		}
	}

	/** Adds Purchase Orders under the MMI dashboard menu. */
	public static function register_submenu(): void {
		add_submenu_page( 'mmi-dashboard', __( 'Purchase Orders', 'mmi-po' ), __( 'Purchase Orders', 'mmi-po' ), mmi_po_capability(), self::PAGE_SLUG, array( __CLASS__, 'render_page' ) );
	}

	/** Raw (unescaped) URL of this admin page with the given query args added. */
	public static function url( array $args = array() ): string {
		return add_query_arg( array_merge( array( 'page' => self::PAGE_SLUG ), $args ), admin_url( 'admin.php' ) );
	}

	/**
	 * Raw (unescaped) URLs: they are handed to JavaScript as well as printed. wp_nonce_url()
	 * HTML-escapes its result, which turned every & into &amp; in the editor's Preview/Download
	 * links. Templates escape these with esc_url() at output.
	 */
	public static function pdf_url( int $po_id, bool $download ): string {
		return add_query_arg(
			array(
				'action'   => 'mmi_po_pdf',
				'po'       => $po_id,
				'download' => $download ? 1 : 0,
				'_wpnonce' => wp_create_nonce( self::NONCE_ACTION ),
			),
			admin_url( 'admin-post.php' )
		);
	}

	/** Raw (unescaped) nonced URL that downloads an archived PDF; escape with esc_url() at output. */
	public static function stored_file_url( string $file ): string {
		return add_query_arg(
			array(
				'action'   => 'mmi_po_file',
				'file'     => rawurlencode( $file ),
				'_wpnonce' => wp_create_nonce( self::NONCE_ACTION ),
			),
			admin_url( 'admin-post.php' )
		);
	}

	/** Substring match: the hook suffix derives from the parent menu's title, not its slug. */
	public static function enqueue_assets( string $hook ): void {
		if ( strpos( $hook, self::PAGE_SLUG ) === false ) {
			return;
		}
		$tab = self::current_tab();

		wp_enqueue_style( 'mmi-po-admin', MMI_PO_URL . 'assets/css/admin-po.css', array( 'mmi-suite-common' ), MMI_PO_VERSION );
		if ( $tab === 'settings' ) {
			wp_enqueue_media();
		}
		wp_enqueue_script( 'mmi-po-admin', MMI_PO_URL . 'assets/js/admin-po.js', array( 'jquery', 'jquery-ui-sortable', 'mmi-modal', 'mmi-escape-html', 'mmi-table-manager' ), MMI_PO_VERSION, true );

		$config = array(
			'ajaxUrl'   => admin_url( 'admin-ajax.php' ),
			'nonce'     => wp_create_nonce( self::NONCE_ACTION ),
			'tab'       => $tab,
			'minSearch' => self::MIN_SEARCH,
			'currency'  => html_entity_decode( get_woocommerce_currency_symbol(), ENT_QUOTES, 'UTF-8' ),
			'listUrl'   => self::url(),
			'editUrl'   => self::url( array( 'tab' => 'edit', 'po' => '%id%' ) ),
		);

		if ( $tab === 'edit' ) {
			$po_id              = isset( $_GET['po'] ) ? absint( $_GET['po'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification -- read-only view.
			$order              = $po_id ? MMI_PO_Orders::get( $po_id ) : null;
			$config['order']    = $order ? self::order_for_js( $order ) : null;
			$config['suppliers'] = self::suppliers_for_js();
			$config['defaults'] = array(
				'ship_to_fields' => MMI_PO_Settings::get( 'store_address' ),
				'instructions'   => MMI_PO_Settings::get( 'default_instructions' ),
				'po_date'        => current_time( 'Y-m-d' ),
				'package'        => self::package_for_js( MMI_PO_Shipping::clean_package( array() ) ),
			);
			$config['shipstation'] = array(
				'configured' => MMI_PO_ShipStation::is_configured(),
				'expiry'     => MMI_PO_ShipStation::expiry()['level'],
				'expiryText' => MMI_PO_ShipStation::expiry_message(),
				'appUrl'     => 'https://ship.shipstation.com/',
			);
			$config['wcOrderUrl'] = admin_url( 'post.php?post=%id%&action=edit' );
			$config['pdfUrl']      = $order ? self::pdf_url( $po_id, false ) : '';
			$config['downloadUrl'] = $order ? self::pdf_url( $po_id, true ) : '';
		}
		if ( $tab === 'suppliers' ) {
			$config['suppliers'] = self::suppliers_for_js();
			$config['brands']    = MMI_PO_Suppliers::all_brands();
		}

		wp_localize_script( 'mmi-po-admin', 'mmiPo', $config );
	}

	/** Prints the page for the current tab; nothing for a user without access. */
	public static function render_page(): void {
		if ( ! mmi_po_user_can() ) {
			return;
		}
		$tab = self::current_tab();
		include MMI_PO_PATH . 'includes/admin/views/page.php';
	}

	/** The requested tab when this user may open it, else Purchase Orders. */
	public static function current_tab(): string {
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'orders'; // phpcs:ignore WordPress.Security.NonceVerification -- navigation only.
		return isset( self::visible_tabs()[ $tab ] ) ? $tab : 'orders';
	}

	/** The tabs this user may open: Settings only for the 'manage' capability. */
	public static function visible_tabs(): array {
		$can_manage = mmi_po_user_can( 'manage' );
		return array_filter( self::TABS, static function ( $key ) use ( $can_manage ) {
			return $can_manage || ! in_array( $key, self::MANAGE_TABS, true );
		}, ARRAY_FILTER_USE_KEY );
	}

	/* ── AJAX ─────────────────────────────────────────────────────────────── */

	/** Product search for PO lines, limited to the supplier's brands when brand_only is set. */
	public static function ajax_search_products(): void {
		self::guard();
		$term = sanitize_text_field( wp_unslash( $_POST['term'] ?? '' ) );
		if ( mb_strlen( $term ) < self::MIN_SEARCH ) {
			wp_send_json_success( array( 'results' => array() ) );
		}
		$brand_ids = array();
		$supplier  = MMI_PO_Suppliers::get( absint( $_POST['supplier_id'] ?? 0 ) );
		if ( $supplier && ! empty( $_POST['brand_only'] ) ) {
			$brand_ids = $supplier['brand_ids'];
		}
		wp_send_json_success( array( 'results' => MMI_PO_Products::search( $term, $brand_ids ) ) );
	}

	/** Saves the editor's PO (new or existing) and sends it back as the editor sees it. */
	public static function ajax_save(): void {
		self::guard();
		$payload = json_decode( wp_unslash( $_POST['payload'] ?? '' ), true ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- each field sanitized in MMI_PO_Orders::save().
		if ( ! is_array( $payload ) ) {
			wp_send_json_error( array( 'message' => __( 'Nothing to save.', 'mmi-po' ) ), 400 );
		}
		$id = MMI_PO_Orders::save( $payload, absint( $payload['id'] ?? 0 ) );
		self::respond_order( $id );
	}

	/** Moves a PO to another status and sends it back, or the reason it can't move. */
	public static function ajax_set_status(): void {
		self::guard();
		$id     = absint( $_POST['id'] ?? 0 );
		$result = MMI_PO_Orders::set_status( $id, sanitize_key( wp_unslash( $_POST['status'] ?? '' ) ) );
		self::respond_order( is_wp_error( $result ) ? $result : $id );
	}

	/** Copies a PO as a new draft and sends back the copy. */
	public static function ajax_duplicate(): void {
		self::guard();
		self::respond_order( MMI_PO_Orders::duplicate( absint( $_POST['id'] ?? 0 ) ) );
	}

	/** Deletes a PO, records it in the audit log and sends back the list URL. */
	public static function ajax_delete(): void {
		self::guard();
		$id     = absint( $_POST['id'] ?? 0 );
		$result = MMI_PO_Orders::delete( $id );
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ), 400 );
		}
		mmi_po_audit( 'po.delete', array( 'object_type' => 'purchase_order', 'object_id' => $id ) );
		wp_send_json_success( array( 'redirect' => self::url() ) );
	}

	/** The Send dialog's prefilled fields for a PO: to, cc, subject, body and any label to attach. */
	public static function ajax_email_draft(): void {
		self::guard();
		$order = MMI_PO_Orders::get( absint( $_POST['id'] ?? 0 ) );
		if ( ! $order ) {
			wp_send_json_error( array( 'message' => __( 'That purchase order no longer exists.', 'mmi-po' ) ), 404 );
		}
		wp_send_json_success( MMI_PO_Mailer::draft( $order ) );
	}

	/** Emails a PO to the supplier from the site, with the PDF and optional label attached. */
	public static function ajax_send(): void {
		self::guard();
		$id = absint( $_POST['id'] ?? 0 );
		self::respond_emailed( $id, MMI_PO_Mailer::send(
			$id,
			sanitize_text_field( wp_unslash( $_POST['to'] ?? '' ) ),
			sanitize_text_field( wp_unslash( $_POST['cc'] ?? '' ) ),
			sanitize_text_field( wp_unslash( $_POST['subject'] ?? '' ) ),
			sanitize_textarea_field( wp_unslash( $_POST['body'] ?? '' ) ),
			! empty( $_POST['attach_label'] ),
			! empty( $_POST['no_cost_ok'] )
		) );
	}

	/** The message as a draft file with the PDF attached, for the user's own mail app. Errors come back as JSON. */
	public static function ajax_draft_file(): void {
		self::guard();
		$file = MMI_PO_Mailer::draft_file(
			absint( $_POST['id'] ?? 0 ),
			sanitize_text_field( wp_unslash( $_POST['to'] ?? '' ) ),
			sanitize_text_field( wp_unslash( $_POST['cc'] ?? '' ) ),
			sanitize_text_field( wp_unslash( $_POST['subject'] ?? '' ) ),
			sanitize_textarea_field( wp_unslash( $_POST['body'] ?? '' ) ),
			! empty( $_POST['attach_label'] ),
			! empty( $_POST['no_cost_ok'] )
		);
		if ( is_wp_error( $file ) ) {
			wp_send_json_error( array( 'message' => $file->get_error_message() ), 400 );
		}
		nocache_headers();
		header( 'Content-Type: message/rfc822' );
		header( 'Content-Disposition: attachment; filename="' . $file['name'] . '"' );
		header( 'Content-Length: ' . strlen( $file['bytes'] ) );
		header( 'X-Content-Type-Options: nosniff' );
		echo $file['bytes']; // phpcs:ignore WordPress.Security.EscapeOutput -- a MIME message built in MMI_PO_Mailer::draft_file().
		exit;
	}

	/** The user sent the PO from their own mail app and says so: record it, send nothing. */
	public static function ajax_mark_emailed(): void {
		self::guard();
		$id = absint( $_POST['id'] ?? 0 );
		self::respond_emailed( $id, MMI_PO_Mailer::record_own_send(
			$id,
			sanitize_text_field( wp_unslash( $_POST['to'] ?? '' ) ),
			sanitize_text_field( wp_unslash( $_POST['cc'] ?? '' ) ),
			sanitize_text_field( wp_unslash( $_POST['subject'] ?? '' ) ),
			sanitize_key( wp_unslash( $_POST['app'] ?? '' ) ),
			! empty( $_POST['no_cost_ok'] )
		) );
	}

	/** @param array|WP_Error $result From either way of emailing a PO. */
	private static function respond_emailed( int $id, $result ): void {
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ), 400 );
		}
		if ( ! empty( $_POST['remember'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification -- both callers ran guard().
			self::remember_supplier_email( $id, sanitize_text_field( wp_unslash( $_POST['to'] ?? '' ) ) ); // phpcs:ignore WordPress.Security.NonceVerification -- both callers ran guard(), which checks the nonce.
		}
		self::respond_order( $id );
	}

	/** Saves a supplier and sends back the full supplier list for the editor. */
	public static function ajax_save_supplier(): void {
		self::guard();
		$raw = wp_unslash( $_POST ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- each field sanitized in MMI_PO_Suppliers::save().
		$id  = MMI_PO_Suppliers::save( is_array( $raw ) ? $raw : array(), absint( $raw['id'] ?? 0 ) );
		if ( is_wp_error( $id ) ) {
			wp_send_json_error( array( 'message' => $id->get_error_message() ), 400 );
		}
		wp_send_json_success( array( 'id' => $id, 'suppliers' => self::suppliers_for_js() ) );
	}

	/** Order picker: the latest WooCommerce orders, or a search by number, customer or product. */
	public static function ajax_search_wc_orders(): void {
		self::guard();
		$term = sanitize_text_field( wp_unslash( $_POST['term'] ?? '' ) );
		wp_send_json_success( array( 'results' => MMI_PO_Orders::find_wc_orders( mb_strlen( $term ) < self::MIN_SEARCH ? '' : $term ) ) );
	}

	/**
	 * A picked WooCommerce order: its picker row, shipping address and products (as PO lines, each
	 * with its usual supplier so the editor can keep one supplier's lines per PO).
	 */
	public static function ajax_load_wc_order(): void {
		self::guard();
		$wc_order = wc_get_order( absint( $_POST['order'] ?? 0 ) );
		if ( ! $wc_order || $wc_order->get_type() !== 'shop_order' ) {
			wp_send_json_error( array( 'message' => __( 'That WooCommerce order no longer exists.', 'mmi-po' ) ), 404 );
		}
		$qty   = array();
		$names = array();
		foreach ( $wc_order->get_items() as $item ) {
			$pid           = (int) ( $item->get_variation_id() ? $item->get_variation_id() : $item->get_product_id() );
			$qty[ $pid ]   = ( $qty[ $pid ] ?? 0 ) + (int) $item->get_quantity();
			$names[ $pid ] = html_entity_decode( $item->get_name(), ENT_QUOTES, 'UTF-8' );
		}
		$lines = array();
		foreach ( MMI_PO_Products::by_ids( array_keys( $qty ) ) as $product ) {
			$product['qty'] = $qty[ $product['product_id'] ] ?? 1;
			$lines[]        = $product;
			unset( $names[ $product['product_id'] ] );
		}
		wp_send_json_success( array(
			'order'   => MMI_PO_Orders::wc_order_rows( array( $wc_order ) )[0],
			'address' => MMI_PO_Address::from_wc_order( $wc_order ),
			'lines'   => $lines,
			// Sold items whose product has since been deleted: they cannot become catalog lines.
			'missing' => array_values( $names ),
		) );
	}

	/** Rate Browser: the carriers to quote (ticked in Settings, else all). */
	public static function ajax_rate_carriers(): void {
		self::guard();
		$carriers = MMI_PO_ShipStation::quote_carriers();
		if ( is_wp_error( $carriers ) ) {
			wp_send_json_error( array( 'message' => $carriers->get_error_message() ), 400 );
		}
		wp_send_json_success( array( 'carriers' => $carriers ) );
	}

	/**
	 * Rate Browser: one carrier's rates. The browser calls this once per carrier, one at a time,
	 * so counts fill in progressively and no more than one ShipStation request runs per user.
	 */
	public static function ajax_rates(): void {
		self::guard();
		$quote = MMI_PO_Shipping::clean_quote( (array) wp_unslash( $_POST['quote'] ?? array() ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- sanitized in clean_quote().
		if ( $quote['from_postal'] === '' || $quote['to_postal'] === '' || $quote['weight_oz'] <= 0 ) {
			wp_send_json_error( array( 'message' => __( 'Enter both postal codes and a weight.', 'mmi-po' ) ), 400 );
		}
		$rates = MMI_PO_ShipStation::carrier_rates( sanitize_key( wp_unslash( $_POST['carrier_code'] ?? '' ) ), $quote );
		if ( is_wp_error( $rates ) ) {
			wp_send_json_success( array( 'rates' => array(), 'error' => $rates->get_error_message() ) );
		}
		wp_send_json_success( array( 'rates' => $rates, 'error' => '' ) );
	}

	/**
	 * Buys real postage. Only reachable from the Rate Browser's priced confirm; expected_cost is
	 * the price the user confirmed, and the purchase is refused if ShipStation now quotes more.
	 */
	public static function ajax_buy_label(): void {
		self::guard();
		$id     = absint( $_POST['id'] ?? 0 );
		$result = MMI_PO_Shipping::buy_label(
			$id,
			sanitize_key( wp_unslash( $_POST['carrier_code'] ?? '' ) ),
			sanitize_text_field( wp_unslash( $_POST['service_code'] ?? '' ) ),
			sanitize_text_field( wp_unslash( $_POST['service_name'] ?? '' ) ),
			(float) wp_unslash( $_POST['expected_cost'] ?? 0 )
		);
		if ( is_wp_error( $result ) ) {
			// The PO's label state may have changed (a 'pending' purchase), so send it back with the error.
			wp_send_json_error( array( 'message' => $result->get_error_message(), 'refresh' => MMI_PO_Orders::get( $id ) ? self::order_payload( $id ) : null ), 400 );
		}
		self::respond_order( $id );
	}

	/** Voids a bought shipping label and sends back the PO. */
	public static function ajax_void_label(): void {
		self::guard();
		$result = MMI_PO_Shipping::void_label( absint( $_POST['shipment_id'] ?? 0 ) );
		self::respond_order( is_wp_error( $result ) ? $result : absint( $_POST['id'] ?? 0 ) );
	}

	/** Clears a label purchase whose outcome was unknown, once the user has checked ShipStation. */
	public static function ajax_resolve_label(): void {
		self::guard();
		$result = MMI_PO_Shipping::resolve_pending( absint( $_POST['shipment_id'] ?? 0 ) );
		self::respond_order( is_wp_error( $result ) ? $result : absint( $_POST['id'] ?? 0 ) );
	}

	/** Settings → Test connection: lists the account's carriers (also refreshes the cache). */
	public static function ajax_ss_carriers(): void {
		self::guard( 'manage' );
		$carriers = MMI_PO_ShipStation::carriers( true );
		if ( is_wp_error( $carriers ) ) {
			wp_send_json_error( array( 'message' => $carriers->get_error_message() ), 400 );
		}
		wp_send_json_success( array( 'carriers' => $carriers, 'selected' => MMI_PO_ShipStation::settings()['carriers'] ) );
	}

	/* ── admin-post handlers ──────────────────────────────────────────────── */

	/** Settings form handler: saves PO and ShipStation settings, audits what changed, returns to Settings. */
	public static function save_settings(): void {
		self::require_cap( 'manage', 'settings.update' );
		check_admin_referer( self::NONCE_ACTION );
		$raw = wp_unslash( $_POST ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- sanitized per field in MMI_PO_Settings::save().
		$raw = is_array( $raw ) ? $raw : array();

		$settings_before = MMI_PO_Settings::all();
		$ss_before       = MMI_PO_ShipStation::settings();
		MMI_PO_Settings::save( $raw );
		MMI_PO_ShipStation::save_settings( $raw );
		$ss_after = MMI_PO_ShipStation::settings();

		if ( class_exists( 'MMI_Audit_Log' ) ) {
			$changed = MMI_Audit_Log::changed_keys( $settings_before, MMI_PO_Settings::all() );
			if ( $changed ) {
				mmi_po_audit( 'settings.update', array( 'details' => array( 'keys' => $changed ) ) );
			}
			$ss_changed = MMI_Audit_Log::changed_keys( $ss_before, $ss_after );
			if ( array_intersect( $ss_changed, array( 'api_key', 'api_secret' ) ) ) {
				mmi_po_audit( 'credentials.update', array( 'object_type' => 'shipstation', 'details' => array( 'keys' => $ss_changed, 'cleared' => $ss_after['api_key'] === '' ) ) );
			} elseif ( $ss_changed ) {
				mmi_po_audit( 'settings.update', array( 'object_type' => 'shipstation', 'details' => array( 'keys' => $ss_changed ) ) );
			}
		}
		wp_safe_redirect( self::url( array( 'tab' => 'settings', 'saved' => 1 ) ) );
		exit;
	}

	/** Renders a PO's PDF on the fly: inline for Preview, attachment for Download. */
	public static function serve_pdf(): void {
		self::require_cap( 'operate', 'export.download' );
		check_admin_referer( self::NONCE_ACTION );
		$order = MMI_PO_Orders::get( absint( $_GET['po'] ?? 0 ) );
		if ( ! $order ) {
			wp_die( esc_html__( 'That purchase order no longer exists.', 'mmi-po' ) );
		}
		// Looking at the PDF is always allowed; taking a copy away goes through the unit-cost gate.
		$download = ! empty( $_GET['download'] );
		$costs    = $download ? MMI_PO_Orders::check_costs( $order, ! empty( $_GET['nocost'] ), 'PDF download' ) : true;
		if ( is_wp_error( $costs ) ) {
			wp_die( esc_html( $costs->get_error_message() ), '', array( 'response' => 409, 'back_link' => true ) );
		}
		$bytes = MMI_PO_Document::pdf( $order );
		if ( is_wp_error( $bytes ) ) {
			wp_die( esc_html( $bytes->get_error_message() ) );
		}
		if ( $download ) {
			MMI_PO_Log::add( (int) $order['id'], 'pdf_exported', 'PDF downloaded' );
			mmi_po_audit( 'export.download', array( 'object_type' => 'purchase_order', 'object_id' => (int) $order['id'] ) );
		}
		self::send_pdf( $bytes, MMI_PO_Document::filename( $order ), $download );
	}

	/** Serves an archived copy of a PDF exactly as it was emailed. */
	public static function serve_stored_file(): void {
		self::require_cap( 'operate', 'export.download' );
		check_admin_referer( self::NONCE_ACTION );
		$name = sanitize_file_name( wp_unslash( $_GET['file'] ?? '' ) );
		$path = MMI_PO_Document::stored_path( $name );
		if ( $path === '' ) {
			wp_die( esc_html__( 'That file is no longer available.', 'mmi-po' ) );
		}
		mmi_po_audit( 'export.download', array( 'object_type' => 'stored_file', 'object_id' => $name ) );
		self::send_pdf( (string) file_get_contents( $path ), $name, false );
	}

	/* ── Helpers ─────────────────────────────────────────────────────────── */

	/** Sends PDF bytes to the browser, inline or as a download, and ends the request. */
	private static function send_pdf( string $bytes, string $filename, bool $download ): void {
		nocache_headers();
		header( 'Content-Type: application/pdf' );
		header( 'Content-Disposition: ' . ( $download ? 'attachment' : 'inline' ) . '; filename="' . $filename . '"' );
		header( 'Content-Length: ' . strlen( $bytes ) );
		header( 'X-Content-Type-Options: nosniff' );
		echo $bytes; // phpcs:ignore WordPress.Security.EscapeOutput -- binary PDF.
		exit;
	}

	/** AJAX gate: a valid nonce and the capability for $context, else a JSON 403 (recorded in the audit log). */
	private static function guard( string $context = 'operate' ): void {
		if ( ! check_ajax_referer( self::NONCE_ACTION, 'nonce', false ) ) {
			if ( class_exists( 'MMI_Audit_Log' ) ) {
				MMI_Audit_Log::denied( 'mmi-po', 'ajax.' . sanitize_key( wp_unslash( $_REQUEST['action'] ?? '' ) ) );
			}
			wp_send_json_error( array( 'message' => __( 'Your session expired. Reload the page and try again.', 'mmi-po' ) ), 403 );
		}
		if ( ! mmi_po_user_can( $context ) ) {
			if ( class_exists( 'MMI_Audit_Log' ) ) {
				MMI_Audit_Log::denied( 'mmi-po', 'ajax.' . sanitize_key( wp_unslash( $_REQUEST['action'] ?? '' ) ) );
			}
			wp_send_json_error( array( 'message' => __( 'Insufficient permissions.', 'mmi-po' ) ), 403 );
		}
	}

	/** admin-post handlers: refuse (and record the refusal) without the capability. */
	private static function require_cap( string $context, string $action ): void {
		if ( ! mmi_po_user_can( $context ) ) {
			if ( class_exists( 'MMI_Audit_Log' ) ) {
				MMI_Audit_Log::denied( 'mmi-po', $action );
			}
			wp_die( esc_html__( 'Insufficient permissions.', 'mmi-po' ), '', array( 'response' => 403 ) );
		}
	}

	/** @param int|WP_Error $id */
	private static function respond_order( $id ): void {
		if ( is_wp_error( $id ) ) {
			wp_send_json_error( array( 'message' => $id->get_error_message() ), 400 );
		}
		wp_send_json_success( self::order_payload( (int) $id ) );
	}

	/** What every PO response carries: the order for the editor plus its edit and PDF URLs. */
	private static function order_payload( int $id ): array {
		return array(
			'order'       => self::order_for_js( MMI_PO_Orders::get( $id ) ),
			'editUrl'     => self::url( array( 'tab' => 'edit', 'po' => $id ) ),
			'pdfUrl'      => self::pdf_url( $id, false ),
			'downloadUrl' => self::pdf_url( $id, true ),
		);
	}

	/** Saves the address a PO was sent to as its supplier's email. */
	private static function remember_supplier_email( int $po_id, string $to ): void {
		$order    = MMI_PO_Orders::get( $po_id );
		$supplier = $order ? MMI_PO_Suppliers::get( (int) $order['supplier_id'] ) : null;
		if ( ! $supplier ) {
			return;
		}
		$supplier['email']     = $to;
		$supplier['active']    = $supplier['active'] ? 1 : 0;
		MMI_PO_Suppliers::save( $supplier, (int) $supplier['id'] );
	}

	/** A PO shaped for the editor: lines with package sizes, labels, quote defaults and the last 20 history rows. */
	private static function order_for_js( array $order ): array {
		$sizes = MMI_PO_Products::sizes( wp_list_pluck( $order['items'], 'product_id' ) );
		$history = MMI_PO_Log::query( (int) $order['id'], 1, 20 )['rows'];
		foreach ( $history as &$row ) {
			$row['file_url'] = ! empty( $row['meta']['file'] ) ? self::stored_file_url( $row['meta']['file'] ) : '';
		}
		return array(
			'id'           => (int) $order['id'],
			'po_number'    => $order['po_number'],
			'status'       => $order['status'],
			'status_label' => MMI_PO_Orders::STATUSES[ $order['status'] ] ?? $order['status'],
			'supplier_id'  => (int) $order['supplier_id'],
			'po_date'      => $order['po_date'],
			'ship_to_fields' => is_array( $order['ship_to_fields'] ) ? MMI_PO_Address::clean( $order['ship_to_fields'] ) : MMI_PO_Settings::get( 'store_address' ),
			'wc_order_id'    => (int) $order['wc_order_id'],
			'label_mode'     => $order['label_mode'],
			'package'        => self::package_for_js( MMI_PO_Shipping::package_for_editor( $order ) ),
			'labels'         => MMI_PO_Shipping::labels( (int) $order['id'] ),
			'quote'          => MMI_PO_Shipping::default_quote( $order ),
			'label_blocker'  => MMI_PO_Shipping::label_blocker( $order ),
			'instructions' => (string) $order['instructions'],
			'notes'        => (string) $order['notes'],
			'tax'          => (float) $order['tax'],
			'shipping'     => (float) $order['shipping'],
			'total'        => (float) $order['total'],
			'sent_at'      => $order['sent_at'],
			'sent_to'      => $order['sent_to'],
			'items'        => array_map( static function ( $i ) use ( $sizes ) {
				$size = $sizes[ (int) $i['product_id'] ] ?? array( 'dims' => null, 'weight_lb' => null, 'size_source' => '' );
				return array(
					'size_source' => $size['size_source'],
					'dims'        => $size['dims'],
					'weight_lb'   => $size['weight_lb'],
					'product_id'  => (int) $i['product_id'],
					'item_number' => $i['item_number'],
					'sku'         => $i['sku'],
					'description' => (string) $i['description'],
					'qty'         => (int) $i['qty'],
					'unit_cost'   => (float) $i['unit_cost'],
				);
			}, $order['items'] ),
			'history'      => $history,
		);
	}

	/** Editor shows weight as lb + oz. */
	private static function package_for_js( array $p ): array {
		$oz = (float) ( $p['weight_oz'] ?? 0 );
		return array(
			'weight_lb'      => (int) floor( $oz / MMI_PO_Shipping::OZ_PER_LB ),
			'weight_oz_part' => round( fmod( $oz, MMI_PO_Shipping::OZ_PER_LB ), 1 ),
			'length'         => (float) ( $p['length'] ?? 0 ),
			'width'          => (float) ( $p['width'] ?? 0 ),
			'height'         => (float) ( $p['height'] ?? 0 ),
			'confirmation'   => $p['confirmation'] ?? 'none',
			'ship_date'      => max( (string) ( $p['ship_date'] ?? '' ), current_time( 'Y-m-d' ) ),
		);
	}

	/** All suppliers, each with brand names in the same order as its brand_ids. */
	private static function suppliers_for_js(): array {
		$suppliers = MMI_PO_Suppliers::all();
		$brand_ids = array();
		foreach ( $suppliers as $s ) {
			$brand_ids = array_merge( $brand_ids, $s['brand_ids'] );
		}
		$names = MMI_PO_Suppliers::brand_names( array_unique( $brand_ids ) );
		$out   = array();
		foreach ( $suppliers as $s ) {
			// Same order as brand_ids, so index i of each describes the same brand.
			$s['brands'] = array_map( static function ( $id ) use ( $names ) {
				return $names[ $id ] ?? '#' . $id;
			}, $s['brand_ids'] );
			$out[]       = $s;
		}
		return $out;
	}
}
