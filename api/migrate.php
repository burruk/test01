<?php
/**
 * Скрипт миграции: создаёт таблицу tasks, если её нет.
 * Запуск: php migrate.php
 */

declare(strict_types=1);

$configPath = __DIR__ . '/config.json';
if (!file_exists($configPath)) {
    echo "Ошибка: файл config.json не найден.\n";
    exit(1);
}

$config = json_decode(file_get_contents($configPath), true);
if (json_last_error() !== JSON_ERROR_NONE) {
    echo "Ошибка: неверный формат config.json.\n";
    exit(1);
}

$db = $config['db'] ?? null;
if (!$db) {
    echo "Ошибка: секция 'db' отсутствует в config.json.\n";
    exit(1);
}

$dsn = sprintf(
    'mysql:host=%s;port=%d;dbname=%s;charset=%s',
    $db['host'] ?? 'localhost',
    (int)($db['port'] ?? 3306),
    $db['database'] ?? '',
    $db['charset'] ?? 'utf8mb4'
);

try {
    $pdo = new PDO(
        $dsn,
        $db['username'] ?? 'root',
        $db['password'] ?? '',
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]
    );
} catch (PDOException $e) {
    echo "Ошибка подключения к БД: " . $e->getMessage() . "\n";
    exit(1);
}

$tableName = 'tasks';
$stmt = $pdo->query("SHOW TABLES LIKE '{$tableName}'");
if ($stmt->rowCount() > 0) {
    echo "Таблица '{$tableName}' уже существует. Миграция не требуется.\n";
    exit(0);
}

$sql = <<<SQL
CREATE TABLE `{$tableName}` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `user_id` BIGINT UNSIGNED NULL DEFAULT NULL,
    `parent_id` INT UNSIGNED NULL DEFAULT NULL,
    `title` VARCHAR(500) NOT NULL,
    `description` TEXT NULL,
    `status` ENUM('draft','new','processing','await','done') NOT NULL DEFAULT 'new',
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    `deleted_at` DATETIME NULL DEFAULT NULL,
    PRIMARY KEY (`id`),
    INDEX `idx_user_id` (`user_id`),
    INDEX `idx_parent_id` (`parent_id`),
    INDEX `idx_status` (`status`),
    INDEX `idx_deleted_at` (`deleted_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
SQL;

try {
    $pdo->exec($sql);
    echo "Таблица '{$tableName}' успешно создана.\n";
} catch (PDOException $e) {
    echo "Ошибка создания таблицы: " . $e->getMessage() . "\n";
    exit(1);
}
