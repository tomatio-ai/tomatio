<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Sso;

/**
 * Checks an OpenID Connect ID token (#1296): a signed JWT (compact JWS)
 * whose key comes from the provider's JWKS. No JWT library ships with the
 * plugin, so this does the small part OpenID Connect needs with PHP's
 * openssl extension: RS256, RS384, RS512, ES256 and ES384. "none" and the
 * HMAC algorithms are refused, so a token can never pick a key the brain
 * did not fetch from the provider.
 *
 * WordPress-free, so the unit suite covers it.
 */
final class Jwt {

	/** @var array<string, array{kty:string, hash:int, size:int}> alg => key type, openssl digest, EC coordinate size */
	private const ALGS = [
		'RS256' => [ 'kty' => 'RSA', 'hash' => OPENSSL_ALGO_SHA256, 'size' => 0 ],
		'RS384' => [ 'kty' => 'RSA', 'hash' => OPENSSL_ALGO_SHA384, 'size' => 0 ],
		'RS512' => [ 'kty' => 'RSA', 'hash' => OPENSSL_ALGO_SHA512, 'size' => 0 ],
		'ES256' => [ 'kty' => 'EC', 'hash' => OPENSSL_ALGO_SHA256, 'size' => 32 ],
		'ES384' => [ 'kty' => 'EC', 'hash' => OPENSSL_ALGO_SHA384, 'size' => 48 ],
	];

	/** Clock skew allowed between this server and the provider, in seconds. */
	public const LEEWAY = 120;

	/** @return array<int, string> */
	public static function algorithms(): array {
		return array_keys( self::ALGS );
	}

	/**
	 * The header and claims of a compact JWS, without checking anything.
	 *
	 * @return array{header:array<string, mixed>, claims:array<string, mixed>, input:string, signature:string}
	 * @throws SsoException When it is not a JWS.
	 */
	public static function parse( string $jwt ): array {
		$parts = explode( '.', $jwt );
		if ( count( $parts ) !== 3 || strlen( $jwt ) > 16384 ) {
			throw new SsoException( 'token_format' );
		}
		$header    = json_decode( self::b64urlDecode( $parts[0] ), true );
		$claims    = json_decode( self::b64urlDecode( $parts[1] ), true );
		$signature = self::b64urlDecode( $parts[2] );
		if ( ! is_array( $header ) || ! is_array( $claims ) || $signature === '' ) {
			throw new SsoException( 'token_format' );
		}

		return [ 'header' => $header, 'claims' => $claims, 'input' => $parts[0] . '.' . $parts[1], 'signature' => $signature ];
	}

	/**
	 * The token's claims once its signature checks out against one of
	 * $jwks's keys. Claims are not checked here (claims() does that).
	 *
	 * @param array<string, mixed> $jwks The provider's JWKS document ({"keys": [...]}).
	 * @return array<string, mixed>
	 * @throws SsoException When the algorithm is not allowed, no key fits or the signature is wrong.
	 */
	public static function verify( string $jwt, array $jwks ): array {
		$parsed = self::parse( $jwt );
		$alg    = $parsed['header']['alg'] ?? null;
		if ( ! is_string( $alg ) || ! isset( self::ALGS[ $alg ] ) ) {
			throw new SsoException( 'token_alg' );
		}
		$spec = self::ALGS[ $alg ];
		$kid  = isset( $parsed['header']['kid'] ) && is_string( $parsed['header']['kid'] ) ? $parsed['header']['kid'] : null;

		$keys = self::candidateKeys( $jwks, $spec['kty'], $alg, $kid );
		if ( $keys === [] ) {
			throw new SsoException( 'token_key' );
		}

		$signature = $parsed['signature'];
		if ( $spec['kty'] === 'EC' ) {
			$signature = self::ecdsaToDer( $signature, $spec['size'] );
		}

		foreach ( $keys as $jwk ) {
			$pem = self::jwkToPem( $jwk );
			if ( $pem === null ) {
				continue;
			}
			$key = openssl_pkey_get_public( $pem );
			if ( $key === false ) {
				continue;
			}
			if ( openssl_verify( $parsed['input'], $signature, $key, $spec['hash'] ) === 1 ) {
				return $parsed['claims'];
			}
		}

		throw new SsoException( 'token_signature' );
	}

