<?php
/**
 * EasyParcel (WooCommerce shipping): read the account, orders waiting for a parcel, shipment details, courier rates and
 * couriers; book a parcel for an order and download its label.
 *
 * Everything goes through the EasyParcel Shipping plugin's own classes (Easyparcel_Shipping_API and
 * WC_Easyparcel_Shipping_Method), so the account key (integration ID) stays in that plugin's settings: this plugin never
 * stores, reads out or logs it. When the EasyParcel plugin or WooCommerce is not active the group is not offered.
 *
 * Group "easyparcel" (on by default): read only, nothing is booked and no money moves.
 * Group "easyparcel-edit" (off by default): "easyparcel-fulfill-order" books the parcel and PAYS for it from the
 * EasyParcel credit balance, "easyparcel-get-label" asks EasyParcel for the label link. Without confirm=true
 * fulfill-order only shows what would be booked and what it would cost (a dry run). There is no cancel tool: the
 * EasyParcel plugin has no cancel flow for normal orders, cancel in the EasyParcel dashboard.
 *
 * Honours access levels (the write tools are not available in "read only" or "drafts only") and the activity log.
 *
 * @package WPMCPTools
 */

defined( 'ABSPATH' ) || exit;

final class WPMCP_Easyparcel {

	const GROUP      = 'easyparcel';
	const EDIT_GROUP = 'easyparcel-edit';

	const WRITE_TOOLS = array( 'easyparcel-fulfill-order', 'easyparcel-get-label' );

	/** Order meta the EasyParcel plugin writes, shown by get-order-shipment. */
	const ORDER_META = array(
		'ep_order_number'  => '_ep_order_number',
		'awb'              => '_ep_awb',
		'tracking_url'     => '_ep_tracking_url',
		'courier'          => '_ep_selected_courier',
		'service_id'       => '_ep_shipping_provider',
		'payment_status'   => '_ep_payment_status',
		'awb_link'         => '_ep_awb_id_link',
		'fulfillment_date' => '_ep_fulfillment_date',
		'auto_fulfil'      => '_ep_auto_fulfill_statue',
		'pickup_point'     => '_ep_pickup_point',
		'parcel_category'  => '_ep_parcel_category',
		'hs_code'          => '_ep_hs_code',
		'sender_address'   => '_ep_sender_address',
		'ondemand'         => '_ep_ondemand',
	);

	public static function is_available(): bool {
		return class_exists( 'WooCommerce' ) && defined( 'EASYPARCEL_VERSION' );
	}

	/* ---------------- helpers ---------------- */

	/** Load and initialise the EasyParcel API class. */
	private static function api() {
		if ( ! class_exists( 'Easyparcel_Shipping_API' ) && defined( 'EASYPARCEL_SERVICE_PATH' ) ) {
			include_once EASYPARCEL_SERVICE_PATH . 'easyparcel_api.php';
		}
		if ( ! class_exists( 'Easyparcel_Shipping_API' ) ) {
			return WPMCP_Helpers::error( 'easyparcel_missing', 'The EasyParcel Shipping plugin is not active on this site.', 404 );
		}
		Easyparcel_Shipping_API::init();
		return true;
	}

	/** The EasyParcel shipping method object (holds its settings and the rate / booking code). */
	private static function method() {
		$ok = self::api();
		if ( is_wp_error( $ok ) ) {
			return $ok;
		}
		if ( ! class_exists( 'WC_Easyparcel_Shipping_Method' ) && defined( 'EASYPARCEL_MODULE_PATH' ) ) {
			include_once EASYPARCEL_MODULE_PATH . 'setup/WC_Easyparcel_Shipping_Method.php';
		}
		if ( ! class_exists( 'WC_Easyparcel_Shipping_Method' ) ) {
			return WPMCP_Helpers::error( 'easyparcel_missing', 'The EasyParcel shipping method could not be loaded.', 500 );
		}
		return new WC_Easyparcel_Shipping_Method();
	}

