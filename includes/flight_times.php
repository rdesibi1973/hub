<?php
/**
 * flight_times.php — clock times and full dates in a flight text (Calc ARRIVAL / DEPARTURE), 23 Dec 2026.
 *
 * Shared by the ITI parser (modules/iti/includes/iti_intl_flights.php) and the Operations checks
 * (modules/operations/includes/ops_service.php). The JS movement extractor follows the same rules (mxTimes()).
 * Sellers write 12-hour times too: "ET 814 JRO/ADD 07.10 PM -09.30 PM" is 19:10–21:30 (request 2727).
 * No side effects on load; PHP-7 style.
 */

/** Optional AM / PM after a time ("PM", "pm", "P.M."): one capture group, 'A' | 'P' (any case) or absent. */
const FLT_AMPM_RE = '(?:\s*(?i:([AP])\.?M)\b\.?)?';

/** A full numeric date, day first: 25.09.2027, 25/09/2027, 25-09-2027, 25.09.27 (named groups d, m, y). */
const FLT_DATE_RE = '(?<![\d.:\/])(?P<d>0?[1-9]|[12]\d|3[01])(?P<sep>[.\/-])(?P<m>0?[1-9]|1[0-2])(?P=sep)(?P<y>20\d{2}|\d{2})(?![.:\/]?\d)';

/** Hour + minutes + AM / PM marker ('' = none) → "HH:MM". An hour over 12 with a marker is already 24-hour: kept. */
function flt_time_24h(int $h, string $min, string $ap = ''): string {
    $ap = strtoupper($ap);
    if ($ap === 'P' && $h < 12) $h += 12;
    elseif ($ap === 'A' && $h === 12) $h = 0;
    return sprintf('%02d:%s', $h, $min);
}

/** The text with its full numeric dates blanked, same length ("20.09.2027" is not 20:09). */
function flt_blank_dates(string $text): string {
    return (string)preg_replace_callback('/' . FLT_DATE_RE . '/', function ($m) { return str_repeat(' ', strlen($m[0])); }, $text);
}
