<?php

namespace MajorDoMo\Core\Api;

/**
 * Общий каталог маршрутов, валидации и OpenAPI.
 * Изменения: 2026-10-25 — общий список непрочитанных уведомлений панели.
 * Изменения: 2026-12-22 — регистрация, вход и управление ключами доступа.
 * Изменения: 2026-10-23 — вход, профиль и выход пользователя по временному токену.
 * Изменения: 2026-10-22 — внешние операции сообщений и подписок вместо /objects/.
 * Изменения: 2026-10-22 — служебные маршруты панели /api/v1/panel/*.
 */
final class Contract
{
    public static function operations(): array
    {
        $string = array('type' => 'string', 'minLength' => 1, 'maxLength' => 255);
        $room = array('type' => 'object', 'required' => array('title'), 'additionalProperties' => false, 'properties' => array(
            'title' => $string, 'priority' => array('type' => 'integer'), 'roomIcon' => array('type' => 'string', 'maxLength' => 255),
        ));
        $params = array('type' => 'object', 'additionalProperties' => true);
        $passkeyOptions = array('type' => 'object', 'required' => array('origin'), 'additionalProperties' => false, 'properties' => array('origin' => $string));
        $binary = array('type' => 'string', 'minLength' => 1, 'maxLength' => 65536);
        $passkeyResponse = array('credentialId' => $binary, 'clientDataJSON' => $binary);
        $passkeyBody = static fn(array $extra, array $optional = array()) => array('type' => 'object', 'required' => array_keys($passkeyResponse + $extra), 'additionalProperties' => false, 'properties' => $passkeyResponse + $extra + $optional);
        $speech = array('message' => array('type' => 'string', 'minLength' => 1, 'maxLength' => 10000),
            'level' => array('type' => 'integer', 'minimum' => 0));
        $speechBody = static fn(array $extra, array $required = array()) => array('type' => 'object',
            'required' => array_merge(array('message'), $required), 'additionalProperties' => false,
            'properties' => array_merge($speech, $extra));
        $definitions = array(
            array('GET', '/openapi.json', 'spec', 'Спецификация OpenAPI', 'Система', null, null, array()),
            array('POST', '/auth/login', 'authLogin', 'Вход пользователя и временный токен', 'Авторизация', array('type' => 'object', 'required' => array('username', 'password'), 'additionalProperties' => false,
                'properties' => array('username' => array('type' => 'string', 'minLength' => 1, 'maxLength' => 255), 'password' => array('type' => 'string', 'minLength' => 1, 'maxLength' => 1024, 'format' => 'password'))), null, array('username' => 'user', 'password' => 'YOUR_PASSWORD')),
            array('GET', '/auth/me', 'authMe', 'Пользователь и срок текущего сеанса', 'Авторизация', null, null, array()),
            array('POST', '/auth/logout', 'authLogout', 'Выход и отзыв текущего токена', 'Авторизация', array('type' => 'object', 'additionalProperties' => false, 'properties' => array()), null, new \stdClass()),
            array('POST', '/auth/passkeys/login/options', 'authPasskeyLoginOptions', 'Получить запрос для входа с ключом', 'Авторизация', $passkeyOptions, null, array('origin' => 'https://example.com')),
            array('POST', '/auth/passkeys/login', 'authPasskeyLogin', 'Войти с ключом доступа', 'Авторизация', $passkeyBody(array('authenticatorData' => $binary, 'signature' => $binary, 'userHandle' => $binary)), null, new \stdClass()),
            array('GET', '/auth/passkeys', 'authPasskeyList', 'Список ключей текущего пользователя', 'Авторизация', null, null, array()),
            array('POST', '/auth/passkeys/register/options', 'authPasskeyRegisterOptions', 'Получить запрос для создания ключа', 'Авторизация', $passkeyOptions, null, array('origin' => 'https://example.com')),
            array('POST', '/auth/passkeys/register', 'authPasskeyRegister', 'Создать ключ доступа', 'Авторизация', $passkeyBody(array('attestationObject' => $binary), array('name' => array('type' => 'string', 'maxLength' => 190))), null, new \stdClass()),
            array('DELETE', '/auth/passkeys/{id}', 'authPasskeyDelete', 'Удалить ключ доступа', 'Авторизация', null, null, array()),
            array('GET', '/objects', 'objects', 'Все объекты', 'Объекты', null, 'objects', array()),
            array('GET', '/objects/{class}', 'objects', 'Объекты класса со значениями свойств', 'Объекты', null, 'objects', array()),
            array('GET', '/data/{target}', 'dataGet', 'Значение свойства или свойства объекта', 'Свойства', null, 'data', array()),
            array('POST', '/data', 'dataBulk', 'Пакетное чтение свойств и объектов', 'Свойства', array('type' => 'object', 'required' => array('properties'), 'additionalProperties' => false, 'properties' => array('properties' => array('type' => 'array', 'minItems' => 1, 'maxItems' => 1000, 'items' => $string))), 'data', array('properties' => array('ThisComputer.SomebodyHome'))),
            array('POST', '/data/{target}', 'dataSet', 'Изменить значение свойства', 'Свойства', array('type' => 'object', 'required' => array('data'), 'additionalProperties' => false, 'properties' => array('data' => new \stdClass())), null, array('data' => 1)),
            array('GET', '/history/{property}', 'history', 'История и агрегаты свойства', 'История', null, 'result', array()),
            array('POST', '/method/{target}', 'method', 'Вызвать метод объекта', 'Выполнение', $params, 'result', new \stdClass()),
            array('POST', '/script/{script}', 'script', 'Выполнить сценарий по ID или названию', 'Выполнение', $params, 'result', new \stdClass()),
            array('POST', '/say', 'say', 'Произнести сообщение или команду пользователя', 'Сообщения', $speechBody(array('member_id' => array('type' => 'integer', 'minimum' => 0), 'source' => $string)), 'result', array('message' => 'Проверка связи')),
            array('POST', '/say/reply', 'sayReply', 'Ответить на голосовой запрос', 'Сообщения', $speechBody(array('replyto' => array('type' => 'string', 'maxLength' => 10000))), 'result', array('message' => 'Готово')),
            array('POST', '/say/to', 'sayTo', 'Отправить сообщение терминалу', 'Сообщения', $speechBody(array('destination' => $string), array('destination')), 'result', array('message' => 'Готово', 'destination' => 'Кухня')),
            array('POST', '/subscriptions/{event}', 'subscriptions', 'Обработать подписки события', 'События', array('type' => 'object', 'additionalProperties' => false, 'properties' => array('details' => $params, 'return_output' => array('type' => 'boolean'))), 'result', array('details' => new \stdClass(), 'return_output' => false)),
            array('POST', '/events/{event}', 'event', 'Зарегистрировать событие', 'События', $params, null, array('source' => 'API')),
            array('GET', '/messages', 'messages', 'Журнал сообщений и пользователь', 'Сообщения', null, null, array()),
            array('POST', '/messages', 'messages', 'Отправить сообщение', 'Сообщения', array('type' => 'object', 'required' => array('message'), 'additionalProperties' => false, 'properties' => array('message' => array('type' => 'string', 'minLength' => 1, 'maxLength' => 10000))), 'result', array('message' => 'Проверка API')),
            array('GET', '/rooms', 'rooms', 'Список помещений', 'Помещения', null, 'rooms', array()),
            array('POST', '/rooms', 'roomSave', 'Создать помещение', 'Помещения', $room, null, array('title' => 'Кухня', 'priority' => 10)),
            array('POST', '/rooms/order', 'roomOrder', 'Изменить порядок помещений', 'Помещения', array('type' => 'object', 'required' => array('rooms'), 'additionalProperties' => false, 'properties' => array('rooms' => array('type' => 'array', 'minItems' => 1, 'maxItems' => 1000, 'items' => array('type' => 'object', 'required' => array('id', 'priority'), 'additionalProperties' => false, 'properties' => array('id' => array('type' => 'integer', 'minimum' => 1), 'priority' => array('type' => 'integer')))))), null, array('rooms' => array(array('id' => 1, 'priority' => 20)))),
            array('GET', '/rooms/{id}', 'roomGet', 'Помещение по ID', 'Помещения', null, 'room', array()),
            array('PUT', '/rooms/{id}', 'roomSave', 'Обновить помещение', 'Помещения', $room, null, array('title' => 'Кухня', 'priority' => 20)),
            array('DELETE', '/rooms/{id}', 'roomDelete', 'Удалить помещение и его привязки', 'Помещения', null, null, array()),
            array('POST', '/modulePropertySet/{module}', 'modulePropertySet', 'Вызвать обработчик связанного свойства', 'Модули', array('type' => 'object', 'required' => array('object', 'property', 'value'), 'additionalProperties' => false, 'properties' => array('object' => $string, 'property' => $string, 'value' => new \stdClass())), null, array('object' => 'ThisComputer', 'property' => 'SomebodyHome', 'value' => 1)),
        );
        foreach (array('GET', 'POST', 'PUT', 'PATCH', 'DELETE') as $method) $definitions[] = array($method, '/module/{module}', 'module', 'API установленного модуля', 'Модули', in_array($method, array('POST', 'PUT', 'PATCH'), true) ? $params : null, 'apiHandleResult', new \stdClass());
        return array_map(static function ($d) {
            return array_combine(array('method', 'path', 'action', 'summary', 'tag', 'body', 'dataKey', 'example'), $d);
        }, $definitions);
    }

