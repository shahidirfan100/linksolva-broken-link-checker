<?php
/**
 * Focused regression checks for request-target validation.
 *
 * Run with: php tests/ssrf-guard.php
 */

define( 'ABSPATH', __DIR__ . '/' );

function absint( $value ) {
	return abs( (int) $value );
}

function home_url( $path = '' ) {
	$base = isset( $GLOBALS['sblc_home_url'] ) ? $GLOBALS['sblc_home_url'] : 'https://linksolva.test';
	return $base . $path;
}

function wp_parse_url( $url, $component = -1 ) {
	return parse_url( $url, $component );
}

function wp_http_validate_url( $url ) {
	return true;
}

require_once dirname( __DIR__ ) . '/includes/class-ssrf-guard.php';

use LinkSolva\BrokenLinkChecker\Ssrf_Guard;

$cases = array(
	'loopback IPv4'              => array( 'http://127.0.0.1/', false, 'blocked_address' ),
	'private IPv4'                => array( 'http://10.2.3.4/', false, 'blocked_address' ),
	'link-local metadata IPv4'    => array( 'http://169.254.169.254/', false, 'blocked_address' ),
	'loopback IPv6'               => array( 'http://[::1]/', false, 'blocked_address' ),
	'private IPv6'                => array( 'http://[fd00::1]/', false, 'blocked_address' ),
	'link-local IPv6'             => array( 'http://[fe80::1]/', false, 'blocked_address' ),
	'multicast IPv6'              => array( 'http://[ff02::1]/', false, 'blocked_address' ),
	'IPv4-mapped loopback IPv6'   => array( 'http://[::ffff:127.0.0.1]/', false, 'blocked_address' ),
	'localhost hostname'          => array( 'http://localhost/', false, 'blocked_host' ),
	'internal hostname'           => array( 'http://db.internal/', false, 'blocked_host' ),
	'embedded credentials'        => array( 'https://user:pass@example.com/', false, 'invalid_scheme' ),
	'non-http scheme'             => array( 'ftp://example.com/file', false, 'invalid_scheme' ),
	'nonstandard external port'   => array( 'https://example.com:8080/', false, 'blocked_port' ),
	'public IPv4 literal'         => array( 'https://8.8.8.8/', true, '' ),
	'IPv4-compatible loopback IPv6' => array( 'http://[::7f00:1]/', false, 'blocked_address' ),
	'IPv4-compatible private IPv6' => array( 'http://[::a00:1]/', false, 'blocked_address' ),
	'NAT64 metadata IPv4'         => array( 'http://[64:ff9b::a9fe:a9fe]/', false, 'blocked_address' ),
	'6to4 loopback IPv4'          => array( 'http://[2002:7f00:1::]/', false, 'blocked_address' ),
	'Teredo prefix'               => array( 'http://[2001::1]/', false, 'blocked_address' ),
	'local-use NAT64 prefix'      => array( 'http://[64:ff9b:1::1]/', false, 'blocked_address' ),
	'public IPv4 over NAT64'      => array( 'http://[64:ff9b::808:808]/', true, '' ),
	'public IPv4 over 6to4'       => array( 'http://[2002:808:808::]/', true, '' ),
	'decimal host form'           => array( 'http://2130706433/', false, 'blocked_address' ),
	'hexadecimal host form'       => array( 'http://0x7f000001/', false, 'blocked_address' ),
	'octal host form'             => array( 'http://0177.0.0.1/', false, 'blocked_address' ),
	'short-form host'             => array( 'http://127.1/', false, 'blocked_address' ),
	'public IPv6 literal'         => array( 'https://[2001:4860:4860::8888]/', true, '' ),
);

$bypass_cases = array(
	'unspecified address'             => 'http://0.0.0.0/',
	'compressed IPv4-mapped IPv6'     => 'http://[0:0:0:0:0:ffff:7f00:1]/',
	'trailing-dot localhost'          => 'http://localhost./',
	'uppercase localhost'             => 'http://LOCALHOST/',
	'reserved local hostname'         => 'http://printer.local/',
	'cloud metadata hostname'         => 'http://metadata.google.internal/',
	'trailing-dot loopback'           => 'http://127.0.0.1./',
	'IPv6 zone identifier'            => 'http://[fe80::1%25eth0]/',
	'resolver-based loopback name'    => 'http://127.0.0.1.nip.io/',
	'alternate service port'          => 'https://example.com:6379/',
);

foreach ( $cases as $label => $case ) {
	$result = Ssrf_Guard::validate( $case[0] );
	if ( $case[1] !== $result['safe'] || $case[2] !== $result['code'] ) {
		fwrite( STDERR, sprintf( "%s: expected safe=%s code=%s, got safe=%s code=%s\n", $label, $case[1] ? 'true' : 'false', $case[2], ! empty( $result['safe'] ) ? 'true' : 'false', $result['code'] ) );
		exit( 1 );
	}
}

foreach ( $bypass_cases as $label => $url ) {
	$result = Ssrf_Guard::validate( $url );
	if ( ! empty( $result['safe'] ) ) {
		fwrite( STDERR, sprintf( "%s: bypass payload was accepted (%s)\n", $label, $url ) );
		exit( 1 );
	}
}

// Confirm the private-address exception is limited to the configured site authority.
$GLOBALS['sblc_home_url'] = 'https://127.0.0.1';
$site_target              = Ssrf_Guard::validate( 'https://127.0.0.1/' );
if ( empty( $site_target['safe'] ) || '' !== $site_target['code'] ) {
	fwrite( STDERR, "Configured site address should remain available for local checks.\n" );
	exit( 1 );
}
$other_site_port = Ssrf_Guard::validate( 'https://127.0.0.1:8080/' );
if ( ! empty( $other_site_port['safe'] ) || 'blocked_port' !== $other_site_port['code'] ) {
	fwrite( STDERR, "An alternate port on the configured site host must be blocked.\n" );
	exit( 1 );
}
$explicit_default_port = Ssrf_Guard::validate( 'https://127.0.0.1:443/' );
if ( empty( $explicit_default_port['safe'] ) || '' !== $explicit_default_port['code'] ) {
	fwrite( STDERR, "An explicit default port should match the configured site authority.\n" );
	exit( 1 );
}
$other_scheme = Ssrf_Guard::validate( 'http://127.0.0.1/' );
if ( ! empty( $other_scheme['safe'] ) || 'blocked_address' !== $other_scheme['code'] ) {
	fwrite( STDERR, "A different scheme must not inherit the configured site's private-address exception.\n" );
	exit( 1 );
}
$GLOBALS['sblc_home_url'] = 'https://127.0.0.1:8443';
$configured_site_port    = Ssrf_Guard::validate( 'https://127.0.0.1:8443/' );
if ( empty( $configured_site_port['safe'] ) || '' !== $configured_site_port['code'] ) {
	fwrite( STDERR, "The configured site authority should remain available for local checks.\n" );
	exit( 1 );
}
$other_configured_port = Ssrf_Guard::validate( 'https://127.0.0.1:8444/' );
if ( ! empty( $other_configured_port['safe'] ) || 'blocked_port' !== $other_configured_port['code'] ) {
	fwrite( STDERR, "Only the configured site port may bypass the nonstandard-port block.\n" );
	exit( 1 );
}

echo sprintf( "SSRF guard regression checks passed (%d cases).\n", count( $cases ) + count( $bypass_cases ) + 6 );
