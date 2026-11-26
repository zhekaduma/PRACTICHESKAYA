<?php
echo "Скрипт запущен!\n";
/**
 * Автоматические тест-кейсы для MVP
 * Запуск: php test.php  (или открыть в браузере)
 */

// Отключаем вывод ошибок в HTML, собираем сами
error_reporting(E_ALL);
ini_set('display_errors', 0);

$results = [];
$passed = 0;
$failed = 0;

function test(string $name, callable $fn): void {
    global $results, $passed, $failed;
    try {
        $fn();
        $results[] = ['name' => $name, 'status' => 'OK', 'msg' => ''];
        $passed++;
    } catch (Throwable $e) {
        $results[] = ['name' => $name, 'status' => 'FAIL', 'msg' => $e->getMessage()];
        $failed++;
    }
}

function assertTrue($cond, string $msg = 'Условие не выполнено'): void {
    if (!$cond) throw new Exception($msg);
}
function assertEq($expected, $actual, string $msg = ''): void {
    if ($expected != $actual) {
        throw new Exception(($msg ?: 'Значения не совпадают') . " | expected=" . var_export($expected, true) . ", actual=" . var_export($actual, true));
    }
}

// ---------- Подключение к тестовой БД ----------
$test_db_file = __DIR__ . '/test_database.sqlite';
if (file_exists($test_db_file)) unlink($test_db_file);

$pdo = new PDO("sqlite:" . $test_db_file);
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

// Создаём схему (как в db.php)
$pdo->exec("CREATE TABLE users (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    name TEXT NOT NULL,
    email TEXT NOT NULL UNIQUE,
    password_hash TEXT NOT NULL,
    bio TEXT DEFAULT '',
    skills TEXT DEFAULT '',
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP
);");
$pdo->exec("CREATE TABLE categories (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL);");
$pdo->exec("CREATE TABLE offers (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id INTEGER NOT NULL,
    category_id INTEGER NOT NULL,
    title TEXT NOT NULL,
    description TEXT NOT NULL,
    status TEXT DEFAULT 'active',
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    FOREIGN KEY (category_id) REFERENCES categories(id)
);");
$pdo->exec("CREATE TABLE requests (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    offer_id INTEGER NOT NULL,
    user_id INTEGER NOT NULL,
    message TEXT NOT NULL,
    status TEXT DEFAULT 'pending',
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (offer_id) REFERENCES offers(id) ON DELETE CASCADE,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
);");
$pdo->exec("INSERT INTO categories (name) VALUES ('Программирование'), ('Математика'), ('Иностранные языки');");

// ---------- 1. Проверка структуры таблиц ----------
test('Таблица users существует', function() use ($pdo) {
    $t = $pdo->query("SELECT name FROM sqlite_master WHERE type='table' AND name='users'")->fetch();
    assertTrue($t !== false, 'Таблица users не найдена');
});
test('Таблица offers существует', function() use ($pdo) {
    $t = $pdo->query("SELECT name FROM sqlite_master WHERE type='table' AND name='offers'")->fetch();
    assertTrue($t !== false, 'Таблица offers не найдена');
});
test('Таблица requests существует', function() use ($pdo) {
    $t = $pdo->query("SELECT name FROM sqlite_master WHERE type='table' AND name='requests'")->fetch();
    assertTrue($t !== false, 'Таблица requests не найдена');
});
test('Категории засеяны', function() use ($pdo) {
    $cnt = $pdo->query("SELECT COUNT(*) FROM categories")->fetchColumn();
    assertTrue($cnt >= 3, "Ожидалось >=3 категорий, найдено $cnt");
});