    /**
     * Служебные маршруты панели администрирования.
     *
     * Они не входят в публичную спецификацию и OpenAPI: Dispatcher пускает
     * сюда только сеанс администратора, а не токен или локальную сеть.
     * 2026-11-16 — добавлен административный запуск метода объекта с отладочным выводом.
     * 2026-10-22 — замена admin.php?ajax_panel=1 и X-Ray AJAX на /api/v1/panel.
     */
    public static function panelOperations(): array
    {
        $definitions = array(
            array('GET', '/panel/dashboard', 'panelDashboard', 'Данные дашборда', true),
            array('GET', '/panel/search', 'panelSearch', 'Поиск по панели', true),
            array('GET', '/panel/websocket-ticket', 'panelWebsocket', 'Билет WebSocket панели', true),
            array('POST', '/panel/console', 'panelConsole', 'Выполнить код в консоли X-Ray', true),
            array('POST', '/panel/methods/run', 'panelMethodRun', 'Запустить метод объекта из панели', true),
            array('GET', '/panel/notifications', 'panelNotificationList', 'Непрочитанные уведомления модулей', true),
            array('POST', '/panel/notifications/dismiss', 'panelNotifications', 'Отметить уведомления прочитанными', true),
            array('GET', '/panel/xray/content', 'panelXrayContent', 'Данные режима X-Ray', true),
            array('GET', '/panel/xray/services', 'panelXrayServices', 'Список циклов X-Ray', true),
            array('POST', '/panel/xray/services/{cycle}/{command}', 'panelXrayCommand', 'Команда цикла X-Ray', true),
            array('GET', '/panel/xray/services/{cycle}', 'panelXrayService', 'Состояние цикла X-Ray', true),
            array('GET', '/panel/xray/services/{cycle}/log', 'panelXrayCycleLog', 'Журнал цикла X-Ray', true),
            array('DELETE', '/panel/xray/services/{cycle}/log', 'panelXrayClearCycleLog', 'Очистить журнал цикла X-Ray', true),
            array('POST', '/panel/xray/logs/clear', 'panelXrayClearLogs', 'Очистить файлы логов X-Ray', true),
            array('POST', '/panel/xray/database/{table}/{action}', 'panelXrayDatabase', 'Обслуживание таблицы X-Ray', true),
            array('DELETE', '/panel/xray/timers/{timer}', 'panelXrayStopTimer', 'Остановить таймер X-Ray', true),
            array('GET', '/panel/objects/{object}/properties/{property}/history', 'panelPropertyHistory', 'История свойства объекта', true),
            array('GET', '/panel/objects/{object}/properties/{property}/trace', 'panelPropertyTrace', 'Цепочка изменения свойства', true),
            array('GET', '/panel/updates', 'panelUpdates', 'Проверка обновлений системы', true),
        );
        return array_map(static function ($definition) {
            return array_combine(array('method', 'path', 'action', 'summary', 'admin'), $definition);
        }, $definitions);
    }

