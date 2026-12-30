
<?php
declare(strict_types=1);
require_once __DIR__ . '/../config.php';

ini_set('session.use_strict_mode', '1');
session_set_cookie_params([
    'httponly' => true,
    'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
    'samesite' => 'Lax',
    'path' => '/',
]);
session_start();

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function respond(int $status, array $data): never {
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

function body(): array {
    $data = json_decode(file_get_contents('php://input'), true);
    return is_array($data) ? $data : [];
}

function user(): ?array {
    return isset($_SESSION['user']) ? $_SESSION['user'] : null;
}

function require_user(): array {
    $u = user();
    if (!$u) respond(401, ['error' => 'Please log in.']);
    return $u;
}

function require_admin(): array {
    $u = require_user();
    if ($u['role'] !== 'admin') {
        respond(403, ['error' => 'Admin access required.']);
    }
    return $u;
}

function clean_text(string $value, int $max = 100): string {
    return mb_substr(trim($value), 0, $max);
}

$method = $_SERVER['REQUEST_METHOD'];
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$path = preg_replace('#^/api#', '', $path);

// Serve the React frontend and its static assets.
if ($method === 'GET') {
    if ($path === '/') {
        header('Content-Type: text/html; charset=utf-8');
        readfile(__DIR__ . '/index.html');
        exit;
    }

    $file = __DIR__ . $path;

    if (is_file($file)) {
        $mime = mime_content_type($file) ?: 'application/octet-stream';
        header('Content-Type: ' . $mime);
        readfile($file);
        exit;
    }
}

/**
 * Automatically verify old pending receipts that have one unused
 * transaction with the exact same reference and amount.
 *
 * This is retained for older pending receipts. Newly uploaded
 * receipts are handled immediately by the /receipts endpoint.
 */
function auto_match_all(PDO $pdo, ?int $adminId): int {
    if (!$adminId) return 0;

    $pdo->beginTransaction();

    try {
        $matches = $pdo->query(
            "SELECT r.id AS receipt_id, t.id AS transaction_id
             FROM receipts r
             INNER JOIN transactions t
                ON t.reference_code = r.reference_code
               AND t.amount = r.amount
             WHERE r.status = 'pending'
               AND r.matched_transaction_id IS NULL
               AND NOT EXISTS (
                   SELECT 1 FROM receipts used
                   WHERE used.matched_transaction_id = t.id
               )
             ORDER BY r.id ASC, t.id ASC
             FOR UPDATE"
        )->fetchAll();

        $count = 0;

        $update = $pdo->prepare(
            "UPDATE receipts
             SET status='verified',
                 matched_transaction_id=?,
                 reviewed_at=NOW(),
                 reviewed_by=?
             WHERE id=?
               AND status='pending'
               AND matched_transaction_id IS NULL"
        );

        $log = $pdo->prepare(
            "INSERT INTO verification_logs
             (receipt_id, admin_id, decision, reason)
             VALUES (?, ?, 'verified', ?)"
        );

        $usedTransactions = [];

        foreach ($matches as $match) {
            $transactionId = (int)$match['transaction_id'];
            $receiptId = (int)$match['receipt_id'];

            if (isset($usedTransactions[$transactionId])) {
                continue;
            }

            $update->execute([
                $transactionId,
                $adminId,
                $receiptId
            ]);

            if ($update->rowCount() === 1) {
                $log->execute([
                    $receiptId,
                    $adminId,
                    'Automatically verified: exact transaction reference and amount matched.'
                ]);

                $usedTransactions[$transactionId] = true;
                $count++;
            }
        }

        $pdo->commit();
        return $count;

    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

function first_admin_id(PDO $pdo): ?int {
    $value = $pdo->query(
        "SELECT id FROM users
         WHERE role='admin'
         ORDER BY id
         LIMIT 1"
    )->fetchColumn();

    return $value === false ? null : (int)$value;
}

try {

    // REGISTER
    if ($method === 'POST' && $path === '/register') {
        $d = body();

        $username = clean_text((string)($d['username'] ?? ''), 60);
        $password = (string)($d['password'] ?? '');

        if (
            !preg_match('/^[a-zA-Z0-9_.-]{3,60}$/', $username) ||
            strlen($password) < 10
        ) {
            respond(422, [
                'error' => 'Username must be 3–60 valid characters and password at least 10 characters.'
            ]);
        }

        $stmt = db()->prepare(
            'INSERT INTO users (username,password_hash) VALUES (?,?)'
        );

        try {
            $stmt->execute([
                $username,
                password_hash($password, PASSWORD_DEFAULT)
            ]);
        } catch (PDOException $e) {
            if ($e->getCode() === '23000') {
                respond(409, ['error' => 'Username already exists.']);
            }
            throw $e;
        }

        respond(201, [
            'message' => 'Account created. You can log in now.'
        ]);
    }

    // LOGIN
    if ($method === 'POST' && $path === '/login') {
        $d = body();

        $stmt = db()->prepare(
            'SELECT id,username,password_hash,role
             FROM users WHERE username=?'
        );

        $stmt->execute([
            clean_text((string)($d['username'] ?? ''), 60)
        ]);

        $u = $stmt->fetch();

        if (
            !$u ||
            !password_verify(
                (string)($d['password'] ?? ''),
                $u['password_hash']
            )
        ) {
            respond(401, [
                'error' => 'Incorrect username or password.'
            ]);
        }

        session_regenerate_id(true);
        unset($u['password_hash']);
        $_SESSION['user'] = $u;

        respond(200, ['user' => $u]);
    }

    // LOGOUT
    if ($method === 'POST' && $path === '/logout') {
        $_SESSION = [];
        session_destroy();

        respond(200, ['message' => 'Logged out.']);
    }

    // CURRENT USER
    if ($method === 'GET' && $path === '/me') {
        respond(200, ['user' => user()]);
    }

    // PUBLIC VERIFIED TRANSACTIONS
    if ($method === 'GET' && $path === '/public/transactions') {
        $rows = db()->query(
            "SELECT r.id, r.amount, r.reference_code, r.status,
                    DATE_FORMAT(r.created_at,'%Y-%m-%d') AS date,
                    r.matched_transaction_id,
                    t.external_id AS transaction_external_id,
                    t.reference_code AS transaction_reference,
                    t.amount AS transaction_amount,
                    t.received_at AS transaction_received_at,
                    t.source AS transaction_source
             FROM receipts r
             LEFT JOIN transactions t
                ON t.id = r.matched_transaction_id
             WHERE r.status='verified'
             ORDER BY r.reviewed_at DESC
             LIMIT 100"
        )->fetchAll();

        respond(200, ['transactions' => $rows]);
    }

    // PUBLIC VERIFIED RECEIPT IMAGES
    if (
        $method === 'GET' &&
        preg_match(
            '#^/public/receipt-image/(\d+)$#',
            $path,
            $publicImageMatch
        )
    ) {
        $imageQuery = db()->prepare(
            "SELECT image_path
             FROM receipts
             WHERE id=? AND status='verified'
             LIMIT 1"
        );

        $imageQuery->execute([
            (int)$publicImageMatch[1]
        ]);

        $publicImage = $imageQuery->fetch();

        if (!$publicImage) {
            respond(404, [
                'error' => 'Verified receipt image not found.'
            ]);
        }

        $uploadRoot = realpath(UPLOAD_DIR);
        $imageName = basename((string)$publicImage['image_path']);

        $imageFile = $uploadRoot
            ? realpath($uploadRoot . DIRECTORY_SEPARATOR . $imageName)
            : false;

        if (
            !$uploadRoot ||
            !$imageFile ||
            dirname($imageFile) !== $uploadRoot ||
            !is_file($imageFile)
        ) {
            respond(404, [
                'error' => 'Stored receipt image is missing.'
            ]);
        }

        $imageMime = (new finfo(FILEINFO_MIME_TYPE))->file($imageFile);

        if (!in_array(
            $imageMime,
            ['image/jpeg', 'image/png', 'image/webp'],
            true
        )) {
            respond(415, [
                'error' => 'Stored file is not a supported image.'
            ]);
        }

        header_remove('Content-Type');
        header('Content-Type: ' . $imageMime);
        header('Content-Length: ' . filesize($imageFile));
        header('Cache-Control: public, max-age=300');
        header('X-Content-Type-Options: nosniff');

        readfile($imageFile);
        exit;
    }

    // PRIVATE RECEIPT IMAGES
    if (
        $method === 'GET' &&
        preg_match('#^/receipt-image/(\d+)$#', $path, $imageMatch)
    ) {
        $viewer = require_user();

        $imageQuery = db()->prepare(
            'SELECT id,user_id,image_path
             FROM receipts
             WHERE id=?
             LIMIT 1'
        );

        $imageQuery->execute([
            (int)$imageMatch[1]
        ]);

        $imageReceipt = $imageQuery->fetch();

        if (!$imageReceipt) {
            respond(404, ['error' => 'Receipt image not found.']);
        }

        if (
            $viewer['role'] !== 'admin' &&
            (int)$viewer['id'] !== (int)$imageReceipt['user_id']
        ) {
            respond(403, [
                'error' => 'You are not allowed to view this receipt image.'
            ]);
        }

        $uploadRoot = realpath(UPLOAD_DIR);
        $imageName = basename((string)$imageReceipt['image_path']);

        $imageFile = $uploadRoot
            ? realpath($uploadRoot . DIRECTORY_SEPARATOR . $imageName)
            : false;

        if (
            !$uploadRoot ||
            !$imageFile ||
            dirname($imageFile) !== $uploadRoot ||
            !is_file($imageFile)
        ) {
            respond(404, [
                'error' => 'Stored receipt image is missing.'
            ]);
        }

        $imageMime = (new finfo(FILEINFO_MIME_TYPE))->file($imageFile);

        if (!in_array(
            $imageMime,
            ['image/jpeg', 'image/png', 'image/webp'],
            true
        )) {
            respond(415, [
                'error' => 'Stored file is not a supported image.'
            ]);
        }

        while (ob_get_level() > 0) {
            ob_end_clean();
        }

        header_remove();
        header('Content-Type: ' . $imageMime);
        header('Content-Length: ' . filesize($imageFile));
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');

        readfile($imageFile);
        exit;
    }

    // ==========================================================
    // IMMEDIATE RECEIPT VERIFICATION
    // New receipts are VERIFIED or REJECTED immediately.
    // They are never inserted as PENDING.
    // ==========================================================
    if ($method === 'POST' && $path === '/receipts') {

        $u = require_user();

        if (
            !isset($_FILES['receipt']) ||
            $_FILES['receipt']['error'] !== UPLOAD_ERR_OK
        ) {
            respond(422, [
                'error' => 'Please choose a receipt image.'
            ]);
        }

        $amount = filter_var(
            $_POST['amount'] ?? null,
            FILTER_VALIDATE_FLOAT
        );

        $reference = clean_text(
            (string)($_POST['reference'] ?? ''),
            100
        );

        if (
            $amount === false ||
            $amount <= 0 ||
            $amount > 1000000 ||
            $reference === ''
        ) {
            respond(422, [
                'error' => 'Enter a valid amount and transaction reference.'
            ]);
        }

        $file = $_FILES['receipt'];

        if ($file['size'] > 5 * 1024 * 1024) {
            respond(422, [
                'error' => 'Maximum image size is 5 MB.'
            ]);
        }

        $mime = (new finfo(FILEINFO_MIME_TYPE))->file(
            $file['tmp_name']
        );

        $allowed = [
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/webp' => 'webp'
        ];

        if (!isset($allowed[$mime])) {
            respond(422, [
                'error' => 'Only JPG, PNG, and WEBP images are accepted.'
            ]);
        }

        if (
            !is_dir(UPLOAD_DIR) &&
            !mkdir(UPLOAD_DIR, 0700, true)
        ) {
            respond(500, [
                'error' => 'Cannot create upload storage.'
            ]);
        }

        $name = bin2hex(random_bytes(16)) . '.' . $allowed[$mime];
        $imagePath = UPLOAD_DIR . '/' . $name;

        if (!move_uploaded_file($file['tmp_name'], $imagePath)) {
            respond(500, ['error' => 'Upload failed.']);
        }

        $pdo = db();

        try {
            $pdo->beginTransaction();

            /*
             * Lock matching transaction rows first.
             * This helps prevent two simultaneous uploads from
             * using the same Vodafone Cash transaction.
             */
            $transactionQuery = $pdo->prepare(
                "SELECT id
                 FROM transactions
                 WHERE reference_code = ?
                   AND amount = ?
                 ORDER BY id ASC
                 FOR UPDATE"
            );

            $transactionQuery->execute([
                $reference,
                $amount
            ]);

            $candidates = $transactionQuery->fetchAll();

            $matchedTransactionId = null;

            /*
             * Find the first matching transaction that has not
             * already been assigned to another receipt.
             */
            $usedQuery = $pdo->prepare(
                "SELECT id
                 FROM receipts
                 WHERE matched_transaction_id = ?
                 LIMIT 1
                 FOR UPDATE"
            );

            foreach ($candidates as $candidate) {
                $candidateId = (int)$candidate['id'];

                $usedQuery->execute([$candidateId]);

                $alreadyUsed = $usedQuery->fetchColumn();

                if ($alreadyUsed === false) {
                    $matchedTransactionId = $candidateId;
                    break;
                }
            }

            /*
             * Decide immediately:
             * matching unused transaction = verified
             * no matching unused transaction = rejected
             */
            $status = $matchedTransactionId !== null
                ? 'verified'
                : 'rejected';

            $adminId = first_admin_id($pdo);

            // Insert receipt with its FINAL status.
            $insert = $pdo->prepare(
                "INSERT INTO receipts
                 (
                    user_id,
                    image_path,
                    amount,
                    reference_code,
                    status,
                    matched_transaction_id,
                    reviewed_at,
                    reviewed_by
                 )
                 VALUES (?, ?, ?, ?, ?, ?, NOW(), ?)"
            );

            $insert->execute([
                $u['id'],
                $name,
                $amount,
                $reference,
                $status,
                $matchedTransactionId,
                $adminId
            ]);

            $receiptId = (int)$pdo->lastInsertId();

            // Save an audit log when an admin account exists.
            if ($adminId !== null) {
                $reason = $status === 'verified'
                    ? 'Automatically verified immediately: exact transaction reference and amount matched an unused transaction.'
                    : 'Automatically rejected immediately: no unused transaction with the exact reference and amount was found at upload time.';

                $log = $pdo->prepare(
                    "INSERT INTO verification_logs
                     (receipt_id, admin_id, decision, reason)
                     VALUES (?, ?, ?, ?)"
                );

                $log->execute([
                    $receiptId,
                    $adminId,
                    $status,
                    $reason
                ]);
            }

            $pdo->commit();

            respond(201, [
                'receipt_id' => $receiptId,
                'status' => $status,
                'message' => $status === 'verified'
                    ? 'تم التحقق بنجاح'
                    : 'فشل التحقق'
            ]);

        } catch (Throwable $e) {

            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            if (is_file($imagePath)) {
                unlink($imagePath);
            }

            throw $e;
        }
    }

    // MY RECEIPTS
    if ($method === 'GET' && $path === '/my-receipts') {
        $u = require_user();

        $stmt = db()->prepare(
            "SELECT r.id,r.amount,r.reference_code,r.status,
                    r.created_at,r.reviewed_at,
                    t.id AS matched_transaction_id,
                    t.external_id AS transaction_external_id,
                    t.reference_code AS transaction_reference,
                    t.amount AS transaction_amount,
                    t.received_at AS transaction_received_at,
                    t.source AS transaction_source
             FROM receipts r
             LEFT JOIN transactions t
                ON t.id=r.matched_transaction_id
             WHERE r.user_id=?
             ORDER BY r.id DESC"
        );

        $stmt->execute([$u['id']]);

        respond(200, [
            'receipts' => $stmt->fetchAll()
        ]);
    }

    // ADMIN RECEIPTS
    if ($method === 'GET' && $path === '/admin/receipts') {
        $admin = require_admin();

        auto_match_all(db(), (int)$admin['id']);

        $rows = db()->query(
            "SELECT r.id,r.amount,r.reference_code,r.status,
                    r.created_at,r.reviewed_at,
                    r.matched_transaction_id,u.username,
                    t.external_id AS transaction_external_id,
                    t.reference_code AS transaction_reference,
                    t.amount AS transaction_amount,
                    t.received_at AS transaction_received_at,
                    t.source AS transaction_source
             FROM receipts r
             JOIN users u ON u.id=r.user_id
             LEFT JOIN transactions t
                ON t.id=r.matched_transaction_id
             ORDER BY r.created_at DESC"
        )->fetchAll();

        respond(200, ['receipts' => $rows]);
    }

    // ADMIN TRANSACTIONS
    if ($method === 'GET' && $path === '/admin/transactions') {
        $admin = require_admin();

        auto_match_all(db(), (int)$admin['id']);

        $rows = db()->query(
            'SELECT id,external_id,reference_code,amount,received_at,source
             FROM transactions
             ORDER BY id DESC
             LIMIT 100'
        )->fetchAll();

        respond(200, ['transactions' => $rows]);
    }

    // ADD ADMIN TEST TRANSACTION
    if ($method === 'POST' && $path === '/admin/transactions') {
        $admin = require_admin();
        $d = body();

        $external = clean_text(
            (string)($d['external_id'] ?? ''),
            150
        );

        $reference = clean_text(
            (string)($d['reference'] ?? ''),
            100
        );

        $amount = filter_var(
            $d['amount'] ?? null,
            FILTER_VALIDATE_FLOAT
        );

        $received = (string)($d['received_at'] ?? '');

        if (
            !$external ||
            !$reference ||
            $amount === false ||
            $amount <= 0 ||
            !$received
        ) {
            respond(422, [
                'error' => 'Provide unique transaction ID, reference, amount, and received date/time.'
            ]);
        }

        $dt = date_create($received);

        if (!$dt) {
            respond(422, ['error' => 'Invalid date/time.']);
        }

        $pdo = db();

        try {
            $stmt = $pdo->prepare(
                "INSERT INTO transactions
                 (external_id,reference_code,amount,received_at,source)
                 VALUES (?,?,?,?, 'admin_test_entry')"
            );

            $stmt->execute([
                $external,
                $reference,
                $amount,
                $dt->format('Y-m-d H:i:s')
            ]);

        } catch (PDOException $e) {
            if ($e->getCode() === '23000') {
                respond(409, [
                    'error' => 'This transaction ID has already been entered.'
                ]);
            }
            throw $e;
        }

        $matchedCount = auto_match_all(
            $pdo,
            (int)$admin['id']
        );

        respond(201, [
            'message' => $matchedCount > 0
                ? 'Transaction added and matching receipt(s) automatically verified.'
                : 'Transaction added. No matching pending receipt was found.',
            'verified_receipts' => $matchedCount
        ]);
    }

    // ADMIN MANUAL RECEIPT DECISION
    if (
        $method === 'POST' &&
        preg_match(
            '#^/admin/receipts/(\d+)/decision$#',
            $path,
            $m
        )
    ) {
        $admin = require_admin();
        $d = body();

        $decision = $d['decision'] ?? '';

        $reason = clean_text(
            (string)($d['reason'] ?? ''),
            500
        );

        if (!in_array($decision, ['verified', 'rejected'], true)) {
            respond(422, ['error' => 'Invalid decision.']);
        }

        $pdo = db();
        $pdo->beginTransaction();

        $q = $pdo->prepare(
            'SELECT * FROM receipts WHERE id=? FOR UPDATE'
        );

        $q->execute([(int)$m[1]]);
        $receipt = $q->fetch();

        if (!$receipt || $receipt['status'] !== 'pending') {
            $pdo->rollBack();

            respond(409, [
                'error' => 'Receipt is no longer pending.'
            ]);
        }

        $transactionId = null;

        if ($decision === 'verified') {
            $q = $pdo->prepare(
                'SELECT t.id
                 FROM transactions t
                 WHERE t.reference_code=?
                   AND t.amount=?
                   AND NOT EXISTS (
                       SELECT 1
                       FROM receipts r
                       WHERE r.matched_transaction_id=t.id
                   )
                 LIMIT 1
                 FOR UPDATE'
            );

            $q->execute([
                $receipt['reference_code'],
                $receipt['amount']
            ]);

            $match = $q->fetch();

            if (!$match) {
                $pdo->rollBack();

                respond(422, [
                    'error' => 'No unused transaction with matching reference and amount.'
                ]);
            }

            $transactionId = $match['id'];
        }

        $q = $pdo->prepare(
            'UPDATE receipts
             SET status=?,
                 matched_transaction_id=?,
                 reviewed_at=NOW(),
                 reviewed_by=?
             WHERE id=?'
        );

        $q->execute([
            $decision,
            $transactionId,
            $admin['id'],
            $receipt['id']
        ]);

        $q = $pdo->prepare(
            'INSERT INTO verification_logs
             (receipt_id,admin_id,decision,reason)
             VALUES (?,?,?,?)'
        );

        $q->execute([
            $receipt['id'],
            $admin['id'],
            $decision,
            $reason
        ]);

        $pdo->commit();

        respond(200, [
            'message' => 'Receipt decision saved.'
        ]);
    }

    // ANDROID SMS BRIDGE
    if ($method === 'POST' && $path === '/sms/transactions') {

        $expectedToken = defined('SMS_INGEST_TOKEN')
            ? (string)SMS_INGEST_TOKEN
            : (string)(getenv('SMS_INGEST_TOKEN') ?: '');

        $authorization = (string)(
            $_SERVER['HTTP_AUTHORIZATION'] ?? ''
        );

        if ($expectedToken === '') {
            respond(503, [
                'error' => 'SMS ingestion token is not configured on the server.'
            ]);
        }

        if (
            !preg_match(
                '/^Bearer\s+(.+)$/i',
                $authorization,
                $tokenMatch
            ) ||
            !hash_equals($expectedToken, trim($tokenMatch[1]))
        ) {
            respond(401, [
                'error' => 'Invalid device token.'
            ]);
        }

        $d = body();

        $transactionId = clean_text(
            (string)($d['transaction_id'] ?? ''),
            80
        );

        $amount = filter_var(
            $d['amount'] ?? null,
            FILTER_VALIDATE_FLOAT
        );

        $received = (string)($d['received_at'] ?? '');

        $senderNumber = clean_text(
            (string)($d['sender_number'] ?? ''),
            32
        );

        $senderName = clean_text(
            (string)($d['sender_name'] ?? ''),
            100
        );

        $walletNumber = clean_text(
            (string)($d['wallet_number'] ?? ''),
            32
        );

        if (
            !preg_match('/^[A-Za-z0-9_-]{1,80}$/', $transactionId) ||
            $amount === false ||
            $amount <= 0 ||
            $amount > 1000000 ||
            !$senderNumber ||
            !$walletNumber ||
            !$received
        ) {
            respond(422, [
                'error' => 'SMS data is incomplete or invalid.'
            ]);
        }

        $dt = DateTime::createFromFormat(
            'Y-m-d\TH:i:s',
            $received
        );

        $dateErrors = DateTime::getLastErrors();

        if (
            !$dt ||
            (
                $dateErrors &&
                (
                    $dateErrors['warning_count'] ||
                    $dateErrors['error_count']
                )
            )
        ) {
            respond(422, [
                'error' => 'Invalid transaction date/time.'
            ]);
        }

        // The Vodafone SMS transaction number is the reference.
        $reference = $transactionId;

        $external = 'vfcash:' .
            preg_replace('/\D+/', '', $walletNumber) .
            ':' .
            $transactionId;

        $pdo = db();

        try {
            $stmt = $pdo->prepare(
                "INSERT INTO transactions
                 (
                    external_id,
                    reference_code,
                    amount,
                    received_at,
                    source,
                    sender_number,
                    sender_name,
                    wallet_number
                 )
                 VALUES (?, ?, ?, ?, 'trusted_bridge', ?, ?, ?)"
            );

            $stmt->execute([
                $external,
                $reference,
                $amount,
                $dt->format('Y-m-d H:i:s'),
                $senderNumber,
                $senderName,
                $walletNumber
            ]);

        } catch (PDOException $e) {

            if ($e->getCode() === '23000') {
                $q = $pdo->prepare(
                    'SELECT id
                     FROM transactions
                     WHERE external_id=?
                     LIMIT 1'
                );

                $q->execute([$external]);

                respond(200, [
                    'message' => 'This SMS transaction was already imported.',
                    'duplicate' => true,
                    'transaction_id' => $q->fetchColumn() ?: null
                ]);
            }

            throw $e;
        }

        /*
         * This only processes old pending receipts.
         * Newly uploaded rejected receipts remain rejected.
         */
        $matchedCount = auto_match_all(
            $pdo,
            first_admin_id($pdo)
        );

        respond(201, [
            'message' => 'Vodafone Cash SMS transaction imported.',
            'duplicate' => false,
            'verified_receipts' => $matchedCount,
            'reference_code' => $reference
        ]);
    }

    respond(404, ['error' => 'Endpoint not found.']);

} catch (Throwable $e) {

    error_log((string)$e);

    respond(500, [
        'error' => 'Server error. Check the PHP error log.'
    ]);
}

