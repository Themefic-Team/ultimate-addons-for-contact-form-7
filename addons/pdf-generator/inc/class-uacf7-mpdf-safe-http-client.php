<?php
/**
 * Safe HTTP client for mPDF (SSRF protection for the PDF Generator addon).
 *
 * @package Ultimate_Addons_CF7
 * @subpackage PDF_Generator
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Ensure the mPDF third-party autoloader is loaded for the interfaces.
if ( ! interface_exists( 'Mpdf\Http\ClientInterface' ) && defined( 'UACF7_PATH' ) && file_exists( UACF7_PATH . 'third-party/vendor/autoload.php' ) ) {
	require_once UACF7_PATH . 'third-party/vendor/autoload.php';
}

use Mpdf\Http\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Mpdf\PsrHttpMessageShim\Response;

/**
 * Safe HTTP Client for mPDF to prevent Server-Side Request Forgery (SSRF).
 *
 * Intercepts all outgoing mPDF requests to ensure that:
 * 1. Local WordPress media/assets are read directly from the filesystem (avoiding network loopback/timeouts).
 * 2. Requests to private networks, loopback (localhost), and cloud metadata (169.254.169.254) are strictly blocked.
 * 3. Safe external resources are fetched with DNS pinning: the host is resolved once, every resolved
 *    address is validated, and the connection is made to that validated address only (CURLOPT_RESOLVE).
 *    Redirects are followed manually and every hop is resolved, validated and pinned again.
 *    This closes DNS-rebinding (time-of-check / time-of-use) bypasses.
 */
class UACF7_Mpdf_Safe_Http_Client implements ClientInterface {

	/**
	 * Ports allowed for remote fetches (same as earlier versions and wp_http_validate_url()).
	 */
	const ALLOWED_PORTS = array( 80, 443, 8080 );

	/**
	 * Maximum number of redirects to follow (same as earlier versions).
	 */
	const MAX_REDIRECTS = 2;

	/**
	 * Request timeout in seconds (same as earlier versions).
	 */
	const TIMEOUT = 5;

	/**
	 * Address ranges that must never be fetched, in addition to PHP's
	 * FILTER_FLAG_NO_PRIV_RANGE / FILTER_FLAG_NO_RES_RANGE (whose coverage differs between PHP versions).
	 */
	const BLOCKED_CIDRS = array(
		// IPv4.
		'0.0.0.0/8',          // "This" network.
		'10.0.0.0/8',         // Private.
		'100.64.0.0/10',      // Carrier-grade NAT (also used by some cloud metadata services).
		'127.0.0.0/8',        // Loopback.
		'169.254.0.0/16',     // Link-local / cloud metadata.
		'172.16.0.0/12',      // Private.
		'192.0.0.0/24',       // IETF protocol assignments.
		'192.0.2.0/24',       // Documentation.
		'192.168.0.0/16',     // Private.
		'198.18.0.0/15',      // Benchmarking.
		'198.51.100.0/24',    // Documentation.
		'203.0.113.0/24',     // Documentation.
		'224.0.0.0/4',        // Multicast.
		'240.0.0.0/4',        // Reserved and broadcast.
		// IPv6.
		'::/128',             // Unspecified.
		'::1/128',            // Loopback.
		'100::/64',           // Discard.
		'2001:db8::/32',      // Documentation.
		'fc00::/7',           // Unique local.
		'fe80::/10',          // Link-local.
		'fec0::/10',          // Site-local (deprecated).
		'ff00::/8',           // Multicast.
	);

	/**
	 * Intercept and handle mPDF remote content requests safely.
	 *
	 * @param RequestInterface $request The request mPDF wants to send.
	 * @return Response
	 */
	public function sendRequest( RequestInterface $request ) {
		if ( null === $request->getUri() ) {
			return new Response( 400 );
		}

		$url = (string) $request->getUri();

		// 1. Resolve local WordPress files directly from disk.
		$local_path = self::url_to_local_path( $url );
		if ( $local_path && self::is_readable_file( $local_path ) ) {
			$mime = self::get_mime_type( $local_path );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents, WordPress.PHP.NoSilencedErrors.Discouraged -- Reads a local file inside the WordPress install, never a URL.
			$data = @file_get_contents( $local_path );
			if ( false !== $data ) {
				return new Response( 200, array( 'Content-Type' => array( $mime ) ), $data );
			}
		}

		// 2. Anti-SSRF check: strictly block private, loopback, and cloud metadata targets.
		if ( ! self::is_safe_url( $url ) ) {
			return new Response( 400 );
		}

		// 3. Fetch safe remote content, pinned to the validated IP address.
		return self::safe_remote_fetch( $url );
	}

