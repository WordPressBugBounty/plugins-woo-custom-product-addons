<?php

namespace Acowebs\WCPA\Free;

/**
 * Server check of a date value against the minimum and maximum date the field's own picker applies (VAL-015,
 * ticket 37183; Pro has the same rule for all its limit kinds in its own DateLimits class).
 *
 * Until 3.1.11 Free had no server check of a date at all: a date before the field's minimum or after its maximum
 * reached the cart when the browser did not stop it (an iPhone's own date picker, a cached older script, a crafted
 * request, or "Order again" of an old order). FormValidation::validate now refuses such a value with "Please choose
 * an available date for %s".
 *
 * The rule: the server accepts a value only if the picker built by front-app/src/functions.js::datePicConf would
 * offer it. Free's picker is single-date only and applies just two limits, through minMaxDate:
 *
 * | Stored min_date / max_date                       | Editor choice                     | Browser (minMaxDate)      | Server here |
 * | ------------------------------------------------ | --------------------------------- | ------------------------- | ----------- |
 * | {type: 'days', val: '0' / '-1' / '1'} or a number | Today / Yesterday / Tomorrow     | today + val days          | store's day + val, one day of tolerance |
 * | '' or none                                       | None                              | no limit                  | no limit    |
 * | any other object (a Pro fixed date or field limit, from a form made in Pro) | not offered in Free | no date, so no limit | no limit |
 *
 * Days are compared as calendar day numbers read from the text itself (the ORD-010 rule: the value is the day it
 * names). "Today" is the store's day (wp_timezone()); the shopper's browser counts from its own day, up to one day
 * apart, so these limits accept one day either side (owner D2 (a), 2026-11-20). Example: minimum "Tomorrow", store
 * day 2026-11-20: 2026-11-20 passes (tolerance), 2026-11-19 is refused.
 *
 * This class does not use helper.php::getUNIDate: Free's copy reads 'Y-m-d' without '!' and so keeps the time of day
 * (on purpose, for conditions; see its docblock). A value no reader understands is not refused here.
 *
 * @since 3.1.12 (VAL-015)
 */
class DateLimits
{
    /** @var object Field definition */
    private $field;
    /** @var int The store's day number */
    private $today;

    /**
     * @param object $field Field definition (type, min_date, max_date).
     */
    public function __construct($field)
    {
        $this->field = $field;
        $this->today = self::dayNumber(current_datetime()->format('Y-m-d'));
    }

    /**
     * Whether every date in the value is within the field's minimum and maximum.
     *
     * @param mixed $value '2026-12-24' as Free's reader returns it (a list is checked part by part).
     * @return bool
     */
    public function allows($value)
    {
        $min = $this->limitDay(isset($this->field->min_date) ? $this->field->min_date : '');
        $max = $this->limitDay(isset($this->field->max_date) ? $this->field->max_date : '');
        if ($min === null && $max === null) {
            return true;
        }
        $parts = is_array($value) ? array_values($value) : [$value];
        foreach ($parts as $part) {
            $day = $this->read($part);
            if ($day === null) {
                continue;
            }
            if ($min !== null && $day < $min - 1) { // D2: one day of tolerance
                return false;
            }
            if ($max !== null && $day > $max + 1) {
                return false;
            }
        }

        return true;
    }

    /**
     * One limit as Free's minMaxDate resolves it: days from today, or none.
     *
     * @param mixed $v
     * @return int|null Day number, or null for no limit.
     */
    private function limitDay($v)
    {
        if ($v === null || $v === false || $v === '' || ((is_int($v) || is_float($v)) && $v == 0)) {
            return null; // falsy in JavaScript ('0' as text is not)
        }
        if (is_object($v) || is_array($v)) {
            $type = is_object($v) ? (isset($v->type) ? $v->type : null) : (isset($v['type']) ? $v['type'] : null);
            if ($type !== 'days') {
                return null;
            }
            $v = is_object($v) ? (isset($v->val) ? $v->val : null) : (isset($v['val']) ? $v['val'] : null);
        }
        if (is_int($v)) {
            return $this->today + $v;
        }
        if (is_float($v)) {
            return is_finite($v) ? $this->today + (int)$v : null;
        }
        if (is_string($v) && preg_match('/^\s*([+-]?\d+)/', $v, $m)) {
            return $this->today + (int)$m[1];
        }

        return null;
    }

    /**
     * A date text as a day number: 'Y-m-d' (what the picker posts), the site's date format, then PHP's general
     * reader in the store's zone. Null when none reads it.
     */
    private function read($text)
    {
        if (!is_scalar($text)) {
            return null;
        }
        $text = trim((string)$text);
        if ($text === '') {
            return null;
        }
        if (preg_match('/^(\d{4})-(\d{1,2})-(\d{1,2})(?:[ T]\d{1,2}:\d{2}(?::\d{2})?)?$/', $text, $m)) {
            return checkdate((int)$m[2], (int)$m[3], (int)$m[1])
                ? self::dayNumber(sprintf('%04d-%02d-%02d', $m[1], $m[2], $m[3])) : null;
        }
        $format = (string)get_option('date_format');
        if ($format !== '') {
            $d = date_create_from_format('!' . $format, $text, new \DateTimeZone('UTC'));
            if ($d !== false) {
                return self::dayNumber($d->format('Y-m-d'));
            }
        }
        try {
            $d = new \DateTimeImmutable($text, wp_timezone());
        } catch (\Exception $e) {
            return null;
        }

        return self::dayNumber($d->format('Y-m-d'));
    }

    /** Days since 1970-01-01 of a 'Y-m-d' text (no time zone: the calendar day itself). */
    private static function dayNumber($ymd)
    {
        $p = explode('-', $ymd);

        return (int)floor(gmmktime(0, 0, 0, (int)$p[1], (int)$p[2], (int)$p[0]) / 86400);
    }
}
