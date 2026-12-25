<?php

declare(strict_types=1);

namespace App\Services;

use DateTimeImmutable;
use PDO;

final class OccurrenceService
{
    /**
     * Generate bill occurrences forward for every active bill, from the first
     * of the current month through today + window. Idempotent: relies on
     * UNIQUE (bill_id, due_date) with INSERT IGNORE, and never updates
     * existing rows, so edited amounts and paid state are preserved.
     */
    public static function generateForUser(int $userId): void
    {
        BudgetLock::run($userId, static fn (PDO $pdo) => self::generateForUserLocked($pdo, $userId));
    }

    /** Internal composition only: caller must already hold BudgetLock for this user. */
    public static function generateForUserLocked(PDO $pdo, int $userId): void
    {
        $settings = ScheduleService::userSettings($userId, $pdo);
        if ($settings === null) {
            return;
        }

        $today = new DateTimeImmutable('today');
        $from = $today->modify('first day of this month');
        $to = $today->modify('+' . ScheduleService::windowDays($settings) . ' days');

        $bills = $pdo->prepare(
            'SELECT * FROM bills WHERE user_id = ? AND active = 1'
        );
        $bills->execute([$userId]);

        $insert = $pdo->prepare(
            'INSERT IGNORE INTO bill_occurrences (user_id, bill_id, due_date, amount)
             VALUES (?, ?, ?, ?)'
        );

        $paidDates = $pdo->prepare(
            'SELECT due_date FROM bill_occurrences
             WHERE user_id = ? AND bill_id = ? AND paid = 1 AND due_date BETWEEN ? AND ?'
        );
        $firstDay = $from->format('Y-m-d');
        $lastDay = $to->modify('last day of this month')->format('Y-m-d');

        foreach ($bills->fetchAll() as $bill) {
            $dueDates = self::dueDates($bill, $settings, $from, $to);
            $paidMonths = [];
            if ($dueDates !== [] && $bill['recurrence_type'] === 'monthly_day') {
                // The original due date can differ after a due-day edit.
                $paidDates->execute([$userId, (int) $bill['id'], $firstDay, $lastDay]);
                foreach ($paidDates->fetchAll(PDO::FETCH_COLUMN) as $paidDate) {
                    $paidMonths[substr($paidDate, 0, 7)] = true;
                }
            }
            foreach ($dueDates as $dueDate) {
                if (!isset($paidMonths[substr($dueDate, 0, 7)])) {
                    $insert->execute([$userId, (int) $bill['id'], $dueDate, (string) $bill['default_amount']]);
                }
            }
        }
    }

    /**
     * Due dates for one bill within [$from, $to]. Pure given its inputs
     * (the schedule engine is pure too).
     *
     * @param array<string, mixed> $bill
     * @param array<string, mixed> $settings
     * @return list<string>
     */
    public static function dueDates(array $bill, array $settings, DateTimeImmutable $from, DateTimeImmutable $to): array
    {
        $value = json_decode((string) $bill['recurrence_value'], true);
        if (!is_array($value)) {
            return [];
        }

        if ($bill['recurrence_type'] !== 'one_time' && !empty($bill['starts_on'])) {
            $from = max($from, new DateTimeImmutable((string) $bill['starts_on']));
        }

        switch ((string) $bill['recurrence_type']) {
            case 'monthly_day':
                $day = (int) ($value['day'] ?? 0);
                if ($day < 1 || $day > 31) {
                    return [];
                }
                $dates = [];
                $cursor = $from->modify('first day of this month');
                while ($cursor <= $to) {
                    $date = $cursor->setDate(
                        (int) $cursor->format('Y'),
                        (int) $cursor->format('n'),
                        min($day, (int) $cursor->format('t'))
                    );
                    if ($date >= $from && $date <= $to) {
                        $dates[] = $date->format('Y-m-d');
                    }
                    $cursor = $cursor->modify('first day of next month');
                }

                return $dates;

            case 'one_time':
                $date = parse_date((string) ($value['date'] ?? ''));
                // Past one-time dates still generate (INSERT IGNORE makes it
                // harmless) so a bill entered late still shows up as overdue.
                return ($date !== null && $date <= $to) ? [$date->format('Y-m-d')] : [];

            case 'every_n_paychecks':
                $n = (int) ($value['n'] ?? 0);
                $anchor = parse_date((string) ($value['anchor'] ?? ''));
                if ($n < 1 || $anchor === null) {
                    return [];
                }

                $from = max($from, ScheduleService::generationStart($settings, $from), $anchor);
                $skipped = ScheduleService::countBefore($settings, $anchor, $from);
                $dates = [];
                foreach (ScheduleService::payDates($settings, $from, $to) as $i => $payDate) {
                    if (($skipped + $i) % $n === 0) {
                        $dates[] = $payDate['date'];
                    }
                }
                return $dates;
        }

        return [];
    }