	/**
	 * Resolve a URL or path to an existing readable local filesystem path on the WordPress install.
	 *
	 * @param string $url URL or filesystem path.
	 * @return string|false
	 */
	public static function url_to_local_path( $url ) {
		if ( empty( $url ) || ! is_string( $url ) ) {
			return false;
		}

		// Strip query strings and hash anchors for the filesystem check.
		$clean_url = preg_replace( '/[?#].*$/', '', $url );

		// Check if it is already an existing readable filesystem path.
		if ( self::is_readable_file( $clean_url ) ) {
			return self::normalize_path( $clean_url );
		}

		// Handle the file:// scheme.
		if ( stripos( $clean_url, 'file://' ) === 0 ) {
			$local_file = substr( $clean_url, 7 );
			if ( strtoupper( substr( PHP_OS, 0, 3 ) ) === 'WIN' ) {
				$local_file = ltrim( $local_file, '/' );
			}
			if ( self::is_readable_file( $local_file ) ) {
				return self::normalize_path( $local_file );
			}
		}

		// Remove the protocol for URL matching.
		$target_url = preg_replace( '#^https?:#i', '', $clean_url );

		// 1. Match the WordPress uploads directory.
		if ( function_exists( 'wp_upload_dir' ) ) {
			$upload_dir = wp_upload_dir();
			if ( ! empty( $upload_dir['baseurl'] ) && ! empty( $upload_dir['basedir'] ) ) {
				$upload_url = preg_replace( '#^https?:#i', '', $upload_dir['baseurl'] );
				if ( strpos( $target_url, $upload_url ) === 0 ) {
					$rel  = substr( $target_url, strlen( $upload_url ) );
					$path = $upload_dir['basedir'] . $rel;
					if ( self::is_readable_file( $path ) ) {
						return self::normalize_path( $path );
					}
				}
			}
		}

		// 2. Match content_url() / WP_CONTENT_DIR.
		if ( function_exists( 'content_url' ) && defined( 'WP_CONTENT_DIR' ) ) {
			$c_url = preg_replace( '#^https?:#i', '', content_url() );
			if ( strpos( $target_url, $c_url ) === 0 ) {
				$rel  = substr( $target_url, strlen( $c_url ) );
				$path = WP_CONTENT_DIR . $rel;
				if ( self::is_readable_file( $path ) ) {
					return self::normalize_path( $path );
				}
			}
		}

		// 3. Match relative or root-relative wp-content paths: /wp-content/... or wp-content/...
		if ( defined( 'WP_CONTENT_DIR' ) && preg_match( '#^/?wp-content/(.+)$#i', $clean_url, $matches ) ) {
			$path = WP_CONTENT_DIR . '/' . $matches[1];
			if ( self::is_readable_file( $path ) ) {
				return self::normalize_path( $path );
			}
		}

		// 4. Match site_url() / ABSPATH.
		if ( function_exists( 'site_url' ) && defined( 'ABSPATH' ) ) {
			$s_url = preg_replace( '#^https?:#i', '', site_url() );
			if ( strpos( $target_url, $s_url ) === 0 ) {
				$rel  = substr( $target_url, strlen( $s_url ) );
				$path = ABSPATH . ltrim( $rel, '/' );
				if ( self::is_readable_file( $path ) ) {
					return self::normalize_path( $path );
				}
			}
		}

		return false;
	}

	/**
	 * Verify that a remote URL is safe to fetch and not targeting private, loopback, or metadata addresses.
	 *
	 * Public signature unchanged. Note: a "true" result alone does not make a later fetch safe
	 * (DNS can change between check and connect). Actual fetching must go through safe_remote_fetch(),
	 * which pins the connection to the validated address.
	 *
	 * @param string $url URL to check.
	 * @return bool
	 */
	public static function is_safe_url( $url ) {
		return false !== self::resolve_safe_target( $url );
	}

