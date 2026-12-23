<?php
namespace MajorDoMo\Core\Auth;
use MajorDoMo\Core\Http\Session;
use MajorDoMo\Core\Users\UserAccounts;

/** Изменения: 2026-12-22 — создание сеанса администратора после WebAuthn.
 * 2026-12-23 — фоновый опрос запуска не продлевает время бездействия.
 */
final class Authentication
{
    public function __construct(private Session $session, private UserAccounts $users) {}
    public function current(?int $now = null, bool $touch = true): ?array
    {
        $now ??= time();
        $auth = $_SESSION['md_admin'] ?? null;
        if (!is_array($auth)) return null;
        $user = $this->users->adminState((int)($auth['id'] ?? 0));
        if ($user === null || !hash_equals($user['stamp'], (string)($auth['stamp'] ?? ''))
            || (int)($auth['last'] ?? 0) <= $now - 3600 || (int)($auth['created'] ?? 0) <= $now - 43200) {
            $this->session->logout();
            return null;
        }
        if ($touch) $_SESSION['md_admin']['last'] = $now;
        $_SESSION['md_admin']['username'] = $user['username'];
        $_SESSION['md_admin']['name'] = $user['name'];
        return $user;
    }
    public function login(string $username, string $password): bool
    {
        $user = $this->users->verifyAdmin($username, $password);
        if ($user === null) return false;
        return $this->start($user);
    }

    public function loginPasskey(array $verifiedUser): bool
    {
        $user = $this->users->adminState((int)$verifiedUser['id']);
        if ($user === null || !hash_equals($user['stamp'], $verifiedUser['stamp'])) return false;
        return $this->start($user);
    }

    private function start(array $user): bool
    {
        $this->session->logout();
        $_SESSION['md_admin'] = array('id' => $user['id'], 'stamp' => $user['stamp'], 'username' => $user['username'], 'name' => $user['name'], 'created' => time(), 'last' => time());
        return true;
    }
}
