<?php
/**
 * Event table, visitor context (session hash, device, source) and inserts.
 */
defined( 'ABSPATH' ) || exit;

class ATS_WNS_Store {

	const DB_VERSION = 1;
	const KEEP_DAYS  = 90;

	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'ats_wns_events';
	}

	public static function maybe_install(): void {
		if ( (int) get_option( 'ats_wns_db_version' ) === self::DB_VERSION ) {
			return;
		}
		self::install();
	}

	public static function install(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$t = self::table();
		dbDelta( "CREATE TABLE {$t} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			created_at datetime NOT NULL,
			sid char(16) NOT NULL,
			device varchar(8) NOT NULL DEFAULT 'desktop',
			event varchar(24) NOT NULL,
			detail varchar(255) NOT NULL DEFAULT '',
			value decimal(10,2) DEFAULT NULL,
			source varchar(32) NOT NULL DEFAULT '',
			layer varchar(8) NOT NULL DEFAULT 'server',
			PRIMARY KEY  (id),
			KEY created_at (created_at),
			KEY sid (sid),
			KEY event (event)
		) {$wpdb->get_charset_collate()};" );
		update_option( 'ats_wns_db_version', self::DB_VERSION, false );
	}

	public static function purge(): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . self::table() . ' WHERE created_at < %s', gmdate( 'Y-m-d H:i:s', time() - self::KEEP_DAYS * DAY_IN_SECONDS ) ) );
	}

	/** Staff, bots and requests without a WooCommerce session are not tracked. */
	public static function should_track(): bool {
		if ( is_user_logged_in() && current_user_can( 'manage_woocommerce' ) ) {
			return false;
		}
		return ! self::is_bot( $_SERVER['HTTP_USER_AGENT'] ?? '' );
	}

	public static function is_bot( string $ua ): bool {
		return '' === $ua || (bool) preg_match( '/bot|crawl|spider|slurp|facebookexternalhit|meta-externalagent|headlesschrome|lighthouse|pagespeed|curl|wget|python|httpclient|preview/i', $ua );
	}

	/** 16-hex hash of the WooCommerce customer/session id, '' when there is none. */
	public static function sid(): string {
		if ( ! function_exists( 'WC' ) || ! WC()->session ) {
			return '';
		}
		$id = (string) WC()->session->get_customer_id();
		return '' === $id ? '' : self::hash( $id );
	}

	public static function hash( string $id ): string {
		return substr( hash_hmac( 'sha256', $id, wp_salt( 'auth' ) ), 0, 16 );
	}

	public static function device( ?string $ua = null ): string {
		$ua = $ua ?? ( $_SERVER['HTTP_USER_AGENT'] ?? '' );
		if ( preg_match( '/iPad|Tablet|Kindle|Silk|PlayBook|Android(?!.*Mobile)/i', $ua ) ) {
			return 'tablet';
		}
		return preg_match( '/Mobi|iPhone|iPod|Android|BlackBerry|Opera Mini|IEMobile/i', $ua ) ? 'phone' : 'desktop';
	}

	/** Traffic source from the sourcebuster cookie the site already sets, else ''. */
	public static function source(): string {
		$raw = isset( $_COOKIE['sbjs_current'] ) ? wp_unslash( $_COOKIE['sbjs_current'] ) : '';
		if ( '' === $raw ) {
			return '';
		}
		$f = array();
		foreach ( explode( '|||', $raw ) as $pair ) {
			$kv = explode( '=', $pair, 2 );
			if ( 2 === count( $kv ) ) {
				$f[ $kv[0] ] = strtolower( $kv[1] );
			}
		}
		$typ = $f['typ'] ?? '';
		$src = $f['src'] ?? '';
		$mdm = $f['mdm'] ?? '';
		if ( preg_match( '/chatgpt|openai|perplexity|copilot|gemini|claude/', $src ) ) {
			return 'ai';
		}
		if ( preg_match( '/facebook|instagram|^fb|^ig|meta/', $src ) ) {
			return 'facebook';
		}
		if ( 'email' === $mdm || preg_match( '/brevo|sendinblue|newsletter|mail/', $src ) ) {
			return 'email';
		}
		if ( false !== strpos( $src, 'google' ) ) {
			return ( 'utm' === $typ && preg_match( '/cpc|ppc|paid|shopping|pmax/', $mdm ) ) ? 'google-ads' : 'google';
		}
		if ( 'typein' === $typ ) {
			return 'direct';
		}
		return $typ ? 'other' : '';
	}

	/** Strip tags and anything personal-looking from free text. */
	public static function clean( string $text ): string {
		$text = wp_strip_all_tags( html_entity_decode( $text, ENT_QUOTES ) );
		$text = preg_replace( '/[^\s@]+@[^\s@]+\.[^\s@]+/', '[email]', $text );
		$text = preg_replace( '/\d[\d\s-]{5,}\d/', '[n]', $text );
		$text = trim( preg_replace( '/\s+/', ' ', $text ) );
		return function_exists( 'mb_substr' ) ? mb_substr( $text, 0, 255 ) : substr( $text, 0, 255 );
	}

	/**
	 * Insert one event. $dedupe > 0 skips the same sid+event+detail within that many seconds.
	 *
	 * @param array $row sid, device, event, detail, value, source, layer.
	 */
	public static function insert( array $row, int $dedupe = 0 ): void {
		global $wpdb;
		if ( empty( $row['sid'] ) || empty( $row['event'] ) ) {
			return;
		}
		$row = array(
			'created_at' => gmdate( 'Y-m-d H:i:s' ),
			'sid'        => substr( $row['sid'], 0, 16 ),
			'device'     => $row['device'] ?? self::device(),
			'event'      => substr( $row['event'], 0, 24 ),
			'detail'     => self::clean( (string) ( $row['detail'] ?? '' ) ),
			'value'      => isset( $row['value'] ) && '' !== $row['value'] ? round( (float) $row['value'], 2 ) : null,
			'source'     => substr( (string) ( $row['source'] ?? self::source() ), 0, 32 ),
			'layer'      => $row['layer'] ?? 'server',
		);
		if ( $dedupe > 0 ) {
			$key = 'ats_wns_d_' . md5( $row['sid'] . '|' . $row['event'] . '|' . $row['detail'] );
			if ( get_transient( $key ) ) {
				return;
			}
			set_transient( $key, 1, $dedupe );
		}
		$ok = $wpdb->insert( self::table(), $row );
		if ( false === $ok && false !== stripos( (string) $wpdb->last_error, "doesn't exist" ) ) {
			self::install();
			$wpdb->insert( self::table(), $row );
		}
	}
}
