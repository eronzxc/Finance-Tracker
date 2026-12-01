<?php
// Sentimo budget engine: rule-based + 7-day moving average. No external services.
date_default_timezone_set('Asia/Manila');

function peso_fmt($n) { return ($n < 0 ? '−' : '') . '₱' . number_format(abs($n), 2); }

/** Account type flag: true = also tracks income (working student). Defaults to student if the column is missing. */
function sentimo_has_income(PDO $pdo, int $user_id): bool
{
    try {
        $q = $pdo->prepare("SELECT has_income FROM users WHERE id = ?");
        $q->execute([$user_id]);
        return (bool) $q->fetchColumn();
    } catch (PDOException $e) {
        return false;
    }
}

function sentimo_budget_context(PDO $pdo, int $user_id, ?string $today = null): array
{
    $today = $today ?: date('Y-m-d');

    $s = $pdo->prepare("SELECT allowance, cycle_start, cycle_end FROM budget_settings WHERE user_id = ?");
    $s->execute([$user_id]);
    $b = $s->fetch();

    if (!$b || (float)$b['allowance'] <= 0) {
        return ['configured' => false, 'today' => $today];
    }

    $allowance = (float)$b['allowance'];
    $start = $b['cycle_start'];
    $end   = $b['cycle_end'];

    // Today clamped into the cycle (before start -> day 1, after end -> last day).
    $eff = max($start, min($today, $end));
    $d0 = new DateTime($start);
    $dE = new DateTime($end);
    $dT = new DateTime($eff);
    $total_days   = $d0->diff($dE)->days + 1;
    $days_elapsed = $d0->diff($dT)->days + 1;            // includes today
    $days_left    = max(1, $dT->diff($dE)->days + 1);    // includes today
    $cycle_over   = $today > $end;

    // Expenses in cycle, per category
    $q = $pdo->prepare("
        SELECT t.category_id, c.name, SUM(t.amount) AS spent
        FROM transactions t JOIN categories c ON c.id = t.category_id
        WHERE t.user_id = ? AND c.type = 'expense' AND t.date BETWEEN ? AND ?
        GROUP BY t.category_id, c.name");
    $q->execute([$user_id, $start, $end]);
    $by_cat = [];
    $spent = 0.0;
    foreach ($q->fetchAll() as $r) {
        $by_cat[(int)$r['category_id']] = (float)$r['spent'];
        $spent += (float)$r['spent'];
    }

    // Today's spend
    $q = $pdo->prepare("
        SELECT COALESCE(SUM(t.amount),0) FROM transactions t JOIN categories c ON c.id = t.category_id
        WHERE t.user_id = ? AND c.type = 'expense' AND t.date = ?");
    $q->execute([$user_id, $today]);
    $spent_today = (float)$q->fetchColumn();

    $remaining = $allowance - $spent;

    // Daily safe-to-spend: what was left at start of today, spread over days left.
    $remaining_start_today = $remaining + $spent_today;
    $daily_budget = $remaining_start_today > 0 ? $remaining_start_today / $days_left : 0.0;
    $safe_left_today = max(0.0, $daily_budget - $spent_today);

    // Moving average: last 7 days (or fewer if the cycle is younger), clamped to the cycle.
    $win = min(7, $days_elapsed);
    $win_start = (clone $dT)->modify('-' . ($win - 1) . ' days')->format('Y-m-d');
    $q = $pdo->prepare("
        SELECT COALESCE(SUM(t.amount),0) FROM transactions t JOIN categories c ON c.id = t.category_id
        WHERE t.user_id = ? AND c.type = 'expense' AND t.date BETWEEN ? AND ?");
    $q->execute([$user_id, $win_start, $eff]);
    $avg_daily = (float)$q->fetchColumn() / $win;

    // Projection: rest of today tops up to the average, then average for remaining days.
    $future_days = $days_left - 1;
    $projected_spend_ahead = max(0.0, $avg_daily - $spent_today) + $avg_daily * $future_days;
    $projected_end_balance = $remaining - $projected_spend_ahead;

    $runout_date = null;
    $days_short = 0;
    if ($avg_daily > 0 && $remaining > 0) {
        $cover = (int) floor(($remaining + $spent_today) / $avg_daily); // days covered counting from today
        if ($cover < $days_left) {
            $runout_date = (clone $dT)->modify('+' . max(0, $cover) . ' days')->format('Y-m-d');
            $days_short = $days_left - $cover;
        }
    } elseif ($remaining <= 0) {
        $runout_date = $today;
        $days_short = $days_left;
    }

    if ($cycle_over)                                      $status = 'ended';
    elseif ($remaining <= 0 || $projected_end_balance < 0) $status = 'risk';
    elseif ($projected_end_balance < 0.10 * $allowance)   $status = 'tight';
    else                                                  $status = 'ok';

    // Category limits
    $q = $pdo->prepare("
        SELECT l.category_id, c.name, l.limit_amount
        FROM category_limits l JOIN categories c ON c.id = l.category_id
        WHERE l.user_id = ? AND c.type = 'expense' ORDER BY c.name");
    $q->execute([$user_id]);
    $limits = [];
    foreach ($q->fetchAll() as $r) {
        $cid = (int)$r['category_id'];
        $lim = (float)$r['limit_amount'];
        $sp  = $by_cat[$cid] ?? 0.0;
        $pct = $lim > 0 ? ($sp / $lim) * 100 : 0;
        $limits[$cid] = [
            'category_id' => $cid, 'name' => $r['name'], 'limit' => $lim, 'spent' => $sp,
            'left' => $lim - $sp, 'pct' => $pct,
            'state' => $pct >= 100 ? 'over' : ($pct >= 80 ? 'warn' : 'ok'),
        ];
    }

    return [
        'configured' => true, 'today' => $today,
        'allowance' => $allowance, 'cycle_start' => $start, 'cycle_end' => $end,
        'total_days' => $total_days, 'days_elapsed' => $days_elapsed, 'days_left' => $days_left,
        'cycle_over' => $cycle_over,
        'spent' => $spent, 'remaining' => $remaining, 'spent_today' => $spent_today,
        'daily_budget' => $daily_budget, 'safe_left_today' => $safe_left_today,
        'avg_daily' => $avg_daily, 'avg_window' => $win,
        'projected_end_balance' => $projected_end_balance,
        'runout_date' => $runout_date, 'days_short' => $days_short, 'status' => $status,
        'limits' => $limits,
    ];
}

/**
 * Pre-save check. Returns a list of warnings (empty = fine to save quietly).
 * $exclude_tx lets edits ignore the row being edited.
 */
function sentimo_check_expense(PDO $pdo, int $user_id, int $category_id, float $amount, string $date, int $exclude_tx = 0): array
{
    $c = $pdo->prepare("SELECT name, type FROM categories WHERE id = ?");
    $c->execute([$category_id]);
    $cat = $c->fetch();
    if (!$cat || $cat['type'] !== 'expense' || $amount <= 0) return [];

    $ctx = sentimo_budget_context($pdo, $user_id);
    if (!$ctx['configured']) return [];
    if ($date < $ctx['cycle_start'] || $date > $ctx['cycle_end']) return [];

    // If editing, give the old amount back before judging.
    $old = ['amount' => 0.0, 'category_id' => 0, 'date' => ''];
    if ($exclude_tx > 0) {
        $o = $pdo->prepare("SELECT amount, category_id, date FROM transactions WHERE id = ? AND user_id = ?");
        $o->execute([$exclude_tx, $user_id]);
        if ($row = $o->fetch()) $old = ['amount' => (float)$row['amount'], 'category_id' => (int)$row['category_id'], 'date' => $row['date']];
    }
    $in_cycle_old = $old['date'] >= $ctx['cycle_start'] && $old['date'] <= $ctx['cycle_end'];
    $remaining = $ctx['remaining'] + ($in_cycle_old ? $old['amount'] : 0);

    $w = [];
    $fmt = fn($n) => '₱' . number_format($n, 2);

    // 1. Category limit
    if (isset($ctx['limits'][$category_id])) {
        $L = $ctx['limits'][$category_id];
        $spent = $L['spent'] - (($in_cycle_old && $old['category_id'] === $category_id) ? $old['amount'] : 0);
        $after = $spent + $amount;
        if ($after > $L['limit']) {
            $w[] = [
                'type' => 'category_limit', 'severity' => 'high',
                'title' => $L['name'] . ' limit exceeded',
                'text' => "This puts {$L['name']} at {$fmt($after)} of your {$fmt($L['limit'])} limit ({$fmt($after - $L['limit'])} over).",
            ];
        } elseif ($after >= 0.8 * $L['limit']) {
            $w[] = [
                'type' => 'category_near', 'severity' => 'low',
                'title' => $L['name'] . ' is almost at its limit',
                'text' => "After this you will have used " . round($after / $L['limit'] * 100) . "% of {$L['name']} ({$fmt($L['limit'] - $after)} left).",
            ];
        }
    }

    // 2. Daily safe-to-spend (only meaningful for today's entries)
    if ($date === $ctx['today'] && $ctx['spent_today'] >= 0) {
        $already = $ctx['spent_today'] - (($old['date'] === $date) ? $old['amount'] : 0);
        $budget_today = ($remaining + $already) / max(1, $ctx['days_left']);
        $safe = max(0, $budget_today - $already);
        if ($amount > $safe && $budget_today > 0) {
            $w[] = [
                'type' => 'daily_safe', 'severity' => 'medium',
                'title' => 'Above your daily safe-to-spend',
                'text' => "You have {$fmt($safe)} safe to spend today. This entry is {$fmt($amount)}, so you would be {$fmt($amount - $safe)} over and later days get less.",
            ];
        }
    }

    // 3. Whole-cycle money
    if ($amount > $remaining) {
        $w[] = [
            'type' => 'cycle', 'severity' => 'high',
            'title' => 'More than your remaining allowance',
            'text' => "Only {$fmt(max(0, $remaining))} is left until " . date('M j', strtotime($ctx['cycle_end'])) . ". This entry would put you {$fmt($amount - max(0, $remaining))} in the red.",
        ];
    }

    return $w;
}
