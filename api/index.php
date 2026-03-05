<?php
/**
 * REST API для управления задачами (To-Do List).
 * Эндпоинт: /api/tasks или /api/tasks/{id}
 * id опционален: не нужен для POST (create) и GET (list).
 *
 * POST   /api/tasks      — создание
 * GET    /api/tasks      — список всех
 * GET    /api/tasks/1    — одна задача
 * PUT    /api/tasks/1    — обновление
 * DELETE /api/tasks/1    — удаление
 */

declare(strict_types=1);

// --- Database ---
class Database
{
    private static ?PDO $instance = null;
    private const VALID_STATUSES = ['draft', 'new', 'processing', 'await', 'done'];

    /**
     * Возвращает подключение к БД (singleton).
     * @throws RuntimeException если config.json не найден или невалиден
     */
    public static function getConnection(): PDO
    {
        if (self::$instance === null) {
            $configPath = __DIR__ . '/config.json';
            if (!file_exists($configPath)) {
                throw new RuntimeException('config.json не найден');
            }
            $config = json_decode(file_get_contents($configPath), true);
            if (json_last_error() !== JSON_ERROR_NONE) {
                throw new RuntimeException('Неверный формат config.json');
            }
            $db = $config['db'] ?? [];
            $dsn = sprintf(
                'mysql:host=%s;port=%d;dbname=%s;charset=%s',
                $db['host'] ?? 'localhost',
                (int)($db['port'] ?? 3306),
                $db['database'] ?? '',
                $db['charset'] ?? 'utf8mb4'
            );
            self::$instance = new PDO(
                $dsn,
                $db['username'] ?? 'root',
                $db['password'] ?? '',
                [
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                    PDO::ATTR_STRINGIFY_FETCHES => true,
                ]
            );
        }
        return self::$instance;
    }

    /** Проверяет, допустим ли статус. */
    public static function isValidStatus(string $status): bool
    {
        return in_array($status, self::VALID_STATUSES, true);
    }

    /** Возвращает список допустимых статусов. */
    public static function getValidStatuses(): array
    {
        return self::VALID_STATUSES;
    }
}

// --- TaskRepository ---
class TaskRepository
{
    public function __construct(private PDO $pdo) {}

    /**
     * Создаёт новую задачу.
     * @param array $data title (обяз.), description, status, user_id, parent_id
     * @return int id созданной задачи
     */
    public function create(array $data): int
    {
        $stmt = $this->pdo->prepare('INSERT INTO tasks (user_id, parent_id, title, description, status) VALUES (:user_id, :parent_id, :title, :description, :status)');
        $stmt->execute([
            ':user_id' => $data['user_id'] ?? null,
            ':parent_id' => $data['parent_id'] ?? null,
            ':title' => $data['title'],
            ':description' => $data['description'] ?? null,
            ':status' => $data['status'] ?? 'draft',
        ]);
        return (int) $this->pdo->lastInsertId();
    }

    /**
     * Возвращает все задачи (плоский список).
     * @param int $deleted 0 — только неудалённые, 1 — все, 2 — только удалённые
     */
    public function findAll(int $deleted = 0): array
    {
        $where = match ($deleted) {
            1 => '',
            2 => ' WHERE deleted_at IS NOT NULL',
            default => ' WHERE deleted_at IS NULL',
        };
        return $this->pdo->query('SELECT id, user_id, parent_id, title, description, status, created_at, updated_at, deleted_at FROM tasks' . $where . ' ORDER BY parent_id, id')->fetchAll();
    }