    public static function match(Request $request): array
    {
        $candidates = array(); $best = -1;
        foreach (array_merge(self::operations(), self::panelOperations()) as $operation) {
            $pattern = explode('/', trim($operation['path'], '/'));
            $segments = $request->segments;
            if ($operation['action'] !== 'module' && count($pattern) !== count($segments)) continue;
            if ($operation['action'] === 'module' && count($segments) < 2) continue;
            $params = array(); $matches = true; $score = 0;
            foreach ($pattern as $i => $part) {
                if (!isset($segments[$i])) { $matches = false; break; }
                if (preg_match('/^\{(\w+)\}$/D', $part, $m)) $params[$m[1]] = $segments[$i];
                elseif ($segments[$i] !== $part) { $matches = false; break; }
                else $score++;
            }
            if (!$matches) continue;
            $params['request'] = array_slice($segments, 2);
            if ($score > $best) { $best = $score; $candidates = array(); }
            if ($score === $best) $candidates[] = array($operation, $params);
        }
        $allowed = array();
        foreach ($candidates as [$operation, $params]) {
            $allowed[] = $operation['method'];
            if ($request->method === $operation['method']) return array($operation, $params);
        }
        if ($allowed !== array()) throw new ApiException(405, 'method_not_allowed', 'HTTP-метод не поддерживается.', array(), array('Allow' => implode(', ', array_unique($allowed))));
        throw new ApiException(404, 'not_found', 'Маршрут не найден.');
    }

