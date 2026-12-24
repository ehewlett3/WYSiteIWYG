<?php
declare(strict_types=1);

namespace WYSite\Security;

/**
 * Passkeys (WebAuthn level 2), the parts WYSite needs: ES256 and RS256 keys, no
 * attestation, user verification (fingerprint, face or PIN) always required.
 * Every check throws \RuntimeException when it fails.
 *
 * Challenges live in the browser's own PHP session and work once.
 */
final class WebAuthn
{
    private const TTL = 3600;
    private const KEEP = 6;   // open tabs per browser
    private const SESSION = 'wysite_webauthn';

    public function __construct(private readonly string $origin, private readonly string $rpId)
    {
    }

    /** For this request's address, or null where browsers offer no passkeys (plain http, a bare IP address). */
    public static function forRequest(string $siteUrl): ?self
    {
        $p = parse_url(strtolower($siteUrl));
        $host = is_array($p) ? (string) ($p['host'] ?? '') : '';
        $scheme = is_array($p) ? (string) ($p['scheme'] ?? '') : '';
        if ($host === '' || !function_exists('openssl_verify') || !preg_match('/^[a-z0-9.-]+$/', $host)
            || filter_var($host, FILTER_VALIDATE_IP) !== false || ($scheme !== 'https' && $host !== 'localhost')) {
            return null;
        }
        $port = (int) ($p['port'] ?? 0);
        $standard = $port === 0 || ($scheme === 'https' && $port === 443) || ($scheme === 'http' && $port === 80);
        return new self($scheme . '://' . $host . ($standard ? '' : ':' . $port), $host);
    }

    public function rpId(): string
    {
        return $this->rpId;
    }

    public static function b64u(string $bin): string
    {
        return rtrim(strtr(base64_encode($bin), '+/', '-_'), '=');
    }

    public static function b64uDecode(string $text): string
    {
        $bin = base64_decode(strtr($text, '-_', '+/'), true);
        return is_string($bin) ? $bin : '';
    }

    /** $binding ties a challenge to what it was made for, e.g. the account adding a passkey. */
    public function challenge(string $kind, string $binding = ''): string
    {
        $challenge = self::b64u(random_bytes(32));
        $open = is_array($_SESSION[self::SESSION] ?? null) ? $_SESSION[self::SESSION] : [];
        $open[$challenge] = ['for' => $kind . '|' . $binding, 'at' => time()];
        $_SESSION[self::SESSION] = array_slice($open, -self::KEEP, null, true);
        return $challenge;
    }

    private function useChallenge(string $kind, string $binding, string $challenge): void
    {
        $made = $_SESSION[self::SESSION][$challenge] ?? null;
        unset($_SESSION[self::SESSION][$challenge]);
        if (!is_array($made) || $made['for'] !== $kind . '|' . $binding || $made['at'] < time() - self::TTL) {
            throw new \RuntimeException('challenge unknown, used or expired');
        }
    }

    /** Checks clientDataJSON and returns its SHA-256. */
    private function clientData(string $json, string $type, string $kind, string $binding): string
    {
        $data = json_decode($json, true);
        if (!is_array($data) || ($data['type'] ?? null) !== $type) {
            throw new \RuntimeException('wrong client data type');
        }
        $this->useChallenge($kind, $binding, is_string($data['challenge'] ?? null) ? $data['challenge'] : '');
        if (($data['origin'] ?? null) !== $this->origin || !empty($data['crossOrigin'])) {
            throw new \RuntimeException('wrong origin');
        }
        return hash('sha256', $json, true);
    }

    /** Checks the authenticator data's site, flags; returns its flags and counter. */
    private function authData(string $data): array
    {
        if (strlen($data) < 37 || !hash_equals(hash('sha256', $this->rpId, true), substr($data, 0, 32))) {
            throw new \RuntimeException('passkey is for another site');
        }
        $flags = ord($data[32]);
        if (($flags & 0x01) === 0 || ($flags & 0x04) === 0) {
            throw new \RuntimeException('the person was not verified');
        }
        return ['flags' => $flags, 'count' => unpack('N', substr($data, 33, 4))[1]];
    }

    /** @return array{credential_id:string,public_key:string,alg:int,sign_count:int} */
    public function verifyCreate(string $clientDataJson, string $attestationObject, string $binding = ''): array
    {
        $this->clientData($clientDataJson, 'webauthn.create', 'create', $binding);
        $at = 0;
        $object = self::cbor($attestationObject, $at);
        $data = is_array($object) ? ($object['authData'] ?? null) : null;
        if (!is_string($data)) {
            throw new \RuntimeException('no authenticator data');
        }
        $auth = $this->authData($data);
        if (($auth['flags'] & 0x40) === 0 || strlen($data) < 55) {
            throw new \RuntimeException('no credential in authenticator data');
        }
        $length = unpack('n', substr($data, 53, 2))[1];
        if ($length < 16 || $length > 1023 || strlen($data) < 55 + $length) {
            throw new \RuntimeException('bad credential id');
        }
        $offset = 55 + $length;
        $key = self::cbor($data, $offset);
        [$pem, $alg] = self::publicKey(is_array($key) ? $key : []);
        return ['credential_id' => self::b64u(substr($data, 55, $length)), 'public_key' => $pem, 'alg' => $alg, 'sign_count' => $auth['count']];
    }

