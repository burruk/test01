<?php
/**
 * Тестовый скрипт для проверки API tasks.
 * Запуск: php test-api.php        — вывод в консоль
 *         php test-api.php --html — HTML-отчёт (читаемый в браузере)
 * URL: BASE_URL
 */

declare(strict_types=1);

const BASE_URL = 'https://super-lasers.ru/api/tasks';

$tests = [];
$passed = 0;
$failed = 0;
$htmlMode = (isset($argv) && in_array('--html', $argv, true)) || !empty($_GET['html']);

/** Добавляет параметр для обхода кэша (важно при запуске через браузер). */
function addNoCache(string $url): string
{
    $sep = str_contains($url, '?') ? '&' : '?';
    return $url . $sep . '_=' . (string) (microtime(true) * 10000);
}

function request(string $method, string $url, ?array $body = null): array
{
    if ($method === 'GET') {
        $url = addNoCache($url);
    }
    $ch = curl_init($url);
    $headers = [
        'Content-Type: application/json; charset=utf-8',
        'Cache-Control: no-cache, no-store, must-revalidate',
        'Pragma: no-cache',
    ];
    $sentBody = null;
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_TIMEOUT => 10,
        CURLOPT_FRESH_CONNECT => true,
    ]);
    if ($body !== null && in_array($method, ['POST', 'PUT'], true)) {
        $sentBody = json_encode($body, JSON_UNESCAPED_UNICODE);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $sentBody);
    }
    $response = curl_exec($ch);
    $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $data = $response ? json_decode($response, true) : null;
    return [
        'code' => $httpCode,
        'body' => $data ?? $response,
        'request' => ['method' => $method, 'url' => $url, 'body' => $body, 'raw' => $sentBody],
    ];
}

function rawRequest(string $method, string $url, string $rawBody): array
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
        CURLOPT_POSTFIELDS => $rawBody,
        CURLOPT_TIMEOUT => 10,
    ]);
    $response = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return [
        'code' => $code,
        'body' => $response ? json_decode($response, true) : null,
        'request' => ['method' => $method, 'url' => $url, 'body' => null, 'raw' => $rawBody],
    ];
}

function test(string $name, callable $fn): void
{
    global $tests, $passed, $failed;
    try {
        $result = $fn();
        $ok = $result['ok'] ?? false;
        $tests[] = [
            'name' => $name,
            'ok' => $ok,
            'msg' => $result['msg'] ?? '',
            'request' => $result['request'] ?? null,
            'response' => $result['response'] ?? $result['detail'] ?? null,
            'code' => $result['code'] ?? null,
        ];
        $ok ? $passed++ : $failed++;
    } catch (Throwable $e) {
        $tests[] = ['name' => $name, 'ok' => false, 'msg' => $e->getMessage(), 'request' => null, 'response' => null, 'code' => null];
        $failed++;
    }
}

// --- Тесты ---

$tr = function ($r, bool $ok, string $msg = '') {
    return [
        'ok' => $ok,
        'msg' => $msg ?: ($ok ? 'OK' : "HTTP {$r['code']}"),
        'request' => $r['request'] ?? null,
        'response' => $r['body'],
        'code' => $r['code'],
    ];
};

test('Список задач — базовый запрос возвращает дерево', function () use ($tr) {
    $r = request('GET', BASE_URL);
    return $tr($r, $r['code'] === 200 && isset($r['body']['tasks']) && is_array($r['body']['tasks']));
});

test('Параметр deleted=1 — список включает удалённые', function () use ($tr) {
    $create = request('POST', BASE_URL, ['title' => 'На удаление ' . time(), 'status' => 'new']);
    $id = $create['body']['id'] ?? null;
    if (!$id) return $tr($create, false, '');
    request('DELETE', BASE_URL . '/' . $id);
    $r = request('GET', BASE_URL . '?deleted=1');
    $ok = $r['code'] === 200 && isset($r['body']['tasks']);
    if ($ok) {
        $hasDeleted = false;
        $check = function ($tasks) use (&$check, &$hasDeleted) {
            foreach ($tasks as $t) {
                if (!empty($t['deleted_at'])) $hasDeleted = true;
                if (!empty($t['children'])) $check($t['children']);
            }
        };
        $check($r['body']['tasks']);
        $ok = $hasDeleted;
    }
    return $tr($r, $ok, $ok ? 'OK (есть deleted_at)' : '');
});