	/**
	 * OpenID Connect Core 3.1.3.7: the issuer is the provider's, the client
	 * is among the audience (and the authorized party when one is named),
	 * the token has not expired and was not issued in the future, the nonce
	 * is the one this sign-in sent (when $nonce is not null) and it names a
	 * subject.
	 *
	 * @param array<string, mixed> $claims
	 * @throws SsoException Naming the first claim that fails.
	 */
	public static function checkClaims( array $claims, string $issuer, string $clientId, ?string $nonce, int $now ): void {
		if ( ! isset( $claims['iss'] ) || ! is_string( $claims['iss'] ) || $issuer === '' || ! hash_equals( $issuer, $claims['iss'] ) ) {
			throw new SsoException( 'claim_iss' );
		}

		$aud = $claims['aud'] ?? null;
		$aud = is_string( $aud ) ? [ $aud ] : ( is_array( $aud ) ? array_values( array_filter( $aud, 'is_string' ) ) : [] );
		if ( $clientId === '' || ! in_array( $clientId, $aud, true ) ) {
			throw new SsoException( 'claim_aud' );
		}
		$azp = $claims['azp'] ?? null;
		if ( ( count( $aud ) > 1 || $azp !== null ) && $azp !== $clientId ) {
			throw new SsoException( 'claim_azp' );
		}

		$exp = $claims['exp'] ?? null;
		if ( ! is_int( $exp ) && ! is_float( $exp ) ) {
			throw new SsoException( 'claim_exp' );
		}
		if ( (int) $exp < $now - self::LEEWAY ) {
			throw new SsoException( 'claim_exp' );
		}
		$iat = $claims['iat'] ?? null;
		if ( ( ! is_int( $iat ) && ! is_float( $iat ) ) || (int) $iat > $now + self::LEEWAY ) {
			throw new SsoException( 'claim_iat' );
		}
		$nbf = $claims['nbf'] ?? null;
		if ( ( is_int( $nbf ) || is_float( $nbf ) ) && (int) $nbf > $now + self::LEEWAY ) {
			throw new SsoException( 'claim_nbf' );
		}

		if ( $nonce !== null ) {
			$got = $claims['nonce'] ?? null;
			if ( ! is_string( $got ) || $nonce === '' || ! hash_equals( $nonce, $got ) ) {
				throw new SsoException( 'claim_nonce' );
			}
		}

		$sub = $claims['sub'] ?? null;
		if ( ! is_string( $sub ) || $sub === '' || strlen( $sub ) > 255 ) {
			throw new SsoException( 'claim_sub' );
		}
	}

	/**
	 * Keys of the right type for $alg; with a kid, only that key.
	 *
	 * @param array<string, mixed> $jwks
	 * @return array<int, array<string, mixed>>
	 */
	private static function candidateKeys( array $jwks, string $kty, string $alg, ?string $kid ): array {
		$keys = isset( $jwks['keys'] ) && is_array( $jwks['keys'] ) ? $jwks['keys'] : [];
		$out  = [];
		foreach ( $keys as $jwk ) {
			if ( ! is_array( $jwk ) || ( $jwk['kty'] ?? null ) !== $kty ) {
				continue;
			}
			if ( isset( $jwk['use'] ) && $jwk['use'] !== 'sig' ) {
				continue;
			}
			if ( isset( $jwk['alg'] ) && $jwk['alg'] !== $alg ) {
				continue;
			}
			if ( $kid !== null && ( $jwk['kid'] ?? null ) !== $kid ) {
				continue;
			}
			$out[] = $jwk;
		}

		return $out;
	}

