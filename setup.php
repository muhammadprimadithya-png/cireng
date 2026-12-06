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
    if ((int)$pdo->query('SELECT COUNT(*) FROM admins')->fetchColumn() > 0) {
        $pdo->rollBack();
        fwrite(STDERR, "Admin sudah dibuat. Skrip setup tidak mengubah akun yang ada.\n");
        exit(1);
    }

    fwrite(STDOUT, "Buat akun admin pertama (username 3-50 karakter, huruf/angka/._-): ");
    $username = trim((string)fgets(STDIN));
    if (!preg_match('/^[A-Za-z0-9._-]{3,50}$/', $username)) {
        $pdo->rollBack();
        fwrite(STDERR, "Username tidak valid.\n");
        exit(1);
    }
    $username = strtolower($username);

    fwrite(STDOUT, "Password admin (minimal 6 karakter): ");
    $password = rtrim((string)fgets(STDIN), "\r\n");
    fwrite(STDOUT, "Ulangi password: ");
    $confirmation = rtrim((string)fgets(STDIN), "\r\n");
    if (text_length($password) < 6 || strlen($password) > 1024 || !hash_equals($password, $confirmation)) {
        $pdo->rollBack();
        fwrite(STDERR, "Password minimal 6 karakter dan harus sama.\n");
        exit(1);
    }

    $statement = $pdo->prepare('INSERT INTO admins (username, password_hash, created_at) VALUES (:username, :hash, :created)');
    $statement->execute([
        'username' => $username,
        'hash' => password_hash($password, PASSWORD_DEFAULT),
        'created' => date(DATE_ATOM),
    ]);
    $productStatement = $pdo->prepare(
        'INSERT INTO products (name, description, price, emoji, active, created_at, updated_at)
         VALUES (:name, :description, :price, :emoji, 1, :created, :updated)'
    );
    $now = date(DATE_ATOM);
    foreach ([
        ['Bakso Aci', 'Bakso aci dengan kuah gurih dan cita rasa pedas yang nikmat.', 12000, '🍲'],
        ['Cireng Kuah Keju', 'Cireng kenyal dengan kuah keju creamy dan gurih.', 15000, '🧀'],
    ] as [$name, $description, $price, $emoji]) {
        $productStatement->execute([
            'name' => $name,
            'description' => $description,
            'price' => $price,
            'emoji' => $emoji,
            'created' => $now,
            'updated' => $now,
        ]);
    }
    $pdo->commit();
    fwrite(STDOUT, "Admin dan dua produk awal berhasil dibuat. Database disimpan di luar folder website.\n");
} catch (Throwable $error) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, "Setup gagal: " . $error->getMessage() . "\n");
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
    if ((int)$pdo->query('SELECT COUNT(*) FROM admins')->fetchColumn() > 0) {
        $pdo->rollBack();
        fwrite(STDERR, "Admin sudah dibuat. Skrip setup tidak mengubah akun yang ada.\n");
        exit(1);
    }

    fwrite(STDOUT, "Buat akun admin pertama (username 3-50 karakter, huruf/angka/._-): ");
    $username = trim((string)fgets(STDIN));
    if (!preg_match('/^[A-Za-z0-9._-]{3,50}$/', $username)) {
        $pdo->rollBack();
        fwrite(STDERR, "Username tidak valid.\n");
        exit(1);
    }
    $username = strtolower($username);

    fwrite(STDOUT, "Password admin (minimal 6 karakter): ");
    $password = rtrim((string)fgets(STDIN), "\r\n");
    fwrite(STDOUT, "Ulangi password: ");
    $confirmation = rtrim((string)fgets(STDIN), "\r\n");
    if (text_length($password) < 6 || strlen($password) > 1024 || !hash_equals($password, $confirmation)) {
        $pdo->rollBack();
        fwrite(STDERR, "Password minimal 6 karakter dan harus sama.\n");
        exit(1);
    }

    $statement = $pdo->prepare('INSERT INTO admins (username, password_hash, created_at) VALUES (:username, :hash, :created)');
    $statement->execute([
        'username' => $username,
        'hash' => password_hash($password, PASSWORD_DEFAULT),
        'created' => date(DATE_ATOM),
    ]);
    $productStatement = $pdo->prepare(
        'INSERT INTO products (name, description, price, emoji, active, created_at, updated_at)
         VALUES (:name, :description, :price, :emoji, 1, :created, :updated)'
    );
    $now = date(DATE_ATOM);
    foreach ([
        ['Bakso Aci', 'Bakso aci dengan kuah gurih dan cita rasa pedas yang nikmat.', 12000, '🍲'],
        ['Cireng Kuah Keju', 'Cireng kenyal dengan kuah keju creamy dan gurih.', 15000, '🧀'],
    ] as [$name, $description, $price, $emoji]) {
        $productStatement->execute([
            'name' => $name,
            'description' => $description,
            'price' => $price,
            'emoji' => $emoji,
            'created' => $now,
            'updated' => $now,
        ]);
    }
    $pdo->commit();
    fwrite(STDOUT, "Admin dan dua produk awal berhasil dibuat. Database disimpan di luar folder website.\n");
} catch (Throwable $error) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, "Setup gagal: " . $error->getMessage() . "\n");
    exit(1);
}
>>>>>>> a2a2e658ab561ed9170bb17c07c01bfe9de0591e
