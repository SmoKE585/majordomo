<?php
// Изолированная проверка WebAuthn: программный ES256-аутентификатор и SQLite.
putenv('APP_ENV=testing'); putenv('DB_HOST='); putenv('DB_NAME='); putenv('BASE_URL=https://example.test');
require_once dirname(__DIR__) . '/lib/core.class.php';
require_once __DIR__ . '/fixtures/api_runtime.php';

use MajorDoMo\Core\Config;
use MajorDoMo\Core\Api\{ApiException, Schema, UserAuthentication, UserTokenStore, Request};
use MajorDoMo\Core\Auth\LoginAttempts;
use MajorDoMo\Core\Users\{Passwords, UserAccounts};

function encode(string $binary): string { return rtrim(strtr(base64_encode($binary), '+/', '-_'), '='); }
function ensure(bool $condition, string $message): void { if (!$condition) throw new RuntimeException($message); }
function reject(callable $call, string $code): void {
    try { $call(); } catch (ApiException $error) { ensure($error->errorCode === $code, 'Unexpected error: ' . $error->errorCode); return; }
    throw new RuntimeException('Expected ' . $code);
}
function clientData(string $type, array $options, string $origin): string {
    return json_encode(array('type' => $type, 'challenge' => $options['publicKey']['challenge'], 'origin' => $origin, 'crossOrigin' => false), JSON_THROW_ON_ERROR);
}

$root = sys_get_temp_dir() . '/mjd-api-' . bin2hex(random_bytes(8));
mkdir($root);
try {
    Config::boot($root);
    $db = new PDO('sqlite::memory:', null, null, array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION));
    $db->exec('CREATE TABLE users (ID INTEGER PRIMARY KEY,USERNAME TEXT,NAME TEXT,PASSWORD TEXT,IS_ADMIN INTEGER,LINKED_OBJECT TEXT,IS_DEFAULT INTEGER DEFAULT 0); CREATE TABLE objects (ID INTEGER PRIMARY KEY,TITLE TEXT,CLASS_ID INTEGER); CREATE TABLE classes (ID INTEGER PRIMARY KEY,TITLE TEXT)');
    foreach (Schema::passkeyStatements(true) as $statement) $db->exec($statement);
    $db->exec(Schema::userSessionsSql(true));
    $db->prepare('INSERT INTO users (ID,USERNAME,NAME,PASSWORD,IS_ADMIN,LINKED_OBJECT) VALUES (?,?,?,?,?,?)')->execute(array(1, 'user', 'User', Passwords::hash('fixture-password'), 1, ''));
    $users = new UserAccounts($db); $keys = $users->passkeys();
    $public = static fn(object $options) => json_decode(json_encode($options, JSON_THROW_ON_ERROR), true, 64, JSON_THROW_ON_ERROR);
    $options = $public($keys->options('https://web.example.test', 1));
    ensure($options['publicKey']['authenticatorSelection']['residentKey'] === 'required', 'Discoverable credential required');
    $handle = $options['publicKey']['user']['id'];
    reject(fn() => $keys->options('https://unknown.example.test'), 'passkey_origin_denied');

    // COSE EC2 public key and none-attestation authenticator data.
    $privateKey = openssl_pkey_new(array('private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1'));
    $details = openssl_pkey_get_details($privateKey)['ec'];
    $cose = "\xA5\x01\x02\x03\x26\x20\x01\x21\x58\x20" . str_pad($details['x'], 32, "\0", STR_PAD_LEFT) . "\x22\x58\x20" . str_pad($details['y'], 32, "\0", STR_PAD_LEFT);
    $credential = random_bytes(32); $rpHash = hash('sha256', 'example.test', true);
    $authData = $rpHash . "\x45" . pack('N', 0) . str_repeat("\0", 16) . pack('n', strlen($credential)) . $credential . $cose;
    $attestation = "\xA3\x63fmt\x64none\x67attStmt\xA0\x68authData\x58" . chr(strlen($authData)) . $authData;
    $registration = array('credentialId' => encode($credential), 'clientDataJSON' => encode(clientData('webauthn.create', $options, 'https://web.example.test')), 'attestationObject' => encode($attestation), 'name' => 'Phone');
    $registered = $keys->register(1, $registration)['keys'];
    ensure(count($registered) === 1 && $registered[0]['name'] === 'Phone', 'Passkey registered');
    reject(fn() => $keys->register(1, $registration), 'invalid_passkey');

    $assertion = function (string $origin, int $counter, ?string $userHandle = null) use ($keys, $public, $credential, $rpHash, $privateKey, $handle): array {
        $options = $public($keys->options($origin));
        $client = clientData('webauthn.get', $options, $origin);
        $authenticator = $rpHash . "\x05" . pack('N', $counter);
        openssl_sign($authenticator . hash('sha256', $client, true), $signature, $privateKey, OPENSSL_ALGO_SHA256);
        return array('credentialId' => encode($credential), 'clientDataJSON' => encode($client), 'authenticatorData' => encode($authenticator), 'signature' => encode($signature), 'userHandle' => $userHandle ?? $handle);
    };
    // The same key works at both trusted origins and issues an ordinary user token.
    $login = $assertion('https://example.test', 1);
    $tokens = new UserTokenStore($db);
    $authentication = new UserAuthentication($users, $tokens, new LoginAttempts($root));
    $response = $authentication->dispatch(new Request('POST', '/api/v1/auth/passkeys/login', array(), $login), null, '127.0.0.1');
    ensure($tokens->authenticate($response['access_token'])['user_id'] === 1, 'Passkey login issues actual user token');
    reject(fn() => $keys->authenticate($login), 'invalid_passkey');
    reject(fn() => $keys->authenticate($assertion('https://web.example.test', 2, encode(random_bytes(32)))), 'invalid_passkey');
    ensure($keys->authenticate($assertion('https://web.example.test', 2))['id'] === 1, 'Cross-origin key login');
    reject(fn() => $keys->authenticate($assertion('https://example.test', 2)), 'invalid_passkey');
    $db->prepare('INSERT INTO users (ID,USERNAME,NAME,PASSWORD,IS_ADMIN,LINKED_OBJECT) VALUES (?,?,?,?,?,?)')->execute(array(2, 'other', 'Other user', '', 0, ''));
    ensure($keys->list(2) === array(), 'Another user has an independent key list');
    reject(fn() => $keys->delete(2, $registered[0]['id']), 'not_found');
    $db->exec("UPDATE users SET PASSWORD='' WHERE ID=1");
    ensure($keys->list(1)[0]['active'] === false, 'Administrator can view invalidated keys after user password is removed');
    ensure($keys->delete(1, $registered[0]['id'])['keys'] === array(), 'Key deleted');
    reject(fn() => $keys->authenticate($assertion('https://example.test', 3)), 'invalid_passkey');
    echo "Passkeys smoke: registration, cross-origin login, token issuance, replay, owner and deletion passed\n";
} finally { ApiFixture::remove($root); }
