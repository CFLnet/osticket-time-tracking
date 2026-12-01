<?php
/**
 * Reads the time formats agents type. Pure PHP; mirrors parseTime() in assets/time-panel.js.
 *
 *   "90" -> 90      "1:30" -> 90     "1.5" or "1.5h" -> 90
 *   "2h" -> 120     "45m" -> 45      "1h 30m" / "1h30m" -> 90
 */
class TTTime {

    /** Minutes as an int, or null when the text can't be read. */
    static function parse($text) {
        $s = strtolower(trim((string) $text));
        if ($s === '')
            return null;
        if (preg_match('/^\d+$/', $s))
            return (int) $s;
        if (preg_match('/^(\d+):([0-5]\d)$/', $s, $m))
            return (int) $m[1] * 60 + (int) $m[2];
        if (preg_match('/^(\d*\.?\d+)\s*h?$/', $s, $m))
            return (int) round((float) $m[1] * 60);
        if (preg_match('/^(?:(\d+)\s*h)?\s*(?:(\d+)\s*m)?$/', $s, $m)
                && (!empty($m[1]) || !empty($m[2])))
            return (int) (isset($m[1]) ? $m[1] : 0) * 60 + (int) (isset($m[2]) ? $m[2] : 0);
        return null;
    }

    /** Timer seconds to billable minutes: any started minute counts. */
    static function secondsToMinutes($seconds) {
        $seconds = (int) $seconds;
        return $seconds <= 0 ? 0 : intdiv($seconds + 59, 60);
    }
}
