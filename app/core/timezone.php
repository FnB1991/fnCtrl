<?php

declare(strict_types=1);
/** the operating timezone (config app.timezone, applied in bootstrap; Europe/Amsterdam when missing). */
function app_timezone(): DateTimeZone
{
    /** @var DateTimeZone|null $z */
    static $z = null;
    $n = date_default_timezone_get();
    if (!$z || $z->getName() !== $n) {
        $z = new DateTimeZone($n);
    } return $z;
}

/** A strict Y-m-d date (calendar-valid), or null. */
function local_date_or_null(string $value): ?DateTimeImmutable
{
    $value = trim($value);
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
        return null;
    }
    $d = DateTimeImmutable::createFromFormat('!Y-m-d', $value, app_timezone());
    return $d !== false && $d->format('Y-m-d') === $value ? $d : null;
}

/**
 * BUG-02 / G-4: a filter "from day A to day B" in the installation's time zone, as a UTC range for a column stored in
 * UTC: [start of A, start of the day after B). Daylight-saving days are 23 or 25 hours long and are handled by the
 * time zone rules. An empty or invalid date gives null (no bound). The comparison `ts >= ? AND ts < ?` can use an index
 * on ts, unlike DATE(ts).
 * @return array{0:?string,1:?string} UTC 'Y-m-d H:i:s' lower bound (inclusive) and upper bound (exclusive)
 */
function local_day_range_utc(string $from, string $to): array
{
    $utc = new DateTimeZone('UTC');
    $a = local_date_or_null($from);
    $b = local_date_or_null($to);
    return [
        $a ? $a->setTimezone($utc)->format('Y-m-d H:i:s') : null,
        $b ? $b->modify('+1 day')->setTimezone($utc)->format('Y-m-d H:i:s') : null,
    ];
}
