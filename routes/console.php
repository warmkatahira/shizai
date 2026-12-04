<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

/*
|--------------------------------------------------------------------------
| スケジュール
|--------------------------------------------------------------------------
| DBのバックアップを毎日 AM3:00（日本時間）に取得する（spatie/laravel-backup）。
| アプリのタイムゾーンは UTC のため、timezone を明示して JST の3時に合わせる。
| 古いバックアップは保持設定（config/backup.php）に従って掃除する。
|
| ※本番サーバーで「* * * * * php artisan schedule:run」の cron 登録が必要。
*/
Schedule::command('backup:clean')
    ->dailyAt('02:45')
    ->timezone('Asia/Tokyo');

Schedule::command('backup:run --only-db')
    ->dailyAt('03:00')
    ->timezone('Asia/Tokyo');

/*
| 総務承認待ちのまま24時間以上たった申請を、総務全員と管理者にメールで催促する。
| 1時間ごとに確認し、1つの申請につき1回だけ送る（App\Console\Commands\RemindPendingAffairs）。
*/
Schedule::command('orders:remind-pending-affairs')
    ->hourly()
    ->withoutOverlapping();