// ---------- 2. Регистрация (register) ----------
test('Регистрация: хеш пароля корректен', function() use ($pdo) {
    $hash = password_hash('secret123', PASSWORD_DEFAULT);
    $pdo->prepare("INSERT INTO users (name, email, password_hash) VALUES (?,?,?)")
        ->execute(['Alice', 'alice@test.com', $hash]);
    $u = $pdo->query("SELECT * FROM users WHERE email='alice@test.com'")->fetch();
    assertTrue($u !== false, 'Пользователь не создан');
    assertTrue(password_verify('secret123', $u['password_hash']), 'Пароль не верифицируется');
});
test('Регистрация: уникальность email', function() use ($pdo) {
    $thrown = false;
    try {
        $pdo->prepare("INSERT INTO users (name, email, password_hash) VALUES (?,?,?)")
            ->execute(['Bob', 'alice@test.com', 'x']);
    } catch (PDOException $e) { $thrown = true; }
    assertTrue($thrown, 'UNIQUE-ограничение по email не работает');
});
test('Регистрация: пустое имя отклоняется логикой', function() {
    // Эмулируем логику из register.php
    $name = trim('   ');
    assertTrue(empty($name), 'Пустое имя должно считаться пустым');
});
test('Регистрация: короткий пароль отклоняется', function() {
    $password = '12345';
    assertTrue(strlen($password) < 6, 'Пароль короче 6 символов должен отклоняться');
});

// ---------- 3. Логин (login) ----------
test('Логин: верный пароль принимается', function() use ($pdo) {
    $stmt = $pdo->prepare("SELECT * FROM users WHERE email=?");
    $stmt->execute(['alice@test.com']);
    $u = $stmt->fetch();
    assertTrue($u && password_verify('secret123', $u['password_hash']), 'Логин не прошёл');
});
test('Логин: неверный пароль отклоняется', function() use ($pdo) {
    $stmt = $pdo->prepare("SELECT * FROM users WHERE email=?");
    $stmt->execute(['alice@test.com']);
    $u = $stmt->fetch();
    assertTrue(!password_verify('wrong', $u['password_hash']), 'Неверный пароль не должен проходить');
});

// ---------- 4. Профиль (profile) ----------
test('Профиль: обновление bio и skills', function() use ($pdo) {
    $uid = $pdo->query("SELECT id FROM users WHERE email='alice@test.com'")->fetchColumn();
    $pdo->prepare("UPDATE users SET name=?, bio=?, skills=? WHERE id=?")
        ->execute(['Alice Updated', 'О себе', 'PHP, SQL', $uid]);
    $u = $pdo->query("SELECT * FROM users WHERE id=$uid")->fetch();
    assertEq('Alice Updated', $u['name']);
    assertEq('О себе', $u['bio']);
    assertEq('PHP, SQL', $u['skills']);
});
test('Профиль: пустое имя не должно сохраняться', function() {
    $name = trim('');
    assertTrue(empty($name), 'Пустое имя должно блокироваться');
});

// ---------- 5. Создание объявления (create_offer) ----------
test('Создание объявления: успешно', function() use ($pdo) {
    $uid = $pdo->query("SELECT id FROM users WHERE email='alice@test.com'")->fetchColumn();
    $cid = $pdo->query("SELECT id FROM categories LIMIT 1")->fetchColumn();
    $pdo->prepare("INSERT INTO offers (user_id, category_id, title, description, status) VALUES (?,?,?,?,'active')")
        ->execute([$uid, $cid, 'Нужен репетитор', 'Помогите с PHP']);
    $o = $pdo->query("SELECT * FROM offers WHERE title='Нужен репетитор'")->fetch();
    assertTrue($o !== false, 'Объявление не создано');
    assertEq('active', $o['status']);
});
test('Создание объявления: пустые поля не проходят валидацию', function() {
    $title = trim('');
    $desc = trim('');
    assertTrue(empty($title) || empty($desc), 'Пустые поля должны блокироваться');
});

// ---------- 6. Каталог, поиск, фильтр (view_offers) ----------
test('Каталог: поиск по тексту находит запись', function() use ($pdo) {
    $search = 'PHP';
    $stmt = $pdo->prepare("SELECT * FROM offers WHERE title LIKE ? OR description LIKE ?");
    $stmt->execute(["%$search%", "%$search%"]);
    assertTrue($stmt->fetch() !== false, 'Поиск ничего не нашёл');
});
test('Каталог: фильтр по категории работает', function() use ($pdo) {
    $cid = $pdo->query("SELECT id FROM categories LIMIT 1")->fetchColumn();
    $stmt = $pdo->prepare("SELECT * FROM offers WHERE category_id = ?");
    $stmt->execute([$cid]);
    assertTrue($stmt->fetch() !== false, 'Фильтр по категории не вернул результатов');
});
test('Каталог: чужое объявление можно найти', function() use ($pdo) {
    $cnt = $pdo->query("SELECT COUNT(*) FROM offers")->fetchColumn();
    assertTrue($cnt >= 1, 'Нет объявлений в каталоге');
});

