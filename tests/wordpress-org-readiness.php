<?php
/**
 * Verify the release matches the WordPress.org directory contract.
 *
 * Run with: php tests/wordpress-org-readiness.php
 */

$slug = 'linksolva-broken-link-checker';
$fail = static function ( $message ) {
	fwrite( STDERR, $message . "\n" );
	exit( 1 );
};

$plugin = str_replace( array( "\r\n", "\r" ), "\n", file_get_contents( dirname( __DIR__ ) . '/' . $slug . '.php' ) );
$readme = str_replace( array( "\r\n", "\r" ), "\n", file_get_contents( dirname( __DIR__ ) . '/readme.txt' ) );
$lines  = explode( "\n", $readme );

$header = array();
$index  = 0;
while ( isset( $lines[ $index ] ) && ! preg_match( '/^===\s+.+\s+===$/', $lines[ $index ] ) ) {
	++$index;
}
++$index;
while ( isset( $lines[ $index ] ) && preg_match( '/^([A-Za-z ]+):\s*(.+)$/', $lines[ $index ], $match ) ) {
	$header[ $match[1] ] = trim( $match[2] );
	++$index;
}
while ( isset( $lines[ $index ] ) && '' === trim( $lines[ $index ] ) ) {
	++$index;
}
foreach ( array( 'Contributors', 'Tags', 'Requires at least', 'Tested up to', 'Requires PHP', 'Stable tag', 'License' ) as $field ) {
	if ( empty( $header[ $field ] ) ) {
		$fail( 'readme.txt is missing the ' . $field . ' header.' );
	}
}
$short = isset( $lines[ $index ] ) ? trim( $lines[ $index ] ) : '';
if ( '' === $short ) {
	$fail( 'readme.txt is missing a short description.' );
}
if ( strlen( $short ) > 150 ) {
	$fail( 'The short description is longer than 150 characters (' . strlen( $short ) . ').' );
}
if ( preg_match( '/<[a-z]/i', $short ) ) {
	$fail( 'The short description contains HTML.' );
}
$tags = array_filter( array_map( 'trim', explode( ',', $header['Tags'] ) ) );
if ( count( $tags ) > 5 ) {
	$fail( 'WordPress.org allows at most five tags.' );
}
foreach ( array( 'Requires at least', 'Tested up to', 'Requires PHP' ) as $field ) {
	if ( ! preg_match( '/^\d+\.\d+$/', $header[ $field ] ) ) {
		$fail( $field . ' must be a major.minor version.' );
	}
}

if ( ! preg_match( '/^ \* Version:\s+(\S+)$/m', $plugin, $version ) ) {
	$fail( 'The plugin header is missing Version.' );
}
if ( ! preg_match( '/^ \* Text Domain:\s+(\S+)$/m', $plugin, $domain ) || $slug !== $domain[1] ) {
	$fail( 'The plugin Text Domain must match the directory slug ' . $slug . '.' );
}
if ( ! preg_match( '/^ \* Domain Path:\s+(\S+)$/m', $plugin, $path ) || '/languages' !== $path[1] ) {
	$fail( 'The plugin Domain Path must be /languages.' );
}
if ( ! file_exists( dirname( __DIR__ ) . '/languages/' . $slug . '.pot' ) ) {
	$fail( 'The translation template is missing from languages/.' );
}
if ( ! preg_match( '/^define\( \'LINKSOLVA_BLC_VERSION\', \'([^\']+)\' \);/m', $plugin, $constant ) || $version[1] !== $constant[1] ) {
	$fail( 'The version constant must match the plugin header.' );
}
if ( 'trunk' === $header['Stable tag'] || $version[1] !== $header['Stable tag'] ) {
	$fail( 'Stable tag must be the release version, not trunk.' );
}

$changelog = substr( $readme, strpos( $readme, '== Changelog ==' ) );
$changelog = substr( $changelog, 0, strpos( $changelog, "\n== ", 3 ) ?: strlen( $changelog ) );
preg_match_all( '/^= ([\d.]+) =$/m', $changelog, $releases );
$releases = $releases[1];
if ( empty( $releases ) || $version[1] !== $releases[0] ) {
	$fail( 'The changelog must start with the release ' . $version[1] . '.' );
}
$seen = array();
$previous = '';
foreach ( $releases as $release ) {
	if ( isset( $seen[ $release ] ) ) {
		$fail( 'The changelog lists ' . $release . ' more than once.' );
	}
	$seen[ $release ] = true;
	if ( '' !== $previous && version_compare( $release, $previous, '>=' ) ) {
		$fail( 'Changelog entries must be newest first: ' . $release . ' follows ' . $previous . '.' );
	}
	$previous = $release;
}
$notice_at = strpos( $readme, '== Upgrade Notice ==' );
if ( false !== $notice_at ) {
	preg_match_all( '/^= ([\d.]+) =$/m', substr( $readme, $notice_at ), $notices );
	if ( ! empty( $notices[1] ) && $version[1] !== $notices[1][0] ) {
		$fail( 'The first upgrade notice must describe ' . $version[1] . '.' );
	}
}

$screenshots = 0;
if ( preg_match( '/== Screenshots ==(.*?)(?:\n== |$)/s', $readme, $section ) ) {
	preg_match_all( '/^(\d+)\.\s+/m', $section[1], $numbers );
	$screenshots = count( $numbers[1] );
	foreach ( $numbers[1] as $position => $number ) {
		if ( (string) ( $position + 1 ) !== $number ) {
			$fail( 'Screenshot entries must be numbered in order.' );
		}
	}
}
$asset_dir = dirname( __DIR__ ) . '/wordpress-org-assets/';
foreach ( array( 'banner-772x250.png' => array( 772, 250 ), 'banner-1544x500.png' => array( 1544, 500 ), 'icon-128x128.png' => array( 128, 128 ), 'icon-256x256.png' => array( 256, 256 ) ) as $file => $size ) {
	$info = @getimagesize( $asset_dir . $file );
	if ( ! $info || $size[0] !== $info[0] || $size[1] !== $info[1] || IMAGETYPE_PNG !== $info[2] ) {
		$fail( 'Missing or incorrectly sized directory asset: ' . $file );
	}
}
$files = glob( $asset_dir . 'screenshot-*.png' );
if ( count( $files ) !== $screenshots ) {
	$fail( 'Screenshot image count (' . count( $files ) . ') does not match the readme entries (' . $screenshots . ').' );
}

printf( "WordPress.org readiness checks passed for %s (%d screenshots).\n", $version[1], $screenshots );