test('Параметр deleted=2 — список только удалённых', function () use ($tr) {
    $create = request('POST', BASE_URL, ['title' => 'Только deleted ' . time(), 'status' => 'new']);
    $id = $create['body']['id'] ?? null;
    if (!$id) return $tr($create, false, '');
    request('DELETE', BASE_URL . '/' . $id);
    $r = request('GET', BASE_URL . '?deleted=2');
    $ok = $r['code'] === 200 && isset($r['body']['tasks']);
    if ($ok && !empty($r['body']['tasks'])) {
        $allDeleted = true;
        $check = function ($tasks) use (&$check, &$allDeleted) {
            foreach ($tasks as $t) {
                if (empty($t['deleted_at'])) $allDeleted = false;
                if (!empty($t['children'])) $check($t['children']);
            }
        };
        $check($r['body']['tasks']);
        $ok = $allDeleted;
    }
    return $tr($r, $ok, $ok ? 'OK (только deleted)' : '');
});

test('Без deleted — видны только активные задачи', function () use ($tr) {
    $r = request('GET', BASE_URL);
    $ok = $r['code'] === 200;
    if ($ok && !empty($r['body']['tasks'])) {
        $hasDeleted = false;
        $check = function ($tasks) use (&$check, &$hasDeleted) {
            foreach ($tasks as $t) {
                if (!empty($t['deleted_at'])) $hasDeleted = true;
                if (!empty($t['children'])) $check($t['children']);
            }
        };
        $check($r['body']['tasks']);
        $ok = !$hasDeleted;
    }
    return $tr($r, $ok, $ok ? 'OK' : '');
});

test('По id — удалённая возвращает 404 без ?deleted', function () use ($tr) {
    $create = request('POST', BASE_URL, ['title' => 'Удаляемая ' . time(), 'status' => 'draft']);
    $id = $create['body']['id'] ?? null;
    if (!$id) return $tr($create, false, '');
    request('DELETE', BASE_URL . '/' . $id);
    $r = request('GET', BASE_URL . '/' . $id);
    return $tr($r, $r['code'] === 404, $r['code'] === 404 ? 'OK (404)' : '');
});

test('По id — ?deleted=1 возвращает удалённую задачу', function () use ($tr) {
    $create = request('POST', BASE_URL, ['title' => 'Восстановимая ' . time(), 'status' => 'await']);
    $id = $create['body']['id'] ?? null;
    if (!$id) return $tr($create, false, '');
    request('DELETE', BASE_URL . '/' . $id);
    $r = request('GET', BASE_URL . '/' . $id . '?deleted=1');
    $ok = $r['code'] === 200 && isset($r['body']['task']) && !empty($r['body']['task']['deleted_at']);
    return $tr($r, $ok, $ok ? 'OK' : '');
});

test('По id — ?deleted=2 возвращает только удалённую', function () use ($tr) {
    $create = request('POST', BASE_URL, ['title' => 'Для deleted=2 ' . time(), 'status' => 'new']);
    $id = $create['body']['id'] ?? null;
    if (!$id) return $tr($create, false, '');
    request('DELETE', BASE_URL . '/' . $id);
    $r = request('GET', BASE_URL . '/' . $id . '?deleted=2');
    $ok = $r['code'] === 200 && isset($r['body']['task']) && !empty($r['body']['task']['deleted_at']);
    return $tr($r, $ok, $ok ? 'OK' : '');
});

test('Параметр deleted=true — работает как deleted=1', function () use ($tr) {
    $r = request('GET', BASE_URL . '?deleted=true');
    return $tr($r, $r['code'] === 200 && isset($r['body']['tasks']));
});