    /**
     * Возвращает одну задачу по id или null.
     * @param int $deleted 0 — только неудалённые, 1 — показывать и удалённые
     */
    public function findById(int $id, int $deleted = 0): ?array
    {
        $where = $deleted === 1
            ? 'id = :id'
            : 'id = :id AND deleted_at IS NULL';
        $stmt = $this->pdo->prepare('SELECT id, user_id, parent_id, title, description, status, created_at, updated_at, deleted_at FROM tasks WHERE ' . $where);
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    /** Возвращает прямых потомков задачи (parent_id = $parentId). */
    public function findChildren(int $parentId): array
    {
        $stmt = $this->pdo->prepare('SELECT id, user_id, parent_id, title, description, status, created_at, updated_at, deleted_at FROM tasks WHERE parent_id = :parent_id AND deleted_at IS NULL ORDER BY id');
        $stmt->execute([':parent_id' => $parentId]);
        return $stmt->fetchAll();
    }

    /** Рекурсивно добавляет в задачу массив children с потомками. */
    private function attachChildren(array $task, array $allById): array
    {
        $task['children'] = [];
        foreach ($allById as $t) {
            if (($t['parent_id'] ?? null) == $task['id']) {
                $task['children'][] = $this->attachChildren($t, $allById);
            }
        }
        return $task;
    }

    /** Возвращает дерево задач: корневые (parent_id IS NULL) с вложенным массивом children. @param int $deleted 0|1|2 */
    public function findAllWithChildren(int $deleted = 0): array
    {
        $all = $this->findAll($deleted);
        $result = [];
        foreach ($all as $t) {
            if (($t['parent_id'] ?? null) === null) {
                $result[] = $this->attachChildren($t, $all);
            }
        }
        return $result;
    }

    /** Возвращает задачу по id с массивом children. @param int $deleted 0|1|2 */
    public function findByIdWithChildren(int $id, int $deleted = 0): ?array
    {
        $task = $this->findById($id, $deleted);
        if ($task === null) return null;
        $all = $this->findAll($deleted);
        return $this->attachChildren($task, $all);
    }

    /**
     * Обновляет задачу. Обновляются только переданные поля.
     * @param array $data title, description, status, user_id, parent_id
     */
    public function update(int $id, array $data): bool
    {
        $updates = [];
        $params = [':id' => $id];
        $fields = ['title', 'description', 'status', 'user_id', 'parent_id'];
        foreach ($fields as $f) {
            if (!array_key_exists($f, $data)) continue;
            $updates[] = "{$f} = :{$f}";
            $params[":{$f}"] = $data[$f];
        }
        if (empty($updates)) return false;
        $stmt = $this->pdo->prepare('UPDATE tasks SET ' . implode(', ', $updates) . ' WHERE id = :id');
        $stmt->execute($params);
        return $stmt->rowCount() > 0;
    }

    /**
     * Мягкое удаление задачи и всех её дочерних (рекурсивно).
     * Устанавливает deleted_at = NOW() для задачи и всех подзадач.
     * @return bool true, если задача была удалена (или уже удалена)
     */
    public function delete(int $id): bool
    {
        $children = $this->findChildren($id);
        foreach ($children as $child) {
            $this->delete((int) $child['id']);
        }
        $stmt = $this->pdo->prepare('UPDATE tasks SET deleted_at = NOW() WHERE id = :id AND deleted_at IS NULL');
        $stmt->execute([':id' => $id]);
        return $stmt->rowCount() > 0;
    }
}

// --- Helpers ---

/** Приводит значение к строке (для title/description). Защита от неверных типов. */
function toUtf8String(mixed $value): string
{
    if ($value === null || $value === '') return '';
    if (is_scalar($value)) return (string) $value;
    return '';
}

/** Очищает строку: тип, trim, strip_tags. Для null/empty возвращает null. */
function sanitizeString(mixed $value): ?string
{
    $s = toUtf8String($value);
    if ($s === '') return null;
    $s = strip_tags(trim($s));
    return $s === '' ? null : $s;
}

/** Санитизирует строку: убирает HTML/скрипты. Не обрезает — длина проверяется отдельно. */
function sanitizeForStorage(mixed $value): string
{
    $s = toUtf8String($value);
    return strip_tags(trim($s));
}

/** Проверяет длину строки. Возвращает ошибку или null. */
function validateMaxLength(string $value, int $max, string $fieldName): ?string
{
    $len = mb_strlen($value);
    if ($len <= $max) return null;
    return "Поле {$fieldName} не должно превышать {$max} символов (получено {$len})";
}

/** Валидирует и приводит user_id/parent_id к int. Возвращает [value, error]. */
function parseOptionalInt(mixed $value, string $fieldName): array
{
    if ($value === null || $value === '') return [null, null];
    $v = filter_var($value, FILTER_VALIDATE_INT);
    if ($v === false) return [null, "Поле {$fieldName} должно быть целым числом"];
    return [$v, null];
}

/**
 * Валидирует входные данные задачи. status приводится к нижнему регистру.
 * Строки: типы проверяются, HTML/скрипты удаляются (XSS). Числа: жёсткая валидация.
 * @return array{valid: bool, data: array, errors: array}
 */
function validateTaskInput(array $input, bool $requireTitle = true): array
{
    $errors = [];
    $data = [];
    $hasTitle = array_key_exists('title', $input);
    $titleRaw = $input['title'] ?? '';
    if ($requireTitle && !$hasTitle) {
        $errors['title'] = 'Поле title обязательно';
    } elseif (is_array($titleRaw) || (is_object($titleRaw) && !method_exists($titleRaw, '__toString'))) {
        $errors['title'] = 'Поле title должно быть строкой';
    } else {
        $title = sanitizeForStorage($titleRaw);
        if ($requireTitle && $title === '') {
            $errors['title'] = 'Поле title не должно быть пустым';
        } else {
            $lenErr = validateMaxLength($title, 500, 'title');
            if ($lenErr !== null) $errors['title'] = $lenErr;
            $data['title'] = $title;
        }
    }
    $maxDescLen = 10000;
    $descRaw = $input['description'] ?? null;
    if (is_array($descRaw) || (is_object($descRaw) && !method_exists($descRaw, '__toString'))) {
        $data['description'] = null;
    } else {
        $desc = sanitizeString($descRaw);
        if ($desc !== null) {
            $lenErr = validateMaxLength($desc, $maxDescLen, 'description');
            if ($lenErr !== null) $errors['description'] = $lenErr;
        }
        $data['description'] = $desc;
    }
    $status = isset($input['status']) ? mb_strtolower(trim(toUtf8String($input['status']))) : null;
    if ($status !== null && $status !== '') {
        if (!Database::isValidStatus($status)) {
            $errors['status'] = 'Недопустимый статус. Допустимые: ' . implode(', ', Database::getValidStatuses());
        } else {
            $data['status'] = $status;
        }
    }
    [$uid, $uidErr] = parseOptionalInt($input['user_id'] ?? null, 'user_id');
    if ($uidErr !== null) $errors['user_id'] = $uidErr;
    $data['user_id'] = $uid;
    [$pid, $pidErr] = parseOptionalInt($input['parent_id'] ?? null, 'parent_id');
    if ($pidErr !== null) $errors['parent_id'] = $pidErr;
    $data['parent_id'] = $pid;
    return ['valid' => empty($errors), 'data' => $data, 'errors' => $errors];
}

/**
 * Проверяет parent_id: родитель должен существовать и не быть удалён.
 * @return ?string сообщение об ошибке или null
 */
function validateParentId(?int $parentId, TaskRepository $repo): ?string
{
    if ($parentId === null || $parentId <= 0) return null;
    $parent = $repo->findById($parentId, 1);
    if ($parent === null) return 'Родительская задача не найдена';
    if (!empty($parent['deleted_at'])) return 'Родительская задача удалена — нельзя добавить дочернюю';
    return null;
}

/** Проверяет id: только целое положительное число. */
function validateId(mixed $id): ?int
{
    if ($id === null || $id === '') return null;
    $id = filter_var($id, FILTER_VALIDATE_INT);
    return ($id !== false && $id > 0) ? $id : null;
}

/** Нормализует задачу для JSON: DateTime → строка (значение из БД не меняется). */
function normalizeTask(array $task): array
{
    foreach (['created_at', 'updated_at', 'deleted_at'] as $key) {
        if (!array_key_exists($key, $task)) continue;
        $v = $task[$key];
        if ($v instanceof \DateTimeInterface) {
            $task[$key] = $v->format('Y-m-d H:i:s');
        }
    }
    return $task;
}

/** Рекурсивно нормализует дерево задач (включая children). */
function normalizeTaskTree(array $tasks): array
{
    $result = [];
    foreach ($tasks as $t) {
        $t = normalizeTask($t);
        if (!empty($t['children'])) {
            $t['children'] = normalizeTaskTree($t['children']);
        }
        $result[] = $t;
    }
    return $result;
}

/** Отправляет JSON-ответ с указанным HTTP-кодом. */
function jsonResponse(array $data, int $code = 200): void
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
}