    public static function validate(mixed $value, array|\stdClass $schema, string $field = 'body'): void
    {
        $schema = (array)$schema;
        $type = $schema['type'] ?? '';
        if ($type === 'object' && $value instanceof \stdClass) $value = (array)$value;
        $valid = match ($type) {
            'object' => is_array($value) && ($value === array() || !array_is_list($value)),
            'array' => is_array($value) && array_is_list($value),
            'string' => is_string($value), 'integer' => is_int($value), 'boolean' => is_bool($value), default => true,
        };
        if (!$valid) self::invalid($field, 'Некорректный тип поля.');
        if ($type === 'object') {
            foreach ($schema['required'] ?? array() as $key) if (!array_key_exists($key, $value)) self::invalid($field . '.' . $key, 'Обязательное поле.');
            foreach ($value as $key => $item) {
                if (isset($schema['properties'][$key])) self::validate($item, $schema['properties'][$key], $field . '.' . $key);
                elseif (($schema['additionalProperties'] ?? true) === false) self::invalid($field . '.' . $key, 'Неизвестное поле.');
            }
        } elseif ($type === 'array') {
            if (count($value) < ($schema['minItems'] ?? 0) || count($value) > ($schema['maxItems'] ?? PHP_INT_MAX)) self::invalid($field, 'Недопустимое количество элементов.');
            foreach ($value as $i => $item) self::validate($item, $schema['items'], $field . '.' . $i);
        } elseif ($type === 'string') {
            if (mb_strlen($value) < ($schema['minLength'] ?? 0) || mb_strlen($value) > ($schema['maxLength'] ?? PHP_INT_MAX) || preg_match('/[\x00-\x1f\x7f]/', $value)) self::invalid($field, 'Недопустимая длина или управляющие символы.');
        } elseif ($type === 'integer' && $value < ($schema['minimum'] ?? PHP_INT_MIN)) self::invalid($field, 'Значение меньше допустимого.');
    }

    private static function invalid(string $field, string $message): void { throw new ApiException(422, 'validation_failed', $message, array('field' => $field)); }