	/**
	 * Validate a URL and resolve its host once.
	 *
	 * @param string $url URL to validate.
	 * @return array|false { scheme: string, host: string, port: int, ips: string[] }, or false when unsafe.
	 */
	private static function resolve_safe_target( $url ) {
		if ( ! is_string( $url ) || empty( $url ) ) {
			return false;
		}

		// Reject carriage returns, line feeds, tabs, or null bytes.
		if ( preg_match( '/[\r\n\t\0]/', $url ) ) {
			return false;
		}

		// WordPress built-in validation.
		if ( function_exists( 'wp_http_validate_url' ) && ! wp_http_validate_url( $url ) ) {
			return false;
		}

		$parsed = wp_parse_url( $url );
		if ( empty( $parsed['scheme'] ) || empty( $parsed['host'] ) ) {
			return false;
		}

		$scheme = strtolower( $parsed['scheme'] );
		if ( ! in_array( $scheme, array( 'http', 'https' ), true ) ) {
			return false;
		}

		// Disallow user:pass credentials in the URL.
		if ( isset( $parsed['user'] ) || isset( $parsed['pass'] ) ) {
			return false;
		}

		// Disallow non-standard ports (only 80, 443, 8080 allowed).
		if ( isset( $parsed['port'] ) && ! in_array( (int) $parsed['port'], self::ALLOWED_PORTS, true ) ) {
			return false;
		}

		if ( isset( $parsed['port'] ) ) {
			$port = (int) $parsed['port'];
		} else {
			$port = ( 'https' === $scheme ) ? 443 : 80;
		}

		$host = strtolower( trim( $parsed['host'] ) );

		// IP literals in brackets (IPv6) are not supported, same as wp_http_validate_url().
		if ( '' === $host || false !== strpos( $host, '[' ) ) {
			return false;
		}

		// Disallow localhost / known special local hostnames.
		if ( in_array( $host, array( 'localhost', '127.0.0.1', '::1', '0.0.0.0' ), true ) ) {
			return false;
		}

		// Block dangerous domain suffixes.
		$blocked_suffixes = array( '.localhost', '.local', '.internal', '.corp', '.home', '.lan' );
		foreach ( $blocked_suffixes as $suffix ) {
			$len = strlen( $suffix );
			if ( substr( $host, -$len ) === $suffix ) {
				return false;
			}
		}

		// Block cloud metadata hostnames.
		if ( strpos( $host, '169.254' ) !== false || strpos( $host, 'metadata.google' ) !== false || strpos( $host, 'metadata.azure' ) !== false ) {
			return false;
		}

		// Resolve the host to IP addresses (once).
		if ( filter_var( $host, FILTER_VALIDATE_IP ) ) {
			$ip_list = array( $host );
		} else {
			$ip_list = self::resolve_host( $host );
		}

		if ( empty( $ip_list ) ) {
			return false;
		}

		// Every resolved address must be public; one bad address rejects the whole host.
		foreach ( $ip_list as $ip ) {
			if ( ! self::is_public_ip( $ip ) ) {
				return false;
			}
		}

		return array(
			'scheme' => $scheme,
			'host'   => $host,
			'port'   => $port,
			'ips'    => $ip_list,
		);
	}

	/**
	 * Resolve a hostname to all of its IPv4/IPv6 addresses.
	 * IPv4 addresses are returned first (they are tried first when connecting).
	 *
	 * @param string $host Hostname.
	 * @return string[]
	 */
	private static function resolve_host( $host ) {
		$ipv4 = array();
		$ipv6 = array();

		// System resolver (honours the hosts file, same as the HTTP layer would use).
		if ( function_exists( 'gethostbynamel' ) ) {
			$records = gethostbynamel( $host );
			if ( is_array( $records ) ) {
				$ipv4 = $records;
			}
		}

		// DNS A + AAAA records.
		if ( function_exists( 'dns_get_record' ) ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- dns_get_record() emits a warning when the lookup fails; failure is handled below.
			$records = @dns_get_record( $host, DNS_A + DNS_AAAA );
			if ( ! empty( $records ) && is_array( $records ) ) {
				foreach ( $records as $rec ) {
					if ( ! empty( $rec['ip'] ) ) {
						$ipv4[] = $rec['ip'];
					}
					if ( ! empty( $rec['ipv6'] ) ) {
						$ipv6[] = $rec['ipv6'];
					}
				}
			}
		}

		$all = array_filter(
			array_merge( $ipv4, $ipv6 ),
			function ( $ip ) {
				return (bool) filter_var( $ip, FILTER_VALIDATE_IP );
			}
		);

		return array_values( array_unique( $all ) );
	}