	/** @return WC_Order|WP_Error */
	private static function order( $id ) {
		$order = wc_get_order( absint( $id ) );
		if ( ! $order || ! ( $order instanceof WC_Order ) ) {
			return WPMCP_Helpers::error( 'order_not_found', 'Order not found.', 404 );
		}
		return $order;
	}

	private static function paid( WC_Order $order ): bool {
		return '1' === (string) $order->get_meta( '_ep_payment_status' );
	}

	/** The order's shipping country must be the EasyParcel account country, or the booking is international. */
	private static function country_note( $method, WC_Order $order ): array {
		$sender = strtoupper( (string) ( $method->settings['sender_country'] ?? '' ) );
		$dest   = strtoupper( (string) $order->get_shipping_country() );
		return array(
			'sender_country'   => $sender,
			'shipping_country' => $dest,
			'international'    => ( '' !== $sender && '' !== $dest && $sender !== $dest ),
		);
	}

	private static function shipment( WC_Order $order ): array {
		$out = array();
		foreach ( self::ORDER_META as $key => $meta ) {
			$out[ $key ] = $order->get_meta( $meta );
		}
		$out['paid']       = self::paid( $order );
		$out['fulfilled']  = self::paid( $order ) && '' !== (string) $order->get_meta( '_ep_awb' );
		return $out;
	}

	/** Trim a rate from compile_rate_format() to what is useful for deciding. */
	private static function slim_rate( array $r ): array {
		return array(
			'service_id'        => $r['id'] ?? '',
			'courier_id'        => $r['courier_id'] ?? '',
			'service_name'      => $r['service_name'] ?? '',
			'service_detail'    => $r['service_detail'] ?? '',
			'price'             => $r['cost'] ?? '',
			'price_before_coupon' => $r['ep_cost'] ?? '',
			'coupon_discount'   => $r['coupon_discount'] ?? '0.00',
			'dropoff_point'     => ! empty( $r['dropoff_point'] ),
			'delivers_to_point' => $r['is_deliver_to_point'] ?? null,
			'easycover_available' => ! empty( $r['easycover'] ),
			'easycover_price'   => $r['easycover_price'] ?? '',
			'ddp_available'     => ! empty( $r['ddp_available'] ),
			'cod_available'     => ! empty( $r['cod_available'] ),
			'is_byoc'           => ! empty( $r['is_byoc'] ),
		);
	}

	private static function rates_for( $method, int $order_id, ?string $parcel_category, ?bool $auto_coupon ) {
		$rates = $method->get_order_shipping_price_list( $order_id, null, $parcel_category, $auto_coupon );
		return is_array( $rates ) ? $rates : array();
	}

	/* ---------------- registration ---------------- */