    /**
     * Pure phase filter: the members of $payDates that are the anchor's
     * paycheck or a multiple of $n paychecks after it. Dates before the
     * anchor are excluded (the anchor is the bill's first paycheck). If the
     * anchor no longer lands exactly on a pay date (schedule changed), it
     * snaps to the nearest earlier pay date to keep the phase stable.
     *
     * @param list<string> $payDates sorted Y-m-d strings
     * @return list<string>
     */
    public static function everyNth(array $payDates, string $anchor, int $n): array
    {
        if ($payDates === [] || $n < 1) {
            return [];
        }

        $anchorIndex = null;
        foreach ($payDates as $i => $date) {
            if ($date === $anchor) {
                $anchorIndex = $i;
                break;
            }
            if ($date < $anchor) {
                $anchorIndex = $i; // best "nearest earlier" candidate so far
            }
        }

        if ($anchorIndex === null) {
            // Anchor precedes the whole sequence; treat the first date as
            // phase-aligned only if the anchor is in the future beyond range.
            $anchorIndex = 0;
        }

        $result = [];
        foreach ($payDates as $i => $date) {
            if ($i >= $anchorIndex && ($i - $anchorIndex) % $n === 0 && $date >= $anchor) {
                $result[] = $date;
            }
        }

        return $result;
    }

    /**
     * Mark an occurrence paid. The single seam for both the UI checkbox
     * (source=manual) and a future bank sync (source=sync).
     */
    public static function markPaid(int $occurrenceId, int $userId, string $source = 'manual'): bool
    {
        if (!in_array($source, ['manual', 'sync'], true)) {
            return false;
        }

        return BudgetLock::run($userId, static fn (PDO $pdo): bool =>
            self::setPaidLocked($pdo, $occurrenceId, $userId, true, $source));
    }

    public static function markUnpaid(int $occurrenceId, int $userId): bool
    {
        return BudgetLock::run($userId, static fn (PDO $pdo): bool =>
            self::setPaidLocked($pdo, $occurrenceId, $userId, false));
    }

    /** Internal composition only: caller must already hold BudgetLock for this user. */
    public static function setPaidLocked(PDO $pdo, int $occurrenceId, int $userId, bool $paid, string $source = 'manual'): bool
    {
        $occ = self::ownedLocked($pdo, $occurrenceId, $userId);
        if (!in_array($source, ['manual', 'sync'], true) || $occ === null || $occ['skipped']) {
            return false;
        }
        $stmt = $pdo->prepare($paid
            ? 'UPDATE bill_occurrences SET paid = 1, paid_at = NOW(), paid_source = ? WHERE id = ?'
            : 'UPDATE bill_occurrences SET paid = 0, paid_at = NULL, paid_source = NULL WHERE id = ?');
        $stmt->execute($paid ? [$source, $occurrenceId] : [$occurrenceId]);
        return true;
    }

    public static function skip(int $occurrenceId, int $userId): bool
    {
        return BudgetLock::run($userId, static function (PDO $pdo) use ($occurrenceId, $userId): bool {
            $occ = self::ownedLocked($pdo, $occurrenceId, $userId);
            if ($occ === null || $occ['paid'] || $occ['skipped']) {
                return false;
            }
            $pdo->prepare('UPDATE bill_occurrences SET skipped = 1 WHERE id = ?')->execute([$occurrenceId]);
            $pdo->prepare('DELETE FROM allocations WHERE occurrence_id = ? AND user_id = ?')
                ->execute([$occurrenceId, $userId]);
            return true;
        });
    }

    public static function updateAmount(int $occurrenceId, int $userId, string $amount): bool
    {
        return BudgetLock::run($userId, static function (PDO $pdo) use ($occurrenceId, $userId, $amount): bool {
            $occ = self::ownedLocked($pdo, $occurrenceId, $userId);
            if ($occ === null || $occ['skipped']) {
                return false;
            }
            $pdo->prepare('UPDATE bill_occurrences SET amount = ? WHERE id = ?')->execute([$amount, $occurrenceId]);
            AllocationService::syncSingleAllocationLocked($pdo, $occurrenceId, $userId);
            return true;
        });
    }

    private static function ownedLocked(PDO $pdo, int $occurrenceId, int $userId): ?array
    {
        $stmt = $pdo->prepare('SELECT * FROM bill_occurrences WHERE id = ? AND user_id = ? FOR UPDATE');
        $stmt->execute([$occurrenceId, $userId]);
        return $stmt->fetch() ?: null;
    }
}