	/**
	 * Is this IP address a public, routable unicast address?
	 *
	 * @param string $ip IP address.
	 * @return bool
	 */
	private static function is_public_ip( $ip ) {
		if ( ! is_string( $ip ) || ! filter_var( $ip, FILTER_VALIDATE_IP ) ) {
			return false;
		}

		$packed = inet_pton( $ip );
		if ( false === $packed ) {
			return false;
		}

		// IPv6 addresses that embed an IPv4 address: check the embedded IPv4 address instead.
		if ( 16 === strlen( $packed ) ) {
			$prefix    = substr( $packed, 0, 12 );
			$last_four = substr( $packed, 12 );

			$is_mapped     = str_repeat( "\0", 10 ) . "\xff\xff" === $prefix;            // ::ffff:a.b.c.d (IPv4-mapped).
			$is_nat64      = "\x00\x64\xff\x9b" . str_repeat( "\0", 8 ) === $prefix;      // 64:ff9b::a.b.c.d (NAT64).
			$is_compatible = str_repeat( "\0", 12 ) === $prefix && "\0\0\0\0" !== $last_four && "\0\0\0\1" !== $last_four; // ::a.b.c.d (IPv4-compatible).

			if ( $is_mapped || $is_nat64 || $is_compatible ) {
				$embedded = inet_ntop( $last_four );
				return false !== $embedded && self::is_public_ip( $embedded );
			}
		}

		// Reject private and reserved IP ranges (PHP built-in lists).
		if ( ! filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) ) {
			return false;
		}

