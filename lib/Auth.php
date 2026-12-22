<?php

/*
 * Access tokens.
 *
 * A token is a key pair in one string, so it can be typed or pasted as a
 * single value:
 *
 *     nsp_<key id>_<secret>
 *          16 hex    43 characters of base64url = 256 bits
 *
 * Only the key id is stored in the clear. The secret is checked against
 * PBKDF2-HMAC-SHA3-512 over a random salt per key, so the tokens file does
 * not let anyone who reads it sign in.
 *
 * A client trades its token for a session once (POST ?auth) and then sends
 * the session with every request:
 *
 *     Authorization: Bearer <session>
 *
 * Checking a token is slow on purpose; checking a session is one HMAC.
 * There is one kind of token and it only reads: nothing a token holder can
 * call changes the library.
 */
class Auth
{
    const PREFIX = 'nsp';
    const ITERATIONS = 200000;
    const KEY_ID_BYTES = 8;
    const SECRET_BYTES = 32;
    const SALT_BYTES = 16;
    const DERIVED_BYTES = 32;
    const SESSION_LIFETIME = 12 * 60 * 60;

    // Sign-in attempts per minute: from one address, and from everyone
    // together. Each attempt costs a full key derivation, so the second
    // number is what bounds the work a flood can cause.
    const ATTEMPTS_PER_ADDRESS = 5;
    const ATTEMPTS_TOTAL = 30;

    private $tokensFile;
    private $stateDir;
    private $keys = null;

    public function __construct($tokensFile, $stateDir)
    {
        $this->tokensFile = $tokensFile;
        $this->stateDir = $stateDir;
    }

    // ---------------------------------------------------------------- keys

    public static function b64($bytes)
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    public static function unb64($text)
    {
        return base64_decode(strtr($text, '-_', '+/'), true);
    }

    /*
     * Creates a new token and the record that verifies it. The token is
     * returned here and exists nowhere else afterwards.
     */
    public static function mint($label, $iterations = self::ITERATIONS)
    {
        $id = bin2hex(random_bytes(self::KEY_ID_BYTES));
        $secret = self::b64(random_bytes(self::SECRET_BYTES));
        $salt = random_bytes(self::SALT_BYTES);
        $record = array(
            'id' => $id,
            'label' => $label,
            'salt' => self::b64($salt),
            'iter' => $iterations,
            'hash' => self::b64(hash_pbkdf2('sha3-512', $secret, $salt, $iterations, self::DERIVED_BYTES, true)),
            'created' => gmdate('Y-m-d\TH:i:s\Z'),
        );
        return array(self::PREFIX . '_' . $id . '_' . $secret, $record);
    }

    /*
     * The key records, or an empty list when the file is missing. A file
     * that is there but unreadable or damaged is an error: quietly treating
     * it as "no tokens" would hide the problem.
     */
    public function keys()
    {
        if ($this->keys !== null) {
            return $this->keys;
        }
        $this->keys = self::readKeys($this->tokensFile);
        return $this->keys;
    }

    public static function readKeys($file)
    {
        if ($file === '' || !file_exists($file)) {
            return array();
        }
        $raw = @file_get_contents($file);
        $data = ($raw === false) ? null : json_decode($raw, true);
        if (!is_array($data) || !isset($data['keys']) || !is_array($data['keys'])) {
            throw new RuntimeException("The tokens file cannot be read or is not valid.");
        }
        return $data['keys'];
    }