	public static function register(): void {
		$h = 'WPMCP_Helpers';

		WPMCP_Registry::add_group(
			self::GROUP,
			array(
				'label'       => 'EasyParcel',
				'description' => 'Read the EasyParcel account (country, credit balance), orders waiting for a parcel, an order\'s shipment (AWB, courier, tracking), courier rates for an order and the courier list. Needs WooCommerce and the EasyParcel Shipping plugin. Nothing is booked and no money moves.',
				'available'   => array( __CLASS__, 'is_available' ),
			)
		);
		WPMCP_Registry::add_group(
			self::EDIT_GROUP,
			array(
				'label'       => 'EasyParcel: book parcels',
				'description' => 'Book a parcel for an order (this PAYS from the EasyParcel credit balance) and download its label. Booking needs confirm=true; without it you get a dry run. Needs WooCommerce and the EasyParcel Shipping plugin.',
				'available'   => array( __CLASS__, 'is_available' ),
			)
		);

		$ro = array( 'readonly' => true, 'idempotent' => true, 'capability' => 'manage_woocommerce' );

		WPMCP_Registry::add(
			self::GROUP,
			'get-easyparcel-status',
			array(
				'label'       => 'EasyParcel: status',
				'description' => 'EasyParcel plugin version, account country, whether an integration key is set (never shown), store country and currency, whether the account country matches the store country (bookings need it), API edition and the EasyParcel credit balance.',
				'properties'  => array(),
				'callback'    => array( __CLASS__, 'status' ),
			) + $ro
		);

		WPMCP_Registry::add(
			self::GROUP,
			'get-order-shipment',
			array(
				'label'       => 'EasyParcel: order shipment',
				'description' => 'Shipment of one order: EasyParcel order number, AWB (tracking number), courier, service id, tracking link, whether the parcel is paid, fulfilment date and the order\'s shipping address.',
				'properties'  => array(
					'order_id' => $h::s_int( 'WooCommerce order ID.', array( 'minimum' => 1 ) ),
				),
				'required'    => array( 'order_id' ),
				'callback'    => array( __CLASS__, 'order_shipment' ),
			) + $ro
		);

		WPMCP_Registry::add(
			self::GROUP,
			'list-unfulfilled-orders',
			array(
				'label'       => 'EasyParcel: orders waiting for a parcel',
				'description' => 'Orders that have no paid EasyParcel booking yet. status defaults to "processing". Returns order id, number, status, date, shipping country / postcode, total and item count.',
				'properties'  => array(
					'status' => $h::s_list( 'Order statuses without the "wc-" prefix, for example ["processing","on-hold"]. Default ["processing"].' ),
					'limit'  => $h::s_int( 'Orders to return (1-100). Default 25.', array( 'minimum' => 1, 'maximum' => 100 ) ),
				),
				'callback'    => array( __CLASS__, 'list_unfulfilled' ),
			) + $ro
		);

		WPMCP_Registry::add(
			self::GROUP,
			'get-shipping-rates',
			array(
				'label'       => 'EasyParcel: courier rates for an order',
				'description' => 'Quotes EasyParcel services and prices for an order\'s items and shipping address (the same list as the order screen). The service_id of a row is what easyparcel-fulfill-order needs. Prices are in the EasyParcel account currency.',
				'properties'  => array(
					'order_id'           => $h::s_int( 'WooCommerce order ID.', array( 'minimum' => 1 ) ),
					'parcel_category_id' => $h::s_str( 'Parcel category ID, only for international or insured parcels.' ),
					'auto_apply_coupon'  => array( 'type' => 'boolean', 'description' => 'Override the integration\'s automatic coupon setting for this quote.' ),
				),
				'required'    => array( 'order_id' ),
				'callback'    => array( __CLASS__, 'shipping_rates' ),
			) + $ro
		);

		WPMCP_Registry::add(
			self::GROUP,
			'list-couriers',
			array(
				'label'       => 'EasyParcel: couriers',
				'description' => 'Couriers available to the EasyParcel account.',
				'properties'  => array(),
				'callback'    => array( __CLASS__, 'couriers' ),
			) + $ro
		);

		$rw = array( 'capability' => 'manage_woocommerce' );

		WPMCP_Registry::add(
			self::EDIT_GROUP,
			'easyparcel-fulfill-order',
			array(
				'label'       => 'EasyParcel: book a parcel',
				'description' => 'Books an EasyParcel parcel for an order and PAYS for it from the EasyParcel credit balance (real money). Without confirm=true nothing is booked: you get a dry run with the chosen service, its price, the credit balance and warnings. Get service_id from get-shipping-rates. Refuses an order that already has a paid booking. Use list-unfulfilled-orders to find orders.',
				'properties'  => array(
					'order_id'           => $h::s_int( 'WooCommerce order ID.', array( 'minimum' => 1 ) ),
					'service_id'         => $h::s_str( 'service_id of the chosen rate, from get-shipping-rates.' ),
					'pick_up_date'       => $h::s_str( 'Drop-off / pick-up date, YYYY-MM-DD, today or later.' ),
					'drop_off_point'     => $h::s_str( 'Drop-off point ID, when the service uses one.' ),
					'easycover'          => $h::s_bool( 'Add EasyCover insurance.' ),
					'ddp'                => $h::s_bool( 'Delivered duty paid (international).' ),
					'parcel_category'    => $h::s_str( 'Parcel category ID (international, insured or DDP).' ),
					'hs_code'            => $h::s_str( 'HS code (international, insured or DDP).' ),
					'parcel_content'     => $h::s_str( 'Short description of the parcel contents.' ),
					'pickup_point'       => $h::s_str( 'Collection point ID, when the service delivers to a collection point.' ),
					'cod_amount'         => $h::s_str( 'Cash on delivery amount to collect, when the service offers it.' ),
					'auto_apply_coupon'  => array( 'type' => 'boolean', 'description' => 'Override the automatic coupon setting for the payment.' ),
					'confirm'            => $h::s_bool( 'true books AND pays. Leave false for a dry run.' ),
				),
				'required'    => array( 'order_id', 'service_id', 'pick_up_date' ),
				'destructive' => true,
				'callback'    => array( __CLASS__, 'fulfill_order' ),
			) + $rw
		);

		WPMCP_Registry::add(
			self::EDIT_GROUP,
			'easyparcel-get-label',
			array(
				'label'       => 'EasyParcel: parcel label',
				'description' => 'Asks EasyParcel for the label (AWB) PDF link of a fulfilled order. The link is for one download; print it from EasyParcel.',
				'properties'  => array(
					'order_id' => $h::s_int( 'WooCommerce order ID.', array( 'minimum' => 1 ) ),
				),
				'required'    => array( 'order_id' ),
				'callback'    => array( __CLASS__, 'get_label' ),
			) + $rw
		);
	}

