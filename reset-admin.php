<<<<<<< HEAD
<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require __DIR__ . DIRECTORY_SEPARATOR . 'bootstrap.php';

try {
    $pdo = database();
    $pdo->beginTransaction();

    fwrite(STDOUT, "Username admin yang password-nya akan direset: ");
    $username = trim((string)fgets(STDIN));
    if (!preg_match('/^[A-Za-z0-9._-]{3,50}$/', $username)) {
        $pdo->rollBack();
        fwrite(STDERR, "Username tidak valid.\n");
        exit(1);
    }

    $lookup = $pdo->prepare('SELECT id FROM admins WHERE username = :username COLLATE NOCASE');
    $lookup->execute(['username' => $username]);
    $admins = $lookup->fetchAll();
    if (count($admins) !== 1) {
        $pdo->rollBack();
        fwrite(STDERR, count($admins) === 0 ? "Akun admin tidak ditemukan.\n" : "Username cocok dengan lebih dari satu akun; hubungi administrator database.\n");
        exit(1);
    }

    fwrite(STDOUT, "Password baru (minimal 6 karakter): ");
    $password = rtrim((string)fgets(STDIN), "\r\n");
    fwrite(STDOUT, "Ulangi password baru: ");
    $confirmation = rtrim((string)fgets(STDIN), "\r\n");
    if (text_length($password) < 6 || strlen($password) > 1024 || !hash_equals($password, $confirmation)) {
        $pdo->rollBack();
        fwrite(STDERR, "Password minimal 6 karakter dan harus sama.\n");
        exit(1);
    }

    $update = $pdo->prepare('UPDATE admins SET password_hash = :hash WHERE id = :id');
    $update->execute([
        'hash' => password_hash($password, PASSWORD_DEFAULT),
        'id' => (int)$admins[0]['id'],
    ]);
    $pdo->commit();
    fwrite(STDOUT, "Password admin berhasil direset. Silakan login kembali.\n");
} catch (Throwable $error) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, "Reset gagal: " . $error->getMessage() . "\n");
    exit(1);
}
=======
<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require __DIR__ . DIRECTORY_SEPARATOR . 'bootstrap.php';

try {
    $pdo = database();
    $pdo->beginTransaction();

    fwrite(STDOUT, "Username admin yang password-nya akan direset: ");
    $username = trim((string)fgets(STDIN));
    if (!preg_match('/^[A-Za-z0-9._-]{3,50}$/', $username)) {
        $pdo->rollBack();
        fwrite(STDERR, "Username tidak valid.\n");
        exit(1);
    }

    $lookup = $pdo->prepare('SELECT id FROM admins WHERE username = :username COLLATE NOCASE');
    $lookup->execute(['username' => $username]);
    $admins = $lookup->fetchAll();
    if (count($admins) !== 1) {
        $pdo->rollBack();
        fwrite(STDERR, count($admins) === 0 ? "Akun admin tidak ditemukan.\n" : "Username cocok dengan lebih dari satu akun; hubungi administrator database.\n");
        exit(1);
    }

    fwrite(STDOUT, "Password baru (minimal 6 karakter): ");
    $password = rtrim((string)fgets(STDIN), "\r\n");
    fwrite(STDOUT, "Ulangi password baru: ");
    $confirmation = rtrim((string)fgets(STDIN), "\r\n");
    if (text_length($password) < 6 || strlen($password) > 1024 || !hash_equals($password, $confirmation)) {
        $pdo->rollBack();
        fwrite(STDERR, "Password minimal 6 karakter dan harus sama.\n");
        exit(1);
    }

    $update = $pdo->prepare('UPDATE admins SET password_hash = :hash WHERE id = :id');
    $update->execute([
        'hash' => password_hash($password, PASSWORD_DEFAULT),
        'id' => (int)$admins[0]['id'],
    ]);
    $pdo->commit();
    fwrite(STDOUT, "Password admin berhasil direset. Silakan login kembali.\n");
} catch (Throwable $error) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, "Reset gagal: " . $error->getMessage() . "\n");
    exit(1);
}
>>>>>>> a2a2e658ab561ed9170bb17c07c01bfe9de0591e
