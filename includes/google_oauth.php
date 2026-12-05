<?php
/**
 * THE LOVE SHACK — Google OAuth 2.0 / OpenID Connect Helper
 * Implements Authorization Code Flow with PKCE, state, nonce, and RS256 JWKS verification.
 */

declare(strict_types=1);

const GOOGLE_OAUTH_AUTH_URL  = 'https://accounts.google.com/o/oauth2/v2/auth';
const GOOGLE_OAUTH_TOKEN_URL = 'https://oauth2.googleapis.com/token';
const GOOGLE_OAUTH_JWKS_URL  = 'https://www.googleapis.com/oauth2/v3/certs';

function is_oauth_placeholder_value(string $val): bool {
    return $val === ''
        || str_starts_with($val, 'YOUR_')
        || str_contains($val, 'REPLACE_WITH');
}

/**
 * Load Google OAuth configuration from config/config.php or environment variables.
 */
function get_google_oauth_config(): array {
    $configFile = __DIR__ . '/../config/config.php';
    $oauthCfg = [];

    if (file_exists($configFile)) {
        $loaded = require $configFile;
        if (is_array($loaded)) {
            $oauthCfg = $loaded['google_oauth'] ?? $loaded;
        }
    }

    $pickValue = static function (array $keys, string $envName) use ($oauthCfg): string {
        foreach ($keys as $k) {
            if (isset($oauthCfg[$k])) {
                $val = trim((string)$oauthCfg[$k]);
                if (!is_oauth_placeholder_value($val)) {
                    return $val;
                }
            }
        }
        $envVal = getenv($envName);
        if (is_string($envVal) && trim($envVal) !== '') {
            return trim($envVal);
        }
        foreach ($keys as $k) {
            if (isset($oauthCfg[$k])) {
                return trim((string)$oauthCfg[$k]);
            }
        }
        return '';
    };

    return [
        'client_id'     => $pickValue(['GOOGLE_CLIENT_ID', 'client_id'], 'GOOGLE_CLIENT_ID'),
        'client_secret' => $pickValue(['GOOGLE_CLIENT_SECRET', 'client_secret'], 'GOOGLE_CLIENT_SECRET'),
        'redirect_uri'  => $pickValue(['GOOGLE_REDIRECT_URI', 'redirect_uri'], 'GOOGLE_REDIRECT_URI'),
    ];
}

/**
 * Verify that OAuth credentials are configured and not left as template placeholders.
 */
function is_google_oauth_configured(?array $cfg = null): bool {
    $cfg = $cfg ?? get_google_oauth_config();

    $clientId     = $cfg['client_id'] ?? '';
    $clientSecret = $cfg['client_secret'] ?? '';
    $redirectUri  = $cfg['redirect_uri'] ?? '';

    if (is_oauth_placeholder_value($clientId) || is_oauth_placeholder_value($clientSecret) || $redirectUri === '') {
        return false;
    }

    return filter_var($redirectUri, FILTER_VALIDATE_URL) !== false;
}

function base64url_encode(string $data): string {
    return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
}

function base64url_decode(string $data): ?string {
    if ($data === '') {
        return null;
    }
    $padded = strtr($data, '-_', '+/');
    $remainder = strlen($padded) % 4;
    if ($remainder !== 0) {
        $padded .= str_repeat('=', 4 - $remainder);
    }
    $decoded = base64_decode($padded, true);
    return $decoded === false ? null : $decoded;
}

/**
 * Build Google OAuth 2.0 authorization URL with state, nonce, and PKCE S256 challenge.
 */
function google_oauth_build_auth_url(array $cfg, string $state, string $nonce, string $codeChallenge): string {
    $params = [
        'client_id'             => $cfg['client_id'],
        'redirect_uri'          => $cfg['redirect_uri'],
        'response_type'         => 'code',
        'scope'                 => 'openid email profile',
        'state'                 => $state,
        'nonce'                 => $nonce,
        'code_challenge'        => $codeChallenge,
        'code_challenge_method' => 'S256',
        'prompt'                => 'select_account',
    ];

    return GOOGLE_OAUTH_AUTH_URL . '?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986);
}