	/* ---------------- read tools ---------------- */

	public static function status( array $input = array() ) {
		$method = self::method();
		if ( is_wp_error( $method ) ) {
			return $method;
		}
		$settings = (array) $method->settings;
		$sender   = strtoupper( (string) ( $settings['sender_country'] ?? '' ) );
		$base     = strtoupper( (string) ( new WC_Countries() )->get_base_country() );
		$out      = array(
			'plugin_version'      => defined( 'EASYPARCEL_VERSION' ) ? EASYPARCEL_VERSION : '',
			'sender_country'      => $sender,
			'store_country'       => $base,
			'country_matches'     => ( '' !== $sender && $sender === $base ),
			'integration_key_set' => ! empty( $settings['integration_id'] ),
			'store_currency'      => get_woocommerce_currency(),
			'account_currency'    => 'SG' === $sender ? 'SGD' : ( 'MY' === $sender ? 'MYR' : '' ),
			'conversion_rate'     => $settings['conversion_rate'] ?? '',
		);
		if ( empty( $settings['integration_id'] ) || '' === $sender || 'NONE' === $sender ) {
			$out['note'] = 'EasyParcel is not connected yet: set the country and integration ID in WooCommerce > Settings > Shipping > EasyParcel.';
			return $out;
		}
		try {
			$out['credit_balance'] = Easyparcel_Shipping_API::getCreditBalance( $settings['integration_id'], $sender );
			$out['api_version']    = Easyparcel_Shipping_API::getAPIVersion( $settings['integration_id'], $sender );
		} catch ( \Throwable $e ) {
			$out['balance_error'] = $e->getMessage();
		}
		return $out;
	}

	public static function order_shipment( array $input ) {
		$order = self::order( $input['order_id'] ?? 0 );
		if ( is_wp_error( $order ) ) {
			return $order;
		}
		$out = array(
			'order_id' => $order->get_id(),
			'number'   => $order->get_order_number(),
			'status'   => $order->get_status(),
			'shipment' => self::shipment( $order ),
			'ship_to'  => array(
				'name'     => trim( $order->get_shipping_first_name() . ' ' . $order->get_shipping_last_name() ),
				'address'  => trim( $order->get_shipping_address_1() . ' ' . $order->get_shipping_address_2() ),
				'city'     => $order->get_shipping_city(),
				'state'    => $order->get_shipping_state(),
				'postcode' => $order->get_shipping_postcode(),
				'country'  => $order->get_shipping_country(),
				'phone'    => $order->get_shipping_phone() ? $order->get_shipping_phone() : $order->get_billing_phone(),
			),
		);
		$method = self::method();
		if ( ! is_wp_error( $method ) ) {
			$out['country_check'] = self::country_note( $method, $order );
		}
		return $out;
	}

