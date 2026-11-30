<?php
/**
 * Visitor journeys: tables, the journey id cookie and inserts.
 *
 * A journey is one visit (30 minutes without activity ends it). Its id lives in the
 * first-party cookie `ats_jid`, which the browser script sets only after the visitor
 * accepts analytics cookies. Server hooks (basket, coupons, checkout, orders) add steps
 * only when that cookie is present, so nothing is joined up for visitors who declined.
 * No IPs, names, emails, addresses or typed values are stored.
 */
defined( 'ABSPATH' ) || exit;

class ATS_WNS_Journey_Store {

	const DB_VERSION   = 1;
	const KEEP_DAYS    = 90;
	const MAX_STEPS    = 400;     // Per journey.
	const MAX_JOURNEYS = 400000;  // Table caps, oldest removed first.
	const MAX_ROWS     = 4000000;
	const IDLE_MINUTES = 30;
	const COOKIE       = 'ats_jid';

	public static function journeys(): string {
		global $wpdb;
		return $wpdb->prefix . 'ats_wns_journeys';
	}

	public static function steps(): string {
		global $wpdb;
		return $wpdb->prefix . 'ats_wns_steps';
	}

	public static function weekly(): string {
		global $wpdb;
		return $wpdb->prefix . 'ats_wns_weekly';
	}

	public static function maybe_install(): void {
		if ( (int) get_option( 'ats_wns_journey_db' ) !== self::DB_VERSION ) {
			self::install();
		}
	}

	public static function install(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$c = $wpdb->get_charset_collate();
		$j = self::journeys();
		$s = self::steps();
		$w = self::weekly();
		dbDelta( "CREATE TABLE {$j} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			jid char(16) NOT NULL,
			started_at datetime NOT NULL,
			last_at datetime NOT NULL,
			device varchar(8) NOT NULL DEFAULT 'desktop',
			source varchar(24) NOT NULL DEFAULT 'direct',
			is_ad tinyint(1) NOT NULL DEFAULT 0,
			landing varchar(191) NOT NULL DEFAULT '',
			ref_host varchar(64) NOT NULL DEFAULT '',
			utm varchar(160) NOT NULL DEFAULT '',
			pages smallint(5) unsigned NOT NULL DEFAULT 0,
			steps smallint(5) unsigned NOT NULL DEFAULT 0,
			sid char(16) NOT NULL DEFAULT '',
			reached tinyint(1) NOT NULL DEFAULT 0,
			ordered tinyint(1) NOT NULL DEFAULT 0,
			basket_value decimal(10,2) DEFAULT NULL,
			order_value decimal(10,2) DEFAULT NULL,
			stage varchar(12) NOT NULL DEFAULT '',
			reason varchar(40) NOT NULL DEFAULT '',
			reason_note varchar(255) NOT NULL DEFAULT '',
			classified_at datetime DEFAULT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY jid (jid),
			KEY started_at (started_at),
			KEY last_at (last_at),
			KEY reason (reason),
			KEY sid (sid)
		) {$c};" );
		dbDelta( "CREATE TABLE {$s} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			jid char(16) NOT NULL,
			at datetime NOT NULL,
			ev varchar(16) NOT NULL,
			kind varchar(12) NOT NULL DEFAULT '',
			path varchar(191) NOT NULL DEFAULT '',
			detail varchar(255) NOT NULL DEFAULT '',
			value decimal(12,2) DEFAULT NULL,
			layer varchar(8) NOT NULL DEFAULT 'browser',
			PRIMARY KEY  (id),
			KEY jid (jid),
			KEY at (at),
			KEY ev (ev)
		) {$c};" );
		dbDelta( "CREATE TABLE {$w} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			week_start date NOT NULL,
			created_at datetime NOT NULL,
			emailed tinyint(1) NOT NULL DEFAULT 0,
			data longtext NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY week_start (week_start)
		) {$c};" );
		update_option( 'ats_wns_journey_db', self::DB_VERSION, false );
	}