test('Параметр deleted=ONLY — работает как deleted=2 (без учёта регистра)', function () use ($tr) {
    $create = request('POST', BASE_URL, ['title' => 'For ONLY ' . time(), 'status' => 'new']);
    $id = $create['body']['id'] ?? null;
    if (!$id) return $tr($create, false, '');
    request('DELETE', BASE_URL . '/' . $id);
    $r = request('GET', BASE_URL . '?deleted=ONLY');
    $ok = $r['code'] === 200 && isset($r['body']['tasks']);
    if ($ok && !empty($r['body']['tasks'])) {
        $allDeleted = true;
        $check = function ($tasks) use (&$check, &$allDeleted) {
            foreach ($tasks as $t) {
                if (empty($t['deleted_at'])) $allDeleted = false;
                if (!empty($t['children'])) $check($t['children']);
            }
        };
        $check($r['body']['tasks']);
        $ok = $allDeleted;
    }
    return $tr($r, $ok, $ok ? 'OK' : '');
});

test('Создание задачи — валидный JSON', function () use ($tr) {
    $body = ['title' => 'Тест ' . date('H:i:s'), 'description' => 'Описание', 'status' => 'new'];
    $r = request('POST', BASE_URL, $body);
    $ok = $r['code'] === 201 && isset($r['body']['id']);
    return $tr($r, $ok, $ok ? 'OK (id=' . ($r['body']['id'] ?? '') . ')' : '');
});

test('Невалидный JSON — пропуск запятой между полями', function () use ($tr) {
    $r = rawRequest('POST', BASE_URL, '{"title":"test","description":"x""status":"new"}');
    return $tr($r, $r['code'] === 400 && isset($r['body']['error']) && str_contains($r['body']['error'] ?? '', 'JSON'));
});

test('Невалидный JSON — незакрытая фигурная скобка', function () use ($tr) {
    $r = rawRequest('POST', BASE_URL, '{"title":"test","status":"new"');
    return $tr($r, $r['code'] === 400 && isset($r['body']['error']));
});

test('Невалидный JSON — некорректная escape-последовательность', function () use ($tr) {
    $r = rawRequest('POST', BASE_URL, '{"title":"test\x","status":"new"}');
    return $tr($r, $r['code'] === 400 && isset($r['body']['error']));
});

test('Тело запроса — plain text вместо JSON', function () use ($tr) {
    $r = rawRequest('POST', BASE_URL, 'not json at all');
    return $tr($r, $r['code'] === 400 && isset($r['body']['error']));
});

test('Валидация — пустой объект {} без обязательного title', function () use ($tr) {
    $r = rawRequest('POST', BASE_URL, '{}');
    return $tr($r, $r['code'] === 400 && isset($r['body']['errors']['title']));
});

test('Валидация — заголовок не может быть пустой строкой', function () use ($tr) {
    $r = request('POST', BASE_URL, ['title' => '', 'description' => 'x', 'status' => 'draft']);
    return $tr($r, $r['code'] === 400 && isset($r['body']['errors']['title']));
});

test('Валидация — заголовок из одних пробелов отклоняется', function () use ($tr) {
    $r = request('POST', BASE_URL, ['title' => '   ', 'description' => 'x', 'status' => 'draft']);
    return $tr($r, $r['code'] === 400 && isset($r['body']['errors']['title']));
});

test('Валидация — отсутствие title при создании', function () use ($tr) {
    $r = request('POST', BASE_URL, ['description' => 'Без заголовка', 'status' => 'draft']);
    return $tr($r, $r['code'] === 400 && isset($r['body']['errors']['title']));
});

// --- Безопасность ---
test('SQL-инъекция — title с DROP TABLE сохраняется как текст (prepared stmt)', function () use ($tr) {
    $r = request('POST', BASE_URL, ['title' => "'; DROP TABLE tasks; --", 'status' => 'new']);
    $ok = $r['code'] === 201 && isset($r['body']['id']);
    if ($ok) {
        $get = request('GET', BASE_URL . '/' . $r['body']['id']);
        $t = $get['body']['task']['title'] ?? '';
        $ok = ($get['code'] === 200 && str_contains($t, 'DROP')); // строка сохранена, не выполнена
    }
    return $tr($r, $ok, $ok ? 'OK (строка как текст)' : '');
});