    public static function openApi(string $root = '/'): array
    {
        $spec = array('openapi' => '3.0.3', 'info' => array('title' => 'MajorDoMo Core API', 'version' => '1.0.0', 'description' => 'Локальные сети: доступ без токена. Внешний доступ: Bearer-токен или X-API-Key. POST /auth/login принимает логин/пароль пользователя и выдаёт временный токен с профилем. Токены дают весь публичный API без объектных ACL; служебный /panel/* требует сеанс администратора. CORS v1: домен и поддомены BASE_URL с тем же протоколом, без cookie и с явным токеном. Запросы с телом — только JSON. Методы и сценарии выполняются синхронно; повтор запроса может повторить действие. Legacy URL /api/* и /api.php/* сохраняют прежний формат.'),
            'servers' => array(array('url' => rtrim($root, '/') . '/api/v1')),
            'security' => array(array('bearerAuth' => array()), array('apiKey' => array()), new \stdClass()),
            'components' => array('securitySchemes' => array('bearerAuth' => array('type' => 'http', 'scheme' => 'bearer'), 'apiKey' => array('type' => 'apiKey', 'in' => 'header', 'name' => 'X-API-Key')), 'schemas' => array(
                'Error' => array('type' => 'object', 'required' => array('ok', 'error', 'meta'), 'properties' => array('ok' => array('type' => 'boolean', 'enum' => array(false)), 'error' => array('type' => 'object', 'required' => array('code', 'message', 'details'), 'properties' => array('code' => array('type' => 'string'), 'message' => array('type' => 'string'), 'details' => array('type' => 'object'))), 'meta' => array('type' => 'object'))),
            )), 'paths' => array());
        foreach (self::operations() as $operation) {
            $parameters = array();
            preg_match_all('/\{(\w+)\}/', $operation['path'], $matches);
            $pathDescriptions = array(
                'class' => 'Класс объекта.',
                'target' => 'Объект или объект.свойство.',
                'property' => 'Объект.свойство.',
                'script' => 'ID или название сценария.',
                'event' => 'Имя события.',
                'id' => 'ID записи.',
                'module' => 'Имя установленного модуля.',
            );
            foreach ($matches[1] as $name) $parameters[] = array('name' => $name, 'in' => 'path', 'required' => true, 'description' => $pathDescriptions[$name] ?? 'Сегмент пути.', 'schema' => $name === 'id' ? array('type' => 'integer', 'minimum' => 1) : array('type' => 'string', 'minLength' => 1));
            if ($operation['action'] === 'history') {
                $parameters[] = array('name' => 'period', 'in' => 'query', 'schema' => array('type' => 'string', 'default' => 'day'), 'description' => 'Часы числом либо day, 7day, week, 2week, month, year. Максимум 10 лет.');
                $parameters[] = array('name' => 'aggregate', 'in' => 'query', 'schema' => array('type' => 'string', 'enum' => array('max', 'min', 'count', 'sum', 'avg')));
            }
            if ($operation['action'] === 'messages' && $operation['method'] === 'GET') $parameters[] = array('name' => 'limit', 'in' => 'query', 'description' => 'Сколько последних сообщений вернуть.', 'schema' => array('type' => 'integer', 'minimum' => 1, 'maximum' => 1000, 'default' => 50));
            $dataSchema = self::responseSchema($operation['action']);
            $entry = array('operationId' => $operation['action'] . '_' . strtolower($operation['method']) . '_' . substr(sha1($operation['path']), 0, 6), 'summary' => $operation['summary'], 'tags' => array($operation['tag']), 'parameters' => $parameters,
                'responses' => array('200' => array('description' => 'Успех. Полезная нагрузка находится в data; meta содержит request_id, timestamp и duration_ms.', 'content' => array('application/json' => array('schema' => array('type' => 'object', 'required' => array('ok', 'data', 'meta'), 'properties' => array('ok' => array('type' => 'boolean', 'enum' => array(true)), 'data' => $dataSchema, 'meta' => array('type' => 'object'))))))));
            foreach (array(400 => 'invalid_json / invalid_path', 401 => 'token_required / invalid_token / token_expired / token_revoked / invalid_credentials / user_token_required', 403 => 'cross_origin_denied', 404 => 'not_found', 405 => 'method_not_allowed', 410 => 'gone', 413 => 'payload_too_large', 415 => 'unsupported_media_type', 422 => 'validation_failed', 429 => 'login_throttled', 500 => 'internal_error', 503 => 'unavailable') as $status => $description) $entry['responses'][(string)$status] = array('description' => $description, 'content' => array('application/json' => array('schema' => array('$ref' => '#/components/schemas/Error'))));
            if (str_starts_with($operation['action'], 'auth')) {
                $entry['security'] = in_array($operation['action'], array('authLogin', 'authPasskeyLoginOptions', 'authPasskeyLogin'), true) ? array() : array(array('bearerAuth' => array()), array('apiKey' => array()));
                $entry['description'] = $operation['action'] === 'authLogin'
                    ? 'Вход любого пользователя users с непустым паролем, без API-ключа и cookie. Три ошибки блокируют IP на 15 минут. Токен действует час без HTTP-запросов, максимум 12 часов. expires_at и absolute_expires_at — Unix timestamp. Пароли длиннее 1024 байт отклоняются. В user возвращаются id, username, name, is_admin, linked_object и object с классом. Секрет выдаётся только здесь.'
                    : 'Требуется пользовательский токен mdmu_, постоянный ключ интеграции и cookie администратора не подходят. Истечение: HTTP 401 token_expired; выход, смена пароля/логина или удаление пользователя: 401 token_revoked. details.reauthenticate=true означает необходимость нового входа.';
                if (in_array($operation['action'], array('authPasskeyLoginOptions', 'authPasskeyLogin'), true)) $entry['description'] = 'Публичный вход WebAuthn без пользовательского токена. Требуется одноразовый challenge и подтверждение устройства.';
            }
            if ($operation['body'] !== null) $entry['requestBody'] = array('required' => true, 'content' => array('application/json' => array('schema' => $operation['body'], 'example' => $operation['example'])));
            if ($operation['action'] === 'module') $entry['description'] = 'Совместимый вызов module::api($params). Дополнительные сегменты после имени модуля доступны в params.request. Query и JSON передаются модулю; результат определяется модулем. Схемы произвольного стороннего модуля ядру неизвестны.';
            $spec['paths'][$operation['path']][strtolower($operation['method'])] = $entry;
        }
        return $spec;
    }