	/** Daily: 90-day retention, then hard caps (oldest first). Weekly reports are kept a year. */
	public static function purge(): void {
		global $wpdb;
		$cut = gmdate( 'Y-m-d H:i:s', time() - self::KEEP_DAYS * DAY_IN_SECONDS );
		$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . self::steps() . ' WHERE at < %s', $cut ) );
		$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . self::journeys() . ' WHERE last_at < %s', $cut ) );
		$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . self::weekly() . ' WHERE week_start < %s', gmdate( 'Y-m-d', time() - 400 * DAY_IN_SECONDS ) ) );

		$n = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . self::steps() );
		if ( $n > self::MAX_ROWS ) {
			$id = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . self::steps() . ' ORDER BY id ASC LIMIT 1 OFFSET %d', $n - self::MAX_ROWS ) );
			$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . self::steps() . ' WHERE id < %d', $id ) );
		}
		$n = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . self::journeys() );
		if ( $n > self::MAX_JOURNEYS ) {
			$id = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . self::journeys() . ' ORDER BY id ASC LIMIT 1 OFFSET %d', $n - self::MAX_JOURNEYS ) );
			$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . self::journeys() . ' WHERE id < %d', $id ) );
			$wpdb->query( 'DELETE s FROM ' . self::steps() . ' s LEFT JOIN ' . self::journeys() . ' j ON j.jid = s.jid WHERE j.jid IS NULL' );
		}
	}

	/** Journey id from the consent-gated cookie, '' when absent or malformed. */
	public static function cookie_jid(): string {
		$v = isset( $_COOKIE[ self::COOKIE ] ) ? (string) $_COOKIE[ self::COOKIE ] : '';
		return preg_match( '/^[a-f0-9]{16}$/', $v ) ? $v : '';
	}

	/** Analytics consent from the banner's cookie (same rule as the browser layer). */
	public static function has_consent(): bool {
		$raw = isset( $_COOKIE['ats_consent'] ) ? wp_unslash( $_COOKIE['ats_consent'] ) : '';
		$c   = json_decode( urldecode( $raw ), true );
		return is_array( $c ) && ! empty( $c['a'] );
	}

	/** Server hooks may write a step only for a consenting, non-staff, non-bot visitor with a journey. */
	public static function server_jid(): string {
		if ( ! self::has_consent() || ! ATS_WNS_Store::should_track() ) {
			return '';
		}
		return self::cookie_jid();
	}

	public static function now(): string {
		return gmdate( 'Y-m-d H:i:s' );
	}

	/** Source of a new journey from its landing data (no cookies needed). */
	public static function classify_source( string $ref_host, array $utm, bool $gclid, bool $fbclid ): array {
		$us  = strtolower( $utm['s'] ?? '' );
		$um  = strtolower( $utm['m'] ?? '' );
		$paid = (bool) preg_match( '/^(cpc|ppc|paid|paid_social|paidsocial|shopping|pmax|display|ads?)$/', $um );
		if ( $gclid || ( false !== strpos( $us, 'google' ) && $paid ) ) {
			return array( 'google-ads', 1 );
		}
		if ( $fbclid || preg_match( '/facebook|instagram|^fb$|^ig$|meta/', $us ) ) {
			return array( 'facebook', $paid ? 1 : 0 );
		}
		if ( 'email' === $um || preg_match( '/brevo|sendinblue|newsletter|mail/', $us ) ) {
			return array( 'email', 0 );
		}
		if ( $us ) {
			return array( substr( preg_replace( '/[^a-z0-9.\-]/', '', $us ), 0, 24 ), $paid ? 1 : 0 );
		}
		$h = strtolower( $ref_host );
		if ( '' === $h ) {
			return array( 'direct', 0 );
		}
		if ( preg_match( '/chatgpt|openai|perplexity|copilot|gemini\.google|claude\.ai/', $h ) ) {
			return array( 'ai', 0 );
		}
		if ( preg_match( '/(^|\.)google\./', $h ) ) {
			return array( 'google', 0 );
		}
		if ( preg_match( '/(^|\.)(bing|duckduckgo|yahoo|ecosia)\./', $h ) ) {
			return array( 'other-search', 0 );
		}
		if ( preg_match( '/facebook|instagram|fb\.com|l\.messenger/', $h ) ) {
			return array( 'facebook', 0 );
		}
		if ( preg_match( '/mail\.|outlook|brevo|sendibt/', $h ) ) {
			return array( 'email', 0 );
		}
		return array( 'referral', 0 );
	}

	/** Make sure a journey row exists (server-side events can arrive before the first beacon). */
	public static function ensure( string $jid, array $start = array() ): void {
		global $wpdb;
		$t = self::journeys();
		if ( $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$t} WHERE jid = %s", $jid ) ) ) {
			return;
		}
		$utm = array(
			's' => substr( sanitize_key( $start['us'] ?? '' ), 0, 50 ),
			'm' => substr( sanitize_key( $start['um'] ?? '' ), 0, 50 ),
			'c' => substr( sanitize_text_field( $start['uc'] ?? '' ), 0, 50 ),
		);
		$ref = strtolower( (string) ( $start['ref'] ?? '' ) );
		$ref = preg_replace( '/[^a-z0-9.\-]/', '', $ref );
		$own = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		if ( $ref === $own || $ref === preg_replace( '/^www\./', '', $own ) || 'www.' . $ref === $own ) {
			$ref = '';
		}
		list( $source, $is_ad ) = self::classify_source( $ref, $utm, ! empty( $start['gc'] ), ! empty( $start['fb'] ) );
		$wpdb->query( $wpdb->prepare(
			"INSERT IGNORE INTO {$t} (jid, started_at, last_at, device, source, is_ad, landing, ref_host, utm, sid)
			VALUES (%s, %s, %s, %s, %s, %d, %s, %s, %s, %s)",
			$jid, self::now(), self::now(), ATS_WNS_Store::device(), $source, $is_ad,
			substr( self::path( (string) ( $start['lp'] ?? '' ) ), 0, 191 ), substr( $ref, 0, 64 ),
			substr( implode( '|', $utm ), 0, 160 ), ATS_WNS_Store::sid()
		) );
	}

	/** Path only (no query string, which can carry personal values). */
	public static function path( string $url ): string {
		$p = (string) wp_parse_url( $url, PHP_URL_PATH );
		return '' === $p ? '/' : substr( $p, 0, 191 );
	}

	/**
	 * Add one step. Returns false when the journey is full.
	 *
	 * @param array $s ev, kind, path, detail, value, layer.
	 */
	public static function add( string $jid, array $s ): bool {
		global $wpdb;
		$j   = self::journeys();
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT steps, sid FROM {$j} WHERE jid = %s", $jid ) );
		if ( ! $row || (int) $row->steps >= self::MAX_STEPS ) {
			return false;
		}
		$wpdb->insert( self::steps(), array(
			'jid'    => $jid,
			'at'     => $s['at'] ?? self::now(),
			'ev'     => substr( (string) $s['ev'], 0, 16 ),
			'kind'   => substr( (string) ( $s['kind'] ?? '' ), 0, 12 ),
			'path'   => substr( (string) ( $s['path'] ?? '' ), 0, 191 ),
			'detail' => ATS_WNS_Store::clean( (string) ( $s['detail'] ?? '' ) ),
			'value'  => isset( $s['value'] ) && is_numeric( $s['value'] ) ? round( (float) $s['value'], 2 ) : null,
			'layer'  => $s['layer'] ?? 'browser',
		) );
		$sid  = '' === (string) $row->sid ? ATS_WNS_Store::sid() : (string) $row->sid;
		$set  = 'steps = steps + 1, last_at = %s, sid = %s';
		$args = array( self::now(), $sid );
		if ( 'pv' === $s['ev'] ) {
			$set .= ', pages = pages + 1';
		}
		// Anything new re-opens the journey for classification.
		$set   .= ', classified_at = NULL';
		$args[] = $jid;
		$wpdb->query( $wpdb->prepare( "UPDATE {$j} SET {$set} WHERE jid = %s", $args ) );
		return true;
	}

	/** Plain type of a checkout or payment error message. */
	public static function error_type( string $msg ): string {
		$m = strtolower( $msg );
		$map = array(
			'terms'    => '/terms|conditions/',
			'session'  => '/session|nonce/',
			'postcode' => '/postcode|post code|zip/',
			'coupon'   => '/coupon|discount code|promo/',
			'stock'    => '/stock|available/',
			'shipping' => '/shipping|delivery method|deliver to/',
			'email'    => '/email/',
			'phone'    => '/phone/',
			'card'     => '/card|declined|insufficient|cvc|security code|expir|authenticat|3d|payment/',
			'required' => '/required|missing|please enter|is not valid|invalid/',
		);
		foreach ( $map as $k => $re ) {
			if ( preg_match( $re, $m ) ) {
				return $k;
			}
		}
		return 'other';
	}
}
