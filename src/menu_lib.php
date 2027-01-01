<?php
declare(strict_types=1);

/** Shared menu/rotation helpers (used by menu planner and list builder). */

const ROTATION_WEEKS = 4;

/** Monday of the week containing $date. */
function monday_of(DateTimeImmutable $date): DateTimeImmutable
{
    $dow = (int)$date->format('N'); // 1 = Monday
    return $date->modify('-' . ($dow - 1) . ' days')->setTime(0, 0);
}

/** The anchor date (a Monday) whose week is rotation week 1. */
function rotation_anchor(PDO $db): DateTimeImmutable
{
    $value = db_val($db, "SELECT setting_value FROM settings WHERE setting_key = 'rotation_anchor_date'");
    if ($value) {
        return monday_of(new DateTimeImmutable($value));
    }
    // Unset: treat the current week as week 1.
    return monday_of(new DateTimeImmutable('today'));
}

/** Rotation week number (1..4) for a given date. */
function rotation_week_for(PDO $db, DateTimeImmutable $date): int
{
    $anchor = rotation_anchor($db);
    $days = (int)$anchor->diff(monday_of($date))->format('%r%a');
    $weeks = intdiv($days, 7);
    return (($weeks % ROTATION_WEEKS) + ROTATION_WEEKS) % ROTATION_WEEKS + 1;
}

/** Last day of the current four-week rotation cycle. */
function menu_rotation_end(DateTimeImmutable $today, int $currentWeek): DateTimeImmutable
{
    return monday_of($today)->modify('+' . ((ROTATION_WEEKS - $currentWeek) * 7 + 6) . ' days');
}

/** Validate an inclusive review range within the current rotation cycle. */
function menu_review_range(mixed $startValue, mixed $endValue, DateTimeImmutable $today, DateTimeImmutable $lastDay): ?array
{
    if (!is_string($startValue) || !is_string($endValue)
        || !preg_match('/^\d{4}-\d{2}-\d{2}$/D', $startValue)
        || !preg_match('/^\d{4}-\d{2}-\d{2}$/D', $endValue)) {
        return null;
    }
    $start = DateTimeImmutable::createFromFormat('!Y-m-d', $startValue);
    $end = DateTimeImmutable::createFromFormat('!Y-m-d', $endValue);
    if (!$start || !$end || $start->format('Y-m-d') !== $startValue || $end->format('Y-m-d') !== $endValue
        || $start < $today->setTime(0, 0) || $end > $lastDay || $start > $end) {
        return null;
    }
    return [$start, $end];
}

/** Use the account's selected review range while it remains in the current cycle. */
function menu_review_default_range(DateTimeImmutable $today, DateTimeImmutable $lastDay): array
{
    $accountId = (int)($_SESSION['account_id'] ?? 0);
    $saved = $_SESSION['menu_review_range'] ?? null;
    if ($accountId > 0 && is_array($saved) && ($saved['account_id'] ?? null) === $accountId) {
        $range = menu_review_range($saved['start'] ?? null, $saved['end'] ?? null, $today, $lastDay);
        if ($range !== null) {
            return $range;
        }
    }
    return [$today, min($today->modify('+6 days'), $lastDay)];
}

/** Enabled meal times, ordered. */
function enabled_meal_times(PDO $db): array
{
    return db_all($db, 'SELECT * FROM meal_times WHERE enabled = 1 ORDER BY sort_order, name');
}

/** Whether a meal date is within an item's keeping window, measured from today. */
function menu_date_within_keep_window(DateTimeImmutable $date, DateTimeImmutable $today, ?int $keepsFor): bool
{
    $days = (int)$today->setTime(0, 0)->diff($date->setTime(0, 0))->format('%r%a');
    return $days >= 0 && ($keepsFor === null || $days <= $keepsFor);
}

/**
 * Expand the rotation over a real date range.
 * Returns one entry per (date, enabled meal time) with any planned recipe,
 * leftover source and skip flag:
 * [date, meal_time_id, meal_time_name, recipe_id, recipe_name,
 *  leftover_of_id, leftover_of_name, skipped]
 */
function expand_menu(PDO $db, DateTimeImmutable $start, int $days): array
{
    $mealTimes = enabled_meal_times($db);
    if (!$mealTimes || $days < 1) {
        return [];
    }

    $slots = [];
    foreach (db_all($db,
        'SELECT ms.week_no, ms.day_of_week, ms.meal_time_id, ms.recipe_id, r.name AS recipe_name
         FROM menu_slots ms LEFT JOIN recipes r ON r.id = ms.recipe_id') as $s) {
        $slots[$s['week_no'] . '-' . $s['day_of_week'] . '-' . $s['meal_time_id']] = $s;
    }
    $leftovers = [];
    foreach (db_all($db,
        'SELECT ml.week_no, ml.day_of_week, ml.meal_time_id, ml.source_recipe_id, r.name AS recipe_name
         FROM menu_leftovers ml LEFT JOIN recipes r ON r.id = ml.source_recipe_id') as $l) {
        $leftovers[$l['week_no'] . '-' . $l['day_of_week'] . '-' . $l['meal_time_id']] = $l;
    }

    $end = $start->modify('+' . ($days - 1) . ' days');
    $skips = [];
    foreach (db_all($db,
        'SELECT skip_date, meal_time_id FROM menu_skips WHERE skip_date BETWEEN ? AND ?',
        [$start->format('Y-m-d'), $end->format('Y-m-d')]) as $sk) {
        $skips[$sk['skip_date'] . '-' . $sk['meal_time_id']] = true;
    }

    $out = [];
    for ($i = 0; $i < $days; $i++) {
        $date = $start->modify('+' . $i . ' days');
        $week = rotation_week_for($db, $date);
        $dow  = (int)$date->format('N');
        foreach ($mealTimes as $mt) {
            $key  = $week . '-' . $dow . '-' . $mt['id'];
            $slot = $slots[$key] ?? null;
            $left = $leftovers[$key] ?? null;
            $out[] = [
                'date'             => $date,
                'week_no'          => $week,
                'day_of_week'      => $dow,
                'meal_time_id'     => (int)$mt['id'],
                'meal_time_name'   => $mt['name'],
                'recipe_id'        => $slot && $slot['recipe_id'] !== null ? (int)$slot['recipe_id'] : null,
                'recipe_name'      => $slot['recipe_name'] ?? null,
                'leftover_of_id'   => $left && $left['source_recipe_id'] !== null ? (int)$left['source_recipe_id'] : null,
                'leftover_of_name' => $left['recipe_name'] ?? null,
                'is_leftover'      => $left !== null,
                'skipped'          => $left !== null || isset($skips[$date->format('Y-m-d') . '-' . $mt['id']]),
            ];
        }
    }
    return $out;
}
