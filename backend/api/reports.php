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

// Pakistan timezone so bill dates match reports
date_default_timezone_set('Asia/Karachi');

function receivedAmountBetween(PDO $db, string $from, string $to): float {
    $payments = $db->prepare("
        SELECT COALESCE(SUM(LEAST(
            payment.amount,
            GREATEST(bill.paid_amount - COALESCE(prior_payments.total_amount,0),0)
        )),0)
        FROM payment_history payment
        JOIN bills bill ON bill.id = payment.bill_id
        LEFT JOIN (
            SELECT current_payment.id,
                   SUM(previous_payment.amount) AS total_amount
            FROM payment_history current_payment
            JOIN payment_history previous_payment
              ON previous_payment.bill_id = current_payment.bill_id
             AND (
                 previous_payment.paid_at < current_payment.paid_at
                 OR (
                     previous_payment.paid_at = current_payment.paid_at
                     AND previous_payment.id < current_payment.id
                 )
             )
            GROUP BY current_payment.id
        ) prior_payments ON prior_payments.id = payment.id
        WHERE payment.paid_at >= ? AND payment.paid_at < ?
    ");
    $payments->execute([$from, $to]);
    $recordedPayments = (float)$payments->fetchColumn();

    $legacyPayments = $db->prepare("
        SELECT COALESCE(SUM(GREATEST(b.paid_amount - COALESCE(ph.total_amount,0),0)),0)
        FROM bills b
        LEFT JOIN (
            SELECT bill_id, SUM(amount) AS total_amount
            FROM payment_history
            GROUP BY bill_id
        ) ph ON ph.bill_id = b.id
        WHERE DATE(b.created_at) >= ? AND DATE(b.created_at) < ?
    ");
    $legacyPayments->execute([$from, $to]);
    $untrackedPayments = (float)$legacyPayments->fetchColumn();

    $entries = $db->prepare('SELECT COALESCE(SUM(amount),0) FROM add_profit_entries WHERE profit_date >= ? AND profit_date < ?');
    $entries->execute([$from, $to]);
    $standaloneProfit = (float)$entries->fetchColumn();

    return $recordedPayments + $untrackedPayments + $standaloneProfit;
}

$db = getDB();
ensureAddProfitEntriesTable($db);
try {
    $db->exec("SET time_zone = '+05:00'");
} catch (Exception $e) { /* ignore if not allowed */ }

$period = $_GET['period'] ?? 'all';

$currentDate = date('Y-m-d');
$today = $currentDate;
if (!empty($_GET['from']) && !empty($_GET['to'])) {
    $period = 'range';
}
// always include tomorrow buffer so TZ never hides today's bills
$to = date('Y-m-d', strtotime('+1 day'));

// Explicit date range from Dashboard
if ($period === 'range') {
    $from = $_GET['from'];
    $lastDay = $_GET['to'];
    $to = date('Y-m-d', strtotime($lastDay . ' +1 day'));
    $today = $lastDay;
// Specific calendar month: period=2026-03
} elseif (preg_match('/^\d{4}-\d{2}$/', $period)) {
    $from = $period . '-01';
    $lastDay = date('Y-m-t', strtotime($from));
    $to = date('Y-m-d', strtotime($lastDay . ' +1 day'));
} elseif (preg_match('/^year:(\d{4})$/', $period, $ym)) {
    // Full calendar year
    $from = $ym[1] . '-01-01';
    $to = date('Y-m-d', strtotime(($ym[1] + 1) . '-01-01'));
} else {
    switch ($period) {
        case 'weekly':
            // Working week: Saturday → Thursday
            // PHP: 0=Sun ... 6=Sat
            $dow = (int)date('w'); // today
            if ($dow === 6) {
                // Saturday = start of this week
                $from = $today;
            } elseif ($dow === 5) {
                // Friday = off / after week → last week's Saturday
                $from = date('Y-m-d', strtotime('last saturday'));
            } elseif ($dow === 0) {
                // Sunday → this week's Saturday was yesterday
                $from = date('Y-m-d', strtotime('yesterday')); // sat
            } else {
                // Mon(1)–Thu(4): go back to most recent Saturday
                $from = date('Y-m-d', strtotime('last saturday'));
            }
            // End = Thursday of same week (Sat+5) or today if earlier
            $weekThu = date('Y-m-d', strtotime($from . ' +5 days'));
            $to = date('Y-m-d', strtotime(min($weekThu, $today) . ' +1 day'));
            break;
        case 'monthly':
            $from = date('Y-m-01');
            break;
        case 'daily':
            $from = date('Y-m-d', strtotime('-1 day'));
            break;
        case 'all':
        default:
            $from = '2000-01-01';
            break;
    }
}

$periodEnd = date('Y-m-d', strtotime($to . ' -1 day'));

try {
    $stmt = $db->prepare("
        SELECT 
            COUNT(*) as bill_count,
            COALESCE(SUM(grand_total),0) as gross_total,
            COALESCE(SUM(discount),0) as total_discount,
            COALESCE(SUM(net_total),0) as net_total,
            0 as total_paid,
            COALESCE(SUM(remaining_balance),0) as total_remaining,
            COALESCE(SUM(personal_total),0) as bill_personal
        FROM bills
        WHERE DATE(created_at) BETWEEN ? AND ?
    ");
    $stmt->execute([$from, $to]);
    $revenue = $stmt->fetch();
    $revenue['total_paid'] = receivedAmountBetween($db, $from, $to);
    $profitSalesStmt = $db->prepare('SELECT COALESCE(SUM(amount),0) FROM add_profit_entries WHERE profit_date BETWEEN ? AND ?');
    $profitSalesStmt->execute([$from, $periodEnd]);
    $standaloneProfitSales = (float)$profitSalesStmt->fetchColumn();
    $revenue['gross_total'] = (float)$revenue['gross_total'] + $standaloneProfitSales;
    $revenue['net_total'] = (float)$revenue['net_total'] + $standaloneProfitSales;

    $stmt = $db->prepare("SELECT COALESCE(SUM(amount),0) FROM expenses WHERE expense_date BETWEEN ? AND ?");
    $stmt->execute([$from, $to]);
    $bizExp = (float)$stmt->fetchColumn();

    $stmt = $db->prepare("SELECT COALESCE(SUM(amount),0) FROM personal_expenses WHERE expense_date BETWEEN ? AND ?");
    $stmt->execute([$from, $to]);
    $persExp = (float)$stmt->fetchColumn();

    $totalPersonal = $persExp + (float)$revenue['bill_personal'];
    $collected = (float)$revenue['total_paid'];
    $profit = $collected - $totalPersonal - $bizExp;

    $stmt = $db->prepare("
        SELECT COALESCE(NULLIF(TRIM(bf.bill_category), ''), 'cnc_only') as bill_category,
               COUNT(*) as items, COALESCE(SUM(bf.total),0) as amount
        FROM bill_frames bf
        JOIN bills b ON b.id = bf.bill_id
        WHERE DATE(b.created_at) BETWEEN ? AND ?
        GROUP BY COALESCE(NULLIF(TRIM(bf.bill_category), ''), 'cnc_only')
        ORDER BY amount DESC
    ");
    $stmt->execute([$from, $to]);
    $byCategory = $stmt->fetchAll();

    // Client-wise totals for period
    $stmt = $db->prepare("
        SELECT b.client_name,
               COUNT(*) as bills,
               COALESCE(SUM(b.net_total),0) as net_total,
               COALESCE(SUM(b.paid_amount),0) as paid,
               COALESCE(SUM(b.remaining_balance),0) as remaining,
               MAX(b.created_at) as last_date
        FROM bills b
        WHERE DATE(b.created_at) BETWEEN ? AND ?
        GROUP BY b.client_name
        ORDER BY net_total DESC
    ");
    $stmt->execute([$from, $to]);
    $byClient = $stmt->fetchAll();

    // All sheet-material usage — MS-CNC / SS-CNC / SG-CNC / GP (legacy aliases mapped)
    $stmt = $db->prepare("
        SELECT
            bf.material,
            bf.cnc_material,
            bf.gauge,
            bf.cnc_gauge,
            bf.pipe_gauge,
            bf.sheet_size,
            bf.area,
            bf.total,
            bf.rate,
            bf.bill_category,
            bf.pcs,
            b.created_at as used_at,
            b.sr_no,
            b.client_name
        FROM bill_frames bf
        JOIN bills b ON b.id = bf.bill_id
        WHERE DATE(b.created_at) BETWEEN ? AND ?
        ORDER BY b.created_at DESC
    ");
    $stmt->execute([$from, $to]);
    $rawFrames = $stmt->fetchAll();

    $agg = [];
    $usageDetail = [];
    foreach ($rawFrames as $row) {
        $rawMat = trim($row['cnc_material'] ?: $row['material'] ?: '');
        if ($rawMat === '') $rawMat = '(no material)';
        $base = $rawMat;
        // normalize known sheet bases from composites + legacy names
        foreach (['MS-CNC', 'SS-CNC', 'SG-CNC', 'GP', 'MS-BLACK', 'SS-SILVER', 'SS-GOLDEN'] as $b) {
            if (strcasecmp($rawMat, $b) === 0 || preg_match('/' . preg_quote($b, '/') . '$/i', $rawMat)) {
                $base = $b;
                if (strcasecmp($b, 'MS-BLACK') === 0) $base = 'MS-CNC';
                if (strcasecmp($b, 'SS-SILVER') === 0) $base = 'SS-CNC';
                if (strcasecmp($b, 'SS-GOLDEN') === 0) $base = 'SG-CNC';
                break;
            }
        }

        if ($row['bill_category'] === 'pipe_grill') {
            $gauge = $row['pipe_gauge'] ?: $row['gauge'] ?: '';
        } elseif ($row['bill_category'] === 'cnc_only') {
            $gauge = $row['gauge'] ?: $row['cnc_gauge'] ?: '';
        } elseif ($row['bill_category'] === 'cnc_pipe') {
            $gauge = $row['cnc_gauge'] ?: $row['gauge'] ?: '';
        } else {
            $gauge = $row['gauge'] ?: $row['cnc_gauge'] ?: '';
        }
        $size = $row['sheet_size'] ?: '';
        $pcs = max(1, (int)$row['pcs']);
        $lineTotal = (float)($row['total'] ?? 0);
        $cat = $row['bill_category'] ?? '';
        $area = (float)$row['area'];
        if (in_array($cat, ['bending_sheet', 'only_cutting'], true)) {
            if (preg_match('/^(\d+(?:\.\d+)?)\s*x\s*(\d+(?:\.\d+)?)$/i', $size, $matches)) {
                $area = (float)$matches[1] * (float)$matches[2] * $pcs;
            }
        } elseif ($cat === 'sheet_sale' && $area === 0.0 && preg_match('/^(\d+(?:\.\d+)?)\s*x\s*(\d+(?:\.\d+)?)$/i', $size, $matches)) {
            $area = (float)$matches[1] * (float)$matches[2] * $pcs;
        }

        $key = $base . '|' . $gauge . '|' . $size . '|' . $cat;
        if (!isset($agg[$key])) {
            $agg[$key] = [
                'material' => $base,
                'gauge' => $gauge,
                'sheet_size' => $size,
                'bill_category' => $cat,
                'total_area' => 0,
                'total_amount' => 0,
                'items' => 0,
                'clients' => [],
            ];
        }
        $agg[$key]['total_area'] += $area;
        $agg[$key]['total_amount'] += $lineTotal;
        $agg[$key]['items'] += $pcs;
        $cn = $row['client_name'] ?? '';
        if ($cn && !in_array($cn, $agg[$key]['clients'])) {
            $agg[$key]['clients'][] = $cn;
        }

        $usageDetail[] = [
            'material' => $base,
            'gauge' => $gauge,
            'sheet_size' => $size,
            'bill_category' => $cat,
            'area' => $area,
            'pcs' => $pcs,
            'amount' => $lineTotal,
            'sr_no' => $row['sr_no'],
            'client_name' => $row['client_name'],
            'used_at' => $row['used_at'],
        ];
    }
    // clients as comma string for JSON simplicity
    foreach ($agg as &$a) {
        $a['clients'] = implode(', ', $a['clients']);
    }
    unset($a);
    $materialUsage = array_values($agg);

    $stock = $db->query('SELECT * FROM sheet_stock ORDER BY material, gauge, sheet_size')->fetchAll();

    $stmt = $db->prepare("SELECT id, sr_no, client_name, net_total, paid_amount, remaining_balance, payment_status, created_at
                          FROM bills WHERE DATE(created_at) BETWEEN ? AND ? ORDER BY created_at DESC LIMIT 50");
    $stmt->execute([$from, $to]);
    $recentBills = $stmt->fetchAll();

    $allTimeTo = date('Y-m-d', strtotime($currentDate . ' +1 day'));
    $allStmt = $db->prepare("SELECT COUNT(*), COALESCE(SUM(grand_total),0), COALESCE(SUM(paid_amount),0), COALESCE(SUM(remaining_balance),0), COALESCE(SUM(personal_total),0) FROM bills WHERE DATE(created_at) < ?");
    $allStmt->execute([$allTimeTo]);
    [$allBillCount, $allGrand, $allPaid, $allRemaining, $allBillPersonal] = $allStmt->fetch(PDO::FETCH_NUM);
    $allProfitStmt = $db->prepare('SELECT COALESCE(SUM(amount),0) FROM add_profit_entries WHERE profit_date < ?');
    $allProfitStmt->execute([$allTimeTo]);
    $allStandaloneProfit = (float)$allProfitStmt->fetchColumn();

    $allBusinessStmt = $db->prepare('SELECT COALESCE(SUM(amount),0) FROM expenses WHERE expense_date < ?');
    $allBusinessStmt->execute([$allTimeTo]);
    $allBusinessExpenses = (float)$allBusinessStmt->fetchColumn();

    $allPersonalStmt = $db->prepare('SELECT COALESCE(SUM(amount),0) FROM personal_expenses WHERE expense_date < ?');
    $allPersonalStmt->execute([$allTimeTo]);
    $allPersonalExpenses = (float)$allPersonalStmt->fetchColumn();

    $monthProfits = [];
    $firstActivityStmt = $db->query("
        SELECT MIN(activity_date) FROM (
            SELECT DATE(created_at) AS activity_date FROM bills
            UNION ALL SELECT DATE(paid_at) FROM payment_history
            UNION ALL SELECT profit_date FROM add_profit_entries
            UNION ALL SELECT expense_date FROM expenses
            UNION ALL SELECT expense_date FROM personal_expenses
        ) activity_dates
        WHERE activity_date >= '2000-01-01'
    ");
    $firstActivityDate = $firstActivityStmt->fetchColumn();
    $monthCursor = new DateTime($currentDate);
    $monthCursor->setDate((int)$monthCursor->format('Y'), (int)$monthCursor->format('m'), 1);
    $monthCursor->modify('-1 month');

    $latestMonthCursor = clone $monthCursor;
    $firstMonthCursor = $firstActivityDate ? new DateTime(substr((string)$firstActivityDate, 0, 7) . '-01') : clone $monthCursor;
    $cumulativeProfit = 0.0;

    $monthList = [];
    $cursor = clone $firstMonthCursor;
    while ($cursor <= $latestMonthCursor) {
        $monthList[] = $cursor->format('Y-m');
        $cursor->modify('+1 month');
    }

    foreach ($monthList as $monthKey) {
        $monthFrom = $monthKey . '-01';
        $monthToExclusive = date('Y-m-01', strtotime($monthFrom . ' +1 month'));

        $monthPaid = receivedAmountBetween($db, $monthFrom, $monthToExclusive);

        $billPersonalStmt = $db->prepare("SELECT COALESCE(SUM(personal_total),0) FROM bills WHERE DATE(created_at) >= ? AND DATE(created_at) < ?");
        $billPersonalStmt->execute([$monthFrom, $monthToExclusive]);
        $monthBillPersonal = (float)$billPersonalStmt->fetchColumn();

        $expStmt = $db->prepare("SELECT COALESCE(SUM(amount),0) FROM expenses WHERE expense_date >= ? AND expense_date < ?");
        $expStmt->execute([$monthFrom, $monthToExclusive]);
        $monthBusiness = (float)$expStmt->fetchColumn();

        $personalStmt = $db->prepare("SELECT COALESCE(SUM(amount),0) FROM personal_expenses WHERE expense_date >= ? AND expense_date < ?");
        $personalStmt->execute([$monthFrom, $monthToExclusive]);
        $monthPersonal = (float)$personalStmt->fetchColumn();

        $monthlyProfit = (float)$monthPaid - (float)$monthBillPersonal - $monthPersonal - $monthBusiness;
        $cumulativeProfit += $monthlyProfit;
        $monthProfits[] = [
            'month' => $monthKey,
            'label' => date('F Y', strtotime($monthFrom)),
            'profit' => $cumulativeProfit,
            'monthly_profit' => $monthlyProfit,
        ];
    }
    $monthProfits = array_reverse($monthProfits);

    $currentMonthFrom = date('Y-m-01', strtotime($currentDate));
    $currentMonthEnd = date('Y-m-01', strtotime($currentMonthFrom . ' +1 month'));
    $currentMonthReceived = receivedAmountBetween($db, $currentMonthFrom, $currentMonthEnd);
    $currentMonthBillStmt = $db->prepare('SELECT COUNT(*) FROM bills WHERE DATE(created_at) >= ? AND DATE(created_at) < ?');
    $currentMonthBillStmt->execute([$currentMonthFrom, $currentMonthEnd]);
    $currentMonthBillCount = (int)$currentMonthBillStmt->fetchColumn();

    $currentMonthExpensesStmt = $db->prepare("
        SELECT
            (SELECT COALESCE(SUM(amount),0) FROM expenses WHERE expense_date >= ? AND expense_date < ?) AS business_expenses,
            (SELECT COALESCE(SUM(amount),0) FROM personal_expenses WHERE expense_date >= ? AND expense_date < ?) AS personal_expenses,
            (SELECT COALESCE(SUM(personal_total),0) FROM bills WHERE DATE(created_at) >= ? AND DATE(created_at) < ?) AS bill_personal
    ");
    $currentMonthExpensesStmt->execute([
        $currentMonthFrom, $currentMonthEnd,
        $currentMonthFrom, $currentMonthEnd,
        $currentMonthFrom, $currentMonthEnd,
    ]);
    $currentMonthCosts = $currentMonthExpensesStmt->fetch(PDO::FETCH_ASSOC);
    $currentMonthProfit = $currentMonthReceived
        - (float)$currentMonthCosts['business_expenses']
        - (float)$currentMonthCosts['personal_expenses']
        - (float)$currentMonthCosts['bill_personal'];
    $currentMonthExpenses = (float)$currentMonthCosts['business_expenses']
        + (float)$currentMonthCosts['personal_expenses']
        + (float)$currentMonthCosts['bill_personal'];
    $profitEntryStmt = $db->prepare(
        'SELECT id, description, amount, profit_date
         FROM add_profit_entries
         WHERE profit_date BETWEEN ? AND ?
         ORDER BY profit_date DESC, id DESC'
    );
    $profitEntryStmt->execute([$from, $periodEnd]);
    $addProfitEntries = $profitEntryStmt->fetchAll();

    jsonResponse([
        'success' => true,
        'period' => $period,
        'from' => $from,
        'to' => $periodEnd,
        'revenue' => $revenue,
        'business_expenses' => $bizExp,
        'personal_expenses' => $persExp,
        'bill_personal_expenses' => (float)$revenue['bill_personal'],
        'profit' => $profit,
        'by_category' => $byCategory,
        'by_client' => $byClient,
        'material_usage' => $materialUsage,
        'usage_detail' => $usageDetail,
        'all_time_grand' => (float)$allGrand + $allStandaloneProfit,
        'all_time_paid' => (float)$allPaid + $allStandaloneProfit,
        'all_time_remaining' => (float)$allRemaining,
        'all_time_bill_count' => (int)$allBillCount,
        'all_time_expenses' => $allBusinessExpenses + $allPersonalExpenses,
        'all_time_profit' => (float)$allPaid + $allStandaloneProfit - (float)$allBillPersonal - $allBusinessExpenses - $allPersonalExpenses,
        'add_profit_entries' => $addProfitEntries,
        'current_month_bill_count' => $currentMonthBillCount,
        'current_month_expenses' => $currentMonthExpenses,
        'month_profits' => $monthProfits,
        'current_month_received' => $currentMonthReceived,
        'current_month_profit' => $currentMonthProfit,
        'stock' => $stock,
        'recent_bills' => $recentBills,
    ]);
} catch (Exception $e) {
    jsonResponse(['error' => $e->getMessage()], 500);
}