    /** Checks a sign-in with $passkey (its saved record) and returns the new counter. */
    public function verifyGet(array $passkey, string $clientDataJson, string $authenticatorData, string $signature, string $binding = ''): int
    {
        $hash = $this->clientData($clientDataJson, 'webauthn.get', 'get', $binding);
        $auth = $this->authData($authenticatorData);
        if (openssl_verify($authenticatorData . $hash, $signature, $passkey['public_key'], OPENSSL_ALGO_SHA256) !== 1) {
            throw new \RuntimeException('bad signature');
        }
        // Synced passkeys always say 0. A counter that goes backwards suggests a copied key.
        if (($auth['count'] !== 0 || $passkey['sign_count'] !== 0) && $auth['count'] <= $passkey['sign_count']) {
            throw new \RuntimeException('counter went backwards');
        }
        return $auth['count'];
    }

    /** A COSE key as PEM. @return array{0:string,1:int} */
    private static function publicKey(array $key): array
    {
        $alg = $key[3] ?? null;
        if (($key[1] ?? null) === 2 && $alg === -7 && ($key[-1] ?? null) === 1) {
            $x = $key[-2] ?? null;
            $y = $key[-3] ?? null;
            if (!is_string($x) || !is_string($y) || strlen($x) !== 32 || strlen($y) !== 32) {
                throw new \RuntimeException('bad EC key');
            }
            $der = hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200') . "\x04" . $x . $y;
        } elseif (($key[1] ?? null) === 3 && $alg === -257) {
            $n = $key[-1] ?? null;
            $e = $key[-2] ?? null;
            if (!is_string($n) || !is_string($e) || strlen($n) < 256 || strlen($n) > 1024 || $e === '' || strlen($e) > 8) {
                throw new \RuntimeException('bad RSA key');
            }
            $rsa = self::der(0x30, self::derInt($n) . self::derInt($e));
            $der = self::der(0x30, hex2bin('300d06092a864886f70d0101010500') . self::der(0x03, "\0" . $rsa));
        } else {
            throw new \RuntimeException('unsupported key type');
        }
        $pem = "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END PUBLIC KEY-----\n";
        if (openssl_pkey_get_public($pem) === false) {
            throw new \RuntimeException('invalid public key');
        }
        return [$pem, $alg];
    }

    private static function der(int $tag, string $body): string
    {
        $n = strlen($body);
        $length = $n < 128 ? chr($n) : ($n < 256 ? "\x81" . chr($n) : "\x82" . pack('n', $n));
        return chr($tag) . $length . $body;
    }

    private static function derInt(string $bytes): string
    {
        $bytes = ltrim($bytes, "\0");
        if ($bytes === '' || ord($bytes[0]) > 127) {
            $bytes = "\0" . $bytes;
        }
        return self::der(0x02, $bytes);
    }

    /** Reads one CBOR item (definite lengths only, as CTAP2 requires). */
    private static function cbor(string $s, int &$at, int $depth = 0): mixed
    {
        if ($depth > 8) {
            throw new \RuntimeException('CBOR too deep');
        }
        $first = ord(self::take($s, $at, 1));
        $major = $first >> 5;
        $info = $first & 31;
        if ($major === 7) {
            return match ($info) {
                20 => false, 21 => true, 22 => null,
                default => throw new \RuntimeException('unsupported CBOR value'),
            };
        }
        $n = match (true) {
            $info < 24 => $info,
            $info === 24 => ord(self::take($s, $at, 1)),
            $info === 25 => unpack('n', self::take($s, $at, 2))[1],
            $info === 26 => unpack('N', self::take($s, $at, 4))[1],
            default => throw new \RuntimeException('unsupported CBOR length'),
        };
        switch ($major) {
            case 0:
                return $n;
            case 1:
                return -1 - $n;
            case 2:
            case 3:
                return self::take($s, $at, $n);
            case 4:
            case 5:
                if ($n > 64) {
                    throw new \RuntimeException('CBOR too large');
                }
                $out = [];
                for ($i = 0; $i < $n; $i++) {
                    $key = $major === 5 ? self::cbor($s, $at, $depth + 1) : $i;
                    if (!is_int($key) && !is_string($key)) {
                        throw new \RuntimeException('bad CBOR key');
                    }
                    $out[$key] = self::cbor($s, $at, $depth + 1);
                }
                return $out;
        }
        throw new \RuntimeException('unsupported CBOR type');
    }

    private static function take(string $s, int &$at, int $n): string
    {
        if ($n > strlen($s) - $at) {
            throw new \RuntimeException('CBOR ends early');
        }
        $part = substr($s, $at, $n);
        $at += $n;
        return $part;
    }
}
