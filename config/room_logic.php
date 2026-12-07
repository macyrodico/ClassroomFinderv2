<?php
/**
 * Room status is calculated, never stored.
 *
 *   Checked-In  > Reserved > Scheduled > Vacant   (highest one covering "now" wins)
 *
 * A reservation that nobody checked in to within the grace period is released,
 * so the room goes back to Vacant by itself.
 */
const RESERVATION_GRACE_MINUTES = 10;
const CHECKIN_EARLY_MINUTES = 10;

function sched_start_ts(array $s): int { return strtotime($s['schedule_date'] . ' ' . $s['start_time']); }
function sched_end_ts(array $s): int   { return strtotime($s['schedule_date'] . ' ' . $s['end_time']); }

function schedule_is_released(array $s, int $nowTs): bool
{
    return $s['source_type'] === 'reservation'
        && $s['status'] === 'Reserved'
        && $nowTs > sched_start_ts($s) + RESERVATION_GRACE_MINUTES * 60;
}

/** @return array{status:string,current:?array,next:?array} */
function compute_room_state(array $schedules, int $nowTs): array
{
    $priority = ['Checked-In' => 3, 'Reserved' => 2, 'Scheduled' => 1];
    $current = null;
    $next = null;

    foreach ($schedules as $s) {
        if (schedule_is_released($s, $nowTs)) {
            continue;
        }
        $start = sched_start_ts($s);
        $end = sched_end_ts($s);

        if ($nowTs >= $start && $nowTs < $end) {
            if ($current === null || $priority[$s['status']] > $priority[$current['status']]) {
                $current = $s;
            }
        } elseif ($start > $nowTs) {
            if ($next === null || $start < sched_start_ts($next)) {
                $next = $s;
            }
        }
    }

    return [
        'status'  => $current['status'] ?? 'Vacant',
        'current' => $current,
        'next'    => $next,
    ];
}

function can_check_in(array $s, array $user, int $nowTs): bool
{
    if ($s['status'] === 'Checked-In' || schedule_is_released($s, $nowTs)) {
        return false;
    }
    if ($nowTs < sched_start_ts($s) - CHECKIN_EARLY_MINUTES * 60 || $nowTs >= sched_end_ts($s)) {
        return false;
    }
    $privileged = in_array($user['role'], ['faculty', 'admin'], true);
    if ($s['source_type'] === 'reservation') {
        return $privileged || (int) $s['requested_by'] === (int) $user['id'];
    }
    return $privileged; // CSV class schedules: faculty/admin only
}

/** 24h "HH:MM[:SS]" -> "7:30 AM" */
function fmt12(string $t): string
{
    return date('g:i A', strtotime($t));
}
