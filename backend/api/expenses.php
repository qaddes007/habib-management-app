<?php
require_once __DIR__ . '/../security/request_guard.php';
enforceTrustedRequest();
require_once __DIR__ . '/../config/database.php';

set_exception_handler(function($e) {
    http_response_code(500);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['error' => $e->getMessage()]);
    exit;
});

$db = getDB();
try { $db->exec("ALTER TABLE personal_expenses ADD COLUMN category VARCHAR(100) DEFAULT 'Food'"); } catch (Exception $e) {}
try { $db->exec("UPDATE personal_expenses SET category='Food' WHERE category IS NULL OR TRIM(category)='' "); } catch (Exception $e) {}
$method = $_SERVER['REQUEST_METHOD'];
$action = $_GET['action'] ?? '';
$type = $_GET['type'] ?? 'business'; // business | personal

$table = $type === 'personal' ? 'personal_expenses' : 'expenses';

try {
    switch ($method) {
        case 'GET':
            $dateFrom = $_GET['from'] ?? date('Y-m-d');
            $dateTo   = $_GET['to'] ?? date('Y-m-d');

            $category = trim($_GET['category'] ?? 'All');
            if ($type === 'all') {
                $whereBusiness = 'expense_date BETWEEN ? AND ?';
                $paramsBusiness = [$dateFrom, $dateTo];
                $wherePersonal = 'expense_date BETWEEN ? AND ?';
                $paramsPersonal = [$dateFrom, $dateTo];
                if ($category !== '' && strcasecmp($category, 'All') !== 0) {
                    if (strcasecmp($category, 'Others') === 0) {
                        $whereBusiness .= " AND category IN ('Others','Other')";
                    } elseif (strcasecmp($category, 'Utility Bills') === 0) {
                        $whereBusiness .= " AND category IN ('Utility Bills','Utilities')";
                    } else {
                        $whereBusiness .= ' AND category=?';
                        $paramsBusiness[] = $category;
                    }
                    $wherePersonal .= " AND COALESCE(NULLIF(category,''),'Food')=?";
                    $paramsPersonal[] = $category;
                }
                $rows = [];
                $bizStmt = $db->prepare("SELECT id, description, amount, category, expense_date, 'business' AS expense_type FROM expenses WHERE $whereBusiness ORDER BY expense_date DESC, id DESC");
                $bizStmt->execute($paramsBusiness);
                foreach ($bizStmt->fetchAll() as $row) $rows[] = $row;
                $perStmt = $db->prepare("SELECT id, description, amount, COALESCE(NULLIF(category,''),'Food') AS category, expense_date, 'personal' AS expense_type FROM personal_expenses WHERE $wherePersonal ORDER BY expense_date DESC, id DESC");
                $perStmt->execute($paramsPersonal);
                foreach ($perStmt->fetchAll() as $row) $rows[] = $row;
                usort($rows, function($a, $b) {
                    $dateCompare = strcmp((string)$b['expense_date'], (string)$a['expense_date']);
                    return $dateCompare !== 0 ? $dateCompare : ((int)$b['id'] - (int)$a['id']);
                });
                $total = array_sum(array_map(fn($row) => (float)$row['amount'], $rows));
            } else {
                $where = 'expense_date BETWEEN ? AND ?';
                $params = [$dateFrom, $dateTo];
                if ($category !== '' && strcasecmp($category, 'All') !== 0) {
                    $column = $type === 'personal' ? "COALESCE(NULLIF(category,''),'Food')" : 'category';
                    if ($type === 'business' && strcasecmp($category, 'Others') === 0) {
                        $where .= " AND category IN ('Others','Other')";
                    } elseif ($type === 'business' && strcasecmp($category, 'Utility Bills') === 0) {
                        $where .= " AND category IN ('Utility Bills','Utilities')";
                    } else {
                        $where .= " AND $column=?";
                        $params[] = $category;
                    }
                }
                $stmt = $db->prepare("SELECT *, '" . ($type === 'personal' ? 'personal' : 'business') . "' AS expense_type FROM $table WHERE $where ORDER BY expense_date DESC, id DESC");
                $stmt->execute($params);
                $rows = $stmt->fetchAll();
                $sumColumn = $type === 'personal' ? 'amount' : 'amount';
                $sumStmt = $db->prepare("SELECT COALESCE(SUM($sumColumn),0) FROM $table WHERE $where");
                $sumStmt->execute($params);
                $total = (float)$sumStmt->fetchColumn();
            }

            jsonResponse(['success' => true, 'data' => $rows, 'total' => $total]);

        case 'POST':
            $input = json_decode(file_get_contents('php://input'), true);
            if (!$input) jsonResponse(['error' => 'Invalid JSON'], 400);

            $desc = trim($input['description'] ?? '');
            $amount = (float)($input['amount'] ?? 0);
            $date = $input['expense_date'] ?? date('Y-m-d');
            $cat = trim($input['category'] ?? ($type === 'personal' ? 'Food' : 'General'));
            if ($type === 'personal') $cat = $cat === '' ? 'Food' : $cat;

            if ($desc === '' || $amount <= 0) jsonResponse(['error' => 'Description and amount required'], 400);

            // Update existing expense
            if ($action === 'update') {
                $id = (int)($input['id'] ?? 0);
                if ($id <= 0) jsonResponse(['error' => 'Invalid ID'], 400);
                $mutationId = getOfflineMutationId();
                if ($mutationId !== null) {
                    ensureOfflineMutationColumn($db, $table);
                    $existing = $db->prepare("SELECT id FROM `$table` WHERE offline_mutation_id=?");
                    $existing->execute([$mutationId]);
                    $saved = $existing->fetch();
                    if ($saved) jsonResponse(['success' => true, 'id' => (int)$saved['id']]);
                }
                $record = $db->prepare("SELECT id FROM `$table` WHERE id=?");
                $record->execute([$id]);
                if (!$record->fetch()) jsonResponse(['error' => 'Expense not found'], 404);
                if ($type === 'personal') {
                    $sql = 'UPDATE personal_expenses SET description=?, amount=?, category=?, expense_date=?';
                    $params = [$desc, $amount, $cat ?: 'Food', $date];
                } else {
                    $sql = 'UPDATE expenses SET description=?, amount=?, category=?, expense_date=?';
                    $params = [$desc, $amount, $cat, $date];
                }
                if ($mutationId !== null) {
                    $sql .= ', offline_mutation_id=?';
                    $params[] = $mutationId;
                }
                $sql .= ' WHERE id=?';
                $params[] = $id;
                ensureDataChangeCounterTable($db);
                $db->beginTransaction();
                $db->prepare($sql)->execute($params);
                bumpDataChangeToken($db);
                $db->commit();
                jsonResponse(['success' => true, 'id' => $id]);
            }

            $mutationId = getOfflineMutationId();
            ensureOfflineMutationColumn($db, $table);
            if ($mutationId !== null) {
                $existing = $db->prepare("SELECT id FROM `$table` WHERE offline_mutation_id=?");
                $existing->execute([$mutationId]);
                $saved = $existing->fetch();
                if ($saved) jsonResponse(['success' => true, 'id' => (int)$saved['id']]);
            }

            ensureDataChangeCounterTable($db);
            $db->beginTransaction();
            if ($type === 'personal') {
                $db->prepare('INSERT INTO personal_expenses (description, amount, category, expense_date, offline_mutation_id) VALUES (?,?,?,?,?)')
                   ->execute([$desc, $amount, $cat ?: 'Food', $date, $mutationId]);
            } else {
                $db->prepare('INSERT INTO expenses (description, amount, category, expense_date, offline_mutation_id) VALUES (?,?,?,?,?)')
                   ->execute([$desc, $amount, $cat, $date, $mutationId]);
            }
            bumpDataChangeToken($db);
            $newId = (int)$db->lastInsertId();
            $db->commit();
            jsonResponse(['success' => true, 'id' => $newId]);

        case 'DELETE':
            $id = (int)($_GET['id'] ?? 0);
            if ($id <= 0) jsonResponse(['error' => 'Invalid ID'], 400);
            ensureDataChangeCounterTable($db);
            $db->beginTransaction();
            $delete = $db->prepare("DELETE FROM $table WHERE id=?");
            $delete->execute([$id]);
            if ($delete->rowCount() > 0) bumpDataChangeToken($db);
            $db->commit();
            jsonResponse(['success' => true]);

        default:
            jsonResponse(['error' => 'Method not allowed'], 405);
    }
} catch (Exception $e) {
    if ($db->inTransaction()) $db->rollBack();
    jsonResponse(['error' => $e->getMessage()], 500);
}