	public static function list_unfulfilled( array $input = array() ) {
		$status = array_values( array_filter( array_map( 'sanitize_key', (array) ( $input['status'] ?? array( 'processing' ) ) ) ) );
		if ( ! $status ) {
			$status = array( 'processing' );
		}
		$limit  = max( 1, min( 100, absint( $input['limit'] ?? 25 ) ) );
		$orders = wc_get_orders(
			array(
				'status'  => $status,
				'limit'   => 200,
				'orderby' => 'date',
				'order'   => 'DESC',
				'type'    => 'shop_order',
			)
		);
		$rows = array();
		foreach ( $orders as $o ) {
			if ( self::paid( $o ) ) {
				continue;
			}
			$rows[] = array(
				'order_id' => $o->get_id(),
				'number'   => $o->get_order_number(),
				'status'   => $o->get_status(),
				'date'     => $o->get_date_created() ? $o->get_date_created()->date( 'c' ) : '',
				'country'  => $o->get_shipping_country(),
				'postcode' => $o->get_shipping_postcode(),
				'total'    => $o->get_total(),
				'currency' => $o->get_currency(),
				'items'    => $o->get_item_count(),
				'needs_shipping' => $o->needs_shipping_address(),
			);
			if ( count( $rows ) >= $limit ) {
				break;
			}
		}
		return array( 'count' => count( $rows ), 'orders' => $rows );
	}

	public static function shipping_rates( array $input ) {
		$order = self::order( $input['order_id'] ?? 0 );
		if ( is_wp_error( $order ) ) {
			return $order;
		}
		$method = self::method();
		if ( is_wp_error( $method ) ) {
			return $method;
		}
		$cat  = isset( $input['parcel_category_id'] ) && '' !== $input['parcel_category_id'] ? sanitize_text_field( $input['parcel_category_id'] ) : null;
		$auto = array_key_exists( 'auto_apply_coupon', $input ) ? (bool) $input['auto_apply_coupon'] : null;
		try {
			$rates = self::rates_for( $method, $order->get_id(), $cat, $auto );
		} catch ( \Throwable $e ) {
			return WPMCP_Helpers::error( 'easyparcel_rates', 'EasyParcel rate quote failed: ' . $e->getMessage(), 502 );
		}
		$out = array();
		foreach ( $rates as $r ) {
			if ( is_array( $r ) ) {
				$out[] = self::slim_rate( $r );
			}
		}
		return array(
			'order_id'      => $order->get_id(),
			'country_check' => self::country_note( $method, $order ),
			'count'         => count( $out ),
			'rates'         => $out,
			'note'          => $out ? '' : 'No rate returned: check the shipping address, item weights / sizes and that the store country matches the EasyParcel account country.',
		);
	}

	public static function couriers( array $input = array() ) {
		$ok = self::api();
		if ( is_wp_error( $ok ) ) {
			return $ok;
		}
		$list = Easyparcel_Shipping_API::getCourierList();
		$out  = array();
		foreach ( (array) $list as $c ) {
			$c = (array) $c;
			unset( $c['api'], $c['token'] );
			$out[] = $c;
		}
		return array( 'count' => count( $out ), 'couriers' => $out );
	}

	/* ---------------- write tools ---------------- */

