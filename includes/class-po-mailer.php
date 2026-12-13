<?php
/**
 * Emails a PO to its supplier with the PDF attached. Uses the site's own wp_mail() transport —
 * no email provider of its own. Sending only ever happens from an
 * explicit click in the Send dialog; nothing in this plugin emails a supplier automatically.
 *
 * @package MannMade\PurchaseOrders
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class MMI_PO_Mailer {

	const MAX_RECIPIENTS = 10;

	/** Per-user send cap: far above real PO volume, low enough that a misused account can't mass-mail. */
	const MAX_SENDS_PER_HOUR = 30;
	const SEND_COUNT_PREFIX  = 'mmi_po_sends_';

	/**
	 * Where the Send dialog can open the message as a draft instead of sending it from the site.
	 * These are the names shown and logged; what each key does is in admin-po.js ("Own mail app").
	 * The first is the default. A link opens a true draft (the app's own sender and signature)
	 * but can never carry a file; only 'share' and 'eml' (a draft file built here) can.
	 */
	const MAIL_APPS = array(
		'link'       => 'Mail app (opens a draft; you attach the files)',
		'share'      => 'Share sheet to Mail (files attached)',
		'eml'        => 'Draft file for Outlook or Thunderbird (files attached)',
		'gmail'      => 'Gmail',
		'outlook365' => 'Outlook on the web (work or school)',
		'outlook'    => 'Outlook.com',
		'yahoo'      => 'Yahoo Mail',
	);

	/** Prefilled Send dialog for a PO. */
	public static function draft( array $order ): array {
		$supplier = MMI_PO_Orders::supplier_for( $order );
		$settings = MMI_PO_Settings::all();
		$tokens   = self::tokens( $order, $supplier, $settings );

		$cc = array_merge(
			MMI_PO_Settings::parse_emails( (string) ( $supplier['cc'] ?? '' ) ),
			MMI_PO_Settings::parse_emails( (string) $settings['default_cc'] )
		);

		return array(
			'to'      => implode( ', ', MMI_PO_Settings::parse_emails( (string) ( $supplier['email'] ?? '' ) ) ),
			'cc'      => implode( ', ', array_unique( $cc ) ),
			'subject' => strtr( (string) $settings['email_subject'], $tokens ),
			'body'    => strtr( (string) $settings['email_body'], $tokens ),
			'label'   => ( $order['label_mode'] ?? '' ) === 'ours' ? MMI_PO_Shipping::active_label( (int) $order['id'] ) : null,
		);
	}

	/**
	 * What both ways of emailing a PO check first: the PO and its lines, the recipients, the subject.
	 *
	 * @return array|WP_Error {order: array, to: string[], cc: string[], subject: string}
	 */
	private static function ready( int $po_id, string $to, string $cc, string $subject ) {
		$order = MMI_PO_Orders::get( $po_id );
		if ( ! $order ) {
			return new WP_Error( 'mmi_po_missing', __( 'That purchase order no longer exists.', 'mmi-po' ) );
		}
		if ( empty( $order['items'] ) ) {
			return new WP_Error( 'mmi_po_empty', __( 'Add at least one line before sending.', 'mmi-po' ) );
		}

		$invalid = MMI_PO_Settings::invalid_emails( $to . ' ' . $cc );
		if ( $invalid ) {
			return new WP_Error( 'mmi_po_invalid', sprintf( /* translators: %s: addresses */ __( 'Not a valid email address: %s', 'mmi-po' ), implode( ', ', $invalid ) ) );
		}
		$to_list = MMI_PO_Settings::parse_emails( $to );
		$cc_list = MMI_PO_Settings::parse_emails( $cc );
		if ( ! $to_list ) {
			return new WP_Error( 'mmi_po_to', __( 'Enter at least one valid supplier email address.', 'mmi-po' ) );
		}
		if ( count( $to_list ) + count( $cc_list ) > self::MAX_RECIPIENTS ) {
			return new WP_Error( 'mmi_po_many', sprintf( /* translators: %d: limit */ __( 'At most %d recipients per email.', 'mmi-po' ), self::MAX_RECIPIENTS ) );
		}
		$subject = trim( $subject );
		if ( $subject === '' ) {
			return new WP_Error( 'mmi_po_subject', __( 'Enter a subject.', 'mmi-po' ) );
		}
		return array( 'order' => $order, 'to' => $to_list, 'cc' => $cc_list, 'subject' => $subject );
	}

	/**
	 * Records a PO the user emailed from their own mail app or webmail. Nothing is sent from
	 * here and the site cannot see that message: the user says it went. The PDF as the PO
	 * stands now is archived as the copy on record.
	 *
	 * @return array|WP_Error {to: string[], file: string} on success.
	 */
	public static function record_own_send( int $po_id, string $to, string $cc, string $subject, string $app, bool $no_cost_ok = false ) {
		$ready = self::ready( $po_id, $to, $cc, $subject );
		if ( is_wp_error( $ready ) ) {
			return $ready;
		}
		$order = $ready['order'];
		$app   = self::MAIL_APPS[ $app ] ?? self::MAIL_APPS['link'];
		$costs = MMI_PO_Orders::check_costs( $order, $no_cost_ok, 'an email from ' . $app );
		if ( is_wp_error( $costs ) ) {
			return $costs;
		}
		$bytes = MMI_PO_Document::pdf( $order );
		if ( is_wp_error( $bytes ) ) {
			return $bytes;
		}
		$stored = MMI_PO_Document::store( $order, $bytes );
		if ( is_wp_error( $stored ) ) {
			return $stored;
		}
		$file = basename( $stored );
		mmi_po_audit( 'po.email', array( 'object_type' => 'purchase_order', 'object_id' => $po_id, 'details' => array( 'to' => $ready['to'], 'cc' => $ready['cc'], 'own_mail' => $app ) ) );
		MMI_PO_Orders::mark_sent( $po_id, array_merge( $ready['to'], $ready['cc'] ) );
		MMI_PO_Log::add( $po_id, 'emailed_own', sprintf( 'Marked as sent to %s from %s. The PDF kept here is the PO as it stood when marked, not a copy of that email.', implode( ', ', $ready['to'] ), $app ), array( 'to' => $ready['to'], 'cc' => $ready['cc'], 'subject' => $ready['subject'], 'file' => $file ) );
		return array( 'to' => $ready['to'], 'file' => $file );
	}

	/**
	 * The message as a draft file (.eml) with the PO's PDF, and the shipping label when asked,
	 * attached: for the user's own mail app. X-Unsent asks Outlook and Thunderbird to open it for
	 * editing rather than as received mail. X-Uniform-Type-Identifier is Apple Mail's own draft
	 * mark, but current Apple Mail shows the file as received mail all the same, which is why
	 * this is not the default. There is no From header: the app sends from its own account.
	 *
	 * @return array|WP_Error {name: string, bytes: string}
	 */
	public static function draft_file( int $po_id, string $to, string $cc, string $subject, string $body, bool $attach_label = true, bool $no_cost_ok = false ) {
		$ready = self::ready( $po_id, $to, $cc, $subject );
		if ( is_wp_error( $ready ) ) {
			return $ready;
		}
		$order = $ready['order'];
		$costs = MMI_PO_Orders::check_costs( $order, $no_cost_ok, 'a draft email file' );
		if ( is_wp_error( $costs ) ) {
			return $costs;
		}
		$pdf = MMI_PO_Document::pdf( $order );
		if ( is_wp_error( $pdf ) ) {
			return $pdf;
		}
		$files = array( MMI_PO_Document::filename( $order ) => $pdf );
		$label = self::label_to_attach( $order, $attach_label );
		if ( $label ) {
			$files[ sanitize_file_name( 'Shipping-Label-' . $order['po_number'] . '.pdf' ) ] = (string) file_get_contents( $label['path'] ); // audit-ok: one stored label PDF, a single page.
		}

		$eol      = "\r\n";
		$boundary = 'mmi-po-' . wp_generate_password( 24, false );
		$head     = array( 'MIME-Version: 1.0', 'X-Unsent: 1', 'X-Uniform-Type-Identifier: com.apple.mail-draft', 'To: ' . implode( ', ', $ready['to'] ) );
		if ( $ready['cc'] ) {
			$head[] = 'Cc: ' . implode( ', ', $ready['cc'] );
		}
		$head[] = 'Subject: ' . mb_encode_mimeheader( $ready['subject'], 'UTF-8', 'B', $eol );
		$head[] = 'Content-Type: multipart/mixed; boundary="' . $boundary . '"';

		$text  = preg_replace( '/\r\n|\r|\n/', $eol, $body );
		$parts = '--' . $boundary . $eol . 'Content-Type: text/plain; charset=UTF-8' . $eol . 'Content-Transfer-Encoding: base64' . $eol . $eol . chunk_split( base64_encode( $text ) );
		foreach ( $files as $name => $bytes ) {
			$parts .= '--' . $boundary . $eol . 'Content-Type: application/pdf; name="' . $name . '"' . $eol . 'Content-Transfer-Encoding: base64' . $eol
				. 'Content-Disposition: attachment; filename="' . $name . '"' . $eol . $eol . chunk_split( base64_encode( $bytes ) );
		}

		mmi_po_audit( 'export.download', array( 'object_type' => 'purchase_order', 'object_id' => $po_id, 'details' => array( 'draft_file' => true, 'label' => (bool) $label ) ) );
		MMI_PO_Log::add( $po_id, 'pdf_exported', 'Draft email file downloaded for ' . implode( ', ', $ready['to'] ) . ( $label ? ', with shipping label' : '' ) );
		return array(
			'name'  => sanitize_file_name( $order['po_number'] . '.eml' ),
			'bytes' => implode( $eol, $head ) . $eol . $eol . $parts . '--' . $boundary . '--' . $eol,
		);
	}

	/** The PO's active prepaid label with the path of its stored PDF, when one should go with the email. */
	private static function label_to_attach( array $order, bool $attach ): ?array {
		$label = $attach && $order['label_mode'] === 'ours' ? MMI_PO_Shipping::active_label( (int) $order['id'] ) : null;
		$path  = $label ? MMI_PO_Document::stored_path( $label['label_file'] ) : '';
		return $path !== '' ? $label + array( 'path' => $path ) : null;
	}

	/**
	 * @return array|WP_Error {to: string[], file: string} on success.
	 */
	public static function send( int $po_id, string $to, string $cc, string $subject, string $body, bool $attach_label = true, bool $no_cost_ok = false ) {
		$ready = self::ready( $po_id, $to, $cc, $subject );
		if ( is_wp_error( $ready ) ) {
			return $ready;
		}
		$order   = $ready['order'];
		$to_list = $ready['to'];
		$cc_list = $ready['cc'];
		$subject = $ready['subject'];
		$count_key = self::SEND_COUNT_PREFIX . get_current_user_id();
		$sends     = (int) get_transient( $count_key );
		if ( $sends >= self::MAX_SENDS_PER_HOUR ) {
			mmi_po_audit( 'po.email', array( 'object_type' => 'purchase_order', 'object_id' => $po_id, 'outcome' => 'denied', 'details' => array( 'reason' => 'rate_limit' ) ) );
			return new WP_Error( 'mmi_po_rate', sprintf( /* translators: %d: limit */ __( 'You have sent %d purchase order emails in the last hour. Wait a while before sending more.', 'mmi-po' ), self::MAX_SENDS_PER_HOUR ) );
		}
		$costs = MMI_PO_Orders::check_costs( $order, $no_cost_ok, 'email' );
		if ( is_wp_error( $costs ) ) {
			return $costs;
		}

		$bytes = MMI_PO_Document::pdf( $order );
		if ( is_wp_error( $bytes ) ) {
			return $bytes;
		}
		$stored = MMI_PO_Document::store( $order, $bytes );
		if ( is_wp_error( $stored ) ) {
			return $stored;
		}

		// wp_mail() names the attachment after the file on disk; send a copy with the friendly name.
		$attach = trailingslashit( get_temp_dir() ) . wp_unique_filename( get_temp_dir(), MMI_PO_Document::filename( $order ) );
		copy( $stored, $attach );

		$attachments = array( $attach );
		$label       = self::label_to_attach( $order, $attach_label );
		$label_path  = $label ? $label['path'] : '';
		if ( $label_path !== '' ) {
			$label_copy = trailingslashit( get_temp_dir() ) . wp_unique_filename( get_temp_dir(), sanitize_file_name( 'Shipping-Label-' . $order['po_number'] . '.pdf' ) );
			copy( $label_path, $label_copy );
			$attachments[] = $label_copy;
		}

		$settings = MMI_PO_Settings::all();
		$headers  = array();
		if ( is_email( $settings['reply_to'] ) ) {
			// wp_mail() splits address headers on commas, so the display name must not carry one.
			$name      = trim( preg_replace( '/[,;<>"\x5c\r\n]+/', ' ', (string) $settings['buyer_name'] ) );
			$headers[] = 'Reply-To: ' . ( $name !== '' ? '"' . $name . '" ' : '' ) . '<' . $settings['reply_to'] . '>';
		}
		foreach ( $cc_list as $address ) {
			$headers[] = 'Cc: ' . $address;
		}
		$user = wp_get_current_user();
		if ( ! empty( $settings['bcc_self'] ) && $user && is_email( $user->user_email ) ) {
			$headers[] = 'Bcc: ' . $user->user_email;
		}

		$failure = '';
		$capture = static function ( $error ) use ( &$failure ) {
			$failure = $error instanceof WP_Error ? $error->get_error_message() : 'unknown';
		};
		add_action( 'wp_mail_failed', $capture );
		$sent = wp_mail( $to_list, $subject, $body, $headers, $attachments );
		remove_action( 'wp_mail_failed', $capture );
		set_transient( $count_key, $sends + 1, HOUR_IN_SECONDS );
		array_map( 'wp_delete_file', $attachments );

		$file = basename( $stored );
		$meta = array( 'to' => $to_list, 'cc' => $cc_list, 'subject' => $subject, 'file' => $file, 'label' => $label_path !== '' ? $label['tracking_number'] : '' );

		$audit = array( 'object_type' => 'purchase_order', 'object_id' => $po_id, 'details' => array( 'to' => $to_list, 'cc' => $cc_list, 'label' => $label_path !== '' ) );
		if ( ! $sent ) {
			mmi_po_audit( 'po.email', array_merge( $audit, array( 'outcome' => 'failure' ) ) );
			MMI_PO_Log::add( $po_id, 'email_failed', $failure !== '' ? $failure : 'wp_mail() returned false', $meta );
			MMI_Logger::error( 'PO email failed', array( 'po_id' => $po_id, 'error' => $failure ), 'integrations', 'MMI_PO_Mailer' );
			return new WP_Error( 'mmi_po_mail', sprintf( /* translators: %s: error */ __( 'The email was not sent: %s', 'mmi-po' ), $failure !== '' ? $failure : __( 'the mail transport reported a failure.', 'mmi-po' ) ) );
		}

		mmi_po_audit( 'po.email', $audit );
		MMI_PO_Orders::mark_sent( $po_id, array_merge( $to_list, $cc_list ) );
		MMI_PO_Log::add( $po_id, 'emailed', 'Sent to ' . implode( ', ', $to_list ) . ( $label_path !== '' ? ' with shipping label' : '' ), $meta );
		return array( 'to' => $to_list, 'file' => $file );
	}

	/** Placeholder => value for the email subject and body templates. {supplier_contact} falls back to the supplier name. */
	private static function tokens( array $order, array $supplier, array $settings ): array {
		$contact = trim( (string) ( $supplier['contact_name'] ?? '' ) );
		return array(
			'{po_number}'        => $order['po_number'],
			'{po_date}'          => date_i18n( 'F j, Y', strtotime( $order['po_date'] ) ),
			'{buyer_name}'       => $settings['buyer_name'],
			'{supplier_name}'    => (string) ( $supplier['name'] ?? '' ),
			'{supplier_contact}' => $contact !== '' ? $contact : (string) ( $supplier['name'] ?? '' ),
			'{item_count}'       => (string) count( $order['items'] ),
			'{total}'            => MMI_PO_Orders::money( (float) $order['total'] ),
		);
	}
}