/** Читает тело запроса как JSON или form-urlencoded. При ошибке JSON возвращает ['__json_error' => ...]. */
function getRequestBody(): array
{
    $raw = file_get_contents('php://input');
    if ($raw === '' || $raw === false) return $_POST;
    $trimmed = trim($raw);
    if ($trimmed !== '' && ($trimmed[0] === '{' || $trimmed[0] === '[')) {
        $json = json_decode($raw, true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            return ['__json_error' => 'Неверный формат JSON: ' . json_last_error_msg()];
        }
        return is_array($json) ? $json : [];
    }
    parse_str($raw, $parsed);
    return is_array($parsed) ? $parsed : [];
}

// --- API ---
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$idRaw = $_GET['id'] ?? null;
$id = validateId($idRaw);

if ($idRaw !== null && $idRaw !== '' && $id === null) {
    jsonResponse(['success' => false, 'error' => 'id должен быть целым числом больше 0'], 400);
    exit;
}

try {
    $repo = new TaskRepository(Database::getConnection());
} catch (Throwable $e) {
    jsonResponse(['success' => false, 'error' => 'Ошибка подключения к БД'], 500);
    exit;
}

switch ($method) {
    case 'POST':
        if ($id !== null) {
            jsonResponse(['success' => false, 'error' => 'id не допускается при создании'], 400);
            exit;
        }
        $input = getRequestBody();
        if (isset($input['__json_error'])) {
            jsonResponse(['success' => false, 'error' => $input['__json_error']], 400);
            exit;
        }
        $v = validateTaskInput($input, true);
        if (!$v['valid']) {
            jsonResponse(['success' => false, 'errors' => $v['errors']], 400);
            exit;
        }
        $data = $v['data'];
        $data['status'] = $data['status'] ?? 'draft';
        $parentErr = validateParentId(isset($data['parent_id']) ? (int) $data['parent_id'] : null, $repo);
        if ($parentErr !== null) {
            jsonResponse(['success' => false, 'error' => $parentErr], 400);
            exit;
        }
        $id = $repo->create($data);
        jsonResponse(['success' => true, 'id' => $id, 'message' => 'Задача создана'], 201);
        break;

    case 'GET':
        $deletedRaw = $_GET['deleted'] ?? null;
        if ($deletedRaw === null && isset($_SERVER['QUERY_STRING']) && preg_match('/[?&]deleted=([^&]+)/', '?' . $_SERVER['QUERY_STRING'], $m)) {
            $deletedRaw = $m[1];
        }
        $deletedParam = strtolower(trim((string) ($deletedRaw ?? '')));
        $deleted = match ($deletedParam) {
            '1', 'true' => 1,
            '2', 'only' => 2,
            default => 0,
        };
        $includeDeleted = ($deleted === 1 || $deleted === 2);
        if ($id === null) {
            jsonResponse(['success' => true, 'tasks' => normalizeTaskTree($repo->findAllWithChildren($deleted))]);
            exit;
        }
        $task = $repo->findByIdWithChildren($id, $includeDeleted ? 1 : 0);
        if ($task === null) {
            jsonResponse(['success' => false, 'error' => 'Задача не найдена'], 404);
            exit;
        }
        $normalized = normalizeTaskTree([$task]);
jsonResponse(['success' => true, 'task' => $normalized[0]]);
        break;

    case 'PUT':
        if ($id === null) {
            jsonResponse(['success' => false, 'error' => 'Параметр id обязателен'], 400);
            exit;
        }
        $input = getRequestBody();
        if (isset($input['__json_error'])) {
            jsonResponse(['success' => false, 'error' => $input['__json_error']], 400);
            exit;
        }
        $v = validateTaskInput($input, false);
        if (!$v['valid']) {
            jsonResponse(['success' => false, 'errors' => $v['errors']], 400);
            exit;
        }
        $allowed = ['title', 'description', 'status', 'user_id', 'parent_id'];
        $data = [];
        foreach ($allowed as $key) {
            if (!array_key_exists($key, $input)) continue;
            $val = $v['data'][$key] ?? null;
            if ($key === 'title' && ($val === null || $val === '')) continue;
            if ($key === 'status' && is_string($val)) $val = mb_strtolower($val);
            $data[$key] = $val;
        }
        if (empty($data)) {
            jsonResponse(['success' => false, 'error' => 'Нет данных для обновления'], 400);
            exit;
        }
        if (isset($data['parent_id'])) {
            $parentErr = validateParentId((int) $data['parent_id'] ?: null, $repo);
            if ($parentErr !== null) {
                jsonResponse(['success' => false, 'error' => $parentErr], 400);
                exit;
            }
        }
        if (!$repo->update($id, $data)) {
            jsonResponse(['success' => false, 'error' => 'Задача не найдена'], 404);
            exit;
        }
        jsonResponse(['success' => true, 'message' => 'Задача обновлена']);
        break;

    case 'DELETE':
        if ($id === null) {
            jsonResponse(['success' => false, 'error' => 'Параметр id обязателен'], 400);
            exit;
        }
        if (!$repo->delete($id)) {
            jsonResponse(['success' => false, 'error' => 'Задача не найдена'], 404);
            exit;
        }
        jsonResponse(['success' => true, 'message' => 'Задача удалена']);
        break;

    default:
        jsonResponse(['success' => false, 'error' => 'Метод не поддерживается'], 405);
}