test('XSS — script в description удаляется при сохранении', function () use ($tr) {
    $r = request('POST', BASE_URL, ['title' => 'XSS test', 'description' => "<script>alert('XSS')</script>", 'status' => 'new']);
    $ok = $r['code'] === 201 && isset($r['body']['id']);
    if ($ok) {
        $get = request('GET', BASE_URL . '/' . $r['body']['id']);
        $d = $get['body']['task']['description'] ?? '';
        $ok = ($get['code'] === 200 && !str_contains($d, '<script>'));
    }
    return $tr($r, $ok, $ok ? 'OK (теги удалены)' : '');
});

test('XSS — script в title удаляется при сохранении', function () use ($tr) {
    $r = request('POST', BASE_URL, ['title' => '<img src=x onerror=alert(1)>', 'status' => 'new']);
    $ok = $r['code'] === 201 && isset($r['body']['id']);
    if ($ok) {
        $get = request('GET', BASE_URL . '/' . $r['body']['id']);
        $t = $get['body']['task']['title'] ?? '';
        $ok = ($get['code'] === 200 && !str_contains($t, '<img') && !str_contains($t, 'onerror'));
    }
    return $tr($r, $ok, $ok ? 'OK' : '');
});

test('Типы — title как число принимается (приводится к строке)', function () use ($tr) {
    $r = request('POST', BASE_URL, ['title' => 12345, 'status' => 'new']);
    $ok = $r['code'] === 201 && isset($r['body']['id']);
    if ($ok) {
        $get = request('GET', BASE_URL . '/' . $r['body']['id']);
        $ok = ($get['code'] === 200 && ($get['body']['task']['title'] ?? '') === '12345');
    }
    return $tr($r, $ok, $ok ? 'OK' : '');
});

test('Типы — user_id не число возвращает 400', function () use ($tr) {
    $r = request('POST', BASE_URL, ['title' => 'Задача', 'user_id' => 'not_an_int', 'status' => 'new']);
    return $tr($r, $r['code'] === 400 && isset($r['body']['errors']['user_id']));
});

test('Типы — parent_id не число возвращает 400', function () use ($tr) {
    $r = request('POST', BASE_URL, ['title' => 'Задача', 'parent_id' => 'abc', 'status' => 'new']);
    return $tr($r, $r['code'] === 400 && isset($r['body']['errors']['parent_id']));
});

test('Длина — title > 500 символов возвращает 400', function () use ($tr) {
    $r = request('POST', BASE_URL, ['title' => str_repeat('x', 501), 'status' => 'new']);
    return $tr($r, $r['code'] === 400 && isset($r['body']['errors']['title']));
});

test('Длина — description > 10000 символов возвращает 400', function () use ($tr) {
    $r = request('POST', BASE_URL, ['title' => 'Задача', 'description' => str_repeat('y', 10001), 'status' => 'new']);
    return $tr($r, $r['code'] === 400 && isset($r['body']['errors']['description']));
});

test('Длина — title 500 и description 10000 допустимы', function () use ($tr) {
    $r = request('POST', BASE_URL, ['title' => str_repeat('a', 500), 'description' => str_repeat('b', 10000), 'status' => 'new']);
    return $tr($r, $r['code'] === 201 && isset($r['body']['id']));
});

test('Статус — неизвестное значение отклоняется', function () use ($tr) {
    $r = request('POST', BASE_URL, ['title' => 'Задача', 'description' => 'x', 'status' => 'invalid_status']);
    return $tr($r, $r['code'] === 400 && isset($r['body']['errors']['status']));
});

