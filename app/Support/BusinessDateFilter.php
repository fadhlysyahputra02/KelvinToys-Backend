<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * Filter tanggal kalender bisnis (Asia/Jakarta) untuk kolom TIMESTAMP.
 *
 * `whereDate()` bergantung pada zona sesi database: MySQL `DATE(col)`
 * mengonversi TIMESTAMP menurut `@@session.time_zone`. Sejak sesi
 * dipin ke UTC (config/database.php) `whereDate()` akan memakai
 * tanggal UTC, sehingga baris pukul 00.00-06.59 WIB jatuh ke tanggal
 * sebelumnya. Helper ini menerjemahkan tanggal bisnis menjadi
 * rentang instant UTC `[awal, akhir)` — pola yang sama dengan
 * ReportService::resolvePeriod() — sehingga hasil filter tidak
 * bergantung zona sesi database maupun driver (MySQL/SQLite).
 */
class BusinessDateFilter
{
    /**
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    public static function apply(Builder $query, string $column, ?string $dateFrom, ?string $dateTo): Builder
    {
        $tz = (string) config('reports.business_timezone', 'Asia/Jakarta');
        $appTz = (string) config('app.timezone', 'UTC');

        if ($dateFrom !== null && $dateFrom !== '') {
            $startUtc = CarbonImmutable::parse($dateFrom, $tz)
                ->startOfDay()
                ->setTimezone($appTz)
                ->format('Y-m-d H:i:s');
            $query->where($column, '>=', $startUtc);
        }

        if ($dateTo !== null && $dateTo !== '') {
            $endExclusiveUtc = CarbonImmutable::parse($dateTo, $tz)
                ->startOfDay()
                ->addDay()
                ->setTimezone($appTz)
                ->format('Y-m-d H:i:s');
            $query->where($column, '<', $endExclusiveUtc);
        }

        return $query;
    }
}