/**
 * Exchange authorization code for tokens on the server over verified TLS.
 */
function google_oauth_exchange_code(string $code, string $codeVerifier, array $cfg): array {
    if (!function_exists('curl_init')) {
        return ['success' => false, 'error' => 'Server cURL extension is unavailable.'];
    }

    $ch = curl_init(GOOGLE_OAUTH_TOKEN_URL);
    if ($ch === false) {
        return ['success' => false, 'error' => 'Unable to initialize OAuth token request.'];
    }

    if (preg_match('/[^\x21-\x7E]/', (string)$cfg['client_secret']) === 1) {
        error_log('Google OAuth config warning: GOOGLE_CLIENT_SECRET contains whitespace or non-ASCII characters.');
    }

    $postFields = http_build_query([
        'code'          => $code,
        'client_id'     => $cfg['client_id'],
        'client_secret' => $cfg['client_secret'],
        'redirect_uri'  => $cfg['redirect_uri'],
        'grant_type'    => 'authorization_code',
        'code_verifier' => $codeVerifier,
    ], '', '&', PHP_QUERY_RFC3986);

    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => $postFields,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER     => ['Content-Type: application/x-www-form-urlencoded', 'Accept: application/json'],
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_TIMEOUT        => 15,
        CURLOPT_CONNECTTIMEOUT => 10,
    ]);

    $rawBody = curl_exec($ch);
    $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlErr = curl_error($ch);

    if (!is_string($rawBody) || $rawBody === '') {
        error_log('Google OAuth token exchange failed: ' . $curlErr);
        return ['success' => false, 'code' => 'oauth_failed', 'error' => 'Unable to reach Google authentication service.'];
    }

    $data = json_decode($rawBody, true);
    if ($httpCode !== 200 || !is_array($data) || empty($data['id_token']) || !is_string($data['id_token'])) {
        $errCode = is_array($data) ? (string)($data['error'] ?? 'http_' . $httpCode) : 'invalid_json';
        $errDesc = is_array($data) && !empty($data['error_description']) ? ' - ' . (string)$data['error_description'] : '';
        error_log('Google OAuth token exchange rejected (http=' . $httpCode . ', error=' . $errCode . $errDesc . ')');
        return [
            'success' => false,
            'code'    => $errCode === 'invalid_client' ? 'oauth_invalid_client' : 'oauth_failed',
            'error'   => 'Google token exchange could not be completed.',
        ];
    }

    return [
        'success'  => true,
        'id_token' => $data['id_token'],
    ];
}

/**
 * Fetch and briefly cache Google's official OIDC JWKS public keys.
 */
function google_fetch_jwks(bool $forceRefresh = false): ?array {
    $cacheFile = sys_get_temp_dir() . '/loveshack_google_jwks.json';

    if (!$forceRefresh && is_file($cacheFile)) {
        $cachedRaw = @file_get_contents($cacheFile);
        if (is_string($cachedRaw)) {
            $cached = json_decode($cachedRaw, true);
            if (is_array($cached) && ($cached['expires_at'] ?? 0) > time() && !empty($cached['keys']) && is_array($cached['keys'])) {
                return $cached['keys'];
            }
        }
    }

    if (!function_exists('curl_init')) {
        return null;
    }

    $ch = curl_init(GOOGLE_OAUTH_JWKS_URL);
    if ($ch === false) {
        return null;
    }

    $responseHeaders = [];
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER     => ['Accept: application/json'],
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_TIMEOUT        => 15,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_HEADERFUNCTION => static function ($ch, string $headerLine) use (&$responseHeaders): int {
            $parts = explode(':', $headerLine, 2);
            if (count($parts) === 2) {
                $responseHeaders[strtolower(trim($parts[0]))] = trim($parts[1]);
            }
            return strlen($headerLine);
        },
    ]);

    $rawBody = curl_exec($ch);
    $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlErr = curl_error($ch);

    if (!is_string($rawBody) || $httpCode !== 200) {
        error_log('Google JWKS fetch failed (http=' . $httpCode . ($curlErr !== '' ? ', curl=' . $curlErr : '') . ')');
        return null;
    }

    $decoded = json_decode($rawBody, true);
    if (!is_array($decoded) || empty($decoded['keys']) || !is_array($decoded['keys'])) {
        return null;
    }

    $maxAge = 300;
    if (!empty($responseHeaders['cache-control']) && preg_match('/max-age=(\d+)/i', $responseHeaders['cache-control'], $m)) {
        $maxAge = max(60, min(3600, (int)$m[1]));
    }

    @file_put_contents($cacheFile, json_encode([
        'expires_at' => time() + $maxAge,
        'keys'       => $decoded['keys'],
    ]), LOCK_EX);

    return $decoded['keys'];
}