test('Статус — верхний регистр NEW приводится к new', function () use ($tr) {
    $r = request('POST', BASE_URL, ['title' => 'Задача NEW', 'status' => 'NEW']);
    $ok = $r['code'] === 201 && isset($r['body']['id']);
    if ($ok) {
        $get = request('GET', BASE_URL . '/' . $r['body']['id']);
        $ok = ($get['code'] === 200 && ($get['body']['task']['status'] ?? '') === 'new');
    }
    return $tr($r, $ok, $ok ? 'OK (status=new)' : '');
});

test('Статус — DRAFT в любом регистре сохраняется как draft', function () use ($tr) {
    $r = request('POST', BASE_URL, ['title' => 'Задача DRAFT', 'status' => 'DRAFT']);
    $ok = $r['code'] === 201 && isset($r['body']['id']);
    if ($ok) {
        $get = request('GET', BASE_URL . '/' . $r['body']['id']);
        $ok = ($get['code'] === 200 && ($get['body']['task']['status'] ?? '') === 'draft');
    }
    return $tr($r, $ok, $ok ? 'OK (status=draft)' : '');
});

test('Иерархия — создание подзадачи через parent_id', function () use ($tr) {
    $parent = request('POST', BASE_URL, ['title' => 'Родитель ' . time(), 'status' => 'new']);
    $parentId = $parent['body']['id'] ?? null;
    if (!$parentId) return $tr($parent, false, 'Не удалось создать родителя');
    $r = request('POST', BASE_URL, ['title' => 'Дочерняя задача', 'parent_id' => $parentId, 'status' => 'new']);
    $ok = $r['code'] === 201 && isset($r['body']['id']);
    if ($ok) {
        $get = request('GET', BASE_URL . '/' . $r['body']['id']);
        $ok = ($get['code'] === 200 && ($get['body']['task']['parent_id'] ?? null) == $parentId);
    }
    return $tr($r, $ok, $ok ? 'OK (parent_id=' . $parentId . ')' : '');
});

test('Родитель — нельзя добавить дочь к удалённому родителю', function () use ($tr) {
    $parent = request('POST', BASE_URL, ['title' => 'Удаляемый родитель ' . time(), 'status' => 'new']);
    $parentId = $parent['body']['id'] ?? null;
    if (!$parentId) return $tr($parent, false, '');
    request('DELETE', BASE_URL . '/' . $parentId);
    $r = request('POST', BASE_URL, ['title' => 'Дочерняя', 'parent_id' => $parentId, 'status' => 'new']);
    $ok = $r['code'] === 400 && isset($r['body']['error']) && str_contains($r['body']['error'] ?? '', 'удалена');
    return $tr($r, $ok, $ok ? 'OK (ошибка про удалённого)' : '');
});

test('Родитель — несуществующий parent_id возвращает ошибку', function () use ($tr) {
    $r = request('POST', BASE_URL, ['title' => 'Дочерняя', 'parent_id' => 999999, 'status' => 'new']);
    $ok = $r['code'] === 400 && isset($r['body']['error']) && str_contains($r['body']['error'] ?? '', 'не найдена');
    return $tr($r, $ok, $ok ? 'OK' : '');
});

test('Дерево — у родителя отображается массив children', function () use ($tr) {
    $parent = request('POST', BASE_URL, ['title' => 'Родитель для children ' . time(), 'status' => 'new']);
    $parentId = $parent['body']['id'] ?? null;
    if (!$parentId) return $tr($parent, false, '');
    request('POST', BASE_URL, ['title' => 'Дочерняя 1', 'parent_id' => $parentId, 'status' => 'new']);
    request('POST', BASE_URL, ['title' => 'Дочерняя 2', 'parent_id' => $parentId, 'status' => 'draft']);
    $r = request('GET', BASE_URL . '/' . $parentId);
    $ok = $r['code'] === 200 && isset($r['body']['task']['children']) && count($r['body']['task']['children']) >= 2;
    return $tr($r, $ok, $ok ? 'OK (children=' . count($r['body']['task']['children']) . ')' : '');
});

test('Список — каждая задача имеет поле children', function () use ($tr) {
    $r = request('GET', BASE_URL);
    $ok = $r['code'] === 200 && isset($r['body']['tasks']);
    if ($ok && !empty($r['body']['tasks'])) {
        $first = $r['body']['tasks'][0];
        $ok = array_key_exists('children', $first);
    }
    return $tr($r, $ok, $ok ? 'OK (есть children)' : '');
});

