<?php

namespace MajorDoMo\Core\Auth;

use lbuchs\WebAuthn\WebAuthn;
use lbuchs\WebAuthn\WebAuthnException;
use MajorDoMo\Core\Api\ApiException;
use MajorDoMo\Core\Config;
use MajorDoMo\Core\Users\UserAccounts;

/** Серверные ключи доступа: одна база для панели и пользовательского API.
 * 2026-12-22 — просмотр и отзыв ключей пользователя при отключённом пароле.
 */
final class Passkeys
{
    public function __construct(private UserAccounts $users, private \mysqli|\PDO $connection) {}

    public function options(string $origin, ?int $userId = null): object
    {
        $webAuthn = $this->verifier($origin);
        $user = $userId === null ? null : $this->users->userState($userId);
        if ($userId !== null && $user === null) $this->denied();
        $handle = '';
        if ($user !== null) {
            $keys = $this->query('SELECT CREDENTIAL_ID,USER_HANDLE FROM auth_passkeys WHERE USER_ID=? AND USER_STAMP=?', array($userId, $user['stamp']));
            $handle = $keys[0]['USER_HANDLE'] ?? self::encode(random_bytes(32));
            $excluded = array_map(fn($key) => self::decode($key['CREDENTIAL_ID']), $keys);
            $options = $webAuthn->getCreateArgs(self::decode($handle), $user['username'], $user['name'] ?: $user['username'], 120, true, true, null, $excluded);
        } else {
            $options = $webAuthn->getGetArgs(array(), 120, true, true, true, true, true, true);
        }
        $now = time();
        $this->query('DELETE FROM auth_passkey_challenges WHERE EXPIRES_AT<=?', array($now));
        $this->query('INSERT INTO auth_passkey_challenges (CHALLENGE_HASH,PURPOSE,ORIGIN,USER_ID,USER_STAMP,USER_HANDLE,EXPIRES_AT) VALUES (?,?,?,?,?,?,?)',
            array(hash('sha256', $webAuthn->getChallenge()->getBinaryString()), $user === null ? 'login' : 'register', $origin, $userId ?? 0, $user['stamp'] ?? '', $handle, $now + 180));
        return $options;
    }

    public function register(int $userId, array $response): array
    {
        [$challenge, $clientData, $record] = $this->consume($response, 'register', $userId);
        $user = $this->users->userState($userId);
        if ($user === null || !hash_equals($record['USER_STAMP'], $user['stamp'])) $this->denied();
        try {
            $result = $this->verifier($record['ORIGIN'])->processCreate($clientData, self::decode($response['attestationObject'] ?? ''), $challenge, true, true);
        } catch (WebAuthnException $error) { $this->denied(); }
        $credential = self::encode($result->credentialId);
        if (!hash_equals($credential, $response['credentialId'] ?? '')) $this->denied();
        $hash = hash('sha256', $result->credentialId);
        if ($this->query('SELECT ID FROM auth_passkeys WHERE CREDENTIAL_HASH=?', array($hash)) !== array()) {
            throw new ApiException(409, 'passkey_exists', 'Этот ключ доступа уже зарегистрирован.');
        }
        $name = trim($response['name'] ?? '') ?: 'Ключ доступа';
        if (mb_strlen($name) > 190 || preg_match('/[\x00-\x1f\x7f]/', $name)) throw new ApiException(422, 'validation_failed', 'Некорректное имя ключа.');
        $this->query('INSERT INTO auth_passkeys (USER_ID,USER_STAMP,CREDENTIAL_HASH,CREDENTIAL_ID,USER_HANDLE,PUBLIC_KEY,SIGN_COUNT,NAME,CREATED_AT) VALUES (?,?,?,?,?,?,?,?,?)',
            array($userId, $user['stamp'], $hash, $credential, $record['USER_HANDLE'], $result->credentialPublicKey, $result->signatureCounter ?? 0, $name, time()));
        return array('keys' => $this->list($userId));
    }

    public function authenticate(array $response): array
    {
        [$challenge, $clientData, $record] = $this->consume($response, 'login', 0);
        $credential = self::decode($response['credentialId'] ?? '');
        $key = $this->query('SELECT * FROM auth_passkeys WHERE CREDENTIAL_HASH=?', array(hash('sha256', $credential)))[0] ?? null;
        if ($key === null || !hash_equals($key['CREDENTIAL_ID'], self::encode($credential)) ||
            !hash_equals($key['USER_HANDLE'], $response['userHandle'] ?? '')) $this->denied();
        $user = $this->users->userState((int)$key['USER_ID']);
        if ($user === null || !hash_equals($key['USER_STAMP'], $user['stamp'])) $this->denied();
        $webAuthn = $this->verifier($record['ORIGIN']);
        try {
            $webAuthn->processGet($clientData, self::decode($response['authenticatorData'] ?? ''), self::decode($response['signature'] ?? ''),
                $key['PUBLIC_KEY'], $challenge, (int)$key['SIGN_COUNT'], true, true);
        } catch (WebAuthnException $error) { $this->denied(); }
        $counter = $webAuthn->getSignatureCounter() ?? 0;
        $updated = $this->query('UPDATE auth_passkeys SET SIGN_COUNT=?,LAST_USED_AT=? WHERE ID=? AND SIGN_COUNT=?',
            array($counter, time(), (int)$key['ID'], (int)$key['SIGN_COUNT']));
        if ($updated !== 1 && ($counter !== 0 || !$this->query('SELECT ID FROM auth_passkeys WHERE ID=? AND SIGN_COUNT=0', array((int)$key['ID'])))) $this->denied();
        return $user;
    }