function der_encode_length(int $length): string {
    if ($length < 0x80) {
        return chr($length);
    }
    $temp = ltrim(pack('N', $length), "\x00");
    return chr(0x80 | strlen($temp)) . $temp;
}

function der_encode_integer(string $unsignedBytes): string {
    $trimmed = ltrim($unsignedBytes, "\x00");
    if ($trimmed === '') {
        $trimmed = "\x00";
    }
    if ((ord($trimmed[0]) & 0x80) !== 0) {
        $trimmed = "\x00" . $trimmed;
    }
    return "\x02" . der_encode_length(strlen($trimmed)) . $trimmed;
}

function der_encode_sequence(string $content): string {
    return "\x30" . der_encode_length(strlen($content)) . $content;
}

/**
 * Convert an RSA JWK (n, e) into an X.509 SubjectPublicKeyInfo PEM for OpenSSL verification.
 */
function jwk_rsa_to_pem(array $jwk): ?string {
    if (($jwk['kty'] ?? '') !== 'RSA' || empty($jwk['n']) || empty($jwk['e'])) {
        return null;
    }

    $modulus = base64url_decode((string)$jwk['n']);
    $exponent = base64url_decode((string)$jwk['e']);
    if ($modulus === null || $exponent === null || $modulus === '' || $exponent === '') {
        return null;
    }

    $rsaPublicKey = der_encode_sequence(
        der_encode_integer($modulus) . der_encode_integer($exponent)
    );

    // OID 1.2.840.113549.1.1.1 (rsaEncryption) + NULL
    $algorithmIdentifier = "\x30\x0d\x06\x09\x2a\x86\x48\x86\xf7\x0d\x01\x01\x01\x05\x00";
    $bitStringPayload = "\x00" . $rsaPublicKey;
    $bitString = "\x03" . der_encode_length(strlen($bitStringPayload)) . $bitStringPayload;

    $spki = der_encode_sequence($algorithmIdentifier . $bitString);

    return "-----BEGIN PUBLIC KEY-----\n"
        . chunk_split(base64_encode($spki), 64, "\n")
        . "-----END PUBLIC KEY-----\n";
}

/**
 * Verify a Google OIDC ID token's RS256 signature using OpenSSL + JWKS and validate all claims.
 */