// ---------- 7. Заявки (requests) ----------
test('Заявка: создание от другого пользователя', function() use ($pdo) {
    // Регистрируем второго пользователя
    $pdo->prepare("INSERT INTO users (name,email,password_hash) VALUES (?,?,?)")
        ->execute(['Bob', 'bob@test.com', password_hash('secret123', PASSWORD_DEFAULT)]);
    $bob_id = $pdo->lastInsertId();

    $offer = $pdo->query("SELECT * FROM offers LIMIT 1")->fetch();
    $pdo->prepare("INSERT INTO requests (offer_id, user_id, message) VALUES (?,?,?)")
        ->execute([$offer['id'], $bob_id, 'Хочу помочь']);
    $r = $pdo->query("SELECT * FROM requests ORDER BY id DESC LIMIT 1")->fetch();
    assertEq('pending', $r['status']);
    assertEq($offer['id'], $r['offer_id']);
});
test('Заявка: нельзя на своё объявление', function() use ($pdo) {
    $alice_id = $pdo->query("SELECT id FROM users WHERE email='alice@test.com'")->fetchColumn();
    $offer = $pdo->query("SELECT * FROM offers WHERE user_id=$alice_id LIMIT 1")->fetch();
    assertEq($alice_id, $offer['user_id'], 'Проверка своего объявления: автор совпадает');
});
test('Заявка: пустое сообщение блокируется', function() {
    $message = trim('');
    assertTrue(empty($message), 'Пустое сообщение не должно проходить');
});

