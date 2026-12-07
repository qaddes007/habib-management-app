<?php
require_once __DIR__ . '/../security/request_guard.php';
enforceTrustedRequest();
require_once __DIR__ . '/../config/database.php';

$db = getDB();
ensureAddProfitEntriesTable($db);

try {
    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        $where = [];
        $params = [];
        if (isset($_GET['from']) && $_GET['from'] !== '') {
            $where[] = 'profit_date >= ?';
            $params[] = $_GET['from'];
        }
        if (isset($_GET['to']) && $_GET['to'] !== '') {
            $where[] = 'profit_date <= ?';
            $params[] = $_GET['to'];
        }
        $whereSql = $where ? 'WHERE ' . implode(' AND ', $where) : '';
        $stmt = $db->prepare(
            "SELECT id, description, amount, profit_date, created_at
             FROM add_profit_entries
             $whereSql
             ORDER BY profit_date DESC, id DESC"
        );
        $stmt->execute($params);
        $entries = $stmt->fetchAll();
        $totalStmt = $db->prepare("SELECT COALESCE(SUM(amount),0) FROM add_profit_entries $whereSql");
        $totalStmt->execute($params);
        jsonResponse(['success' => true, 'data' => $entries, 'total' => (float)$totalStmt->fetchColumn()]);
    }

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        jsonResponse(['error' => 'Invalid Add Profit request.'], 405);
    }

    $input = json_decode(file_get_contents('php://input'), true);
    if (!is_array($input)) jsonResponse(['error' => 'Invalid JSON'], 400);
    $description = trim((string)($input['description'] ?? ''));
    $amount = (float)($input['amount'] ?? 0);
    $date = (string)($input['profit_date'] ?? date('Y-m-d'));
    if ($description === '' || $amount <= 0) {
        jsonResponse(['error' => 'Description and positive amount are required.'], 400);
    }
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || !checkdate((int)substr($date, 5, 2), (int)substr($date, 8, 2), (int)substr($date, 0, 4))) {
        jsonResponse(['error' => 'A valid profit date is required.'], 400);
    }

    $mutationId = getOfflineMutationId();
    ensureOfflineMutationColumn($db, 'add_profit_entries');
    if ($mutationId !== null) {
        $existing = $db->prepare('SELECT id FROM add_profit_entries WHERE offline_mutation_id=?');
        $existing->execute([$mutationId]);
        $saved = $existing->fetchColumn();
        if ($saved) jsonResponse(['success' => true, 'id' => (int)$saved]);
    }

    ensureDataChangeCounterTable($db);
    $db->beginTransaction();
    $stmt = $db->prepare(
        'INSERT INTO add_profit_entries (description, amount, profit_date, offline_mutation_id)
         VALUES (?, ?, ?, ?)'
    );
    $stmt->execute([$description, $amount, $date, $mutationId]);
    bumpDataChangeToken($db);
    $id = (int)$db->lastInsertId();
    $db->commit();
    jsonResponse(['success' => true, 'id' => $id]);
} catch (Throwable $e) {
    if ($db->inTransaction()) $db->rollBack();
    jsonResponse(['error' => $e->getMessage()], 500);
}