	/**
	 * A PEM public key from an RSA (n, e) or EC (crv, x, y) JWK; null when
	 * the key is incomplete or of a kind this does not read.
	 *
	 * @param array<string, mixed> $jwk
	 */
	public static function jwkToPem( array $jwk ): ?string {
		$kty = $jwk['kty'] ?? null;
		if ( $kty === 'RSA' ) {
			$n = is_string( $jwk['n'] ?? null ) ? self::b64urlDecode( $jwk['n'] ) : '';
			$e = is_string( $jwk['e'] ?? null ) ? self::b64urlDecode( $jwk['e'] ) : '';
			if ( strlen( $n ) < 256 || $e === '' ) {
				return null; // Under 2048 bits, or missing.
			}
			$rsaKey = self::der( 0x30, self::derInteger( $n ) . self::derInteger( $e ) );
			$algId  = self::der( 0x30, "\x06\x09\x2a\x86\x48\x86\xf7\x0d\x01\x01\x01" . "\x05\x00" );

			return self::pem( self::der( 0x30, $algId . self::der( 0x03, "\x00" . $rsaKey ) ) );
		}
		if ( $kty === 'EC' ) {
			$curves = [
				'P-256' => [ "\x06\x08\x2a\x86\x48\xce\x3d\x03\x01\x07", 32 ],
				'P-384' => [ "\x06\x05\x2b\x81\x04\x00\x22", 48 ],
			];
			$crv = $jwk['crv'] ?? null;
			if ( ! is_string( $crv ) || ! isset( $curves[ $crv ] ) ) {
				return null;
			}
			[ $oid, $size ] = $curves[ $crv ];
			$x = is_string( $jwk['x'] ?? null ) ? self::b64urlDecode( $jwk['x'] ) : '';
			$y = is_string( $jwk['y'] ?? null ) ? self::b64urlDecode( $jwk['y'] ) : '';
			if ( strlen( $x ) !== $size || strlen( $y ) !== $size ) {
				return null;
			}
			$algId = self::der( 0x30, "\x06\x07\x2a\x86\x48\xce\x3d\x02\x01" . $oid );

			return self::pem( self::der( 0x30, $algId . self::der( 0x03, "\x00\x04" . $x . $y ) ) );
		}

		return null;
	}

	/** JWS ECDSA signatures are r || s; openssl wants DER SEQUENCE { INTEGER r, INTEGER s }. */
	private static function ecdsaToDer( string $signature, int $size ): string {
		if ( strlen( $signature ) !== 2 * $size ) {
			return '';
		}

		return self::der( 0x30, self::derInteger( substr( $signature, 0, $size ) ) . self::derInteger( substr( $signature, $size ) ) );
	}

	private static function derInteger( string $bytes ): string {
		$bytes = ltrim( $bytes, "\x00" );
		if ( $bytes === '' || ord( $bytes[0] ) > 0x7f ) {
			$bytes = "\x00" . $bytes;
		}

		return self::der( 0x02, $bytes );
	}

	private static function der( int $tag, string $content ): string {
		$len = strlen( $content );
		if ( $len < 0x80 ) {
			$length = chr( $len );
		} else {
			$bytes  = ltrim( pack( 'N', $len ), "\x00" );
			$length = chr( 0x80 | strlen( $bytes ) ) . $bytes;
		}

		return chr( $tag ) . $length . $content;
	}

	private static function pem( string $der ): string {
		return "-----BEGIN PUBLIC KEY-----\n" . chunk_split( base64_encode( $der ), 64, "\n" ) . "-----END PUBLIC KEY-----\n";
	}

	public static function b64urlDecode( string $value ): string {
		if ( preg_match( '/^[A-Za-z0-9_-]*$/', $value ) !== 1 ) {
			return '';
		}
		$decoded = base64_decode( strtr( $value, '-_', '+/' ) . str_repeat( '=', ( 4 - strlen( $value ) % 4 ) % 4 ), true );

		return $decoded === false ? '' : $decoded;
	}

	public static function b64urlEncode( string $bytes ): string {
		return rtrim( strtr( base64_encode( $bytes ), '+/', '-_' ), '=' );
	}
}
