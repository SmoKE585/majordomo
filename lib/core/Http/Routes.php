<?php

namespace MajorDoMo\Core\Http;

/** Именованные маршруты ядра; легаси-маршруты остаются в admin_router.php. */
final class Routes
{
    private const ROUTES = array(
        'panel.index' => array('panel/', null),
        'panel.saverestore.index' => array('panel/saverestore.html', null),
        'panel.market.index' => array('panel/market.html', null),
        'panel.startup.index' => array('panel/startup', 'cycle-startup'),
        'panel.startup.status' => array('panel/startup/status', 'cycle-startup-status'),
        'panel.startup.continue' => array('panel/startup/continue', 'cycle-startup-continue'),
        'panel.users.index' => array('panel/users.html', null),
        'panel.users.edit' => array('panel/users/{id}.html', null),
        'auth.passkeys.index' => array('panel/passkeys', 'passkeys'),
        'auth.passkeys.list' => array('panel/passkeys/list', 'passkey-list'),
        'auth.passkeys.login.options' => array('panel/passkeys/login/options', 'passkey-login-options'),
        'auth.passkeys.login' => array('panel/passkeys/login', 'passkey-login'),
        'auth.passkeys.register.options' => array('panel/passkeys/register/options', 'passkey-register-options'),
        'auth.passkeys.register' => array('panel/passkeys/register', 'passkey-register'),
        'auth.passkeys.delete' => array('panel/passkeys/delete', 'passkey-delete'),
        'auth.passkeys.users.list' => array('panel/passkeys/users/list', 'passkey-admin-list'),
        'auth.passkeys.users.delete' => array('panel/passkeys/users/delete', 'passkey-admin-delete'),
    );

    public static function url(string $name, array $parameters = array(), ?string $root = null): string
    {
        if (!isset(self::ROUTES[$name])) throw new \InvalidArgumentException('Неизвестный маршрут: ' . $name);
        $relative = preg_replace_callback('/\{([a-zA-Z_][a-zA-Z0-9_]*)\}/', static function ($match) use (&$parameters): string {
            $key = $match[1];
            if (!isset($parameters[$key]) || (!is_int($parameters[$key]) && !is_string($parameters[$key]))) throw new \InvalidArgumentException('Не задан параметр маршрута: ' . $key);
            $value = (string)$parameters[$key]; unset($parameters[$key]);
            return rawurlencode($value);
        }, self::ROUTES[$name][0]);
        $path = rtrim($root ?? Session::cookiePath(), '/') . '/' . $relative;
        return $parameters ? $path . '?' . http_build_query($parameters, '', '&', PHP_QUERY_RFC3986) : $path;
    }

    public static function authOperation(string $path, ?string $root = null): ?string
    {
        foreach (self::ROUTES as $name => $definition) {
            if ($definition[1] !== null && $path === self::url($name, array(), $root)) return $definition[1];
        }
        return null;
    }

    /** Передаём JS готовые URL, чтобы клиент не повторял правила маршрутизации. */
    public static function passkeyEndpoints(): array
    {
        $endpoints = array();
        foreach (self::ROUTES as $name => $definition) {
            if (str_starts_with($name, 'auth.passkeys.')) $endpoints[$definition[1]] = self::url($name);
        }
        return $endpoints;
    }
}