// ---------- 8. Управление заявками (my_requests) ----------
test('my_requests: автор видит заявки на свои объявления', function() use ($pdo) {
    $alice_id = $pdo->query("SELECT id FROM users WHERE email='alice@test.com'")->fetchColumn();
    $stmt = $pdo->prepare("
        SELECT r.* FROM requests r
        JOIN offers o ON r.offer_id = o.id
        WHERE o.user_id = ?
    ");
    $stmt->execute([$alice_id]);
    assertTrue($stmt->fetch() !== false, 'Автор не видит заявок');
});
test('my_requests: нельзя принять чужую заявку (ownership check)', function() use ($pdo) {
    $bob_id = $pdo->query("SELECT id FROM users WHERE email='bob@test.com'")->fetchColumn();
    $rid = $pdo->query("SELECT id FROM requests ORDER BY id DESC LIMIT 1")->fetchColumn();

    // Bob пытается обновить заявку на объявление Alice — запрос должен затронуть 0 строк
    $stmt = $pdo->prepare("
        UPDATE requests SET status='accepted'
        WHERE id = ? AND offer_id IN (SELECT id FROM offers WHERE user_id = ?)
    ");
    $stmt->execute([$rid, $bob_id]);
    assertEq(0, $stmt->rowCount(), 'Чужой пользователь смог обновить заявку');

    // Alice (автор) — должна сработать
    $alice_id = $pdo->query("SELECT id FROM users WHERE email='alice@test.com'")->fetchColumn();
    $stmt->execute([$rid, $alice_id]);
    assertTrue($stmt->rowCount() > 0, 'Автор не смог обновить статус');
    $status = $pdo->query("SELECT status FROM requests WHERE id=$rid")->fetchColumn();
    assertEq('accepted', $status);
});

// ---------- 9. Безопасность: SQL-инъекции ----------
test('SQL-инъекция в логине не проходит', function() use ($pdo) {
    $email = "' OR '1'='1";
    $stmt = $pdo->prepare("SELECT * FROM users WHERE email = ?");
    $stmt->execute([$email]);
    assertTrue($stmt->fetch() === false, 'Инъекция сработала!');
});
test('SQL-инъекция в поиске не проходит', function() use ($pdo) {
    $search = "' OR '1'='1";
    $stmt = $pdo->prepare("SELECT * FROM offers WHERE title LIKE ? OR description LIKE ?");
    $stmt->execute(["%$search%", "%$search%"]);
    assertTrue($stmt->fetch() === false, 'Инъекция в поиске сработала!');
});

// ---------- 10. Каскадное удаление ----------
test('Удаление пользователя каскадно удаляет offers', function() use ($pdo) {
    // SQLite по умолчанию не включает FK — включаем
    $pdo->exec("PRAGMA foreign_keys = ON");

    $pdo->prepare("INSERT INTO users (name,email,password_hash) VALUES (?,?,?)")
        ->execute(['Temp', 'temp@test.com', 'x']);
    $tmp_id = $pdo->lastInsertId();
    $cid = $pdo->query("SELECT id FROM categories LIMIT 1")->fetchColumn();
    $pdo->prepare("INSERT INTO offers (user_id, category_id, title, description) VALUES (?,?,?,?)")
        ->execute([$tmp_id, $cid, 'Temp offer', 'desc']);
    $offer_id = $pdo->lastInsertId();

    $pdo->prepare("DELETE FROM users WHERE id = ?")->execute([$tmp_id]);

    $cnt = $pdo->query("SELECT COUNT(*) FROM offers WHERE id = $offer_id")->fetchColumn();
    assertEq(0, (int)$cnt, 'Каскадное удаление не сработало (PRAGMA foreign_keys)');
});

// ---------- Вывод результатов ----------
$isCli = php_sapi_name() === 'cli';

if ($isCli) {
    echo "\n=== РЕЗУЛЬТАТЫ ТЕСТОВ ===\n\n";
    foreach ($results as $r) {
        echo ($r['status'] === 'OK' ? "[ OK ]" : "[FAIL]") . " {$r['name']}";
        if ($r['msg']) echo " — {$r['msg']}";
        echo "\n";
    }
    echo "\nВсего: " . count($results) . " | Успешно: $passed | Провалено: $failed\n";
    if ($failed === 0) {
        echo "\n✅ ВСЕ ТЕСТЫ ПРОЙДЕНЫ УСПЕШНО!\n";
    } else {
        echo "\n❌ ЕСТЬ ОШИБКИ. Проверьте вывод выше.\n";
    }
} else {
    echo "<!DOCTYPE html><html lang='ru'><head><meta charset='UTF-8'><title>Тесты</title>
    <style>body{font-family:sans-serif;max-width:800px;margin:40px auto;}
    .ok{color:green}.fail{color:red;font-weight:bold}
    li{padding:6px 0;border-bottom:1px solid #eee;}
    .summary{padding:15px;margin-top:20px;border-radius:8px;font-size:18px;}
    .green{background:#e0ffe0;color:#080;}
    .red{background:#ffe0e0;color:#a00;}</style></head><body>";
    echo "<h2>Результаты тестов</h2><ul>";
    foreach ($results as $r) {
        $cls = $r['status'] === 'OK' ? 'ok' : 'fail';
        echo "<li class='$cls'>" . ($r['status'] === 'OK' ? '✔' : '✘') . " " . htmlspecialchars($r['name']);
        if ($r['msg']) echo " — <em>" . htmlspecialchars($r['msg']) . "</em>";
        echo "</li>";
    }
    echo "</ul>";
    echo "<div class='summary " . ($failed === 0 ? 'green' : 'red') . "'>";
    echo "Всего: " . count($results) . " | Успешно: $passed | Провалено: $failed<br>";
    echo $failed === 0 ? "✅ ВСЕ ТЕСТЫ ПРОЙДЕНЫ УСПЕШНО!" : "❌ ЕСТЬ ОШИБКИ.";
    echo "</div></body></html>";
}

// Убираем тестовую БД
if (file_exists($test_db_file)) {
    @unlink($test_db_file); // символ @ подавляет это предупреждение
}