function verify_google_id_token(string $idToken, string $expectedClientId, string $expectedNonce, ?array $overrideJwks = null): array {
    if (!function_exists('openssl_verify')) {
        return ['success' => false, 'code' => 'openssl_missing', 'error' => 'Server OpenSSL extension is unavailable.'];
    }

    $segments = explode('.', $idToken);
    if (count($segments) !== 3) {
        return ['success' => false, 'code' => 'token_invalid', 'error' => 'Malformed authentication token.'];
    }

    [$headerB64, $payloadB64, $sigB64] = $segments;

    $headerRaw = base64url_decode($headerB64);
    $payloadRaw = base64url_decode($payloadB64);
    $signature = base64url_decode($sigB64);

    if ($headerRaw === null || $payloadRaw === null || $signature === null) {
        return ['success' => false, 'code' => 'token_invalid', 'error' => 'Invalid authentication token encoding.'];
    }

    $header = json_decode($headerRaw, true);
    $claims = json_decode($payloadRaw, true);

    if (!is_array($header) || !is_array($claims)) {
        return ['success' => false, 'code' => 'token_invalid', 'error' => 'Invalid authentication token payload.'];
    }

    if (($header['alg'] ?? '') !== 'RS256' || empty($header['kid']) || !is_string($header['kid'])) {
        return ['success' => false, 'code' => 'token_invalid', 'error' => 'Unsupported token signing algorithm or key identifier.'];
    }

    $kid = $header['kid'];
    $jwks = $overrideJwks ?? google_fetch_jwks(false);

    $matchingKey = null;
    if (is_array($jwks)) {
        foreach ($jwks as $jwk) {
            if (is_array($jwk) && ($jwk['kid'] ?? '') === $kid && ($jwk['kty'] ?? '') === 'RSA') {
                $matchingKey = $jwk;
                break;
            }
        }
    }

    // Retry once with fresh JWKS in case Google rotated keys
    if ($matchingKey === null && $overrideJwks === null) {
        $jwks = google_fetch_jwks(true);
        if (is_array($jwks)) {
            foreach ($jwks as $jwk) {
                if (is_array($jwk) && ($jwk['kid'] ?? '') === $kid && ($jwk['kty'] ?? '') === 'RSA') {
                    $matchingKey = $jwk;
                    break;
                }
            }
        }
    }

    if ($matchingKey === null) {
        return ['success' => false, 'code' => 'token_invalid', 'error' => 'Unable to find a matching Google signing key.'];
    }

    if (isset($matchingKey['use']) && $matchingKey['use'] !== 'sig') {
        return ['success' => false, 'code' => 'token_invalid', 'error' => 'Invalid signing key usage.'];
    }

    $pem = jwk_rsa_to_pem($matchingKey);
    if ($pem === null) {
        return ['success' => false, 'code' => 'token_invalid', 'error' => 'Invalid Google signing key format.'];
    }

    $pubKey = openssl_pkey_get_public($pem);
    if ($pubKey === false) {
        return ['success' => false, 'code' => 'token_invalid', 'error' => 'Unable to load Google public key.'];
    }

    $verified = openssl_verify($headerB64 . '.' . $payloadB64, $signature, $pubKey, OPENSSL_ALGO_SHA256);
    if ($verified !== 1) {
        return ['success' => false, 'code' => 'token_invalid', 'error' => 'Invalid Google token signature.'];
    }

    // Validate OIDC standard claims
    $now = time();
    $clockSkew = 60;

    $iss = (string)($claims['iss'] ?? '');
    if ($iss !== 'https://accounts.google.com' && $iss !== 'accounts.google.com') {
        return ['success' => false, 'code' => 'token_invalid', 'error' => 'Untrusted token issuer.'];
    }

    $aud = $claims['aud'] ?? '';
    if (!is_string($aud) || !hash_equals($expectedClientId, $aud)) {
        return ['success' => false, 'code' => 'token_invalid', 'error' => 'Token audience mismatch.'];
    }

    if (!isset($claims['exp']) || !is_numeric($claims['exp']) || (int)$claims['exp'] + $clockSkew <= $now) {
        return ['success' => false, 'code' => 'token_expired', 'error' => 'Authentication token has expired.'];
    }

    if (isset($claims['iat']) && (!is_numeric($claims['iat']) || (int)$claims['iat'] - $clockSkew > $now)) {
        return ['success' => false, 'code' => 'token_invalid', 'error' => 'Authentication token issue time is invalid.'];
    }

    $tokenNonce = $claims['nonce'] ?? '';
    if (!is_string($tokenNonce) || $expectedNonce === '' || !hash_equals($expectedNonce, $tokenNonce)) {
        return ['success' => false, 'code' => 'invalid_nonce', 'error' => 'Authentication nonce mismatch.'];
    }

    $sub = trim((string)($claims['sub'] ?? ''));
    if ($sub === '') {
        return ['success' => false, 'code' => 'token_invalid', 'error' => 'Missing Google subject identifier.'];
    }

    $email = strtolower(trim((string)($claims['email'] ?? '')));
    $emailVerified = $claims['email_verified'] ?? false;
    if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false || $emailVerified !== true) {
        return ['success' => false, 'code' => 'unverified_email', 'error' => 'A verified Google email address is required.'];
    }

    return [
        'success' => true,
        'claims'  => [
            'sub'            => $sub,
            'email'          => $email,
            'email_verified' => true,
            'name'           => trim((string)($claims['name'] ?? '')),
        ],
    ];
}
