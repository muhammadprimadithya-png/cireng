<<<<<<< HEAD
<?php
declare(strict_types=1);

require __DIR__ . DIRECTORY_SEPARATOR . 'bootstrap.php';

ini_set('display_errors', '0');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');

function normalize_product_image(array $file): string
{
    $error = (int)($file['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($error !== UPLOAD_ERR_OK || empty($file['tmp_name']) || !is_uploaded_file($file['tmp_name'])) {
        json_response(['error' => 'Gambar gagal diunggah. Pilih file gambar dan coba lagi.'], 422);
    }

    $maximumBytes = 2 * 1024 * 1024;
    if ((int)($file['size'] ?? 0) < 1 || (int)$file['size'] > $maximumBytes) {
        json_response(['error' => 'Ukuran gambar maksimal 2 MB.'], 413);
    }

    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
    if (!in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)) {
        json_response(['error' => 'Format gambar harus JPEG, PNG, atau WebP.'], 422);
    }

    $imageInfo = @getimagesize($file['tmp_name']);
    if (!$imageInfo || ($imageInfo['mime'] ?? '') !== $mime) {
        json_response(['error' => 'File bukan gambar yang valid.'], 422);
    }
    $width = (int)$imageInfo[0];
    $height = (int)$imageInfo[1];
    if ($width < 1 || $height < 1 || $width > 6000 || $height > 6000 || $width * $height > 20000000) {
        json_response(['error' => 'Resolusi gambar terlalu besar (maksimal 20 megapiksel).'], 422);
    }

    $sourceData = file_get_contents($file['tmp_name']);
    $source = $sourceData === false ? false : @imagecreatefromstring($sourceData);
    if ($source === false) {
        json_response(['error' => 'Gambar tidak dapat diproses.'], 422);
    }

    $normalized = imagecreatetruecolor($width, $height);
    if ($normalized === false) {
        imagedestroy($source);
        json_response(['error' => 'Gambar tidak dapat diproses.'], 422);
    }
    $background = imagecolorallocate($normalized, 255, 255, 255);
    imagefill($normalized, 0, 0, $background);
    imagecopy($normalized, $source, 0, 0, 0, 0, $width, $height);
    ob_start();
    $encoded = imagejpeg($normalized, null, 85);
    $imageData = ob_get_clean();
    imagedestroy($source);
    imagedestroy($normalized);

    if (!$encoded || !is_string($imageData) || strlen($imageData) < 1 || strlen($imageData) > $maximumBytes) {
        json_response(['error' => 'Gambar hasil pemrosesan terlalu besar. Gunakan gambar yang lebih kecil.'], 413);
    }
    return $imageData;
}