test('Статус — значение вне enum (completed) отклоняется', function () use ($tr) {
    $r = request('POST', BASE_URL, ['title' => 'Задача', 'status' => 'completed']);
    return $tr($r, $r['code'] === 400 && isset($r['body']['errors']['status']));
});

test('Маршрут — буквенный id возвращает 400', function () use ($tr) {
    $r = request('GET', BASE_URL . '/abc');
    return $tr($r, $r['code'] === 400 && isset($r['body']['error']) && str_contains($r['body']['error'] ?? '', 'целым числом'));
});

test('Маршрут — отрицательный id возвращает 400', function () use ($tr) {
    $r = request('GET', BASE_URL . '/-1');
    return $tr($r, $r['code'] === 400 && isset($r['body']['error']));
});

test('Маршрут — id = 0 возвращает 400', function () use ($tr) {
    $r = request('GET', BASE_URL . '/0');
    return $tr($r, $r['code'] === 400 && isset($r['body']['error']));
});

test('Обновление — буквенный id возвращает 400', function () use ($tr) {
    $r = request('PUT', BASE_URL . '/abc', ['title' => 'Test']);
    return $tr($r, $r['code'] === 400 && isset($r['body']['error']));
});

test('Обновление — недопустимый статус при PUT', function () use ($tr) {
    $r = request('PUT', BASE_URL . '/1', ['title' => 'Задача', 'status' => 'wrong_enum']);
    return $tr($r, $r['code'] === 400 && isset($r['body']['errors']['status']));
});

test('PUT — user_id не число возвращает 400', function () use ($tr) {
    $r = request('PUT', BASE_URL . '/1', ['user_id' => 'not_an_int']);
    return $tr($r, $r['code'] === 400 && isset($r['body']['errors']['user_id']));
});

test('Обновление — пустое тело без полей', function () use ($tr) {
    $r = request('PUT', BASE_URL . '/1', []);
    return $tr($r, $r['code'] === 400 && isset($r['body']['error']));
});

test('Чтение — получение задачи по id', function () use ($tr) {
    $r = request('GET', BASE_URL . '/1');
    return $tr($r, $r['code'] === 200 && isset($r['body']['task']));
});

test('Чтение — несуществующий id возвращает 404', function () use ($tr) {
    $r = request('GET', BASE_URL . '/99999');
    return $tr($r, $r['code'] === 404 && isset($r['body']['success']) && $r['body']['success'] === false);
});

test('Обновление — частичное изменение полей', function () use ($tr) {
    $r = request('PUT', BASE_URL . '/1', ['title' => 'Обновлённый заголовок', 'status' => 'processing']);
    return $tr($r, $r['code'] === 200 && isset($r['body']['success']));
});

test('PUT — нельзя назначить удалённого родителя', function () use ($tr) {
    $parent = request('POST', BASE_URL, ['title' => 'Родитель для PUT ' . time(), 'status' => 'new']);
    $parentId = $parent['body']['id'] ?? null;
    if (!$parentId) return $tr($parent, false, '');
    request('DELETE', BASE_URL . '/' . $parentId);
    $child = request('POST', BASE_URL, ['title' => 'Дочерняя для PUT', 'status' => 'new']);
    $childId = $child['body']['id'] ?? null;
    if (!$childId) return $tr($child, false, '');
    $r = request('PUT', BASE_URL . '/' . $childId, ['parent_id' => $parentId]);
    $ok = $r['code'] === 400 && isset($r['body']['error']) && str_contains($r['body']['error'] ?? '', 'удалена');
    return $tr($r, $ok, $ok ? 'OK' : '');
});

test('PUT — нельзя назначить несуществующего родителя', function () use ($tr) {
    $r = request('PUT', BASE_URL . '/1', ['parent_id' => 999999]);
    $ok = $r['code'] === 400 && isset($r['body']['error']) && str_contains($r['body']['error'] ?? '', 'не найдена');
    return $tr($r, $ok, $ok ? 'OK' : '');
});