    public static function writeKeys($file, array $keys)
    {
        $json = json_encode(array('keys' => array_values($keys)), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        $tmp = $file . '.' . getmypid() . '.tmp';
        if (@file_put_contents($tmp, $json . "\n") === false || !@rename($tmp, $file)) {
            @unlink($tmp);
            throw new RuntimeException("The tokens file could not be written: " . $file);
        }
    }

    // True when at least one token could sign in.
    public function configured()
    {
        foreach ($this->keys() as $key) {
            if (empty($key['revoked'])) {
                return true;
            }
        }
        return false;
    }

    private function findKey($id)
    {
        $found = null;
        foreach ($this->keys() as $key) {
            if (isset($key['id']) && hash_equals((string)$key['id'], (string)$id)) {
                $found = $key;
            }
        }
        return $found;
    }

    /*
     * Checks a token. Returns its key record, or null.
     *
     * An unknown key id still costs a full derivation against a decoy, so
     * the time an answer takes does not tell which key ids exist. A revoked
     * key fails the same way as a wrong secret.
     */
    public function verify($token)
    {
        $parts = explode('_', trim((string)$token), 3);
        if (count($parts) !== 3 || $parts[0] !== self::PREFIX || $parts[1] === '' || $parts[2] === '') {
            return null;
        }
        $found = $this->findKey($parts[1]);
        $salt = $found ? self::unb64($found['salt'] ?? '') : false;
        $want = $found ? self::unb64($found['hash'] ?? '') : false;
        $iterations = $found ? (int)($found['iter'] ?? 0) : 0;
        if ($salt === false || $want === false || $want === '') {
            $found = null;
            $salt = str_repeat("\0", self::SALT_BYTES);
            $want = str_repeat("\0", self::DERIVED_BYTES);
        }
        if ($iterations <= 0) {
            $iterations = self::ITERATIONS;
        }
        $got = hash_pbkdf2('sha3-512', $parts[2], $salt, $iterations, strlen($want), true);
        if (!hash_equals($want, $got) || $found === null || !empty($found['revoked'])) {
            return null;
        }
        return $found;
    }

    // ------------------------------------------------------------ sessions

    /*
     * The key sessions and download links are signed with. It is made on
     * first use and kept with the other temporary state, so clearing that
     * state (a container restart, for one) ends every session.
     */
    private function signingKey()
    {
        $file = $this->stateDir . '/.auth-signing.key';
        $key = @file_get_contents($file);
        if ($key !== false && strlen($key) === 32) {
            return $key;
        }
        // "x" fails if another request created the file in the meantime;
        // that request's key is then the one to use.
        $handle = @fopen($file, 'x');
        if ($handle !== false) {
            @chmod($file, 0600);
            $key = random_bytes(32);
            fwrite($handle, $key);
            fclose($handle);
            return $key;
        }
        for ($try = 0; $try < 20; $try++) {
            $key = @file_get_contents($file);
            if ($key !== false && strlen($key) === 32) {
                return $key;
            }
            usleep(50000);
        }
        throw new RuntimeException("The session key could not be created in the cache directory.");
    }

    private function mac($text)
    {
        return self::b64(hash_hmac('sha3-256', $text, $this->signingKey(), true));
    }

    // Returns array(session, expiry as a Unix time).
    public function issueSession($keyId)
    {
        $expires = time() + self::SESSION_LIFETIME;
        $payload = self::b64(json_encode(array(
            'kid' => $keyId,
            'exp' => $expires,
            'jti' => self::b64(random_bytes(12)),
        )));
        return array($payload . '.' . $this->mac('session.' . $payload), $expires);
    }

    /*
     * The key record behind a session, or null if the session is not ours,
     * has expired, or its token has since been revoked or removed. The
     * tokens file is read on every request, so a revocation takes effect at
     * once.
     */
    public function checkSession($session)
    {
        $parts = explode('.', trim((string)$session), 2);
        if (count($parts) !== 2 || !hash_equals($this->mac('session.' . $parts[0]), $parts[1])) {
            return null;
        }
        $body = self::unb64($parts[0]);
        $claims = ($body === false) ? null : json_decode($body, true);
        if (!is_array($claims) || !isset($claims['kid'], $claims['exp']) || time() >= (int)$claims['exp']) {
            return null;
        }
        $key = $this->findKey($claims['kid']);
        if ($key === null || !empty($key['revoked'])) {
            return null;
        }
        return $key;
    }

    // ------------------------------------------------------- signed links

    /*
     * Some downloads cannot carry a header: a browser following a link, or
     * a console told to fetch a file. For those a link is signed for one
     * file and a limited time.
     */
    public function signFile($file, $expires)
    {
        return $this->mac("file\n" . $file . "\n" . (int)$expires);
    }

    public function checkFileSignature($file, $expires, $signature)
    {
        if (!ctype_digit((string)$expires) || time() >= (int)$expires) {
            return false;
        }
        return hash_equals($this->signFile($file, $expires), (string)$signature);
    }

    // -------------------------------------------------------- rate limit

    /*
     * Counts a sign-in attempt and says whether it may go ahead. Counted
     * before any work is done.
     */
    public function allowAttempt($address)
    {
        $file = $this->stateDir . '/.auth-attempts.json';
        $handle = @fopen($file, 'c+');
        if ($handle === false) {
            return true; // no state directory: better to work than to lock everyone out
        }
        @chmod($file, 0600);
        flock($handle, LOCK_EX);
        $attempts = json_decode((string)stream_get_contents($handle), true);
        $cutoff = time() - 60;
        $kept = array();
        $fromAddress = 0;
        foreach (is_array($attempts) ? $attempts : array() as $attempt) {
            if (is_array($attempt) && count($attempt) === 2 && $attempt[0] > $cutoff) {
                $kept[] = $attempt;
                if ($attempt[1] === $address) {
                    $fromAddress++;
                }
            }
        }
        $allowed = $fromAddress < self::ATTEMPTS_PER_ADDRESS && count($kept) < self::ATTEMPTS_TOTAL;
        if ($allowed) {
            $kept[] = array(time(), $address);
        }
        ftruncate($handle, 0);
        rewind($handle);
        fwrite($handle, json_encode($kept));
        flock($handle, LOCK_UN);
        fclose($handle);
        return $allowed;
    }
}
