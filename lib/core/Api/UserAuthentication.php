<?php

namespace MajorDoMo\Core\Api;

use MajorDoMo\Core\Auth\LoginAttempts;
use MajorDoMo\Core\Users\UserAccounts;

/**
 * Вход, профиль и выход внешнего интерфейса без cookie администратора.
 * Изменения: 2026-10-23 — единые учётные записи users и общая защита от перебора.
 * Изменения: 2026-12-22 — выпуск токена после подтверждения ключа доступа.
 */
final class UserAuthentication
{
    public function __construct(private UserAccounts $users, private UserTokenStore $tokens, private LoginAttempts $attempts) {}

    public function dispatch(Request $request, ?array $identity, string $ip): array|object
    {
        [$operation, $params] = Contract::match($request);
        if ($operation['body'] !== null) Contract::validate($request->body, $operation['body']);
        if (in_array($operation['action'], array('authPasskeyLoginOptions', 'authPasskeyRegisterOptions'), true)) {
            $retry = $this->attempts->challengeRetry($ip);
            if ($retry > 0) throw new ApiException(429, 'login_throttled', 'Слишком много запросов. Повторите позже.', array('retry_after' => $retry), array('Retry-After' => (string)$retry));
        }
        if ($operation['action'] === 'authPasskeyLoginOptions') return $this->users->passkeys()->options($request->body['origin']);
        if ($operation['action'] === 'authPasskeyLogin') {
            $user = null;
            $result = $this->attempts->attempt($ip, '', function () use ($request, &$user): bool {
                try { $user = $this->users->passkeys()->authenticate($request->body); return true; }
                catch (ApiException $error) { if ($error->status !== 401) throw $error; return false; }
            });
            if (!$result['ok']) {
                if ($result['retry'] > 0) throw new ApiException(429, 'login_throttled', 'Слишком много попыток входа. Повторите позже.', array('retry_after' => $result['retry']), array('Retry-After' => (string)$result['retry']));
                throw new ApiException(401, 'invalid_passkey', 'Не удалось подтвердить ключ доступа.');
            }
            return $this->tokens->issue($user) + array('user' => $this->profile($user['id']));
        }
        if ($operation['action'] === 'authLogin') {
            $username = trim($request->body['username']);
            $user = null;
            $result = $this->attempts->attempt($ip, $username, function () use ($username, $request, &$user): bool {
                $user = $this->users->verifyUser($username, $request->body['password']);
                return $user !== null;
            });
            if (!$result['ok']) {
                if ($result['retry'] > 0) throw new ApiException(429, 'login_throttled', 'Слишком много попыток входа. Повторите позже.', array('retry_after' => $result['retry']), array('Retry-After' => (string)$result['retry']));
                throw new ApiException(401, 'invalid_credentials', 'Неверный логин или пароль.');
            }
            $profile = $this->profile($user['id']);
            return $this->tokens->issue($user) + array('user' => $profile);
        }
        if ($identity === null) throw new ApiException(401, 'user_token_required', 'Передайте пользовательский Bearer-токен.', array('reauthenticate' => true), array('WWW-Authenticate' => 'Bearer'));
        if (str_starts_with($operation['action'], 'authPasskey')) {
            $keys = $this->users->passkeys(); $id = (int)$identity['user_id'];
            if ($operation['action'] === 'authPasskeyDelete' && (!ctype_digit($params['id']) || (int)$params['id'] < 1)) throw new ApiException(422, 'validation_failed', 'Некорректный ключ.');
            return match ($operation['action']) {
                'authPasskeyList' => array('keys' => $keys->list($id)),
                'authPasskeyRegisterOptions' => $keys->options($request->body['origin'], $id),
                'authPasskeyRegister' => $keys->register($id, $request->body),
                'authPasskeyDelete' => $keys->delete($id, (int)$params['id']),
                default => throw new ApiException(404, 'not_found', 'Маршрут не найден.'),
            };
        }
        if ($operation['action'] === 'authLogout') {
            $this->tokens->revoke($identity['id']);
            return array('logged_out' => true);
        }
        if ($operation['action'] !== 'authMe') throw new ApiException(404, 'not_found', 'Маршрут не найден.');
        $userId = $identity['user_id'];
        unset($identity['id'], $identity['user_id']);
        return array('user' => $this->profile($userId)) + $identity;
    }

    private function profile(int $id): array
    {
        try { return $this->users->profile($id); }
        catch (\InvalidArgumentException $error) {
            // Учётную запись могли удалить между проверкой токена и чтением профиля.
            throw new ApiException(401, 'token_revoked', 'Учётная запись удалена. Войдите снова.', array('reauthenticate' => true), array('WWW-Authenticate' => 'Bearer error="invalid_token"'));
        }
    }
}
