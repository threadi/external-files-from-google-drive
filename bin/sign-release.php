<?php
/**
 * Sign the release ZIP with Ed25519 and write the signature as ZIP.sig next to it.
 *
 * External Files in Media Library only installs this extension, if this signature is valid. The name of the extension,
 * the version and the hash of the ZIP are signed. Keep the format in sync with app/Plugin/Signatures.php there.
 *
 * The private key comes from the environment variable EFML_SIGNING_KEY (base64, 88 characters), never from a file.
 *
 * Usage: php bin/sign-release.php <zip> <version>
 *
 * The version must be the tag of the release on GitHub.
 *
 * @package external-files-from-google-drive
 */

declare(strict_types=1);

// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.Security.EscapeOutput.OutputNotEscaped, WordPress.PHP.DiscouragedPHPFunctions, WordPress.NamingConventions.PrefixAllGlobals

if ( 'cli' !== PHP_SAPI ) {
	exit( 1 );
}

// the slug of this extension: the name of its repository on GitHub.
const EFML_SIGN_SLUG = 'external-files-from-google-drive';

// the public keys: the same as in app/Plugin/Signatures.php of External Files in Media Library.
const EFML_SIGN_PUBLIC_KEYS = array(
	'Fv4QW4FlU+WY2P3QHcfySt+ooP02EpBpFvq1cFbYPJo=',
	'mUc1jEqMBJ9+6TZYfBWJtujUfdkdkRQWdQj/7/xsvd4=',
);

/**
 * Stop with a message.
 *
 * @param string $message The message.
 *
 * @return never
 */
function efml_sign_fail( string $message ): never {
	fwrite( STDERR, 'Signature failed: ' . $message . PHP_EOL );
	exit( 1 );
}

$efml_zip     = $argv[1] ?? '';
$efml_version = $argv[2] ?? '';

if ( ! function_exists( 'sodium_crypto_sign_detached' ) ) {
	efml_sign_fail( 'the PHP extension sodium is missing.' );
}
if ( ! is_file( $efml_zip ) || '' === $efml_version ) {
	efml_sign_fail( 'usage: php bin/sign-release.php <zip> <version> (the ZIP must exist).' );
}

// get the private key.
$efml_secret = base64_decode( trim( (string) getenv( 'EFML_SIGNING_KEY' ) ), true );
if ( ! is_string( $efml_secret ) || SODIUM_CRYPTO_SIGN_SECRETKEYBYTES !== strlen( $efml_secret ) ) {
	efml_sign_fail( 'EFML_SIGNING_KEY is missing or invalid (private key, 88 characters base64).' );
}

// it must belong to the public keys of the plugin, otherwise the release could not be installed.
$efml_public = sodium_crypto_sign_publickey_from_secretkey( $efml_secret );
if ( ! in_array( base64_encode( $efml_public ), EFML_SIGN_PUBLIC_KEYS, true ) ) {
	efml_sign_fail( 'the private key does not belong to one of the public keys in this file (its public key: ' . base64_encode( $efml_public ) . ').' );
}

// sign and check it.
$efml_text      = "efml-extension-v1\n" . EFML_SIGN_SLUG . "\n" . $efml_version . "\n" . hash_file( 'sha256', $efml_zip );
$efml_signature = sodium_crypto_sign_detached( $efml_text, $efml_secret );
sodium_memzero( $efml_secret );
if ( ! sodium_crypto_sign_verify_detached( $efml_signature, $efml_text, $efml_public ) || false === file_put_contents( $efml_zip . '.sig', base64_encode( $efml_signature ) . "\n" ) ) {
	efml_sign_fail( 'the signature could not be verified or written.' );
}
echo 'Signed: ' . $efml_zip . '.sig (' . EFML_SIGN_SLUG . ' ' . $efml_version . ', public key ' . base64_encode( $efml_public ) . ')' . PHP_EOL;