    private static function responseSchema(string $action): array|\stdClass
    {
        $room = array('type' => 'object', 'properties' => array('id' => array('type' => 'integer'), 'title' => array('type' => 'string'), 'priority' => array('type' => 'integer'), 'object' => array('type' => 'string'), 'roomIcon' => array('type' => 'string')));
        $entity = array('type' => 'object', 'nullable' => true, 'required' => array('id', 'title'), 'properties' => array('id' => array('type' => 'integer'), 'title' => array('type' => 'string')));
        $object = $entity;
        $object['properties']['class'] = $entity;
        $user = array('type' => 'object', 'required' => array('id', 'username', 'name', 'is_admin', 'linked_object', 'object'), 'properties' => array(
            'id' => array('type' => 'integer'), 'username' => array('type' => 'string'), 'name' => array('type' => 'string'), 'is_admin' => array('type' => 'boolean'),
            'linked_object' => array('type' => 'string', 'nullable' => true), 'object' => $object));
        $session = array('user' => $user, 'expires_at' => array('type' => 'integer', 'format' => 'int64'), 'absolute_expires_at' => array('type' => 'integer', 'format' => 'int64'), 'idle_timeout' => array('type' => 'integer', 'enum' => array(3600)));
        return match ($action) {
            'authLogin', 'authPasskeyLogin' => array('type' => 'object', 'required' => array_merge(array_keys($session), array('access_token', 'token_type')), 'properties' => $session + array('access_token' => array('type' => 'string'), 'token_type' => array('type' => 'string', 'enum' => array('Bearer')))),
            'authMe' => array('type' => 'object', 'required' => array_keys($session), 'properties' => $session),
            'authLogout' => array('type' => 'object', 'required' => array('logged_out'), 'properties' => array('logged_out' => array('type' => 'boolean', 'enum' => array(true)))),
            'authPasskeyLoginOptions', 'authPasskeyRegisterOptions' => array('type' => 'object', 'required' => array('publicKey'), 'properties' => array('publicKey' => array('type' => 'object', 'additionalProperties' => true))),
            'authPasskeyList', 'authPasskeyRegister', 'authPasskeyDelete' => array('type' => 'object', 'required' => array('keys'), 'properties' => array('keys' => array('type' => 'array', 'items' => array('type' => 'object', 'properties' => array('id' => array('type' => 'integer'), 'name' => array('type' => 'string'), 'created_at' => array('type' => 'integer'), 'last_used_at' => array('type' => 'integer', 'nullable' => true), 'active' => array('type' => 'boolean')))))),
            'objects' => array('type' => 'array', 'items' => array('type' => 'object', 'additionalProperties' => true)),
            'rooms' => array('type' => 'array', 'items' => $room), 'roomGet', 'roomSave' => $room,
            'roomOrder', 'roomDelete', 'dataSet', 'modulePropertySet' => array('type' => 'object', 'additionalProperties' => true),
            'event' => array('type' => 'object', 'properties' => array('event_id' => array('type' => 'integer'), 'event_name' => array('type' => 'string'), 'params' => array('type' => 'object'))),
            default => new \stdClass(),
        };
    }
}