// --- Вывод ---

function ddFormat($data): string
{
    if ($data === null) return 'null';
    if (is_array($data) || is_object($data)) {
        return var_export($data, true);
    }
    return var_export($data, true);
}

function renderTest(array $t, bool $html): string
{
    $req = $t['request'] ?? null;
    $method = $req['method'] ?? '?';
    $url = $req['url'] ?? '?';
    $params = $req['body'] ?? $req['raw'] ?? null;
    $resp = $t['response'];
    $code = $t['code'] ?? '?';

    $icon = $t['ok'] ? '✓' : '✗';
    $paramsDd = $params === null || $params === ''
        ? 'null'
        : (is_string($params) ? var_export($params, true) : ddFormat($params));

    $decoded = is_string($resp) && trim($resp) !== '' ? json_decode($resp, true) : null;
    $respDd = ($decoded !== null)
        ? ddFormat($decoded)
        : ddFormat($resp);

    if (is_string($respDd) && strlen($respDd) > 400 && (str_contains($respDd, '<!DOCTYPE') || str_contains($respDd, '<html'))) {
        $respDd = substr($respDd, 0, 250) . "\n... (HTML ответ обрезан)";
    }

    if ($html) {
        $cls = $t['ok'] ? 'ok' : 'fail';
        $out = "<div class='test {$cls}'>";
        $out .= "<div class='test-name'><strong>{$icon} {$t['name']}</strong></div>";
        $out .= "<div class='section'><strong>url</strong> <code>{$method}</code> " . htmlspecialchars($url) . "</div>";
        $out .= "<div class='section'><strong>json_decode(</strong><pre>" . htmlspecialchars($paramsDd) . "</pre><strong>)</strong></div>";
        $out .= "<div class='section'><strong>ответ</strong> <span class='http'>(HTTP {$code})</span><pre>" . htmlspecialchars($respDd) . "</pre></div>";
        $out .= "</div><hr>";
        return $out;
    }

    $out = "{$icon} {$t['name']}\n\n";
    $out .= "url {$method} {$url}\n\n";
    $out .= "json_decode(\n{$paramsDd}\n)\n\n";
    $out .= "ответ:\n{$respDd}\n";
    return $out;
}

if ($htmlMode) {
    if (php_sapi_name() !== 'cli') {
        header('Content-Type: text/html; charset=utf-8');
    }
    echo "<!DOCTYPE html><html><head><meta charset='utf-8'><title>API Test</title>";
    echo "<style>body{font-family:monospace;margin:24px;font-size:14px;line-height:1.6}";
    echo ".test{padding:20px 0}.test.fail .test-name{color:#c00}.test.ok .test-name{color:#060}";
    echo ".test-name{margin-bottom:16px;font-size:15px}";
    echo ".section{margin:16px 0;padding:8px 0}.section strong{color:#333}";
    echo "pre{background:#f8f8f8;padding:12px;overflow:auto;border:1px solid #ddd;margin:6px 0;font-size:13px}";
    echo "code{background:#eee;padding:2px 6px;border-radius:3px}.http{color:#666;font-size:12px}";
    echo "hr{margin:32px 0;border:none;border-top:1px solid #ccc}</style></head><body>";
    echo "<h1>API Tasks</h1><p>" . htmlspecialchars(BASE_URL) . "</p><hr>";
    foreach ($tests as $t) {
        echo renderTest($t, true);
    }
    echo "<p><strong>Итого: {$passed} passed, {$failed} failed</strong></p></body></html>";
} else {
    echo "\n" . str_repeat('=', 60) . "\n  API Tasks  •  " . BASE_URL . "\n" . str_repeat('=', 60) . "\n\n";
    foreach ($tests as $t) {
        echo renderTest($t, false);
        echo str_repeat('-', 60) . "\n\n";
    }
    echo "Итого: {$passed} passed, {$failed} failed\n\n";
}