    public function list(int $userId): array
    {
        $user = $this->users->userState($userId);
        if ($user === null) {
            try { $this->users->find($userId); }
            catch (\InvalidArgumentException $error) { throw new ApiException(404, 'not_found', 'Пользователь не найден.'); }
        }
        $keys = $this->query('SELECT ID,NAME,CREATED_AT,LAST_USED_AT,USER_STAMP FROM auth_passkeys WHERE USER_ID=? ORDER BY ID DESC', array($userId));
        return array_map(fn($key) => array('id' => (int)$key['ID'], 'name' => $key['NAME'], 'created_at' => (int)$key['CREATED_AT'],
            'last_used_at' => $key['LAST_USED_AT'] === null ? null : (int)$key['LAST_USED_AT'], 'active' => $user !== null && hash_equals($key['USER_STAMP'], $user['stamp'])), $keys);
    }

    public function delete(int $userId, int $id): array
    {
        if ($this->query('DELETE FROM auth_passkeys WHERE ID=? AND USER_ID=?', array($id, $userId)) !== 1) {
            throw new ApiException(404, 'not_found', 'Ключ доступа не найден.');
        }
        return array('keys' => $this->list($userId));
    }

    private function verifier(string $origin): WebAuthn
    {
        $base = parse_url(Config::string('BASE_URL'));
        $host = strtolower((string)($base['host'] ?? ''));
        $baseOrigin = 'https://' . $host . (isset($base['port']) && $base['port'] !== 443 ? ':' . $base['port'] : '');
        $allowed = array_merge(array($baseOrigin, 'https://web.' . $host), array_filter(array_map('trim', explode(',', Config::string('PASSKEY_ALLOWED_ORIGINS')))));
        $originHost = strtolower((string)parse_url($origin, PHP_URL_HOST));
        if (($base['scheme'] ?? '') !== 'https' || $host === '' || !in_array($origin, $allowed, true)
            || parse_url($origin, PHP_URL_SCHEME) !== 'https' || ($originHost !== $host && !str_ends_with($originHost, '.' . $host))) {
            throw new ApiException(403, 'passkey_origin_denied', 'Этот HTTPS-адрес не настроен для ключей доступа.');
        }
        return new WebAuthn('MajorDoMo', $host, array('none'), true);
    }

    private function consume(array $response, string $purpose, int $userId): array
    {
        $clientData = self::decode($response['clientDataJSON'] ?? '');
        $data = json_decode($clientData, true);
        if (!is_array($data) || !is_string($data['challenge'] ?? null) || !is_string($data['origin'] ?? null) || ($data['crossOrigin'] ?? false) !== false) $this->denied();
        $challenge = self::decode($data['challenge']);
        // Запрос либо используется ровно один раз, либо истекает. Повтор не выдаёт сеанс.
        $hash = hash('sha256', $challenge);
        $record = $this->query('SELECT * FROM auth_passkey_challenges WHERE CHALLENGE_HASH=? AND PURPOSE=? AND USER_ID=?', array($hash, $purpose, $userId))[0] ?? null;
        if ($record === null || $this->query('DELETE FROM auth_passkey_challenges WHERE CHALLENGE_HASH=? AND PURPOSE=? AND USER_ID=?', array($hash, $purpose, $userId)) !== 1 ||
            (int)$record['EXPIRES_AT'] <= time() || !hash_equals($record['ORIGIN'], $data['origin'])) $this->denied();
        return array($challenge, $clientData, $record);
    }

    private static function encode(string $binary): string { return rtrim(strtr(base64_encode($binary), '+/', '-_'), '='); }

    private static function decode(mixed $value): string
    {
        if (!is_string($value) || strlen($value) > 65536 || !preg_match('/^[A-Za-z0-9_-]+$/D', $value)) self::denied();
        $binary = base64_decode(strtr($value, '-_', '+/'), true);
        if ($binary === false || self::encode($binary) !== $value) self::denied();
        return $binary;
    }

    private static function denied(): never
    {
        throw new ApiException(401, 'invalid_passkey', 'Не удалось подтвердить ключ доступа. Повторите вход.');
    }

    private function query(string $sql, array $parameters): array|int
    {
        if ($this->connection instanceof \PDO) {
            $statement = $this->connection->prepare($sql);
            if (!$statement || !$statement->execute($parameters)) throw new \RuntimeException('Операция с ключами доступа недоступна.');
            return str_starts_with($sql, 'SELECT') ? $statement->fetchAll(\PDO::FETCH_ASSOC) : $statement->rowCount();
        }
        $statement = $this->connection->prepare($sql);
        if (!$statement) throw new \RuntimeException('Операция с ключами доступа недоступна.');
        try {
            $types = implode('', array_map(fn($value) => is_int($value) ? 'i' : 's', $parameters));
            if (!$statement->bind_param($types, ...$parameters) || !$statement->execute()) throw new \RuntimeException('Операция с ключами доступа недоступна.');
            return str_starts_with($sql, 'SELECT') ? $statement->get_result()->fetch_all(MYSQLI_ASSOC) : $statement->affected_rows;
        } finally { $statement->close(); }
    }
}