try {
    start_app_session();
    $pdo = database();
    $action = (string)($_GET['action'] ?? '');
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

    if ($method === 'GET' && $action === 'product-image') {
        $id = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT);
        if ($id === false || $id === null || $id < 1) {
            http_response_code(404);
            exit;
        }
        $statement = $pdo->prepare('SELECT mime_type, image_data FROM product_images WHERE product_id = :id');
        $statement->execute(['id' => $id]);
        $image = $statement->fetch();
        if (!$image) {
            http_response_code(404);
            exit;
        }
        header('Content-Type: ' . $image['mime_type']);
        header('Cache-Control: no-store, private');
        header('X-Content-Type-Options: nosniff');
        echo $image['image_data'];
        exit;
    }

    if ($method === 'GET' && $action === 'bootstrap') {
        $rows = $pdo->query('SELECT p.*, EXISTS (SELECT 1 FROM product_images i WHERE i.product_id = p.id) AS image_available FROM products p WHERE p.active = 1 ORDER BY p.id DESC')->fetchAll();
        $adminExists = (int)$pdo->query('SELECT COUNT(*) FROM admins')->fetchColumn() > 0;
        json_response([
            'csrf' => $_SESSION['csrf'],
            'admin_ready' => $adminExists,
            'setup_ready' => false,
            'authenticated' => isset($_SESSION['admin_id']),
            'products' => array_map('public_product', $rows),
        ]);
    }

    if ($method === 'GET' && $action === 'products') {
        $rows = $pdo->query('SELECT p.*, EXISTS (SELECT 1 FROM product_images i WHERE i.product_id = p.id) AS image_available FROM products p WHERE p.active = 1 ORDER BY p.id DESC')->fetchAll();
        json_response(['products' => array_map('public_product', $rows)]);
    }

    if ($method === 'POST' && $action === 'order') {
        require_csrf();
        $input = request_json();
        $id = (string)($input['id'] ?? '');
        $token = (string)($input['token'] ?? '');
        if (!preg_match('/^PO[0-9]{6}-[A-F0-9]{6}$/', $id) || !preg_match('/^[a-f0-9]{64}$/', $token)) {
            json_response(['error' => 'Pesanan tidak ditemukan.'], 404);
        }
        $statement = $pdo->prepare('SELECT * FROM orders WHERE id = :id');
        $statement->execute(['id' => $id]);
        $order = $statement->fetch();
        if (!$order || !hash_equals($order['access_hash'], hash('sha256', $token))) {
            json_response(['error' => 'Pesanan tidak ditemukan.'], 404);
        }
        json_response(['order' => [
            'id' => $order['id'],
            'name' => $order['customer_name'],
            'phone' => $order['phone'],
            'address' => $order['address'],
            'delivery' => $order['delivery'],
            'note' => $order['note'],
            'payment' => $order['payment'],
            'items' => json_decode($order['items_json'], true, 512, JSON_THROW_ON_ERROR),
            'total' => (int)$order['total'],
            'status' => $order['status'],
            'created_at' => $order['created_at'],
        ]]);
    }

    if ($method === 'POST' && $action === 'login') {
        require_csrf();
        $input = request_json();
        $username = strtolower(trim((string)($input['username'] ?? '')));
        $password = (string)($input['password'] ?? '');
        if ($username === '' || $password === '' || text_length($username) > 50 || text_length($password) > 1024) {
            json_response(['error' => 'Username atau password salah.'], 401);
        }

        $ipHash = hash('sha256', (string)($_SERVER['REMOTE_ADDR'] ?? 'unknown'));
        $now = time();
        $attempt = $pdo->prepare('SELECT * FROM login_attempts WHERE ip_hash = :ip');
        $attempt->execute(['ip' => $ipHash]);
        $rate = $attempt->fetch();
        if ($rate && (int)$rate['blocked_until'] > $now) {
            json_response(['error' => 'Terlalu banyak percobaan. Coba lagi dalam beberapa menit.'], 429);
        }

        $statement = $pdo->prepare('SELECT id, username, password_hash FROM admins WHERE username = :username COLLATE NOCASE');
        $statement->execute(['username' => $username]);
        $admin = $statement->fetch();
        $valid = $admin && password_verify($password, $admin['password_hash']);
        if (!$valid) {
            $windowStarted = $rate ? (int)$rate['window_started'] : $now;
            $attempts = $rate ? (int)$rate['attempts'] : 0;
            if ($now - $windowStarted >= 900) {
                $windowStarted = $now;
                $attempts = 0;
            }
            $attempts++;
            $blockedUntil = $attempts >= 5 ? $now + 900 : 0;
            $saveAttempt = $pdo->prepare(
                'INSERT INTO login_attempts (ip_hash, attempts, window_started, blocked_until)
                 VALUES (:ip, :attempts, :started, :blocked)
                 ON CONFLICT(ip_hash) DO UPDATE SET attempts = excluded.attempts,
                     window_started = excluded.window_started, blocked_until = excluded.blocked_until'
            );
            $saveAttempt->execute([
                'ip' => $ipHash,
                'attempts' => $attempts,
                'started' => $windowStarted,
                'blocked' => $blockedUntil,
            ]);
            json_response(['error' => 'Username atau password salah.'], 401);
        }

        $pdo->prepare('DELETE FROM login_attempts WHERE ip_hash = :ip')->execute(['ip' => $ipHash]);
        session_regenerate_id(true);
        $_SESSION['admin_id'] = (int)$admin['id'];
        $_SESSION['admin_auth_hash'] = hash('sha256', $admin['password_hash']);
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
        json_response(['ok' => true, 'csrf' => $_SESSION['csrf']]);
    }

    if ($method === 'POST' && $action === 'logout') {
        require_csrf();
        require_admin();
        unset($_SESSION['admin_id'], $_SESSION['admin_auth_hash']);
        session_regenerate_id(true);
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
        json_response(['ok' => true, 'csrf' => $_SESSION['csrf']]);
    }

    if ($method === 'POST' && $action === 'order-create') {
        require_csrf();
        $input = request_json();
        $name = trim((string)($input['name'] ?? ''));
        $phone = preg_replace('/[\s().-]/u', '', (string)($input['phone'] ?? ''));
        $address = trim((string)($input['address'] ?? ''));
        $delivery = (string)($input['delivery'] ?? '');
        $note = trim((string)($input['note'] ?? ''));
        $payment = (string)($input['payment'] ?? '');
        $itemsInput = $input['items'] ?? null;

        if ($name === '' || text_length($name) > 100 || !is_string($phone) ||
            !preg_match('/^\+?[0-9]{8,18}$/', $phone) || $address === '' ||
            text_length($address) > 1000 || text_length($note) > 500) {
            json_response(['error' => 'Periksa kembali nama, nomor WhatsApp, alamat, dan catatan.'], 422);
        }
        if (!in_array($delivery, ['Antar', 'Ambil sendiri'], true) ||
            !in_array($payment, ['Transfer / QRIS (konfirmasi admin)', 'Bayar saat menerima pesanan (konfirmasi admin)'], true)) {
            json_response(['error' => 'Metode pengantaran atau pembayaran tidak valid.'], 422);
        }
        if (!is_array($itemsInput) || count($itemsInput) < 1 || count($itemsInput) > 30) {
            json_response(['error' => 'Keranjang kosong atau jumlah jenis produk tidak valid.'], 422);
        }

        $ipHash = hash('sha256', (string)($_SERVER['REMOTE_ADDR'] ?? 'unknown'));
        $since = date('Y-m-d\TH:i:sP', time() - 3600);
        $rateStatement = $pdo->prepare('SELECT COUNT(*) FROM orders WHERE ip_hash = :ip AND created_at >= :since');
        $rateStatement->execute(['ip' => $ipHash, 'since' => $since]);
        if ((int)$rateStatement->fetchColumn() >= 10) {
            json_response(['error' => 'Batas pemesanan tercapai. Hubungi admin melalui WhatsApp.'], 429);
        }

        $productIds = [];
        $quantities = [];
        foreach ($itemsInput as $item) {
            if (!is_array($item)) {
                json_response(['error' => 'Data produk pada keranjang tidak valid.'], 422);
            }
            $productId = filter_var($item['product_id'] ?? null, FILTER_VALIDATE_INT);
            $quantity = filter_var($item['quantity'] ?? null, FILTER_VALIDATE_INT);
            if ($productId === false || $productId === null || $productId < 1 ||
                $quantity === false || $quantity === null || $quantity < 1 || $quantity > 99) {
                json_response(['error' => 'Jumlah produk tidak valid.'], 422);
            }
            if (isset($quantities[$productId])) {
                $quantities[$productId] += $quantity;
                if ($quantities[$productId] > 99) {
                    json_response(['error' => 'Jumlah produk melebihi batas.'], 422);
                }
            } else {
                $productIds[] = $productId;
                $quantities[$productId] = $quantity;
            }
        }

        $placeholders = implode(',', array_fill(0, count($productIds), '?'));
        $productQuery = $pdo->prepare("SELECT id, name, price FROM products WHERE active = 1 AND id IN ($placeholders)");
        $productQuery->execute($productIds);
        $productRows = $productQuery->fetchAll();
        if (count($productRows) !== count($productIds)) {
            json_response(['error' => 'Salah satu produk sudah tidak tersedia. Perbarui keranjang Anda.'], 409);
        }
        $items = [];
        $total = 0;
        foreach ($productRows as $product) {
            $quantity = $quantities[(int)$product['id']];
            $price = (int)$product['price'];
            $total += $price * $quantity;
            $items[] = [
                'product_id' => (int)$product['id'],
                'name' => $product['name'],
                'price' => $price,
                'qty' => $quantity,
            ];
        }
        $createdAt = date(DATE_ATOM);
        $id = 'PO' . date('ymd') . '-' . strtoupper(bin2hex(random_bytes(3)));
        $token = bin2hex(random_bytes(32));
        $saveOrder = $pdo->prepare(
            'INSERT INTO orders
             (id, customer_name, phone, address, delivery, note, payment, items_json, total, status, access_hash, ip_hash, created_at, updated_at)
             VALUES (:id, :name, :phone, :address, :delivery, :note, :payment, :items, :total, :status, :access_hash, :ip, :created, :updated)'
        );
        $saveOrder->execute([
            'id' => $id,
            'name' => $name,
            'phone' => $phone,
            'address' => $address,
            'delivery' => $delivery,
            'note' => $note,
            'payment' => $payment,
            'items' => json_encode($items, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'total' => $total,
            'status' => 'Menunggu konfirmasi',
            'access_hash' => hash('sha256', $token),
            'ip' => $ipHash,
            'created' => $createdAt,
            'updated' => $createdAt,
        ]);
        json_response(['order' => [
            'id' => $id,
            'token' => $token,
            'name' => $name,
            'phone' => $phone,
            'address' => $address,
            'delivery' => $delivery,
            'note' => $note,
            'payment' => $payment,
            'items' => $items,
            'total' => $total,
            'status' => 'Menunggu konfirmasi',
            'created_at' => $createdAt,
        ]], 201);
    }

    if ($method === 'GET' && $action === 'admin-data') {
        require_admin();
        $products = array_map('public_product', $pdo->query('SELECT p.*, EXISTS (SELECT 1 FROM product_images i WHERE i.product_id = p.id) AS image_available FROM products p ORDER BY p.id DESC')->fetchAll());
        $orders = $pdo->query('SELECT id, customer_name, phone, address, delivery, note, payment, items_json, total, status, created_at FROM orders ORDER BY created_at DESC LIMIT 500')->fetchAll();
        foreach ($orders as &$order) {
            $order['total'] = (int)$order['total'];
            $order['items'] = json_decode($order['items_json'], true, 512, JSON_THROW_ON_ERROR);
            unset($order['items_json']);
            $order['name'] = $order['customer_name'];
            unset($order['customer_name']);
        }
        unset($order);
        $report = $pdo->query(
            "SELECT
                SUM(CASE WHEN status != 'Dibatalkan' THEN 1 ELSE 0 END) AS valid_orders,
                SUM(CASE WHEN status != 'Dibatalkan' THEN total ELSE 0 END) AS order_value,
                SUM(CASE WHEN status = 'Selesai' THEN 1 ELSE 0 END) AS completed_orders,
                SUM(CASE WHEN status = 'Selesai' THEN total ELSE 0 END) AS completed_value
             FROM orders"
        )->fetch();
        json_response([
            'products' => $products,
            'orders' => $orders,
            'statuses' => ['Menunggu konfirmasi', 'Diproses', 'Dikirim', 'Selesai', 'Dibatalkan'],
            'report' => array_map(static fn($value) => (int)$value, $report),
        ]);
    }

    if ($method === 'POST' && $action === 'product-save') {
        require_csrf();
        require_admin();
        $input = request_json();
        $id = isset($input['id']) ? filter_var($input['id'], FILTER_VALIDATE_INT) : null;
        $name = trim((string)($input['name'] ?? ''));
        $description = trim((string)($input['description'] ?? ''));
        $emoji = trim((string)($input['emoji'] ?? '🍽️'));
        $price = filter_var($input['price'] ?? null, FILTER_VALIDATE_INT);
        if (($id !== null && ($id === false || $id < 1)) || $name === '' ||
            text_length($name) > 100 || text_length($description) > 1000 ||
            $price === false || $price === null || $price < 1 || $price > 100000000 ||
            $emoji === '' || text_length($emoji) > 8) {
            json_response(['error' => 'Periksa kembali nama, deskripsi, harga, dan ikon produk.'], 422);
        }
        $now = date(DATE_ATOM);
        if ($id === null) {
            $statement = $pdo->prepare(
                'INSERT INTO products (name, description, price, emoji, active, created_at, updated_at)
                 VALUES (:name, :description, :price, :emoji, 1, :created, :updated)'
            );
            $statement->execute(['name' => $name, 'description' => $description, 'price' => $price, 'emoji' => $emoji, 'created' => $now, 'updated' => $now]);
            $productId = (int)$pdo->lastInsertId();
        } else {
            $statement = $pdo->prepare(
                'UPDATE products SET name = :name, description = :description, price = :price, emoji = :emoji, updated_at = :updated
                 WHERE id = :id'
            );
            $statement->execute(['name' => $name, 'description' => $description, 'price' => $price, 'emoji' => $emoji, 'updated' => $now, 'id' => $id]);
            if ($statement->rowCount() === 0) {
                $exists = $pdo->prepare('SELECT 1 FROM products WHERE id = :id');
                $exists->execute(['id' => $id]);
                if (!$exists->fetchColumn()) {
                    json_response(['error' => 'Produk tidak ditemukan.'], 404);
                }
            }
            $productId = $id;
        }
        json_response(['ok' => true, 'id' => $productId]);
    }

    if ($method === 'POST' && $action === 'product-image-upload') {
        require_csrf();
        require_admin();
        $productId = filter_var($_POST['product_id'] ?? null, FILTER_VALIDATE_INT);
        if ($productId === false || $productId === null || $productId < 1) {
            json_response(['error' => 'Produk tidak valid. Simpan produk terlebih dahulu.'], 422);
        }
        $exists = $pdo->prepare('SELECT 1 FROM products WHERE id = :id');
        $exists->execute(['id' => $productId]);
        if (!$exists->fetchColumn()) {
            json_response(['error' => 'Produk tidak ditemukan.'], 404);
        }
        if (!isset($_FILES['image']) || !is_array($_FILES['image'])) {
            json_response(['error' => 'Pilih gambar untuk diunggah.'], 422);
        }
        $imageData = normalize_product_image($_FILES['image']);
        $statement = $pdo->prepare(
            'INSERT INTO product_images (product_id, mime_type, image_data, updated_at)
             VALUES (:id, \'image/jpeg\', :data, :updated)
             ON CONFLICT(product_id) DO UPDATE SET mime_type = excluded.mime_type,
                 image_data = excluded.image_data, updated_at = excluded.updated_at'
        );
        $statement->bindValue(':id', $productId, PDO::PARAM_INT);
        $statement->bindValue(':data', $imageData, PDO::PARAM_LOB);
        $statement->bindValue(':updated', date(DATE_ATOM), PDO::PARAM_STR);
        $statement->execute();
        json_response(['ok' => true]);
    }

    if ($method === 'POST' && $action === 'product-toggle') {
        require_csrf();
        require_admin();
        $input = request_json();
        $id = filter_var($input['id'] ?? null, FILTER_VALIDATE_INT);
        $active = filter_var($input['active'] ?? null, FILTER_VALIDATE_INT);
        if ($id === false || $id === null || $id < 1 || !in_array($active, [0, 1], true)) {
            json_response(['error' => 'Data produk tidak valid.'], 422);
        }
        $statement = $pdo->prepare('UPDATE products SET active = :active, updated_at = :updated WHERE id = :id');
        $statement->execute(['active' => $active, 'updated' => date(DATE_ATOM), 'id' => $id]);
        if ($statement->rowCount() === 0) {
            $exists = $pdo->prepare('SELECT 1 FROM products WHERE id = :id');
            $exists->execute(['id' => $id]);
            if (!$exists->fetchColumn()) {
                json_response(['error' => 'Produk tidak ditemukan.'], 404);
            }
        }
        json_response(['ok' => true]);
    }

    if ($method === 'POST' && $action === 'order-status') {
        require_csrf();
        require_admin();
        $input = request_json();
        $id = (string)($input['id'] ?? '');
        $status = (string)($input['status'] ?? '');
        $statuses = ['Menunggu konfirmasi', 'Diproses', 'Dikirim', 'Selesai', 'Dibatalkan'];
        if (!preg_match('/^PO[0-9]{6}-[A-F0-9]{6}$/', $id) || !in_array($status, $statuses, true)) {
            json_response(['error' => 'Status atau ID pesanan tidak valid.'], 422);
        }
        $statement = $pdo->prepare('UPDATE orders SET status = :status, updated_at = :updated WHERE id = :id');
        $statement->execute(['status' => $status, 'updated' => date(DATE_ATOM), 'id' => $id]);
        if ($statement->rowCount() === 0) {
            $exists = $pdo->prepare('SELECT 1 FROM orders WHERE id = :id');
            $exists->execute(['id' => $id]);
            if (!$exists->fetchColumn()) {
                json_response(['error' => 'Pesanan tidak ditemukan.'], 404);
            }
        }
        json_response(['ok' => true]);
    }

    if ($method === 'GET' && $action === 'admin-session') {
        json_response(['csrf' => $_SESSION['csrf'], 'authenticated' => isset($_SESSION['admin_id'])]);
    }

    json_response(['error' => 'Endpoint tidak ditemukan.'], 404);
} catch (Throwable $error) {
    error_log('Store API error: ' . $error->getMessage());
    json_response(['error' => 'Terjadi kesalahan server. Silakan coba lagi.'], 500);
}
=======
<?php
declare(strict_types=1);

require __DIR__ . DIRECTORY_SEPARATOR . 'bootstrap.php';

ini_set('display_errors', '0');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');

function normalize_product_image(array $file): string
{
    $error = (int)($file['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($error !== UPLOAD_ERR_OK || empty($file['tmp_name']) || !is_uploaded_file($file['tmp_name'])) {
        json_response(['error' => 'Gambar gagal diunggah. Pilih file gambar dan coba lagi.'], 422);
    }

    $maximumBytes = 2 * 1024 * 1024;
    if ((int)($file['size'] ?? 0) < 1 || (int)$file['size'] > $maximumBytes) {
        json_response(['error' => 'Ukuran gambar maksimal 2 MB.'], 413);
    }

    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
    if (!in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)) {
        json_response(['error' => 'Format gambar harus JPEG, PNG, atau WebP.'], 422);
    }

    $imageInfo = @getimagesize($file['tmp_name']);
    if (!$imageInfo || ($imageInfo['mime'] ?? '') !== $mime) {
        json_response(['error' => 'File bukan gambar yang valid.'], 422);
    }
    $width = (int)$imageInfo[0];
    $height = (int)$imageInfo[1];
    if ($width < 1 || $height < 1 || $width > 6000 || $height > 6000 || $width * $height > 20000000) {
        json_response(['error' => 'Resolusi gambar terlalu besar (maksimal 20 megapiksel).'], 422);
    }

    $sourceData = file_get_contents($file['tmp_name']);
    $source = $sourceData === false ? false : @imagecreatefromstring($sourceData);
    if ($source === false) {
        json_response(['error' => 'Gambar tidak dapat diproses.'], 422);
    }

    $normalized = imagecreatetruecolor($width, $height);
    if ($normalized === false) {
        imagedestroy($source);
        json_response(['error' => 'Gambar tidak dapat diproses.'], 422);
    }
    $background = imagecolorallocate($normalized, 255, 255, 255);
    imagefill($normalized, 0, 0, $background);
    imagecopy($normalized, $source, 0, 0, 0, 0, $width, $height);
    ob_start();
    $encoded = imagejpeg($normalized, null, 85);
    $imageData = ob_get_clean();
    imagedestroy($source);
    imagedestroy($normalized);

    if (!$encoded || !is_string($imageData) || strlen($imageData) < 1 || strlen($imageData) > $maximumBytes) {
        json_response(['error' => 'Gambar hasil pemrosesan terlalu besar. Gunakan gambar yang lebih kecil.'], 413);
    }
    return $imageData;
}

try {
    start_app_session();
    $pdo = database();
    $action = (string)($_GET['action'] ?? '');
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

    if ($method === 'GET' && $action === 'product-image') {
        $id = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT);
        if ($id === false || $id === null || $id < 1) {
            http_response_code(404);
            exit;
        }
        $statement = $pdo->prepare('SELECT mime_type, image_data FROM product_images WHERE product_id = :id');
        $statement->execute(['id' => $id]);
        $image = $statement->fetch();
        if (!$image) {
            http_response_code(404);
            exit;
        }
        header('Content-Type: ' . $image['mime_type']);
        header('Cache-Control: no-store, private');
        header('X-Content-Type-Options: nosniff');
        echo $image['image_data'];
        exit;
    }

    if ($method === 'GET' && $action === 'bootstrap') {
        $rows = $pdo->query('SELECT p.*, EXISTS (SELECT 1 FROM product_images i WHERE i.product_id = p.id) AS image_available FROM products p WHERE p.active = 1 ORDER BY p.id DESC')->fetchAll();
        $adminExists = (int)$pdo->query('SELECT COUNT(*) FROM admins')->fetchColumn() > 0;
        json_response([
            'csrf' => $_SESSION['csrf'],
            'admin_ready' => $adminExists,
            'setup_ready' => false,
            'authenticated' => isset($_SESSION['admin_id']),
            'products' => array_map('public_product', $rows),
        ]);
    }

    if ($method === 'GET' && $action === 'products') {
        $rows = $pdo->query('SELECT p.*, EXISTS (SELECT 1 FROM product_images i WHERE i.product_id = p.id) AS image_available FROM products p WHERE p.active = 1 ORDER BY p.id DESC')->fetchAll();
        json_response(['products' => array_map('public_product', $rows)]);
    }

    if ($method === 'POST' && $action === 'order') {
        require_csrf();
        $input = request_json();
        $id = (string)($input['id'] ?? '');
        $token = (string)($input['token'] ?? '');
        if (!preg_match('/^PO[0-9]{6}-[A-F0-9]{6}$/', $id) || !preg_match('/^[a-f0-9]{64}$/', $token)) {
            json_response(['error' => 'Pesanan tidak ditemukan.'], 404);
        }
        $statement = $pdo->prepare('SELECT * FROM orders WHERE id = :id');
        $statement->execute(['id' => $id]);
        $order = $statement->fetch();
        if (!$order || !hash_equals($order['access_hash'], hash('sha256', $token))) {
            json_response(['error' => 'Pesanan tidak ditemukan.'], 404);
        }
        json_response(['order' => [
            'id' => $order['id'],
            'name' => $order['customer_name'],
            'phone' => $order['phone'],
            'address' => $order['address'],
            'delivery' => $order['delivery'],
            'note' => $order['note'],
            'payment' => $order['payment'],
            'items' => json_decode($order['items_json'], true, 512, JSON_THROW_ON_ERROR),
            'total' => (int)$order['total'],
            'status' => $order['status'],
            'created_at' => $order['created_at'],
        ]]);
    }

    if ($method === 'POST' && $action === 'login') {
        require_csrf();
        $input = request_json();
        $username = strtolower(trim((string)($input['username'] ?? '')));
        $password = (string)($input['password'] ?? '');
        if ($username === '' || $password === '' || text_length($username) > 50 || text_length($password) > 1024) {
            json_response(['error' => 'Username atau password salah.'], 401);
        }

        $ipHash = hash('sha256', (string)($_SERVER['REMOTE_ADDR'] ?? 'unknown'));
        $now = time();
        $attempt = $pdo->prepare('SELECT * FROM login_attempts WHERE ip_hash = :ip');
        $attempt->execute(['ip' => $ipHash]);
        $rate = $attempt->fetch();
        if ($rate && (int)$rate['blocked_until'] > $now) {
            json_response(['error' => 'Terlalu banyak percobaan. Coba lagi dalam beberapa menit.'], 429);
        }

        $statement = $pdo->prepare('SELECT id, username, password_hash FROM admins WHERE username = :username COLLATE NOCASE');
        $statement->execute(['username' => $username]);
        $admin = $statement->fetch();
        $valid = $admin && password_verify($password, $admin['password_hash']);
        if (!$valid) {
            $windowStarted = $rate ? (int)$rate['window_started'] : $now;
            $attempts = $rate ? (int)$rate['attempts'] : 0;
            if ($now - $windowStarted >= 900) {
                $windowStarted = $now;
                $attempts = 0;
            }
            $attempts++;
            $blockedUntil = $attempts >= 5 ? $now + 900 : 0;
            $saveAttempt = $pdo->prepare(
                'INSERT INTO login_attempts (ip_hash, attempts, window_started, blocked_until)
                 VALUES (:ip, :attempts, :started, :blocked)
                 ON CONFLICT(ip_hash) DO UPDATE SET attempts = excluded.attempts,
                     window_started = excluded.window_started, blocked_until = excluded.blocked_until'
            );
            $saveAttempt->execute([
                'ip' => $ipHash,
                'attempts' => $attempts,
                'started' => $windowStarted,
                'blocked' => $blockedUntil,
            ]);
            json_response(['error' => 'Username atau password salah.'], 401);
        }

        $pdo->prepare('DELETE FROM login_attempts WHERE ip_hash = :ip')->execute(['ip' => $ipHash]);
        session_regenerate_id(true);
        $_SESSION['admin_id'] = (int)$admin['id'];
        $_SESSION['admin_auth_hash'] = hash('sha256', $admin['password_hash']);
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
        json_response(['ok' => true, 'csrf' => $_SESSION['csrf']]);
    }

    if ($method === 'POST' && $action === 'logout') {
        require_csrf();
        require_admin();
        unset($_SESSION['admin_id'], $_SESSION['admin_auth_hash']);
        session_regenerate_id(true);
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
        json_response(['ok' => true, 'csrf' => $_SESSION['csrf']]);
    }

    if ($method === 'POST' && $action === 'order-create') {
        require_csrf();
        $input = request_json();
        $name = trim((string)($input['name'] ?? ''));
        $phone = preg_replace('/[\s().-]/u', '', (string)($input['phone'] ?? ''));
        $address = trim((string)($input['address'] ?? ''));
        $delivery = (string)($input['delivery'] ?? '');
        $note = trim((string)($input['note'] ?? ''));
        $payment = (string)($input['payment'] ?? '');
        $itemsInput = $input['items'] ?? null;

        if ($name === '' || text_length($name) > 100 || !is_string($phone) ||
            !preg_match('/^\+?[0-9]{8,18}$/', $phone) || $address === '' ||
            text_length($address) > 1000 || text_length($note) > 500) {
            json_response(['error' => 'Periksa kembali nama, nomor WhatsApp, alamat, dan catatan.'], 422);
        }
        if (!in_array($delivery, ['Antar', 'Ambil sendiri'], true) ||
            !in_array($payment, ['Transfer / QRIS (konfirmasi admin)', 'Bayar saat menerima pesanan (konfirmasi admin)'], true)) {
            json_response(['error' => 'Metode pengantaran atau pembayaran tidak valid.'], 422);
        }
        if (!is_array($itemsInput) || count($itemsInput) < 1 || count($itemsInput) > 30) {
            json_response(['error' => 'Keranjang kosong atau jumlah jenis produk tidak valid.'], 422);
        }

        $ipHash = hash('sha256', (string)($_SERVER['REMOTE_ADDR'] ?? 'unknown'));
        $since = date('Y-m-d\TH:i:sP', time() - 3600);
        $rateStatement = $pdo->prepare('SELECT COUNT(*) FROM orders WHERE ip_hash = :ip AND created_at >= :since');
        $rateStatement->execute(['ip' => $ipHash, 'since' => $since]);
        if ((int)$rateStatement->fetchColumn() >= 10) {
            json_response(['error' => 'Batas pemesanan tercapai. Hubungi admin melalui WhatsApp.'], 429);
        }

        $productIds = [];
        $quantities = [];
        foreach ($itemsInput as $item) {
            if (!is_array($item)) {
                json_response(['error' => 'Data produk pada keranjang tidak valid.'], 422);
            }
            $productId = filter_var($item['product_id'] ?? null, FILTER_VALIDATE_INT);
            $quantity = filter_var($item['quantity'] ?? null, FILTER_VALIDATE_INT);
            if ($productId === false || $productId === null || $productId < 1 ||
                $quantity === false || $quantity === null || $quantity < 1 || $quantity > 99) {
                json_response(['error' => 'Jumlah produk tidak valid.'], 422);
            }
            if (isset($quantities[$productId])) {
                $quantities[$productId] += $quantity;
                if ($quantities[$productId] > 99) {
                    json_response(['error' => 'Jumlah produk melebihi batas.'], 422);
                }
            } else {
                $productIds[] = $productId;
                $quantities[$productId] = $quantity;
            }
        }

        $placeholders = implode(',', array_fill(0, count($productIds), '?'));
        $productQuery = $pdo->prepare("SELECT id, name, price FROM products WHERE active = 1 AND id IN ($placeholders)");
        $productQuery->execute($productIds);
        $productRows = $productQuery->fetchAll();
        if (count($productRows) !== count($productIds)) {
            json_response(['error' => 'Salah satu produk sudah tidak tersedia. Perbarui keranjang Anda.'], 409);
        }
        $items = [];
        $total = 0;
        foreach ($productRows as $product) {
            $quantity = $quantities[(int)$product['id']];
            $price = (int)$product['price'];
            $total += $price * $quantity;
            $items[] = [
                'product_id' => (int)$product['id'],
                'name' => $product['name'],
                'price' => $price,
                'qty' => $quantity,
            ];
        }
        $createdAt = date(DATE_ATOM);
        $id = 'PO' . date('ymd') . '-' . strtoupper(bin2hex(random_bytes(3)));
        $token = bin2hex(random_bytes(32));
        $saveOrder = $pdo->prepare(
            'INSERT INTO orders
             (id, customer_name, phone, address, delivery, note, payment, items_json, total, status, access_hash, ip_hash, created_at, updated_at)
             VALUES (:id, :name, :phone, :address, :delivery, :note, :payment, :items, :total, :status, :access_hash, :ip, :created, :updated)'
        );
        $saveOrder->execute([
            'id' => $id,
            'name' => $name,
            'phone' => $phone,
            'address' => $address,
            'delivery' => $delivery,
            'note' => $note,
            'payment' => $payment,
            'items' => json_encode($items, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'total' => $total,
            'status' => 'Menunggu konfirmasi',
            'access_hash' => hash('sha256', $token),
            'ip' => $ipHash,
            'created' => $createdAt,
            'updated' => $createdAt,
        ]);
        json_response(['order' => [
            'id' => $id,
            'token' => $token,
            'name' => $name,
            'phone' => $phone,
            'address' => $address,
            'delivery' => $delivery,
            'note' => $note,
            'payment' => $payment,
            'items' => $items,
            'total' => $total,
            'status' => 'Menunggu konfirmasi',
            'created_at' => $createdAt,
        ]], 201);
    }

    if ($method === 'GET' && $action === 'admin-data') {
        require_admin();
        $products = array_map('public_product', $pdo->query('SELECT p.*, EXISTS (SELECT 1 FROM product_images i WHERE i.product_id = p.id) AS image_available FROM products p ORDER BY p.id DESC')->fetchAll());
        $orders = $pdo->query('SELECT id, customer_name, phone, address, delivery, note, payment, items_json, total, status, created_at FROM orders ORDER BY created_at DESC LIMIT 500')->fetchAll();
        foreach ($orders as &$order) {
            $order['total'] = (int)$order['total'];
            $order['items'] = json_decode($order['items_json'], true, 512, JSON_THROW_ON_ERROR);
            unset($order['items_json']);
            $order['name'] = $order['customer_name'];
            unset($order['customer_name']);
        }
        unset($order);
        $report = $pdo->query(
            "SELECT
                SUM(CASE WHEN status != 'Dibatalkan' THEN 1 ELSE 0 END) AS valid_orders,
                SUM(CASE WHEN status != 'Dibatalkan' THEN total ELSE 0 END) AS order_value,
                SUM(CASE WHEN status = 'Selesai' THEN 1 ELSE 0 END) AS completed_orders,
                SUM(CASE WHEN status = 'Selesai' THEN total ELSE 0 END) AS completed_value
             FROM orders"
        )->fetch();
        json_response([
            'products' => $products,
            'orders' => $orders,
            'statuses' => ['Menunggu konfirmasi', 'Diproses', 'Dikirim', 'Selesai', 'Dibatalkan'],
            'report' => array_map(static fn($value) => (int)$value, $report),
        ]);
    }

    if ($method === 'POST' && $action === 'product-save') {
        require_csrf();
        require_admin();
        $input = request_json();
        $id = isset($input['id']) ? filter_var($input['id'], FILTER_VALIDATE_INT) : null;
        $name = trim((string)($input['name'] ?? ''));
        $description = trim((string)($input['description'] ?? ''));
        $emoji = trim((string)($input['emoji'] ?? '🍽️'));
        $price = filter_var($input['price'] ?? null, FILTER_VALIDATE_INT);
        if (($id !== null && ($id === false || $id < 1)) || $name === '' ||
            text_length($name) > 100 || text_length($description) > 1000 ||
            $price === false || $price === null || $price < 1 || $price > 100000000 ||
            $emoji === '' || text_length($emoji) > 8) {
            json_response(['error' => 'Periksa kembali nama, deskripsi, harga, dan ikon produk.'], 422);
        }
        $now = date(DATE_ATOM);
        if ($id === null) {
            $statement = $pdo->prepare(
                'INSERT INTO products (name, description, price, emoji, active, created_at, updated_at)
                 VALUES (:name, :description, :price, :emoji, 1, :created, :updated)'
            );
            $statement->execute(['name' => $name, 'description' => $description, 'price' => $price, 'emoji' => $emoji, 'created' => $now, 'updated' => $now]);
            $productId = (int)$pdo->lastInsertId();
        } else {
            $statement = $pdo->prepare(
                'UPDATE products SET name = :name, description = :description, price = :price, emoji = :emoji, updated_at = :updated
                 WHERE id = :id'
            );
            $statement->execute(['name' => $name, 'description' => $description, 'price' => $price, 'emoji' => $emoji, 'updated' => $now, 'id' => $id]);
            if ($statement->rowCount() === 0) {
                $exists = $pdo->prepare('SELECT 1 FROM products WHERE id = :id');
                $exists->execute(['id' => $id]);
                if (!$exists->fetchColumn()) {
                    json_response(['error' => 'Produk tidak ditemukan.'], 404);
                }
            }
            $productId = $id;
        }
        json_response(['ok' => true, 'id' => $productId]);
    }

    if ($method === 'POST' && $action === 'product-image-upload') {
        require_csrf();
        require_admin();
        $productId = filter_var($_POST['product_id'] ?? null, FILTER_VALIDATE_INT);
        if ($productId === false || $productId === null || $productId < 1) {
            json_response(['error' => 'Produk tidak valid. Simpan produk terlebih dahulu.'], 422);
        }
        $exists = $pdo->prepare('SELECT 1 FROM products WHERE id = :id');
        $exists->execute(['id' => $productId]);
        if (!$exists->fetchColumn()) {
            json_response(['error' => 'Produk tidak ditemukan.'], 404);
        }
        if (!isset($_FILES['image']) || !is_array($_FILES['image'])) {
            json_response(['error' => 'Pilih gambar untuk diunggah.'], 422);
        }
        $imageData = normalize_product_image($_FILES['image']);
        $statement = $pdo->prepare(
            'INSERT INTO product_images (product_id, mime_type, image_data, updated_at)
             VALUES (:id, \'image/jpeg\', :data, :updated)
             ON CONFLICT(product_id) DO UPDATE SET mime_type = excluded.mime_type,
                 image_data = excluded.image_data, updated_at = excluded.updated_at'
        );
        $statement->bindValue(':id', $productId, PDO::PARAM_INT);
        $statement->bindValue(':data', $imageData, PDO::PARAM_LOB);
        $statement->bindValue(':updated', date(DATE_ATOM), PDO::PARAM_STR);
        $statement->execute();
        json_response(['ok' => true]);
    }

    if ($method === 'POST' && $action === 'product-toggle') {
        require_csrf();
        require_admin();
        $input = request_json();
        $id = filter_var($input['id'] ?? null, FILTER_VALIDATE_INT);
        $active = filter_var($input['active'] ?? null, FILTER_VALIDATE_INT);
        if ($id === false || $id === null || $id < 1 || !in_array($active, [0, 1], true)) {
            json_response(['error' => 'Data produk tidak valid.'], 422);
        }
        $statement = $pdo->prepare('UPDATE products SET active = :active, updated_at = :updated WHERE id = :id');
        $statement->execute(['active' => $active, 'updated' => date(DATE_ATOM), 'id' => $id]);
        if ($statement->rowCount() === 0) {
            $exists = $pdo->prepare('SELECT 1 FROM products WHERE id = :id');
            $exists->execute(['id' => $id]);
            if (!$exists->fetchColumn()) {
                json_response(['error' => 'Produk tidak ditemukan.'], 404);
            }
        }
        json_response(['ok' => true]);
    }

    if ($method === 'POST' && $action === 'order-status') {
        require_csrf();
        require_admin();
        $input = request_json();
        $id = (string)($input['id'] ?? '');
        $status = (string)($input['status'] ?? '');
        $statuses = ['Menunggu konfirmasi', 'Diproses', 'Dikirim', 'Selesai', 'Dibatalkan'];
        if (!preg_match('/^PO[0-9]{6}-[A-F0-9]{6}$/', $id) || !in_array($status, $statuses, true)) {
            json_response(['error' => 'Status atau ID pesanan tidak valid.'], 422);
        }
        $statement = $pdo->prepare('UPDATE orders SET status = :status, updated_at = :updated WHERE id = :id');
        $statement->execute(['status' => $status, 'updated' => date(DATE_ATOM), 'id' => $id]);
        if ($statement->rowCount() === 0) {
            $exists = $pdo->prepare('SELECT 1 FROM orders WHERE id = :id');
            $exists->execute(['id' => $id]);
            if (!$exists->fetchColumn()) {
                json_response(['error' => 'Pesanan tidak ditemukan.'], 404);
            }
        }
        json_response(['ok' => true]);
    }

    if ($method === 'GET' && $action === 'admin-session') {
        json_response(['csrf' => $_SESSION['csrf'], 'authenticated' => isset($_SESSION['admin_id'])]);
    }

    json_response(['error' => 'Endpoint tidak ditemukan.'], 404);
} catch (Throwable $error) {
    error_log('Store API error: ' . $error->getMessage());
    json_response(['error' => 'Terjadi kesalahan server. Silakan coba lagi.'], 500);
}
>>>>>>> a2a2e658ab561ed9170bb17c07c01bfe9de0591e