		// Explicit list (covers ranges that older PHP versions do not flag).
		foreach ( self::BLOCKED_CIDRS as $cidr ) {
			if ( self::ip_in_cidr( $packed, $cidr ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Check whether a packed (inet_pton) address belongs to a CIDR range.
	 *
	 * @param string $packed Packed IP address.
	 * @param string $cidr   CIDR range, e.g. 10.0.0.0/8.
	 * @return bool
	 */
	private static function ip_in_cidr( $packed, $cidr ) {
		list( $net, $bits ) = explode( '/', $cidr );
		$net_packed         = inet_pton( $net );

		if ( false === $net_packed || strlen( $net_packed ) !== strlen( $packed ) ) {
			return false;
		}

		$bits  = (int) $bits;
		$bytes = intdiv( $bits, 8 );
		$rem   = $bits % 8;

		if ( $bytes > 0 && substr( $packed, 0, $bytes ) !== substr( $net_packed, 0, $bytes ) ) {
			return false;
		}

		if ( $rem > 0 ) {
			$mask = ( 0xff << ( 8 - $rem ) ) & 0xff;
			if ( ( ord( $packed[ $bytes ] ) & $mask ) !== ( ord( $net_packed[ $bytes ] ) & $mask ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Fetch a remote URL safely.
	 *
	 * For every hop (the original URL and each redirect):
	 *  - the host is resolved once and every address is validated,
	 *  - the connection is pinned to a validated address (no second DNS lookup by cURL),
	 *  - redirects are NOT followed by cURL; they are followed here and re-validated.
	 *
	 * @param string $url URL to fetch.
	 * @return Response
	 */
	private static function safe_remote_fetch( $url ) {
		// Pinning requires cURL with CURLOPT_RESOLVE. Without it a safe fetch is not possible.
		if ( ! function_exists( 'curl_init' ) || ! defined( 'CURLOPT_RESOLVE' ) ) {
			return new Response( 400 );
		}

		$current = $url;

		for ( $hop = 0; $hop <= self::MAX_REDIRECTS; $hop++ ) {
			$target = self::resolve_safe_target( $current );
			if ( false === $target ) {
				return new Response( 400 );
			}

			$result = self::pinned_request( $current, $target );
			if ( false === $result ) {
				return new Response( 400 );
			}

			$code = (int) $result['code'];

			// Redirect: validate and pin the next hop on the next loop iteration.
			if ( in_array( $code, array( 301, 302, 303, 307, 308 ), true ) ) {
				$location = isset( $result['headers']['location'] ) ? (string) end( $result['headers']['location'] ) : '';
				if ( '' === trim( $location ) ) {
					return new Response( $code );
				}
				$current = self::make_absolute_url( trim( $location ), $current );
				continue;
			}

			if ( $code < 200 || $code >= 300 ) {
				return new Response( $code > 0 ? $code : 400 );
			}

			return new Response( 200, $result['headers'], $result['body'] );
		}

		// Too many redirects.
		return new Response( 400 );
	}

	// phpcs:disable WordPress.WP.AlternativeFunctions -- The WordPress HTTP API cannot pin a connection to a pre-validated IP address (CURLOPT_RESOLVE), which is required to prevent DNS rebinding.

	/**
	 * Perform one HTTP GET with the connection pinned to a validated IP address.
	 * Tries each validated address in turn (IPv4 first) only when the connection itself fails.
	 *
	 * @param string $url    URL to fetch.
	 * @param array  $target Result of resolve_safe_target().
	 * @return array|false { code: int, headers: array, body: string }
	 */
	private static function pinned_request( $url, array $target ) {
		$user_agent = 'WordPress';
		if ( function_exists( 'get_bloginfo' ) ) {
			$user_agent = 'WordPress/' . get_bloginfo( 'version' ) . '; ' . get_bloginfo( 'url' );
		}
		if ( function_exists( 'apply_filters' ) ) {
			// Core WordPress filter, applied the same way as the WordPress HTTP API does.
			$user_agent = apply_filters( 'http_headers_useragent', $user_agent, $url ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		}

		// Use the CA bundle shipped with WordPress, as wp_safe_remote_get() did.
		$ca_bundle = ( defined( 'ABSPATH' ) && defined( 'WPINC' ) ) ? ABSPATH . WPINC . '/certificates/ca-bundle.crt' : '';

		foreach ( $target['ips'] as $ip ) {
			$address = ( false !== strpos( $ip, ':' ) ) ? '[' . $ip . ']' : $ip;
			$headers = array();

			$ch = curl_init();
			if ( false === $ch ) {
				return false;
			}

			$options = array(
				CURLOPT_URL            => $url,
				CURLOPT_RESOLVE        => array( $target['host'] . ':' . $target['port'] . ':' . $address ),
				CURLOPT_FOLLOWLOCATION => false,
				CURLOPT_RETURNTRANSFER => true,
				CURLOPT_HEADER         => false,
				CURLOPT_CONNECTTIMEOUT => self::TIMEOUT,
				CURLOPT_TIMEOUT        => self::TIMEOUT,
				CURLOPT_SSL_VERIFYPEER => true,
				CURLOPT_SSL_VERIFYHOST => 2,
				CURLOPT_PROXY          => '',
				CURLOPT_NOPROXY        => '*',
				CURLOPT_ENCODING       => '',
				CURLOPT_USERAGENT      => $user_agent,
				CURLOPT_HTTPHEADER     => array( 'Accept: image/*, text/css, */*' ),
				CURLOPT_HEADERFUNCTION => function ( $handle, $line ) use ( &$headers ) {
					$length = strlen( $line );
					$line   = trim( $line );

					// A new status line starts a new header block.
					if ( 0 === stripos( $line, 'HTTP/' ) ) {
						$headers = array();
						return $length;
					}

					$pos = strpos( $line, ':' );
					if ( false !== $pos ) {
						$name  = strtolower( trim( substr( $line, 0, $pos ) ) );
						$value = trim( substr( $line, $pos + 1 ) );
						if ( '' !== $name ) {
							$headers[ $name ][] = $value;
						}
					}

					return $length;
				},
			);

			if ( defined( 'CURLOPT_PROTOCOLS' ) && defined( 'CURLPROTO_HTTP' ) && defined( 'CURLPROTO_HTTPS' ) ) {
				$options[ CURLOPT_PROTOCOLS ] = CURLPROTO_HTTP | CURLPROTO_HTTPS;
			}

			if ( $ca_bundle && self::is_readable_file( $ca_bundle ) ) {
				$options[ CURLOPT_CAINFO ] = $ca_bundle;
			}

			if ( ! curl_setopt_array( $ch, $options ) ) {
				self::close_curl( $ch );
				return false;
			}

			$body       = curl_exec( $ch );
			$errno      = curl_errno( $ch );
			$code       = (int) curl_getinfo( $ch, CURLINFO_HTTP_CODE );
			$primary_ip = (string) curl_getinfo( $ch, CURLINFO_PRIMARY_IP );
			self::close_curl( $ch );

			if ( 0 !== $errno ) {
				// Only a failed connection (CURLE_COULDNT_CONNECT) moves on to the next validated address.
				if ( 7 === $errno ) {
					continue;
				}
				return false;
			}

			// Defense in depth: the address actually connected to must be the pinned one.
			if ( '' !== $primary_ip && ! self::same_ip( $primary_ip, $ip ) ) {
				return false;
			}

			return array(
				'code'    => $code,
				'headers' => $headers,
				'body'    => is_string( $body ) ? $body : '',
			);
		}

		return false;
	}

	/**
	 * Close a cURL handle without triggering deprecation notices on PHP 8+.
	 *
	 * @param resource|\CurlHandle $ch cURL handle.
	 * @return void
	 */
	private static function close_curl( $ch ) {
		if ( PHP_VERSION_ID < 80000 ) {
			curl_close( $ch );
		}
	}

	// phpcs:enable WordPress.WP.AlternativeFunctions

	/**
	 * Compare two IP addresses regardless of textual notation.
	 *
	 * @param string $a First IP address.
	 * @param string $b Second IP address.
	 * @return bool
	 */
	private static function same_ip( $a, $b ) {
		$a = trim( $a, '[]' );
		$b = trim( $b, '[]' );

		if ( ! filter_var( $a, FILTER_VALIDATE_IP ) || ! filter_var( $b, FILTER_VALIDATE_IP ) ) {
			return false;
		}

		return inet_pton( $a ) === inet_pton( $b );
	}

	/**
	 * Resolve a (possibly relative) redirect Location against the current URL.
	 *
	 * @param string $location Location header value.
	 * @param string $base     URL of the response that redirected.
	 * @return string
	 */
	private static function make_absolute_url( $location, $base ) {
		if ( class_exists( 'WP_Http' ) && method_exists( 'WP_Http', 'make_absolute_url' ) ) {
			return WP_Http::make_absolute_url( $location, $base );
		}
		return $location;
	}

	/**
	 * Does this path point to an existing, readable file?
	 *
	 * @param string $path Filesystem path.
	 * @return bool
	 */
	private static function is_readable_file( $path ) {
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- file_exists()/is_readable() emit warnings for paths outside open_basedir; those simply mean "not readable".
		return @file_exists( $path ) && @is_readable( $path );
	}

	/**
	 * Detect MIME type for local files.
	 *
	 * @param string $path Filesystem path.
	 * @return string
	 */
	private static function get_mime_type( $path ) {
		if ( function_exists( 'wp_check_filetype' ) ) {
			$ft = wp_check_filetype( $path );
			if ( ! empty( $ft['type'] ) ) {
				return $ft['type'];
			}
		}
		$ext   = strtolower( pathinfo( $path, PATHINFO_EXTENSION ) );
		$mimes = array(
			'png'  => 'image/png',
			'jpg'  => 'image/jpeg',
			'jpeg' => 'image/jpeg',
			'gif'  => 'image/gif',
			'webp' => 'image/webp',
			'svg'  => 'image/svg+xml',
			'css'  => 'text/css',
		);
		return isset( $mimes[ $ext ] ) ? $mimes[ $ext ] : 'application/octet-stream';
	}

	/**
	 * Normalize filesystem path.
	 *
	 * @param string $path Filesystem path.
	 * @return string
	 */
	private static function normalize_path( $path ) {
		if ( function_exists( 'wp_normalize_path' ) ) {
			return wp_normalize_path( $path );
		}
		$path = str_replace( '\\', '/', $path );
		return preg_replace( '|(?<=.)/+|', '/', $path );
	}
}