	public static function fulfill_order( array $input ) {
		$order = self::order( $input['order_id'] ?? 0 );
		if ( is_wp_error( $order ) ) {
			return $order;
		}
		if ( self::paid( $order ) ) {
			return WPMCP_Helpers::error( 'already_fulfilled', 'This order already has a paid EasyParcel booking (AWB ' . $order->get_meta( '_ep_awb' ) . ').', 409 );
		}
		$service = sanitize_text_field( (string) ( $input['service_id'] ?? '' ) );
		$date    = sanitize_text_field( (string) ( $input['pick_up_date'] ?? '' ) );
		if ( '' === $service ) {
			return WPMCP_Helpers::error( 'missing_service', 'service_id is required. Get it from get-shipping-rates.' );
		}
		$d = DateTime::createFromFormat( 'Y-m-d', $date );
		if ( ! $d || $d->format( 'Y-m-d' ) !== $date ) {
			return WPMCP_Helpers::error( 'bad_date', 'pick_up_date must be YYYY-MM-DD.' );
		}
		if ( $date < wp_date( 'Y-m-d' ) ) {
			return WPMCP_Helpers::error( 'bad_date', 'pick_up_date is in the past.' );
		}
		$method = self::method();
		if ( is_wp_error( $method ) ) {
			return $method;
		}
		$country = self::country_note( $method, $order );
		$cat     = isset( $input['parcel_category'] ) ? sanitize_text_field( (string) $input['parcel_category'] ) : '';
		$hs      = isset( $input['hs_code'] ) ? sanitize_text_field( (string) $input['hs_code'] ) : '';
		$easycov = ! empty( $input['easycover'] );
		$ddp     = ! empty( $input['ddp'] );
		$pickup  = isset( $input['pickup_point'] ) ? sanitize_text_field( (string) $input['pickup_point'] ) : '';
		$cod     = ( isset( $input['cod_amount'] ) && '' !== (string) $input['cod_amount'] ) ? sanitize_text_field( (string) $input['cod_amount'] ) : null;
		$auto    = array_key_exists( 'auto_apply_coupon', $input ) ? (bool) $input['auto_apply_coupon'] : null;

		if ( ( $easycov || $ddp || $country['international'] ) && '' === $cat && '' === $hs ) {
			return WPMCP_Helpers::error( 'missing_customs', 'International, EasyCover and DDP bookings need parcel_category and hs_code.' );
		}
		if ( null !== $cod && ( ! is_numeric( $cod ) || (float) $cod <= 0 ) ) {
			return WPMCP_Helpers::error( 'bad_cod', 'cod_amount must be a number above zero.' );
		}

		// Re-quote and make sure the chosen service is still on offer, so the dry run shows the real price.
		try {
			$rates = self::rates_for( $method, $order->get_id(), '' !== $cat ? $cat : null, $auto );
		} catch ( \Throwable $e ) {
			return WPMCP_Helpers::error( 'easyparcel_rates', 'EasyParcel rate quote failed: ' . $e->getMessage(), 502 );
		}
		$chosen = null;
		foreach ( $rates as $r ) {
			if ( is_array( $r ) && (string) ( $r['id'] ?? '' ) === $service ) {
				$chosen = $r;
				break;
			}
		}
		if ( ! $chosen ) {
			return WPMCP_Helpers::error( 'service_not_offered', 'service_id "' . $service . '" is not in the current quote for this order. Run get-shipping-rates again.', 409 );
		}
		if ( ! empty( $chosen['is_deliver_to_point'] ) && '' === $pickup ) {
			return WPMCP_Helpers::error( 'missing_pickup_point', 'This service delivers to a collection point: pass pickup_point.' );
		}

		$balance = null;
		try {
			$balance = Easyparcel_Shipping_API::getCreditBalance();
		} catch ( \Throwable $e ) {
			$balance = null;
		}
		$slim     = self::slim_rate( $chosen );
		$warnings = array();
		if ( is_numeric( $balance ) && is_numeric( $slim['price'] ) && (float) $balance < (float) $slim['price'] ) {
			$warnings[] = 'The credit balance looks lower than the price: payment may fail until the account is topped up.';
		}
		if ( $country['international'] ) {
			$warnings[] = 'International shipment: duties, taxes and customs forms apply.';
		}
		if ( 'processing' !== $order->get_status() && 'completed' !== $order->get_status() ) {
			$warnings[] = 'Order status is "' . $order->get_status() . '", not processing.';
		}

		$summary = array(
			'order_id'       => $order->get_id(),
			'number'         => $order->get_order_number(),
			'service'        => $slim,
			'pick_up_date'   => $date,
			'country_check'  => $country,
			'credit_balance' => $balance,
			'will_pay'       => $slim['price'],
			'warnings'       => $warnings,
		);

		if ( empty( $input['confirm'] ) ) {
			return array(
				'dry_run' => true,
				'booked'  => false,
				'summary' => $summary,
				'next'    => 'Nothing was booked or paid. Call again with confirm=true to book and pay.',
			);
		}

		$obj                             = (object) array();
		$obj->order_id                   = $order->get_id();
		$obj->pick_up_date               = $date;
		$obj->shipping_provider          = $service;
		$obj->courier_name               = (string) ( $chosen['label'] ?? $chosen['service_name'] ?? '' );
		$obj->drop_off_point             = isset( $input['drop_off_point'] ) ? sanitize_text_field( (string) $input['drop_off_point'] ) : '';
		$obj->easycover                  = $easycov ? 'true' : 'false';
		$obj->easyparcel_ddp             = $ddp ? 'true' : 'false';
		$obj->easyparcel_parcel_category = $cat;
		$obj->easyparcel_hs_code         = $hs;
		$obj->parcel_content             = isset( $input['parcel_content'] ) ? sanitize_text_field( (string) $input['parcel_content'] ) : '';
		$obj->sender_address             = null;
		$obj->coupon_codes               = array();
		$obj->auto_apply_coupon          = $auto;
		$obj->eori_acknowledged          = false;
		$obj->cod_amount                 = $cod;
		$obj->deliver_to_point           = isset( $chosen['is_deliver_to_point'] ) ? ( null === $chosen['is_deliver_to_point'] ? null : (bool) $chosen['is_deliver_to_point'] ) : null;
		$obj->pickup_point               = $pickup;
		$obj->pickup_point_label         = '';

		try {
			$result = $method->process_booking_order( $obj );
		} catch ( \Throwable $e ) {
			return WPMCP_Helpers::error( 'easyparcel_booking', 'EasyParcel booking failed: ' . $e->getMessage(), 502 );
		}

		// Success returns '' ; a failure returns a message string; the EU gate returns an array.
		$fresh = wc_get_order( $order->get_id() );
		if ( is_array( $result ) ) {
			return WPMCP_Helpers::error( 'easyparcel_gate', 'EasyParcel needs an extra step before booking: ' . wp_json_encode( array_intersect_key( $result, array_flip( array( 'message', 'code', 'ep_eori_gate' ) ) ) ), 409 );
		}
		if ( '' !== (string) $result || ! $fresh || ! self::paid( $fresh ) ) {
			return array(
				'dry_run' => false,
				'booked'  => false,
				'error'   => wp_strip_all_tags( (string) $result ),
				'summary' => $summary,
				'shipment' => $fresh ? self::shipment( $fresh ) : array(),
				'note'    => 'A failed payment can leave an unpaid EasyParcel order behind: check it in the EasyParcel dashboard before trying again.',
			);
		}
		return array(
			'dry_run'  => false,
			'booked'   => true,
			'summary'  => $summary,
			'shipment' => self::shipment( $fresh ),
		);
	}

	public static function get_label( array $input ) {
		$order = self::order( $input['order_id'] ?? 0 );
		if ( is_wp_error( $order ) ) {
			return $order;
		}
		$awb = (string) $order->get_meta( '_ep_awb' );
		if ( '' === $awb || ! self::paid( $order ) ) {
			return WPMCP_Helpers::error( 'not_fulfilled', 'This order has no paid EasyParcel booking.', 409 );
		}
		$ok = self::api();
		if ( is_wp_error( $ok ) ) {
			return $ok;
		}
		$link = Easyparcel_Shipping_API::getAWBBulk( array( $awb ) );
		if ( '' === (string) $link ) {
			$stored = (string) $order->get_meta( '_ep_awb_id_link' );
			if ( '' !== $stored ) {
				return array( 'order_id' => $order->get_id(), 'awb' => $awb, 'label_url' => $stored, 'source' => 'stored link from the booking' );
			}
			return WPMCP_Helpers::error( 'no_label', 'EasyParcel returned no label link. Download it from the EasyParcel dashboard.', 502 );
		}
		return array( 'order_id' => $order->get_id(), 'awb' => $awb, 'label_url' => $link, 'source' => 'EasyParcel' );
	}
}
